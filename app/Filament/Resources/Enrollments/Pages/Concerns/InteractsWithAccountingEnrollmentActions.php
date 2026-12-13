<?php

namespace App\Filament\Resources\Enrollments\Pages\Concerns;

use App\Actions\Enrollment\RecordRegistrationAdjustmentFinanceConfirmation;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CreateAssessmentFromPublishedFeePlan;
use App\Actions\Finance\CreateContextualFinanceExport;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Finance\IndividualAssessmentSources;
use App\Actions\Finance\MapOfficialReceiptToPayment;
use App\Actions\Finance\PaymentConfirmationService;
use App\Actions\Finance\PromissoryNoteService;
use App\Actions\Finance\RecordApprovedCoverage;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Finance\RevalidateAssessmentEffects;
use App\Actions\Finance\ReverseApprovedCoverage;
use App\Actions\Finance\ReversePaymentPosting;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Actions\StudentLifecycle\RecordLifecycleAccountingReview;
use App\Filament\Resources\FeePlans\Schemas\FeePlanForm;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\CorVersion;
use App\Models\CourseDropRecord;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FinanceExport;
use App\Models\FinancialAccommodation;
use App\Models\Payment;
use App\Models\PaymentEvidenceVersion;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\DecimalMoney;
use App\Support\DisplayDate;
use App\Support\SafeUserNotification;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\RawJs;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

trait InteractsWithAccountingEnrollmentActions
{
    public function recordLifecycleReviewAction(): Action
    {
        return Action::make('recordLifecycleReview')->label('Record review result')->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => $this->isAccountingActor())
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalHeading(fn (): string => ($this->reviewedLifecycleChange['current_result_id'] ?? null) !== null ? 'Correct review result' : 'Record review result')
            ->modalSubmitActionLabel('Record review result')->modalCancelActionLabel(fn (): string => ($this->reviewedLifecycleChange['current_result_id'] ?? null) !== null ? 'Keep current review' : 'Cancel')
            ->mountUsing(function (Schema $schema, array $arguments): void {
                abort_unless($this->isAccountingActor(), 403);
                $reviews = app(LifecycleAccountingReview::class);
                $this->reviewedLifecycleChange = $reviews->snapshot($this->getRecord(), (int) ($arguments['review'] ?? 0));
                $sources = $reviews->financialSources($this->getRecord());
                $this->reviewedLifecycleFinancialSources = collect($sources)->map(fn ($source): string => $reviews->fingerprint($source))->all();
                $this->lifecycleFinancialSourceOptions = collect($sources)->map(fn ($source, string $key): string => $reviews->financialSourceLabel($key, $source))->all();
                $schema->fill();
            })
            ->schema([
                SchemaView::make('filament.admin.enrollments.lifecycle-review-context')
                    ->viewData(function (): array {
                        $event = app(LifecycleAccountingReview::class)->roots()->with('lifecycleReviewSource')->find($this->reviewedLifecycleChange['event_id'] ?? null);

                        return ['case' => $this->getRecord(), 'source' => $event?->lifecycleReviewSource];
                    }),
                Radio::make('outcome')->label('Review result')->required()->live()
                    ->options(fn (): array => LifecycleAccountingReview::outcomes(($this->reviewedLifecycleChange['current_result_id'] ?? null) !== null)),
                Select::make('financial_source')->label('Existing financial record')->searchable()
                    ->options(fn (): array => $this->lifecycleFinancialSourceOptions)
                    ->visible(fn (Get $get): bool => $get('outcome') === LifecycleAccountingReview::FinancialActionRecorded)
                    ->required(fn (Get $get): bool => $get('outcome') === LifecycleAccountingReview::FinancialActionRecorded)
                    ->helperText('Record any needed charge adjustment, approved coverage, or refund reversal in the student account first, then link that record here. Keep this review pending if no matching financial record exists yet.'),
                Textarea::make('reason')->label(fn (Get $get): string => $get('outcome') === LifecycleAccountingReview::FinancialActionRecorded ? 'How this record addresses the change' : 'Reason')
                    ->required()->maxLength(1000)->rows(3),
                Text::make('This records the review only. Fees, academic records, payment clearance and issued documents remain unchanged.'),
            ])
            ->action(function (array $data): void {
                abort_unless($this->isAccountingActor(), 403);
                try {
                    app(RecordLifecycleAccountingReview::class)->execute($this->getRecord(), $this->actor(), $this->reviewedLifecycleChange, $data, $this->reviewedLifecycleFinancialSources);
                    $this->refreshAccountingState('changesPage');
                    $this->resetPage('reviewHistoryPage');
                    Notification::make()->title($data['outcome'] === LifecycleAccountingReview::Pending ? 'Review returned to pending' : 'Review result recorded')->success()->send();
                } catch (ValidationException $exception) {
                    SafeUserNotification::sendError('Review result was not recorded', $exception, persistent: true);
                    throw $exception;
                } catch (Throwable $exception) {
                    SafeUserNotification::sendError(
                        'Review result was not recorded',
                        $exception,
                        'Nothing was saved. Keep this review pending and try again, or contact system support.',
                        persistent: true,
                    );
                    throw ValidationException::withMessages(['reason' => 'Nothing was saved. Try again or contact system support.']);
                }
            });
    }

    public function applicablePublishedFeePlan(): ?FeePlan
    {
        $case = $this->getRecord();

        return FeePlan::query()->with(['charges', 'obligations'])
            ->where('program_id', $case->studentProfile?->program_id ?? $case->admissionApplication?->program_id)
            ->where('term_id', $case->term_id)->where('state', FeePlan::StatePublished)->latest('version')->first();
    }

    /** @return array{initial:bool,adjustment:bool,course_drop:?CourseDropRecord,categories:list<string>} */
    private function individualAssessmentSources(): array
    {
        return $this->individualAssessmentContext ??= $this->actor()->hasRole(User::StaffRoleAccounting)
            ? app(IndividualAssessmentSources::class)->forEnrollment($this->getRecord(), useLoadedRelations: true)
            : ['initial' => false, 'adjustment' => false, 'course_drop' => null, 'categories' => []];
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $charges
     * @param  array<string, mixed>  $enrollmentPayment
     * @param  array<array-key, array<string, mixed>>  $laterPayments
     * @return array{chargeTotal: ?int, paymentTotal: ?int}
     */
    private function assessmentDraftTotals(array $charges, array $enrollmentPayment, array $laterPayments): array
    {
        $money = app(DecimalMoney::class);
        $sum = static function (array $rows) use ($money): ?int {
            if ($rows === [] || collect($rows)->contains(fn (array $row): bool => ! preg_match('/^\d+(\.\d{1,2})?$/', (string) ($row['amount'] ?? '')))) {
                return null;
            }

            return collect($rows)->sum(fn (array $row): int => $money->toCents($row['amount']));
        };

        $paymentRows = array_merge([$enrollmentPayment], $laterPayments);

        return [
            'chargeTotal' => $sum($charges),
            'paymentTotal' => $sum($paymentRows),
        ];
    }

    public function reconcileAssessmentEffectsAction(): Action
    {
        return Action::make('reconcileAssessmentEffects')->label('Match earlier payments and coverage')
            ->icon('heroicon-o-arrows-right-left')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(function (): bool {
                $account = $this->getRecord()->termAccount;

                return $this->isAccountingActor() && $account !== null
                    && (app(TermAccountProjection::class)->forAccount($account)['reconciliation_required'] ?? false);
            })
            ->modalHeading('Match earlier payments to current schedule')
            ->modalDescription('Choose which current payment due date each earlier payment or coverage should apply toward. Original records stay in account history.')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Record mapping')->modalCancelActionLabel('Keep for review')
            ->modalSubmitAction(fn (Action $action): Action|false => ($this->reviewedReconciliation['sources'] ?? []) !== [] ? $action : false)
            ->fillForm(fn (): array => ['mapping' => collect($this->snapshotReconciliation()['sources'] ?? [])
                ->keys()->map(fn (int $id): array => ['source_obligation_id' => $id])->all()])
            ->schema([
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (): array => $this->reconciliationContext()),
                Repeater::make('mapping')->hiddenLabel()->addable(false)->deletable(false)->reorderable(false)->schema([
                    Hidden::make('source_obligation_id'),
                    Text::make(fn (Get $get): string => $this->reconciliationSourceLine((int) $get('source_obligation_id')))->color('neutral')->weight('semibold'),
                    Select::make('target_obligation_id')->label('Apply to')->placeholder('Choose a current payment')
                        ->options(fn (): array => $this->reconciliationTargetOptions())->required(),
                ]),
                Text::make('Assign every earlier source before recording. This updates how amounts count toward the current assessment; it does not move money or add coverage.')->color('neutral'),
            ])
            ->action(function (array $data): void {
                try {
                    [$assessment, $mapping] = $this->reviewedReconciliationMapping($data['mapping'] ?? []);
                    app(RevalidateAssessmentEffects::class)->execute($assessment, $this->actor(), $mapping, null);
                    $this->record = $this->getRecord()->refresh();
                    $this->refreshAccountingState();
                    Notification::make()->title('Earlier payments matched')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Retained effects were not reconciled', $exception);
                }
            });
    }

    private function correctionIdentity(): string
    {
        $case = $this->getRecord()->loadMissing([
            'credentialUser',
            'studentProfile',
            'admissionApplication',
            'term',
        ]);

        return collect([
            AccountingDisplay::learnerName($case),
            AccountingDisplay::learnerIdentifier($case, ''),
            $case->term?->label,
        ])->filter()->implode(' · ');
    }

    /**
     * @param  array<string, string>  $facts
     * @param  list<array{code:string,title:string,section:string,units:float}>  $subjects
     * @return array{identity:string, lead:?string, facts:array<string,string>, subjects:list<array{code:string,title:string,section:string,units:float}>, unavailable:?string}
     */
    private function correctionContext(array $facts = [], ?string $lead = null, ?string $unavailable = null, array $subjects = []): array
    {
        return ['identity' => $this->correctionIdentity(), 'lead' => $lead, 'facts' => $facts, 'subjects' => $subjects, 'unavailable' => $unavailable];
    }

    /**
     * Resolve sorted subject rows for Custom Assessment context and unit prefill.
     * Prefers post-drop active COR courses when applicable, falling back to current proposal items.
     *
     * @return list<array{code:string,title:string,section:string,units:float}>
     */
    private function individualAssessmentSubjectRows(Enrollment $case): array
    {
        $case->loadMissing(['currentProposalVersion.items.section', 'currentCorVersion']);
        $proposal = $case->currentProposalVersion;
        $cor = $case->currentCorVersion;

        $useCorCourses = $cor instanceof CorVersion
            && (int) $cor->enrollment_id === (int) $case->id
            && ! empty($cor->snapshot['courses'])
            && (
                data_get($cor->snapshot, 'change.type') === 'CourseDrop'
                || $proposal === null
                || $proposal->purpose !== RegistrationProposalVersion::PurposeAdjustment
                || (int) $cor->registration_proposal_version_id === (int) $proposal->id
            );

        if ($useCorCourses) {
            return collect($cor->snapshot['courses'])
                ->sortBy([
                    fn (array $a, array $b): int => strtoupper((string) ($a['course_code'] ?? '')) <=> strtoupper((string) ($b['course_code'] ?? '')),
                    fn (array $a, array $b): int => ((int) ($a['course_enrollment_id'] ?? 0)) <=> ((int) ($b['course_enrollment_id'] ?? 0)),
                ])
                ->values()
                ->map(fn (array $row): array => [
                    'code' => (string) ($row['course_code'] ?? ''),
                    'title' => (string) ($row['course_title'] ?? ''),
                    'section' => (string) ($row['section_code'] ?? $row['section_id'] ?? 'Not assigned'),
                    'units' => (float) ($row['units'] ?? 0),
                ])
                ->all();
        }

        return ($proposal?->items ?? collect())
            ->sortBy([
                fn ($a, $b): int => strtoupper((string) ($a->course_code_snapshot ?? '')) <=> strtoupper((string) ($b->course_code_snapshot ?? '')),
                fn ($a, $b): int => ((int) $a->id) <=> ((int) $b->id),
            ])
            ->values()
            ->map(fn ($item): array => [
                'code' => (string) ($item->course_code_snapshot ?? ''),
                'title' => (string) ($item->course_title_snapshot ?? ''),
                'section' => (string) ($item->section?->displayReference() ?? $item->section?->code ?? 'Not assigned'),
                'units' => (float) ($item->units_snapshot ?? 0),
            ])
            ->all();
    }

    /** @return array{identity:string, lead:?string, facts:array<string,string>, subjects:list<array{code:string,title:string,section:string,units:float}>, unavailable:?string} */
    private function individualAssessmentModalContext(): array
    {
        $case = $this->getRecord();
        $proposal = $case->currentProposalVersion;
        $subjectRows = $this->individualAssessmentSubjectRows($case);
        $itemCount = count($subjectRows);
        $units = (float) collect($subjectRows)->sum('units');

        $selectionLabel = match (true) {
            $case->selection_basis === Enrollment::SelectionIndividuallyAdvised => 'Individually Advised',
            $case->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled => 'Authorized adjustment',
            default => 'Special Term / Exception',
        };

        return $this->correctionContext(
            facts: [
                'Selection' => $selectionLabel,
                'Selected load' => ($itemCount > 0 || $proposal !== null)
                    ? $itemCount.' '.Str::plural('subject', $itemCount).' · '.FeePlanForm::formatUnitCount($units).' '.Str::plural('unit', $units)
                    : 'No current proposal',
            ],
            lead: 'Review the selected subject load below before entering the school-approved charges and payment dates.',
            subjects: $subjectRows,
        );
    }

    /** @return array<string, mixed> */
    private function snapshotReconciliation(): array
    {
        $account = $this->getRecord()->termAccount;
        $assessment = $account?->assessments()->where('state', Assessment::StateActive)->latest('version')->first();
        $sources = $assessment !== null ? app(TermAccountProjection::class)->retainedEffects($account, $assessment) : [];
        $earlier = AssessmentObligation::query()->with('assessment:id,version')->whereIn('id', array_column($sources, 'id'))->get()->keyBy('id');

        return $this->reviewedReconciliation = $assessment === null || $sources === [] ? [] : [
            'assessment_id' => $assessment->id,
            'version' => $assessment->version,
            'total' => $this->money($assessment->total),
            'context_fingerprint' => $this->reconciliationAssessmentFingerprint($assessment),
            'sources' => collect($sources)->mapWithKeys(fn (array $source): array => [$source['id'] => [
                'fingerprint' => $this->retainedSourceFingerprint($source),
                'line' => 'Earlier assessment · '.$source['label']
                    .' · payment '.$this->money($source['payment'] / 100).' · coverage '.$this->money($source['committed_coverage'] / 100),
            ]])->all(),
        ];
    }

    private function reconciliationAssessmentFingerprint(Assessment $assessment): string
    {
        $facts = Arr::except($assessment->getAttributes(), ['created_at', 'updated_at']);
        $facts['obligations'] = $assessment->obligations()->orderBy('id')->get()
            ->map(fn (AssessmentObligation $obligation): array => Arr::except($obligation->getAttributes(), ['created_at', 'updated_at']))->all();

        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $source */
    private function retainedSourceFingerprint(array $source): string
    {
        return hash('sha256', json_encode([$source['id'], $source['payment'], $source['committed_coverage']], JSON_THROW_ON_ERROR));
    }

    /** @return array{identity:string, lead:?string, facts:array<string,string>, unavailable:?string} */
    private function reconciliationContext(): array
    {
        if (($this->reviewedReconciliation['sources'] ?? []) === []) {
            return $this->correctionContext(unavailable: 'No retained payment or coverage needs a target in the current assessment. Close this form and review the account.');
        }

        return $this->correctionContext(['Current charges' => $this->reviewedReconciliation['total'], 'Earlier sources to assign' => (string) count($this->reviewedReconciliation['sources'])]);
    }

    private function reconciliationSourceLine(int $sourceId): string
    {
        return $this->reviewedReconciliation['sources'][$sourceId]['line'] ?? 'Retained source unavailable';
    }

    /** @return array<int, string> */
    private function reconciliationTargetOptions(): array
    {
        return AssessmentObligation::query()->where('assessment_id', $this->reviewedReconciliation['assessment_id'] ?? 0)->orderBy('id')->get()
            ->mapWithKeys(fn (AssessmentObligation $obligation): array => [
                $obligation->id => $obligation->label.' ('.$this->money($obligation->amount).')',
            ])->all();
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return array{0: Assessment, 1: array<int, int>}
     */
    private function reviewedReconciliationMapping(array $rows): array
    {
        $reviewed = $this->reviewedReconciliation;
        $stale = fn (string $message): ValidationException => ValidationException::withMessages(['mapping' => $message]);
        $account = $this->getRecord()->termAccount;
        $current = $account?->assessments()->where('state', Assessment::StateActive)->latest('version')->first();
        if ($reviewed === [] || $account === null || $current === null || $current->id !== ($reviewed['assessment_id'] ?? null)
            || ! hash_equals($reviewed['context_fingerprint'] ?? '', $this->reconciliationAssessmentFingerprint($current))) {
            throw $stale('The current assessment changed after you opened this form. Close it and review the account again.');
        }
        $sources = collect(app(TermAccountProjection::class)->retainedEffects($account, $current))
            ->mapWithKeys(fn (array $source): array => [$source['id'] => $this->retainedSourceFingerprint($source)]);
        if ($sources->all() !== collect($reviewed['sources'])->map(fn (array $source): string => $source['fingerprint'])->all()) {
            throw $stale('The retained payment or coverage changed after you opened this form. Close it and review the account again.');
        }
        $rows = array_values($rows);
        $ids = array_map(fn (array $row): int => (int) ($row['source_obligation_id'] ?? 0), $rows);
        if (count($ids) !== $sources->count() || count(array_unique($ids)) !== count($ids) || array_diff($ids, $sources->keys()->all()) !== []) {
            throw $stale('Choose exactly one target for every retained source listed.');
        }
        $targets = array_map(fn (array $row): int => (int) ($row['target_obligation_id'] ?? 0), $rows);
        if (array_diff($targets, $current->obligations()->pluck('id')->all()) !== []) {
            throw $stale('Every target must be an obligation of the current assessment.');
        }

        return [$current, array_combine($ids, $targets)];
    }

    private function evidenceTargetSummary(mixed $evidenceId): string
    {
        $evidence = $this->getRecord()->termAccount?->paymentEvidenceVersions()->find($evidenceId);
        if (! $evidence instanceof PaymentEvidenceVersion) {
            return 'Select the evidence to inspect its captured assessment and named obligations before verification.';
        }
        $targets = collect($evidence->obligation_snapshot ?? []);

        return 'Captured assessment '.($evidence->assessment_id ?? 'unavailable').'. Named targets: '.($targets->isEmpty()
            ? 'Unavailable; obtain current source review before posting.'
            : $targets->map(fn (array $target): string => ($target['label'] ?? $target['code'] ?? 'Obligation '.($target['id'] ?? $target['assessment_obligation_id'] ?? '')).' · '.(isset($target['available_balance']) ? $this->money($target['available_balance']) : 'Captured amount unavailable'))->implode('; '))
            .($evidence->possible_duplicate ? ' Possible duplicate: compare the original external source before posting.' : '');
    }

    public function createAssessmentAction(): Action
    {
        return Action::make('createAssessment')
            ->label('Apply standard fee plan')
            ->icon('heroicon-o-document-currency-dollar')
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting)
                && $this->hasCurrentReservedProposal() && $this->applicablePublishedFeePlan() !== null)
            ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting))
            ->modalHeading('Apply standard fee plan')
            ->modalDescription('Check the approved charges and payment dates before recording this assessment.')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalSubmitActionLabel('Record assessment')
            ->fillForm(fn (): array => [
                'reviewed_proposal_id' => $this->getRecord()->current_proposal_version_id,
                'reviewed_fee_plan_id' => $this->applicablePublishedFeePlan()?->id,
            ])
            ->schema([
                Hidden::make('reviewed_proposal_id')->required(),
                Hidden::make('reviewed_fee_plan_id')->required(),
                SchemaView::make('filament.admin.enrollments.fee-plan-confirmation')->viewData(function (Get $get): array {
                    $case = $this->getRecord();
                    $plan = FeePlan::query()->with(['charges', 'obligations'])
                        ->where('program_id', $case->studentProfile?->program_id ?? $case->admissionApplication?->program_id)
                        ->where('term_id', $case->term_id)
                        ->find($get('reviewed_fee_plan_id'));

                    if (! $plan instanceof FeePlan) {
                        return [
                            'case' => $case,
                            'plan' => null,
                            'units' => 0.0,
                            'materializedCharges' => [],
                            'materializedObligations' => [],
                            'totalCents' => 0,
                        ];
                    }

                    $units = (float) ($case->currentProposalVersion?->items->sum('units_snapshot') ?? 0);
                    $calculator = app(FeePlanCalculator::class);
                    $money = app(DecimalMoney::class);
                    $materializedCharges = $calculator->materializeChargesForUnits($plan->charges, $units);
                    $totalCents = collect($materializedCharges)->sum(
                        fn (array $row): int => $money->toCents($row['amount']),
                    );
                    $materializedObligations = $calculator->materializeObligationsForTotal(
                        $plan->obligations->sortBy('sequence'),
                        $totalCents,
                    );

                    return [
                        'case' => $case,
                        'plan' => $plan,
                        'units' => $units,
                        'materializedCharges' => $materializedCharges,
                        'materializedObligations' => $materializedObligations,
                        'totalCents' => $totalCents,
                    ];
                }),
            ])
            ->action(function (array $data): void {
                try {
                    app(CreateAssessmentFromPublishedFeePlan::class)->execute(
                        $this->getRecord(), $this->actor(),
                        expectedProposalVersionId: (int) $data['reviewed_proposal_id'],
                        expectedFeePlanId: (int) $data['reviewed_fee_plan_id'],
                    );
                    $this->reservedInitialContext = null;
                    $this->refreshAccountingState();
                    Notification::make()->title('Assessment recorded')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Assessment was not recorded', $exception);
                }
            });
    }

    public function recordIndividualAssessmentAction(): Action
    {
        $sources = $this->individualAssessmentSources();
        $categories = collect($sources['categories'])->mapWithKeys(fn (string $category): array => [$category => $this->individualAssessmentCategoryLabel($category)])->all();
        $categoryFields = count($categories) === 1 ? [
            Hidden::make('category')->required(),
            Text::make('Assessment type: '.(reset($categories) ?: 'Unavailable'))->columnSpanFull(),
        ] : [
            Select::make('category')->label('Assessment type')->options($categories)->required()->live()->columnSpanFull(),
        ];

        return Action::make('recordIndividualAssessment')
            ->label('Enter custom assessment')
            ->icon('heroicon-o-document-currency-dollar')
            ->modalHeading('Custom assessment')
            ->modalDescription('Enter school-approved custom charges and payment dates for this student.')
            ->modalWidth(Width::FiveExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal accounting-assessment-modal'])
            ->modalSubmitActionLabel('Record assessment')
            ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting))
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting) && $sources['categories'] !== [])
            ->fillForm(function () use ($categories, $sources): array {
                $units = (float) collect($this->individualAssessmentSubjectRows($this->getRecord()))->sum('units');

                return [
                    'reviewed_proposal_id' => $this->getRecord()->current_proposal_version_id,
                    'reviewed_drop_id' => $sources['course_drop']?->id,
                    'category' => array_key_first($categories),
                    'tuition_rate_per_unit' => null,
                    'tuition_units' => $units > 0 ? FeePlanForm::formatUnitCount($units) : null,
                    'charges' => [['label' => '', 'amount' => null, 'quantity' => null, 'rate' => null, 'line_type' => null]],
                    'enrollment_payment' => ['amount' => null, 'due_at' => null],
                    'later_payments' => [],
                ];
            })
            ->schema([
                Hidden::make('reviewed_proposal_id')->required(),
                Hidden::make('reviewed_drop_id'),
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (): array => $this->individualAssessmentModalContext())
                    ->columnSpanFull(),
                ...$categoryFields,
                SchemaSection::make('Charges')
                    ->description('Add each approved charge and its amount for this assessment.')
                    ->afterHeader([
                        Action::make('loadFromPublishedFeePlan')
                            ->label('Copy from standard fee plan')
                            ->icon('heroicon-o-arrow-down-on-square')
                            ->color('gray')
                            ->visible(fn (): bool => $this->applicablePublishedFeePlan() !== null)
                            ->action(function (Get $get, Set $set): void {
                                $plan = $this->applicablePublishedFeePlan();
                                if ($plan === null) {
                                    return;
                                }

                                $calculator = app(FeePlanCalculator::class);
                                $money = app(DecimalMoney::class);
                                $proposalUnits = (float) collect($this->individualAssessmentSubjectRows($this->getRecord()))->sum('units');
                                $rawUnits = $get('tuition_units');
                                $units = filled($rawUnits) && is_numeric(str_replace(',', '', trim((string) $rawUnits)))
                                    ? max(0.0, (float) str_replace(',', '', trim((string) $rawUnits)))
                                    : $proposalUnits;

                                $perUnitCharge = $plan->charges->first(fn ($charge): bool => $calculator->isPerUnitCharge($charge));
                                if ($perUnitCharge !== null) {
                                    $set('tuition_rate_per_unit', (string) $perUnitCharge->amount);
                                    if (blank($rawUnits) && $units > 0) {
                                        $set('tuition_units', FeePlanForm::formatUnitCount($units));
                                    }
                                }

                                $materializedCharges = $calculator->materializeChargesForUnits($plan->charges, $units);
                                $charges = collect($materializedCharges)
                                    ->map(fn (array $charge): array => [
                                        'label' => $charge['label'],
                                        'amount' => $charge['amount'],
                                        'quantity' => $charge['quantity'] ?? null,
                                        'rate' => $charge['rate'] ?? null,
                                        'line_type' => $charge['line_type'] ?? 'fixed',
                                    ])
                                    ->values()
                                    ->all();

                                if ($charges !== []) {
                                    $set('charges', $charges);
                                }

                                $totalCents = collect($materializedCharges)->sum(
                                    fn (array $charge): int => $money->toCents($charge['amount']),
                                );
                                $obligations = collect($calculator->materializeObligationsForTotal(
                                    $plan->obligations->sortBy('sequence'),
                                    $totalCents,
                                ))->values();

                                if ($obligations->isNotEmpty()) {
                                    $first = $obligations->first();
                                    $firstDueAt = $first['due_at'] ?? null;
                                    $set('enrollment_payment', [
                                        'amount' => (string) $first['amount'],
                                        'due_at' => $firstDueAt instanceof \DateTimeInterface
                                            ? CarbonImmutable::instance($firstDueAt)->timezone(config('app.display_timezone'))->format('Y-m-d H:i:s')
                                            : $firstDueAt,
                                    ]);
                                    $set('later_payments', $obligations->slice(1)->values()->map(function (array $obligation): array {
                                        $dueAt = $obligation['due_at'] ?? null;

                                        return [
                                            'label' => (string) ($obligation['label'] ?? ''),
                                            'amount' => (string) $obligation['amount'],
                                            'due_at' => $dueAt instanceof \DateTimeInterface
                                                ? CarbonImmutable::instance($dueAt)->timezone(config('app.display_timezone'))->format('Y-m-d H:i:s')
                                                : $dueAt,
                                        ];
                                    })->all());
                                }
                            }),
                    ])
                    ->contained(false)
                    ->extraAttributes(['class' => 'accounting-finance-form-section'])
                    ->schema([
                        FeePlanForm::tuitionCalculatorSection(includeCode: false),
                        Repeater::make('charges')->label('Charges')->hiddenLabel()->addActionLabel('Add charge')->reorderable(false)
                            ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? (string) $state['label'] : 'Charge')
                            ->deletable(fn (?array $state): bool => count($state ?? []) > 1)
                            ->schema([
                                Hidden::make('quantity'),
                                Hidden::make('rate'),
                                Hidden::make('line_type'),
                                TextInput::make('label')->label('Charge name')->required()->maxLength(255),
                                TextInput::make('amount')->label('Amount')->numeric()->minValue(0)->prefix('PHP')->required()->live(onBlur: true),
                            ])->minItems(1)->columns(['default' => 1, 'md' => 2]),
                    ])->columnSpanFull(),
                SchemaSection::make(fn (Get $get): string => $get('category') === Assessment::CategoryAuthorizedAdjustment ? 'Payment dates for this change' : 'Payment dates')
                    ->description('Set the amount and due date for each payment. Dates use '.config('app.display_timezone').'.')
                    ->afterHeader([
                        Action::make('matchEnrollmentPaymentToCharges')
                            ->label('Match enrollment payment to total charges')
                            ->icon('heroicon-o-calculator')
                            ->color('gray')
                            ->visible(fn (Get $get): bool => empty($get('later_payments')))
                            ->action(function (Get $get, Set $set): void {
                                $totals = $this->assessmentDraftTotals($get('charges') ?? [], $get('enrollment_payment') ?? [], []);
                                if ($totals['chargeTotal'] !== null) {
                                    $set('enrollment_payment.amount', number_format($totals['chargeTotal'] / 100, 2, '.', ''));
                                }
                            }),
                    ])
                    ->contained(false)
                    ->extraAttributes(['class' => 'accounting-finance-form-section'])
                    ->schema([
                        Group::make([
                            Text::make(fn (Get $get): string => $get('../category') === Assessment::CategoryAuthorizedAdjustment ? 'Additional payment for this change' : 'Enrollment payment')->weight('medium'),
                            TextInput::make('amount')->label('Amount')->numeric()->minValue(0)->prefix('PHP')->required()->live(onBlur: true),
                            DateTimePicker::make('due_at')
                                ->label('Due date and time')
                                ->timezone(DisplayDate::timezone())
                                ->helperText(DisplayDate::timezone())
                                ->required()
                                ->seconds(false)
                                ->minDate(fn () => DisplayDate::today())
                                ->validationMessages([
                                    'after_or_equal' => 'Due date and time cannot be in the past.',
                                ]),
                        ])->statePath('enrollment_payment')->columns(['default' => 1, 'md' => 3]),
                        TextInput::make('no_payment_required_authority_reference')->label('Approval for no enrollment payment')
                            ->helperText('Name the school authority allowing a zero enrollment payment.')
                            ->required(fn (Get $get): bool => filled($get('enrollment_payment.amount')) && (float) $get('enrollment_payment.amount') === 0.0)
                            ->visible(fn (Get $get): bool => filled($get('enrollment_payment.amount')) && (float) $get('enrollment_payment.amount') === 0.0)
                            ->maxLength(255),
                        Repeater::make('later_payments')->hiddenLabel()->addActionLabel('Add later payment')->defaultItems(0)->reorderable(false)
                            ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? (string) $state['label'] : 'Later payment')
                            ->schema([
                                TextInput::make('label')
                                    ->label('Payment label')
                                    ->placeholder('e.g., Midterm, Finals, or Installment 2')
                                    ->default(fn (Get $get): string => match (count((array) ($get('../../later_payments') ?? []))) {
                                        0, 1 => 'Midterm',
                                        2 => 'Finals',
                                        default => 'Installment '.(count((array) ($get('../../later_payments') ?? [])) + 1),
                                    })
                                    ->maxLength(255),
                                TextInput::make('amount')->label('Amount')->numeric()->minValue(0)->prefix('PHP')->required()->live(onBlur: true),
                                DateTimePicker::make('due_at')
                                    ->label('Due date and time')
                                    ->timezone(DisplayDate::timezone())
                                    ->helperText(DisplayDate::timezone())
                                    ->required()
                                    ->seconds(false)
                                    ->minDate(fn () => DisplayDate::today())
                                    ->validationMessages([
                                        'after_or_equal' => 'Due date and time cannot be in the past.',
                                    ])
                                    ->rule(function (Get $get): Closure {
                                        return function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                            if (blank($value)) {
                                                return;
                                            }
                                            $dueAt = DisplayDate::parseDisplayDateTime((string) $value);
                                            if ($dueAt === null) {
                                                return;
                                            }
                                            $enrollmentDueRaw = $get('../../enrollment_payment.due_at');
                                            $enrollmentDueAt = is_scalar($enrollmentDueRaw)
                                                ? DisplayDate::parseStoredDateTimeUtc((string) $enrollmentDueRaw)?->setTimezone(DisplayDate::timezone())
                                                : null;
                                            if ($enrollmentDueAt !== null && $dueAt->lt($enrollmentDueAt)) {
                                                $fail('Later payment due date and time must be on or after the enrollment payment due date.');

                                                return;
                                            }
                                            $items = $get('../../later_payments');
                                            if (! is_array($items)) {
                                                return;
                                            }
                                            $parts = explode('.', $attribute);
                                            $currentKey = count($parts) >= 2 ? $parts[count($parts) - 2] : null;
                                            $previousDueAt = null;
                                            foreach ($items as $key => $item) {
                                                if ((string) $key === (string) $currentKey) {
                                                    if ($previousDueAt !== null && $dueAt->lt($previousDueAt)) {
                                                        $fail('Later payment due dates must stay in chronological order.');
                                                    }

                                                    return;
                                                }
                                                $itemDueRaw = is_array($item) ? ($item['due_at'] ?? null) : null;
                                                $itemDueAt = is_scalar($itemDueRaw)
                                                    ? DisplayDate::parseStoredDateTimeUtc((string) $itemDueRaw)?->setTimezone(DisplayDate::timezone())
                                                    : null;
                                                if ($itemDueAt !== null) {
                                                    $previousDueAt = $itemDueAt;
                                                }
                                            }
                                        };
                                    }),
                            ])->columns(['default' => 1, 'md' => 3]),
                    ])->columnSpanFull(),
                SchemaSection::make('School approval')
                    ->description('Optionally note an external approval memo or reference; the recording timestamp is stamped automatically.')
                    ->contained(false)
                    ->extraAttributes(['class' => 'accounting-finance-form-section'])
                    ->schema([
                        TextInput::make('authority_reference')
                            ->label('External approval memo or reference (optional)')
                            ->placeholder('e.g., Memo 2026-014 or approving office')
                            ->helperText('Optional for routine irregular loads; record when an external memo or approval document applies.')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        SchemaView::make('filament.components.auto-attribution-strip')
                            ->viewData(['actionLabel' => 'Recorded automatically by']),
                    ])->columnSpanFull(),
                SchemaView::make('filament.admin.enrollments.accounting-draft-totals')
                    ->viewData(fn (Get $get): array => $this->assessmentDraftTotals($get('charges') ?? [], $get('enrollment_payment') ?? [], $get('later_payments') ?? []))
                    ->columnSpanFull(),
            ])
            ->action(function (array $data): void {
                try {
                    $money = app(DecimalMoney::class);
                    $charges = collect($data['charges'])->values()->map(function (array $row, int $index) use ($money): array {
                        $amount = $money->normalize((string) $row['amount']);
                        $charge = [
                            'code' => 'CHARGE-'.($index + 1),
                            'label' => $row['label'],
                            'amount' => $amount,
                        ];

                        if (($row['line_type'] ?? null) === 'per_unit'
                            && filled($row['quantity'] ?? null)
                            && filled($row['rate'] ?? null)
                            && (int) round((float) $row['quantity'] * (float) $row['rate'] * 100) === $money->toCents($amount)) {
                            $charge['quantity'] = number_format((float) $row['quantity'], 4, '.', '');
                            $charge['rate'] = $money->normalize((string) $row['rate']);
                            $charge['line_type'] = 'per_unit';
                        } elseif (preg_match('/\(\s*([\d.]+)\s+units?\s*@\s*PHP\s*([\d,]+\.\d{2})\/unit\s*\)/i', (string) ($row['label'] ?? ''), $matches) === 1) {
                            $parsedUnits = (float) $matches[1];
                            $parsedRate = str_replace(',', '', $matches[2]);
                            if ((int) round($parsedUnits * (float) $parsedRate * 100) === $money->toCents($amount)) {
                                $charge['quantity'] = number_format($parsedUnits, 4, '.', '');
                                $charge['rate'] = $money->normalize($parsedRate);
                                $charge['line_type'] = 'per_unit';
                            }
                        } else {
                            $charge['quantity'] = '1.0000';
                            $charge['rate'] = $amount;
                            $charge['line_type'] = 'fixed';
                        }

                        return $charge;
                    })->all();
                    $payments = collect([$data['enrollment_payment'], ...array_values($data['later_payments'] ?? [])])
                        ->map(fn (array $row, int $index): array => [
                            'code' => $index === 0 ? 'ENROLLMENT' : 'PAYMENT-'.($index + 1),
                            'label' => $index === 0
                                ? ($data['category'] === Assessment::CategoryAuthorizedAdjustment ? 'Additional payment for this change' : 'Enrollment payment')
                                : (filled($row['label'] ?? null) ? trim((string) $row['label']) : 'Later payment '.($index)),
                            'purpose' => $index === 0 ? 'Enrollment' : 'TermPayment',
                            'amount' => (string) $row['amount'], 'due_at' => $row['due_at'], 'required_for_enrollment' => $index === 0,
                        ])->all();
                    $drop = filled($data['reviewed_drop_id'] ?? null)
                        ? CourseDropRecord::query()->where('enrollment_id', $this->getRecord()->id)->findOrFail((int) $data['reviewed_drop_id']) : null;
                    app(RecordAuthorizedIndividualAssessment::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        $data['category'],
                        filled($data['authority_reference'] ?? null) ? trim((string) $data['authority_reference']) : null,
                        DisplayDate::today(),
                        $charges,
                        $payments,
                        $data['no_payment_required_authority_reference'] ?? null,
                        courseDrop: $drop,
                        expectedProposalVersionId: (int) $data['reviewed_proposal_id'],
                    );
                    $this->individualAssessmentContext = null;
                    $this->refreshAccountingState();
                    Notification::make()->title('Assessment recorded')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Assessment was not recorded', $exception);
                }
            });
    }

    public function recordApprovedCoverageAction(): Action
    {
        $replacements = $this->replacementCoverageOptions();

        return Action::make('recordApprovedCoverage')
            ->label('Record approved coverage')
            ->icon('heroicon-o-shield-check')
            ->modalHeading('Record approved coverage')
            ->modalDescription('Record the approved scholarship, sponsorship or subsidy against a named fee.')
            ->modalSubmitActionLabel('Record coverage')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor()
                && ($this->coverageFeeOptions() !== [] || $replacements !== []))
            ->fillForm(fn (): array => [
                'reviewed_assessment_id' => $this->accountingViewData()['assessment']?->id,
                'mode' => $this->coverageFeeOptions() !== [] ? 'new' : 'replace',
            ])
            ->schema([
                Hidden::make('reviewed_assessment_id')->required(),
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (): array => $this->correctionContext())
                    ->columnSpanFull(),
                ...($replacements !== [] ? [
                    Radio::make('mode')->label('Coverage entry')->options(fn (): array => [
                        ...($this->coverageFeeOptions() !== [] ? ['new' => 'New coverage'] : []), 'replace' => 'Replace existing coverage',
                    ])->required()->live()->afterStateUpdated(function (Set $set): void {
                        $set('obligation_id', null);
                        $set('supersedes_coverage_id', null);
                    }),
                ] : [Hidden::make('mode')->default('new')->required()]),
                Select::make('supersedes_coverage_id')->label('Approval to replace')->options($replacements)
                    ->visible(fn (Get $get): bool => $get('mode') === 'replace')
                    ->required(fn (Get $get): bool => $get('mode') === 'replace')->live()
                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                        $previous = $this->replacementCoverages()->firstWhere('id', (int) $state);
                        $set('category', $previous?->category);
                        $set('safe_source_description', $previous?->safe_source_description);
                        $set('amount', $previous?->amount);
                    }),
                Text::make(function (Get $get): string {
                    $previous = $this->replacementCoverages()->firstWhere('id', (int) $get('supersedes_coverage_id'));

                    return $previous ? $previous->obligation?->label.' · Existing coverage '.$this->money($previous->amount).'. The replacement remains on this fee. Previous approval stays in account history.' : 'Choose the existing approval to replace.';
                })->visible(fn (Get $get): bool => $get('mode') === 'replace'),
                Select::make('obligation_id')->label('Fee to cover')->options(fn (): array => $this->coverageFeeOptions())
                    ->helperText('Only fees with available balance can receive new coverage.')
                    ->visible(fn (Get $get): bool => $get('mode') !== 'replace')
                    ->required(fn (Get $get): bool => $get('mode') !== 'replace'),
                Grid::make(['md' => 2])->schema([
                    Select::make('category')->label('Coverage type')->options(collect(ApprovedCoverage::Categories)->mapWithKeys(fn (string $category): array => [$category => AccountingDisplay::coverageCategoryLabel($category)])->all())->required(),
                    TextInput::make('amount')->label('Amount')->numeric()->minValue(0.01)->prefix('PHP')->required(),
                ]),
                TextInput::make('safe_source_description')->label('Funding source')->required()->maxLength(255),
                TextInput::make('authority_reference')->label('External approval memo or reference')->placeholder('e.g., Voucher 2026-014 or approving office')->required()->maxLength(255),
                DatePicker::make('effective_date')->label('Effective from')->helperText('Coverage reduces the balance from this date.')->required(),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Recorded automatically by']),
            ])
            ->action(function (array $data): void {
                abort_unless($this->isAccountingActor(), 403);
                try {
                    $account = $this->getRecord()->termAccount()->firstOrFail();
                    $assessment = $account->assessments()->where('state', Assessment::StateActive)->latest('version')->firstOrFail();
                    if ((int) $data['reviewed_assessment_id'] !== (int) $assessment->id) {
                        throw ValidationException::withMessages(['coverage' => 'The assessment changed. Close this form and review the current fees before recording coverage.']);
                    }
                    $previous = $data['mode'] === 'replace'
                        ? $this->replacementCoverages()->firstWhere('id', (int) $data['supersedes_coverage_id']) : null;
                    if ($data['mode'] === 'replace' && $previous === null) {
                        throw ValidationException::withMessages(['coverage' => 'That approval is no longer available to replace. Review the current coverage record.']);
                    }
                    $obligation = $assessment->obligations()->findOrFail($previous?->assessment_obligation_id ?? (int) $data['obligation_id']);
                    app(RecordApprovedCoverage::class)->execute(
                        $account,
                        $obligation,
                        [
                            'category' => $data['category'],
                            'safe_source_description' => $data['safe_source_description'],
                            'amount' => (string) $data['amount'],
                            'authority_reference' => $data['authority_reference'],
                            'authority_date' => DisplayDate::todayString(),
                            'effective_date' => $data['effective_date'],
                            'supersedes_coverage_id' => $previous?->id,
                        ],
                        $this->actor(),
                    );
                    Notification::make()->title('Approved coverage recorded')->success()->send();
                    $this->refreshAccountingState('accountHistoryCoveragePage');
                } catch (Throwable $exception) {
                    $this->failure('Coverage was not recorded', $exception);
                }
            });
    }

    public function verifyPaymentEvidenceAction(): Action
    {
        return Action::make('verifyPaymentEvidence')
            ->label('Verify payment')
            ->modalHeading('Record verified payment')
            ->modalDescription('Recording creates a verified payment and applies it to the targets below.')
            ->modalSubmitActionLabel('Record verified payment')
            ->modalCancelActionLabel('Keep under review')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->icon('heroicon-o-check-circle')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor()
                && ($this->selectedPaymentProof() !== null || $this->isRestoredMountedAction('verifyPaymentEvidence')))
            ->fillForm(fn (): array => ['evidence_id' => $this->selectedPaymentProof()?->id,
                'actual_verified_amount' => $this->selectedPaymentProof()?->claimed_amount])
            ->schema([
                $this->selectedProofField(),
                SchemaView::make('filament.admin.enrollments.payment-proof-context')->viewData(fn (): array => $this->paymentProofViewData()),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('actual_verified_amount')->label('Verified amount')->numeric()->minValue(0.01)->prefix('PHP')->required()->live(onBlur: true)
                        ->helperText('Enter the amount confirmed by the independent source.'),
                    TextInput::make('or_number')->label('Official Receipt (OR) number (optional)')->maxLength(100)
                        ->helperText('Optional. Enter the Official Receipt number now, or map it later from payment history.'),
                ]),
                TextInput::make('external_check_reference')->label('Bank, e-wallet, or cashier reference')->required()->maxLength(255)
                    ->helperText('Enter the bank transaction number, e-wallet reference, or cashier confirmation note used to verify this payment.'),
                SchemaView::make('filament.admin.enrollments.payment-proof-allocation')
                    ->viewData(fn (Get $get): array => $this->paymentProofViewData($get('actual_verified_amount'))),
            ])
            ->action(function (array $data): void {
                try {
                    DB::transaction(function () use ($data): void {
                        $payment = app(ReviewPaymentEvidence::class)->verify(
                            $this->boundSubmittedProof((int) $data['evidence_id']),
                            $this->actor(),
                            (string) $data['actual_verified_amount'],
                            $data['external_check_reference'],
                        );

                        if (filled($data['or_number'] ?? null)) {
                            app(MapOfficialReceiptToPayment::class)->execute(
                                $payment,
                                trim((string) $data['or_number']),
                                $this->actor(),
                            );
                        }
                    });
                    $this->paymentProofId = null;
                    $this->refreshAccountingState();
                    $this->sendPostPaymentAutoEnrollmentNotification('Payment verified', 'Payment receipt verified');
                    if ($this->isAccountingWorkspace()) {
                        $this->resetPage('accountHistoryPaymentPage');
                        $this->resetPage('accountHistoryProofPage');
                    } else {
                        $this->redirectToEnrollment();
                    }
                } catch (Throwable $exception) {
                    $this->failure('Receipt was not verified', $exception);
                }
            });
    }

    public function recordOnsitePaymentAction(): Action
    {
        return Action::make('recordOnsitePayment')
            ->label('Record onsite payment')
            ->icon('heroicon-o-banknotes')
            ->modalHeading('Record onsite payment')
            ->modalDescription('Record a walk-in cash, e-wallet, or bank transfer payment collected by Accounting and apply it directly to this account.')
            ->modalSubmitActionLabel('Record payment')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->isAccountingActor())
            ->visible(fn (): bool => $this->canRecordOnsitePayment())
            ->fillForm(function (): array {
                $position = $this->accountingViewData()['position'] ?? null;
                $money = app(DecimalMoney::class);
                $currentDue = (string) ($position['current_due'] ?? '0');
                $remaining = (string) ($position['remaining_balance'] ?? '0');
                $defaultAmount = $money->toCents($currentDue) > 0 ? $currentDue : $remaining;

                return [
                    'channel' => 'cash',
                    'amount' => $money->toCents($defaultAmount) > 0 ? $defaultAmount : null,
                    'confirmed_at' => DisplayDate::now(),
                ];
            })
            ->schema([
                Select::make('channel')
                    ->label('Payment channel')
                    ->options(Payment::manualConfirmationChannelOptions())
                    ->default('cash')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set): mixed => $set('channel_account_id', null)),
                Select::make('channel_account_id')
                    ->label('School receiving account (optional)')
                    ->options(fn (Get $get): array => app(SchoolPaymentChannels::class)->accountOptionsForGroup((string) ($get('channel') ?? '')))
                    ->visible(fn (Get $get): bool => ($channel = (string) ($get('channel') ?? 'cash')) !== 'cash'
                        && app(SchoolPaymentChannels::class)->accountOptionsForGroup($channel) !== [])
                    ->placeholder('Choose the school account received on (optional)')
                    ->helperText('Optional. Captures the specific bank or e-wallet account in the payment record.')
                    ->live(),
                Grid::make(['md' => 2])->schema([
                    TextInput::make('amount')
                        ->label('Payment amount')
                        ->mask(RawJs::make('$money($input)'))
                        ->stripCharacters(',')
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('PHP')
                        ->extraInputAttributes(['inputmode' => 'decimal'])
                        ->helperText('Applies automatically to the oldest unpaid payment date first. Partial and advance payments are supported.')
                        ->required(),
                    TextInput::make('or_number')
                        ->label('Official Receipt (OR) number')
                        ->maxLength(100)
                        ->required(fn (Get $get): bool => $get('channel') === 'cash')
                        ->helperText(fn (Get $get): string => $get('channel') === 'cash'
                            ? 'Required for cash payments collected at the campus cashier.'
                            : 'Optional. Enter the Official Receipt (OR) number now or map it later from history.'),
                ]),
                Grid::make(['md' => 2])->schema([
                    TextInput::make('payment_reference')
                        ->label('Payment or transfer reference')
                        ->maxLength(120)
                        ->required(fn (Get $get): bool => $get('channel') !== 'cash')
                        ->helperText(function (Get $get): string {
                            $channel = (string) ($get('channel') ?? 'cash');
                            if ($channel === 'cash') {
                                return 'Optional for cash. Leave blank to generate a cashier reference automatically.';
                            }
                            $snapshot = app(SchoolPaymentChannels::class)->resolveAccountSnapshot(
                                $channel,
                                filled($get('channel_account_id')) ? (string) $get('channel_account_id') : null,
                            );

                            return SchoolPaymentChannels::referenceGuidance($channel, $snapshot['provider_or_bank'] ?? null)['hint'];
                        }),
                    DateTimePicker::make('confirmed_at')
                        ->label('Payment date and time')
                        ->timezone(DisplayDate::timezone())
                        ->helperText(DisplayDate::timezone())
                        ->maxDate(fn () => DisplayDate::now()),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                abort_unless($this->isAccountingActor(), 403);
                try {
                    $channel = (string) ($data['channel'] ?? 'cash');
                    $channelSnapshot = $channel !== 'cash'
                        ? app(SchoolPaymentChannels::class)->resolveAccountSnapshot(
                            $channel,
                            filled($data['channel_account_id'] ?? null) ? (string) $data['channel_account_id'] : null,
                        )
                        : null;
                    $reference = filled($data['payment_reference'] ?? null)
                        ? trim((string) $data['payment_reference'])
                        : ($channel === 'cash'
                            ? 'CASH-'.$this->getRecord()->id.'-'.strtoupper(Str::random(6))
                            : null);
                    $orNumber = filled($data['or_number'] ?? null)
                        ? trim((string) $data['or_number'])
                        : null;
                    $confirmedAt = DisplayDate::parseStoredDateTimeUtc($data['confirmed_at'] ?? null);

                    app(PaymentConfirmationService::class)->confirmManualPayment(
                        enrollmentId: (int) $this->getRecord()->id,
                        amount: str_replace(',', '', trim((string) $data['amount'])),
                        channel: $channel,
                        paymentReference: $reference,
                        actor: $this->actor(),
                        confirmedAt: $confirmedAt,
                        orNumber: $orNumber,
                        channelSnapshot: $channelSnapshot,
                    );

                    $this->refreshAccountingState('accountHistoryPaymentPage');

                    $this->sendPostPaymentAutoEnrollmentNotification(
                        'Onsite payment recorded',
                        'Onsite payment recorded and applied to this account.',
                    );
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (RuntimeException $exception) {
                    $this->failure('Onsite payment was not recorded', $exception);
                    $action->halt();
                } catch (Throwable $exception) {
                    $this->failure('Onsite payment was not recorded', $exception);
                    $action->halt();
                }
            });
    }

    public function mapOfficialReceiptAction(): Action
    {
        return Action::make('mapOfficialReceipt')
            ->label('Map OR number')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->size('sm')
            ->modalHeading('Map Official Receipt number')
            ->modalDescription('Assign the physical Official Receipt (OR) number to this verified payment.')
            ->modalSubmitActionLabel('Save OR number')
            ->modalWidth(Width::Medium)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->authorize(function (array $arguments): bool {
                $payment = $this->paymentForOfficialReceiptMapping($arguments);

                return $this->actor()->canAuthenticate()
                    && $this->isAccountingActor()
                    && $payment !== null
                    && Gate::allows('mapOfficialReceipt', $payment);
            })
            ->visible(function (array $arguments): bool {
                $payment = $this->paymentForOfficialReceiptMapping($arguments);

                return $this->isAccountingActor()
                    && $payment !== null
                    && Gate::allows('mapOfficialReceipt', $payment);
            })
            ->mountUsing(function (Schema $schema, array $arguments): void {
                $payment = $this->paymentForOfficialReceiptMapping($arguments);
                abort_unless($payment !== null && Gate::allows('mapOfficialReceipt', $payment), 403);
                $schema->fill(['payment_id' => $payment->id]);
            })
            ->schema([
                Hidden::make('payment_id')->required(),
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (Get $get): array => $this->officialReceiptPaymentContext($get('payment_id'))),
                TextInput::make('or_number')
                    ->label('Official Receipt (OR) number')
                    ->required()
                    ->maxLength(100)
                    ->helperText('Enter the unique physical Official Receipt number issued for this payment.'),
            ])
            ->action(function (array $data, Action $action): void {
                abort_unless($this->isAccountingActor(), 403);
                $payment = $this->getRecord()->termAccount?->payments()->find((int) ($data['payment_id'] ?? 0));
                abort_unless($payment instanceof Payment && Gate::allows('mapOfficialReceipt', $payment), 403);

                try {
                    app(MapOfficialReceiptToPayment::class)->execute(
                        $payment,
                        trim((string) $data['or_number']),
                        $this->actor(),
                    );

                    $this->refreshAccountingState();

                    Notification::make()
                        ->title('Official Receipt mapped')
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (RuntimeException $exception) {
                    $this->failure('Official Receipt was not mapped', $exception);
                    $action->halt();
                } catch (Throwable $exception) {
                    $this->failure('Official Receipt was not mapped', $exception);
                    $action->halt();
                }
            });
    }

    private function canRecordOnsitePayment(): bool
    {
        if (! $this->isAccountingActor()) {
            return false;
        }
        $context = $this->accountingViewData();
        $position = $context['position'] ?? null;

        return $context['assessment'] !== null
            && $position !== null
            && ($position['state'] ?? 'Unavailable') !== 'Unavailable'
            && app(DecimalMoney::class)->toCents((string) ($position['remaining_balance'] ?? '0')) > 0;
    }

    public function activeOrPendingPromissoryNote(): ?FinancialAccommodation
    {
        $studentId = $this->getRecord()->student_profile_id;
        $termId = $this->getRecord()->term_id;
        if ($studentId === null || $termId === null) {
            return null;
        }

        return FinancialAccommodation::query()
            ->where('student_profile_id', $studentId)
            ->where('term_id', $termId)
            ->whereIn('status', [
                FinancialAccommodation::StatusPending,
                FinancialAccommodation::StatusActive,
            ])
            ->latest('id')
            ->first();
    }

    public function approvePromissoryNoteAction(): Action
    {
        return Action::make('approvePromissoryNote')
            ->label('Approve promissory note')
            ->icon('heroicon-o-check-circle')
            ->color('primary')
            ->visible(fn (): bool => $this->isAccountingActor()
                && $this->activeOrPendingPromissoryNote()?->status === FinancialAccommodation::StatusPending)
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->modalHeading('Approve Promissory Note')
            ->modalDescription('Approving this Promissory Note lifts the student’s prior-balance enrollment hold through the agreed due date while keeping this term’s balance open for settlement.')
            ->fillForm(fn (): array => [
                'approved_due_date' => $this->activeOrPendingPromissoryNote()?->expires_on?->toDateString(),
            ])
            ->schema([
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Approved automatically by']),
                DatePicker::make('approved_due_date')
                    ->label('Approved settlement due date')
                    ->required()
                    ->minDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->toDateString()),
                Textarea::make('authority_note')
                    ->label('Accounting approval reference / remarks')
                    ->placeholder('e.g., Approved by Accounting Office per signed promissory note form.')
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Approve Promissory Note')
            ->action(function (array $data, Action $action): void {
                $pn = $this->activeOrPendingPromissoryNote();
                if (! $pn instanceof FinancialAccommodation) {
                    $action->halt();
                }
                try {
                    app(PromissoryNoteService::class)->approveByAccounting(
                        $pn,
                        $this->actor(),
                        (string) $data['authority_note'],
                        filled($data['approved_due_date'] ?? null) ? CarbonImmutable::parse((string) $data['approved_due_date']) : null,
                    );
                    $this->refreshAccountingWorkspace('Promissory Note approved', 'Enrollment hold lifted through the approved due date.');
                } catch (Throwable $exception) {
                    $this->failure('Promissory Note was not approved', $exception);
                    $action->halt();
                }
            });
    }

    public function declinePromissoryNoteAction(): Action
    {
        return Action::make('declinePromissoryNote')
            ->label('Decline request')
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->outlined()
            ->visible(fn (): bool => $this->isAccountingActor()
                && $this->activeOrPendingPromissoryNote()?->status === FinancialAccommodation::StatusPending)
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->modalHeading('Decline promissory note request')
            ->schema([
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Declined automatically by']),
                Textarea::make('reason')
                    ->label('Reason for declining')
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Decline request')
            ->action(function (array $data, Action $action): void {
                $pn = $this->activeOrPendingPromissoryNote();
                if (! $pn instanceof FinancialAccommodation) {
                    $action->halt();
                }
                try {
                    app(PromissoryNoteService::class)->declineOrCancelByAccounting(
                        $pn,
                        $this->actor(),
                        (string) $data['reason'],
                        FinancialAccommodation::StatusCancelled,
                    );
                    $this->refreshAccountingWorkspace('Promissory Note request declined');
                } catch (Throwable $exception) {
                    $this->failure('Promissory Note could not be declined', $exception);
                    $action->halt();
                }
            });
    }

    public function recordPromissoryNoteAction(): Action
    {
        return Action::make('recordPromissoryNote')
            ->label('Record promissory note')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->outlined()
            ->visible(fn (): bool => $this->canRecordOnsitePayment()
                && $this->getRecord()->studentProfile instanceof StudentProfile
                && $this->activeOrPendingPromissoryNote() === null)
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->modalHeading('Record approved Promissory Note')
            ->modalDescription('Records an approved Promissory Note for this unpaid term balance so the student may enroll in the next term while settling this balance.')
            ->fillForm(fn (): array => [
                'promissory_maker' => (string) ($this->getRecord()->credentialUser?->name ?? ''),
                'due_date' => now(config('app.display_timezone', 'Asia/Manila'))->addDays(30)->toDateString(),
            ])
            ->schema([
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Recorded automatically by']),
                TextInput::make('promissory_maker')
                    ->label('Promissory note maker (Student or Parent/Guardian)')
                    ->required()
                    ->maxLength(255),
                DatePicker::make('due_date')
                    ->label('Approved settlement due date')
                    ->required()
                    ->minDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->toDateString()),
                Textarea::make('authority_note')
                    ->label('Accounting approval reference / remarks')
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Save and activate Promissory Note')
            ->action(function (array $data, Action $action): void {
                $account = $this->accountingViewData()['account'] ?? null;
                $student = $this->getRecord()->studentProfile;
                if (! $account instanceof TermAccount || ! $student instanceof StudentProfile) {
                    $action->halt();
                }
                try {
                    app(PromissoryNoteService::class)->recordDirectByAccounting(
                        $student,
                        $account,
                        CarbonImmutable::parse((string) $data['due_date']),
                        (string) $data['promissory_maker'],
                        (string) $data['authority_note'],
                        $this->actor(),
                    );
                    $this->refreshAccountingWorkspace('Promissory Note recorded and activated');
                } catch (Throwable $exception) {
                    $this->failure('Promissory Note was not recorded', $exception);
                    $action->halt();
                }
            });
    }

    public function markPromissoryNoteDefaultedAction(): Action
    {
        return Action::make('markPromissoryNoteDefaulted')
            ->label('Mark promissory note defaulted')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $this->isAccountingActor()
                && $this->activeOrPendingPromissoryNote()?->status === FinancialAccommodation::StatusActive)
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->modalHeading('Mark promissory note as defaulted')
            ->modalDescription('Reinstates the prior-balance enrollment hold until the student settles the balance.')
            ->schema([
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Updated automatically by']),
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Mark defaulted')
            ->action(function (array $data, Action $action): void {
                $pn = $this->activeOrPendingPromissoryNote();
                if (! $pn instanceof FinancialAccommodation) {
                    $action->halt();
                }
                try {
                    app(PromissoryNoteService::class)->declineOrCancelByAccounting(
                        $pn,
                        $this->actor(),
                        (string) $data['reason'],
                        FinancialAccommodation::StatusDefaulted,
                    );
                    $this->refreshAccountingWorkspace('Promissory Note marked defaulted');
                } catch (Throwable $exception) {
                    $this->failure('Promissory Note could not be updated', $exception);
                    $action->halt();
                }
            });
    }

    private function refreshAccountingWorkspace(string $title, ?string $body = null): void
    {
        $this->refreshAccountingState();

        $notification = Notification::make()
            ->title($title)
            ->success();

        if ($body !== null) {
            $notification->body($body);
        }

        $notification->send();
    }

    /** @param array<string, mixed> $arguments */
    private function paymentForOfficialReceiptMapping(array $arguments): ?Payment
    {
        $paymentId = (int) ($arguments['payment'] ?? 0);
        if ($paymentId <= 0) {
            return null;
        }

        return $this->accountingViewData()['account']?->payments->firstWhere('id', $paymentId);
    }

    /** @return array<string, mixed> */
    private function officialReceiptPaymentContext(mixed $paymentId): array
    {
        $payment = $this->accountingViewData()['account']?->payments->firstWhere('id', (int) $paymentId);
        if (! $payment instanceof Payment) {
            return $this->correctionContext(unavailable: 'This payment could not be loaded. Close this form and try again.');
        }

        return $this->correctionContext(array_filter([
            'Payment amount' => $this->money($payment->amount).' · '.$payment->channelDetailLabel(),
            'Paid on' => AccountingDisplay::dateTime($payment->paid_at, fallback: 'Date not recorded'),
            'Reference' => $this->maskedProviderReference($payment->provider_reference) ?? $payment->external_check_reference,
        ]));
    }

    private function individualAssessmentCategoryLabel(string $category): string
    {
        return match ($category) {
            Assessment::CategorySpecialTerm => 'Special term assessment',
            Assessment::CategoryIndividuallyAdvised => 'Individually Advised',
            Assessment::CategoryReducedEnrollment => 'Reduced load assessment',
            Assessment::CategoryAuthorizedAdjustment => 'Subject change or drop assessment',
            default => Str::headline($category),
        };
    }

    public function reverseApprovedCoverageAction(): Action
    {
        return Action::make('reverseApprovedCoverage')
            ->label('Reverse approved coverage')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor() && $this->appliedCoverages()->isNotEmpty())
            ->modalHeading('Reverse approved coverage')
            ->modalDescription('Corrects this term account. It does not refund money or contact a provider.')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Reverse coverage')->modalCancelActionLabel('Keep coverage')
            ->modalSubmitAction(fn (Action $action): Action|false => $this->reviewedCoverage !== [] ? $action : false)
            ->fillForm(function (): array {
                $this->reviewedCoverage = $this->appliedCoverages()->mapWithKeys(fn (ApprovedCoverage $coverage): array => [$coverage->id => $this->sourceFingerprint($coverage)])->all();

                return [];
            })
            ->schema([
                Select::make('coverage_id')->label('Coverage to reverse')->placeholder('Choose the coverage')->required()->live()
                    ->options(fn (): array => $this->coverageChoices())->visible(fn (): bool => count($this->reviewedCoverage) > 1),
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (Get $get): array => $this->coverageContext($get('coverage_id'))),
                TextInput::make('authority_reference')->label('External approval memo or reference')->placeholder('e.g., Correction Memo 2026-019 or approving office')->required()->maxLength(255)
                    ->helperText('The approval for this reversal, not the original coverage reference.'),
                Textarea::make('safe_reason')->label('Reason')->required()->maxLength(1000)
                    ->helperText('Use an explanation that is safe for the student to read. Leave out private eligibility details.'),
                Text::make('The coverage becomes Reversed, the original record stays in history, and the account is recalculated. No refund or provider request is made, and enrollment is not revoked.')->color('neutral'),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Recorded automatically by']),
            ])->action(function (array $data): void {
                try {
                    app(ReverseApprovedCoverage::class)->execute(
                        $this->reviewedCoverageSource($data['coverage_id'] ?? null),
                        $this->actor(), $data['authority_reference'], $data['safe_reason'],
                    );
                    $this->refreshAccountingState('accountHistoryCoveragePage');
                    Notification::make()->title('Approved coverage reversed')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Coverage was not reversed', $exception);
                }
            });
    }

    public function reversePaymentPostingAction(): Action
    {
        return Action::make('reversePaymentPosting')
            ->label('Record refund reversal')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor() && $this->reversiblePayments()->isNotEmpty())
            ->modalHeading('Record refund reversal')
            ->modalDescription('Record an externally completed refund against this verified payment. This action does not send money or contact a provider.')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Record refund reversal')->modalCancelActionLabel('Keep payment unchanged')
            ->modalSubmitAction(fn (Action $action): Action|false => $this->reviewedPayments !== [] ? $action : false)
            ->fillForm(function (): array {
                $this->reviewedPayments = $this->reversiblePayments()->mapWithKeys(fn (Payment $payment): array => [$payment->id => $this->sourceFingerprint($payment)])->all();

                return [];
            })
            ->schema([
                Select::make('payment_id')->label('Payment to correct')->placeholder('Choose the payment')->required()->live()
                    ->options(fn (): array => $this->paymentChoices())->visible(fn (): bool => count($this->reviewedPayments) > 1),
                SchemaView::make('filament.admin.enrollments.accounting-correction-context')
                    ->viewData(fn (Get $get): array => $this->paymentContext($get('payment_id'))),
                TextInput::make('authority_reference')->label('External approval memo or reference')->placeholder('e.g., Refund Voucher 2026-022 or approving office')->required()->maxLength(255),
                Textarea::make('safe_reason')->label('Reason')->required()->maxLength(1000)
                    ->helperText('Use a student-safe explanation of this correction.'),
                TextInput::make('external_refund_reference')->label('Completed external refund reference')->required()->maxLength(255),
                TextInput::make('refund_amount')->label('Actual refunded amount')->numeric()->minValue(0.01)->prefix('PHP')->required()
                    ->maxValue(fn (Get $get): float => $this->paymentRemaining($get('payment_id'))),
                DateTimePicker::make('refunded_at')
                    ->label('Completed refund date and time')
                    ->timezone(DisplayDate::timezone())
                    ->helperText(DisplayDate::timezone())
                    ->required()
                    ->minDate(function (Get $get): ?CarbonImmutable {
                        $id = $this->reviewedSourceId($this->reviewedPayments, $get('payment_id'));
                        $payment = $id === null ? null : $this->reversiblePayments()->firstWhere('id', $id);

                        return $payment?->paid_at !== null
                            ? CarbonImmutable::instance($payment->paid_at)->setTimezone(DisplayDate::timezone())
                            : null;
                    })
                    ->maxDate(fn () => DisplayDate::now())
                    ->validationMessages([
                        'after_or_equal' => 'Completed refund date and time must be on or after the original payment date.',
                        'before_or_equal' => 'Completed refund date and time cannot be in the future.',
                    ]),
                Text::make('This records a reversal against the original named allocations and recalculates the account. The original payment and official enrollment remain in history.')->color('neutral'),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Recorded automatically by']),
            ])->action(function (array $data): void {
                try {
                    $payment = $this->reviewedPaymentSource($data['payment_id'] ?? null);
                    app(ReversePaymentPosting::class)->execute(
                        $payment,
                        $this->actor(),
                        $data['authority_reference'],
                        $data['safe_reason'],
                        $data['external_refund_reference'],
                        (string) $data['refund_amount'],
                        $data['refunded_at'],
                    );
                    $this->refreshAccountingState('accountHistoryPaymentPage');
                    Notification::make()->title('Refund reversal recorded')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Payment was not reversed', $exception);
                }
            });
    }

    /** @return Collection<int, ApprovedCoverage> */
    private function appliedCoverages(): Collection
    {
        return $this->getRecord()->termAccount?->coverages()
            ->where('state', ApprovedCoverage::StateApplied)
            ->with('obligation')
            ->orderBy('id')
            ->get() ?? new Collection;
    }

    /** @return Collection<int, Payment> */
    private function reversiblePayments(): Collection
    {
        return $this->getRecord()->termAccount?->payments()
            ->where('state', Payment::StatePosted)->where('evidence_status', 'verified')->whereNotNull('verified_at')
            ->with(['reversals', 'allocations.assessmentObligation'])
            ->orderByDesc('paid_at')
            ->get()
            ->filter(fn (Payment $payment): bool => $this->remainingReversible($payment) > 0)
            ->values() ?? new Collection;
    }

    private function remainingReversible(Payment $payment): float
    {
        return round((float) $payment->amount - (float) $payment->reversals->sum('amount'), 2);
    }

    /** Fingerprint of every stored fact of one source row, so unrelated account activity never invalidates a review. */
    private function sourceFingerprint(ApprovedCoverage|Payment $source): string
    {
        $facts = Arr::except($source->getAttributes(), ['created_at', 'updated_at']);
        if ($source instanceof Payment) {
            $facts['allocations'] = $source->allocations->map(fn ($allocation): array => [$allocation->assessment_obligation_id, $allocation->amount])->all();
            $facts['reversals'] = $source->reversals->map(fn (Payment $reversal): array => [$reversal->id, $reversal->amount])->all();
        }

        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    /** The reviewed ID: the only reviewed source, or the chosen one when several were offered. */
    private function reviewedSourceId(array $reviewed, mixed $chosen): ?int
    {
        $id = count($reviewed) === 1 ? array_key_first($reviewed) : (is_numeric($chosen) ? (int) $chosen : null);

        return array_key_exists((int) $id, $reviewed) ? (int) $id : null;
    }

    private function reviewedCoverageSource(mixed $chosen): ApprovedCoverage
    {
        $id = $this->reviewedSourceId($this->reviewedCoverage, $chosen);
        $coverage = $id === null ? null : $this->appliedCoverages()->firstWhere('id', $id);
        if (! $coverage instanceof ApprovedCoverage || ! hash_equals($this->reviewedCoverage[$id], $this->sourceFingerprint($coverage))) {
            throw ValidationException::withMessages(['coverage' => 'This coverage changed or is no longer active. Close this form and reopen it from the current account.']);
        }

        return $coverage;
    }

    private function reviewedPaymentSource(mixed $chosen): Payment
    {
        $id = $this->reviewedSourceId($this->reviewedPayments, $chosen);
        $payment = $id === null ? null : $this->reversiblePayments()->firstWhere('id', $id);
        if (! $payment instanceof Payment || ! hash_equals($this->reviewedPayments[$id], $this->sourceFingerprint($payment))) {
            throw ValidationException::withMessages(['payment' => 'This payment changed or has nothing left to correct. Close this form and reopen it from the current account.']);
        }

        return $payment;
    }

    /** @return array<int, string> */
    private function coverageChoices(): array
    {
        return $this->appliedCoverages()->filter(fn (ApprovedCoverage $coverage): bool => array_key_exists($coverage->id, $this->reviewedCoverage))
            ->mapWithKeys(fn (ApprovedCoverage $coverage): array => [
                $coverage->id => $this->money($coverage->amount).' · '.AccountingDisplay::coverageCategoryLabel($coverage->category).' · '.$coverage->obligation?->label,
            ])->all();
    }

    /** @return array<int, string> */
    private function paymentChoices(): array
    {
        return $this->reversiblePayments()->filter(fn (Payment $payment): bool => array_key_exists($payment->id, $this->reviewedPayments))
            ->mapWithKeys(fn (Payment $payment): array => [
                $payment->id => $this->money($this->remainingReversible($payment)).' left · '.$payment->channelLabel().' · '.AccountingDisplay::date($payment->paid_at),
            ])->all();
    }

    /** @return array{identity:string, lead:?string, facts:array<string,string>, unavailable:?string} */
    private function coverageContext(mixed $chosen): array
    {
        if ($this->reviewedCoverage === []) {
            return $this->correctionContext(unavailable: 'No active approved coverage can be reversed on this account. Close this form and review the account.');
        }
        $coverage = $this->appliedCoverages()->firstWhere('id', $this->reviewedSourceId($this->reviewedCoverage, $chosen));
        if (! $coverage instanceof ApprovedCoverage) {
            return $this->correctionContext(lead: 'Choose the coverage to reverse.');
        }

        return $this->correctionContext(array_filter([
            'Amount' => $this->money($coverage->amount).' · '.AccountingDisplay::coverageStateLabel($coverage->state),
            'Applies to' => $coverage->obligation?->label,
            'Category and source' => AccountingDisplay::coverageCategoryLabel($coverage->category).' · '.$coverage->safe_source_description,
            'Original approval' => collect([$coverage->authority_reference, AccountingDisplay::date($coverage->authority_date)])->filter()->implode(' · '),
        ]));
    }

    /** @return array{identity:string, lead:?string, facts:array<string,string>, unavailable:?string} */
    private function paymentContext(mixed $chosen): array
    {
        if ($this->reviewedPayments === []) {
            return $this->correctionContext(unavailable: 'No verified payment has an amount left to correct. Close this form and review the account.');
        }
        $payment = $this->reversiblePayments()->firstWhere('id', $this->reviewedSourceId($this->reviewedPayments, $chosen));
        if (! $payment instanceof Payment) {
            return $this->correctionContext(lead: 'Choose the verified payment to correct.');
        }

        return $this->correctionContext(array_filter([
            'Verified payment' => $this->money($payment->amount).' · '.$payment->channelLabel(),
            'Recorded reference' => $this->maskedProviderReference($payment->provider_reference) ?? $payment->external_check_reference,
            'Allocated to' => $payment->allocations->map(fn ($allocation): string => $allocation->assessmentObligation?->label.' · '.$this->money($allocation->amount))->implode('; '),
            'Already refunded' => (float) $payment->reversals->sum('amount') > 0 ? $this->money($payment->reversals->sum('amount')) : null,
            'Remaining available for correction' => $this->money($this->remainingReversible($payment)),
        ]));
    }

    private function paymentRemaining(mixed $chosen): float
    {
        $payment = $this->reversiblePayments()->firstWhere('id', $this->reviewedSourceId($this->reviewedPayments, $chosen));

        return $payment instanceof Payment ? $this->remainingReversible($payment) : 0.0;
    }

    public function exportTermAccountAction(): Action
    {
        return Action::make('exportTermAccount')
            ->label('Export verified payments (Excel CSV)')
            ->icon('heroicon-o-arrow-down-tray')
            ->modalHeading('Export verified payments (Excel CSV)')
            ->modalDescription('Review verified payments and reversals for this account.')
            ->modalIcon(null)
            ->modalWidth(Width::FiveExtraLarge)
            ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])->stickyModalHeader()->modalFooterActionsAlignment(Alignment::End)->stickyModalFooter()
            ->modalSubmitActionLabel(fn (): string => $this->financeExportFailed ? 'Try download again' : 'Download Excel CSV')
            ->modalCancelActionLabel('Close')
            ->fillForm(function (): array {
                $this->financeExportFailed = false;

                return ['state' => 'all'];
            })
            ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting) && $this->getRecord()->termAccount !== null)
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleAccounting) && $this->getRecord()->termAccount !== null)
            ->schema([
                SchemaView::make('filament.admin.enrollments.finance-export-failure')
                    ->visible(fn (): bool => $this->financeExportFailed),
                SchemaView::make('filament.admin.enrollments.payment-export-context')
                    ->viewData(fn (): array => ['case' => $this->getRecord()]),
                Radio::make('state')->label('Entry type')
                    ->options(['all' => 'All entries', Payment::StatePosted => 'Verified payments', Payment::StateReversal => 'Reversals'])
                    ->default('all')->required()->inline()->live(),
                Grid::make(2)->schema([
                    DatePicker::make('from')->label('Verified from')->live(onBlur: true),
                    DatePicker::make('until')->label('Verified through')->live(onBlur: true)
                        ->rules(fn (Get $get): array => filled($get('from')) ? ['after_or_equal:'.$get('from')] : [])
                        ->validationMessages(['after_or_equal' => 'Choose a Verified through date on or after Verified from.']),
                ]),
                SchemaView::make('filament.admin.enrollments.verified-payment-export')
                    ->viewData(fn (Get $get): array => $this->verifiedPaymentExportData([
                        'state' => $get('state'), 'from' => $get('from'), 'until' => $get('until'),
                    ])),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $account = $this->getRecord()->termAccount()->firstOrFail();
                    $export = app(CreateContextualFinanceExport::class)->createVerifiedPayments(
                        $this->actor(), $account, CreateContextualFinanceExport::VerifiedPaymentsPurpose,
                        $this->paymentExportFilters($data),
                    );
                    if ($export->outcome === FinanceExport::OutcomeNoRows) {
                        Notification::make()->title('No matching payment entries')
                            ->body('Adjust the entry type or verified dates. No CSV file was created.')->info()->send();

                        return;
                    }
                    $this->redirect(route('finance.exports.download', $export));
                } catch (Throwable $exception) {
                    if (! $exception instanceof ValidationException) {
                        report($exception);
                    }
                    $this->financeExportFailed = true;
                    $action->halt();
                }
            });
    }

    /** @param array<string, mixed> $data
     * @return array{state:?string,from:?string,until:?string}
     */
    private function paymentExportFilters(array $data): array
    {
        return [
            'state' => filled($data['state'] ?? null) && $data['state'] !== 'all' ? (string) $data['state'] : null,
            'from' => filled($data['from'] ?? null) ? (string) $data['from'] : null,
            'until' => filled($data['until'] ?? null) ? (string) $data['until'] : null,
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function verifiedPaymentExportData(array $data): array
    {
        abort_unless($this->actor()->hasRole(User::StaffRoleAccounting), 403);
        try {
            return [
                ...app(CreateContextualFinanceExport::class)->verifiedPaymentsPreview(
                    $this->actor(), $this->getRecord()->termAccount()->firstOrFail(), $this->paymentExportFilters($data),
                ),
                'error' => null,
            ];
        } catch (ValidationException $exception) {
            return [
                'headers' => CreateContextualFinanceExport::VerifiedPaymentsHeaders, 'rows' => [], 'count' => null,
                'error' => collect($exception->errors())->flatten()->first(),
            ];
        }
    }

    public function rejectPaymentEvidenceAction(): Action
    {
        return Action::make('rejectPaymentEvidence')
            ->label('Reject receipt')
            ->modalHeading('Reject submitted receipt')
            ->modalDescription('The receipt and reason stay in account history. The student can submit a corrected receipt.')
            ->modalSubmitActionLabel('Reject receipt')
            ->modalCancelActionLabel('Keep under review')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor()
                && ($this->selectedPaymentProof() !== null || $this->isRestoredMountedAction('rejectPaymentEvidence')))
            ->fillForm(fn (): array => ['evidence_id' => $this->selectedPaymentProof()?->id])
            ->schema([
                $this->selectedProofField(),
                SchemaView::make('filament.admin.enrollments.payment-proof-context')->viewData(fn (): array => $this->paymentProofViewData()),
                Textarea::make('safe_reason')->label('Reason for the student')->helperText('Explain what could not be verified and what the student should correct.')->required()->maxLength(1000),
            ])
            ->action(function (array $data): void {
                try {
                    app(ReviewPaymentEvidence::class)->reject(
                        $this->boundSubmittedProof((int) $data['evidence_id']),
                        $this->actor(),
                        $data['safe_reason'],
                    );
                    $this->paymentProofId = null;
                    $this->refreshAccountingState('accountHistoryProofPage');
                    Notification::make()->title('Payment receipt rejected')->success()->send();
                    if (! $this->isAccountingWorkspace()) {
                        $this->redirectToEnrollment();
                    }
                } catch (Throwable $exception) {
                    $this->failure('Receipt was not rejected', $exception);
                }
            });
    }

    public function confirmNoAdditionalCostAction(): Action
    {
        return Action::make('confirmNoAdditionalCost')
            ->label('Confirm no additional cost')
            ->icon('heroicon-o-check-circle')
            ->authorize(fn (): bool => $this->isAccountingActor())
            ->visible(fn (): bool => $this->isAccountingActor() && $this->noCostReviewContext() !== [])
            ->modalHeading('Confirm no additional cost')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-check-circle')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Confirm that this learner-approved change requires no additional payment. Registrar applies the change separately.')
            ->modalSubmitActionLabel('Confirm no additional cost')->modalCancelActionLabel('Keep for review')
            ->fillForm(function (): array {
                $this->reviewedNoCostChange = $this->noCostReviewContext();

                return [];
            })
            ->schema([
                SchemaView::make('filament.admin.enrollments.no-cost-review-context')->viewData(fn (): array => ['context' => $this->reviewedNoCostChange]),
                Text::make('Your confirmation applies only to this reviewed change.')->color('neutral'),
            ])
            ->action(function (): void {
                try {
                    DB::transaction(function (): void {
                        $current = $this->noCostReviewContext(lockForUpdate: true);
                        if ($current === [] || $current !== $this->reviewedNoCostChange) {
                            throw ValidationException::withMessages(['change' => 'The reviewed registration change or confirmation changed. Open the current review again.']);
                        }
                        app(RecordRegistrationAdjustmentFinanceConfirmation::class)->execute(
                            $this->getRecord(),
                            $current['before_id'] !== null ? CourseEnrollment::query()->findOrFail($current['before_id']) : null,
                            Section::query()->findOrFail($current['after_id']),
                            $this->actor(),
                            null,
                            proposalVersionId: (int) $current['proposal_id'],
                        );
                    });
                    $this->individualAssessmentContext = null;
                    $this->refreshAccountingState();
                    Notification::make()->title('No-additional-cost classification confirmed')->body('Registrar may now apply this exact registration change.')->success()->send();
                } catch (Throwable $exception) {
                    $this->failure('Accounting confirmation was not recorded', $exception);
                }
            });
    }

    /** @return array<string, mixed> */
    private function noCostReviewContext(bool $lockForUpdate = false): array
    {
        $case = Enrollment::query()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($this->getRecord()->id);
        $this->record = $case;
        $proposal = $this->pendingAdjustment();
        if ($proposal === null || (int) $proposal->enrollment_id !== (int) $case->id || $proposal->state !== RegistrationProposalVersion::StateConfirmed) {
            return [];
        }
        $proposal = $case->proposalVersions()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($proposal->id);
        $confirmation = $proposal->confirmation()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->first();
        $cor = $case->corVersions()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->find($case->current_cor_version_id);
        $timetable = PublishedTimetableVersion::query()->where('term_id', $case->term_id)->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->first();
        if ($proposal->state !== RegistrationProposalVersion::StateConfirmed || $confirmation === null
            || (int) $confirmation->learner_user_id !== (int) $case->credential_user_id || $confirmation->confirmed_at === null || $cor === null
            || $timetable === null || (int) $proposal->published_timetable_version_id !== (int) $timetable->id) {
            return [];
        }
        $courses = $case->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)
            ->orderBy('id')->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->get();
        $items = $proposal->items()->orderBy('id')->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->get();
        $change = $this->adjustmentChange();
        $after = $change['after'];
        $before = $change['before'];
        $section = $after === null ? null : Section::query()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->find($after->section_id);
        $offering = $section === null ? null : TermOffering::query()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->find($section->term_offering_id);
        if (! $change['valid'] || $section === null || $section->state !== Section::StateOpen
            || (int) $section->term_offering_id !== (int) $after->term_offering_id
            || $offering === null || (int) $offering->term_id !== (int) $case->term_id
            || $items->pluck('section_id')->unique()->count() !== $items->count()) {
            return [];
        }

        return [
            'case_id' => $case->id, 'term_id' => $case->term_id, 'lock_version' => $case->lock_version,
            'proposal_id' => $proposal->id, 'cor_id' => $cor->id, 'before_id' => $before?->id, 'after_id' => $section->id,
            'fingerprint' => hash('sha256', json_encode([$proposal->getAttributes(), $confirmation->getAttributes(), $cor->getAttributes(), $timetable->getAttributes(), $courses->map->getAttributes()->all(), $items->map->getAttributes()->all(), $section->getAttributes(), $offering->getAttributes()], JSON_THROW_ON_ERROR)),
            'learner' => AccountingDisplay::learnerName($case, '') ?: null, 'term' => $case->term?->label,
            'current_subject' => $before?->section?->termOffering?->curriculumEntry?->courseSpecification?->title ?? 'New subject',
            'current_class' => $before?->section?->code, 'proposed_subject' => $after->course_title_snapshot,
            'proposed_class' => $section->code,
        ];
    }

    /** @return array<int, string> */
    private function coverageFeeOptions(): array
    {
        if (! $this->actor()->hasRole(User::StaffRoleAccounting)) {
            return [];
        }
        $position = $this->accountingViewData()['position'];

        return $position !== null && $position['state'] !== 'Unavailable'
            ? collect($position['obligations'])->filter(fn (array $row): bool => (float) $row['available_balance'] > 0)
                ->mapWithKeys(fn (array $row): array => [$row['id'] => $row['label'].' · '.$this->money($row['available_balance']).' available'])->all() : [];
    }

    /** @return Collection<int, ApprovedCoverage> */
    private function replacementCoverages(): Collection
    {
        if (! $this->actor()->hasRole(User::StaffRoleAccounting)) {
            return collect();
        }
        $context = $this->accountingViewData();
        if ($context['position'] === null || $context['position']['state'] === 'Unavailable') {
            return collect();
        }

        return $context['account']->coverages->where('state', ApprovedCoverage::StateApplied)
            ->filter(fn (ApprovedCoverage $coverage): bool => (int) $coverage->obligation?->assessment_id === (int) $context['assessment']?->id);
    }

    /** @return array<int, string> */
    private function replacementCoverageOptions(): array
    {
        return $this->replacementCoverages()->mapWithKeys(fn (ApprovedCoverage $coverage): array => [
            $coverage->id => AccountingDisplay::coverageCategoryLabel($coverage->category).' · '.$coverage->safe_source_description.' · '.$this->money($coverage->amount),
        ])->all();
    }

    /** @return array<int, string> */
    private function submittedEvidenceOptions(): array
    {
        return $this->getRecord()->termAccount?->paymentEvidenceVersions()
            ->where('state', PaymentEvidenceVersion::StateSubmitted)
            ->orderBy('submitted_at')
            ->get()
            ->mapWithKeys(fn (PaymentEvidenceVersion $evidence): array => [
                $evidence->id => "v{$evidence->version} — {$evidence->original_name} — {$this->money($evidence->claimed_amount)}",
            ])->all() ?? [];
    }

    private function maskedProviderReference(?string $reference): ?string
    {
        if (blank($reference)) {
            return null;
        }

        $reference = (string) $reference;

        return 'Provider …'.substr($reference, -6);
    }

    private function latestSubmittedEvidence(): ?PaymentEvidenceVersion
    {
        return $this->getRecord()->termAccount?->paymentEvidenceVersions()
            ->where('state', PaymentEvidenceVersion::StateSubmitted)
            ->latest('submitted_at')
            ->first();
    }

    public function selectedPaymentProof(): ?PaymentEvidenceVersion
    {
        abort_unless($this->actor()->hasRole(User::StaffRoleAccounting), 403);
        $cacheKey = 'payment_proof:'.($this->getRecord()->termAccount?->id ?? 0).':'.($this->paymentProofId ?? 'latest');
        if (array_key_exists($cacheKey, $this->accountingMemo)) {
            return $this->accountingMemo[$cacheKey];
        }

        $proofs = $this->getRecord()->termAccount?->paymentEvidenceVersions();
        if ($this->paymentProofId !== null) {
            return $this->accountingMemo[$cacheKey] = $proofs?->where('state', PaymentEvidenceVersion::StateSubmitted)->find($this->paymentProofId);
        }

        return $this->accountingMemo[$cacheKey] = $proofs?->where('state', PaymentEvidenceVersion::StateSubmitted)->latest('submitted_at')->latest('id')->first();
    }

    private function selectedProofField(): Hidden
    {
        return Hidden::make('evidence_id')->required()->in(fn (): array => [$this->selectedPaymentProof()?->id]);
    }

    /**
     * Keep an already-open modal reachable long enough for validation to report
     * when its underlying submitted proof was reviewed elsewhere while mounted.
     */
    private function isRestoredMountedAction(string $name): bool
    {
        if ($this->originallyMountedActionIndex === null || blank($this->mountedActions ?? [])) {
            return false;
        }

        return collect($this->mountedActions)
            ->slice(0, $this->originallyMountedActionIndex + 1)
            ->contains(fn (array $mounted): bool => ($mounted['name'] ?? null) === $name);
    }

    private function boundSubmittedProof(int $proofId): PaymentEvidenceVersion
    {
        $this->accountingMemo = [];
        if ($this->selectedPaymentProof()?->id !== $proofId) {
            throw ValidationException::withMessages(['evidence_id' => 'This receipt is no longer selected or awaiting review. Refresh the account.']);
        }

        return $this->getRecord()->termAccount->paymentEvidenceVersions()->where('state', PaymentEvidenceVersion::StateSubmitted)->findOrFail($proofId);
    }

    /** @return array<string, mixed> */
    public function paymentProofViewData(mixed $verifiedAmount = null): array
    {
        $proof = $this->selectedPaymentProof();
        $context = $this->accountingViewData();
        $money = app(DecimalMoney::class);
        $targetIds = collect($proof?->obligation_snapshot ?? [])->pluck('id');
        $targets = collect($context['position']['obligations'] ?? [])->whereIn('id', $targetIds)->values();
        $sourceCurrent = $proof !== null && ($context['position']['state'] ?? 'Unavailable') !== 'Unavailable'
            && (int) $context['position']['assessment_id'] === (int) $proof->assessment_id
            && $targetIds->isNotEmpty() && $targets->count() === $targetIds->count();
        $allocation = [];
        $allocationError = null;
        if ($verifiedAmount !== null) {
            try {
                $remaining = $money->toCents((string) $verifiedAmount);
                $available = $targets->sum(fn (array $row): int => $money->toCents($row['available_balance']));
                if (! $sourceCurrent) {
                    $allocationError = 'The captured assessment or payment targets changed. Refresh and resolve the account before posting.';
                } elseif ($remaining <= 0 || $remaining > $available) {
                    $allocationError = 'Enter a positive amount within the current unpaid balance of these targets.';
                } else {
                    foreach ($targets as $target) {
                        $balance = $money->toCents($target['available_balance']);
                        $applied = min($remaining, $balance);
                        $allocation[] = ['label' => $target['label'], 'applied' => $money->fromCents($applied), 'remaining' => $money->fromCents($balance - $applied)];
                        $remaining -= $applied;
                    }
                }
            } catch (\InvalidArgumentException) {
                $allocationError = 'Enter the independently verified amount to see how it will be applied.';
            }
        }

        $autoEnrollPreview = $this->autoEnrollPreview($this->getRecord(), $context, $allocation, $allocationError);

        return ['proof' => $proof, 'case' => $this->getRecord(), 'targets' => $targets,
            'targetBalance' => $sourceCurrent ? $money->fromCents($targets->sum(fn (array $row): int => $money->toCents($row['available_balance']))) : null,
            'sourceCurrent' => $sourceCurrent, 'allocation' => $allocation, 'allocationError' => $allocationError,
            'autoEnrollPreview' => $autoEnrollPreview,
            'pendingProofs' => $context['account']?->paymentEvidenceVersions->where('state', PaymentEvidenceVersion::StateSubmitted)->sortByDesc('submitted_at') ?? collect()];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array{label:string,applied:string,remaining:string}>  $allocation
     * @return array{state:string,remaining?:string,blockers?:list<string>}|null
     */
    private function autoEnrollPreview(Enrollment $case, array $context, array $allocation, ?string $allocationError): ?array
    {
        if ($case->canonical_outcome !== Enrollment::OutcomeInProgress
            || $allocationError !== null
            || $allocation === []) {
            return null;
        }

        $requirement = $context['requirement'] ?? null;
        if (! is_array($requirement) || ($requirement['state'] ?? 'Unavailable') === 'Unavailable') {
            return null;
        }

        $money = app(DecimalMoney::class);
        $requiredLabels = collect($context['position']['obligations'] ?? [])
            ->where('required_for_enrollment', true)
            ->pluck('label')
            ->all();

        $appliedToRequiredCents = collect($allocation)
            ->filter(fn (array $row): bool => in_array($row['label'], $requiredLabels, true))
            ->sum(fn (array $row): int => $money->toCents($row['applied']));

        $currentRequiredBalanceCents = $money->toCents((string) ($requirement['balance'] ?? '0.00'));
        $remainingRequiredCents = max(0, $currentRequiredBalanceCents - $appliedToRequiredCents);

        if ($remainingRequiredCents > 0) {
            return [
                'state' => 'partial',
                'remaining' => $money->fromCents($remainingRequiredCents),
            ];
        }

        $readiness = app(RegistrationReadinessQuery::class)->for($case);
        $nonFinanceBlockers = array_values(array_filter(
            $readiness['blockers'],
            fn (string $blocker): bool => $blocker !== 'Accounting clearance',
        ));

        if ($nonFinanceBlockers === []) {
            return ['state' => 'ready'];
        }

        return [
            'state' => 'blocked',
            'blockers' => $nonFinanceBlockers,
        ];
    }

    private function sendPostPaymentAutoEnrollmentNotification(string $prefix, string $defaultSuccessTitle): void
    {
        $case = $this->getRecord();
        if ($case->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled
            && $case->finalization_mode === Enrollment::FinalizationModeAutomatic
            && $case->currentCorVersion !== null) {
            Notification::make()
                ->title("{$prefix} · Student officially enrolled")
                ->body("COR-{$case->id}-{$case->currentCorVersion->version} issued automatically.")
                ->success()
                ->send();

            return;
        }

        if ($case->canonical_outcome === Enrollment::OutcomeInProgress) {
            $requirement = app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case);
            if ($requirement['state'] === 'Cleared') {
                $readiness = app(RegistrationReadinessQuery::class)->for($case);
                $blockers = array_values(array_filter(
                    $readiness['blockers'],
                    fn (string $blocker): bool => $blocker !== 'Accounting clearance',
                ));

                if ($case->currentProposalVersion?->state === RegistrationProposalVersion::StateIssued
                    && $case->currentProposalVersion?->confirmation === null
                    && $readiness['identity']
                    && $readiness['eligibility']) {
                    Notification::make()
                        ->title($defaultSuccessTitle)
                        ->body('Payment applied. Enrollment will complete automatically once the student confirms subjects.')
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title("{$prefix} · Needs Registrar attention")
                    ->body('Payment applied, but automatic enrollment was blocked ('.implode(', ', $blockers).'). Routed to Registrar issues queue.')
                    ->warning()
                    ->send();

                return;
            }
        }

        Notification::make()
            ->title($defaultSuccessTitle)
            ->success()
            ->send();
    }
}
