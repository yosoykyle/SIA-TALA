<?php

namespace App\Filament\Resources\Enrollments\Pages\Concerns;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\RegistrationNotificationLedger;
use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Actions\Enrollment\StudentUnitLoadService;
use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\Enrollments\Tables\EnrollmentsTable;
use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\OperationalEvent;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalVersion;
use App\Models\TimetableRevision;
use App\Models\TranscriptRequest;
use App\Models\User;
use App\Support\SafeUserNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

trait InteractsWithEnrollmentPresentation
{
    public function isHeadReader(): bool
    {
        return app(WorkspaceContextResolver::class)->isAcademicHeadWorkspace($this->actor());
    }

    public function getExtraBodyAttributes(): array
    {
        return $this->isHeadReader() ? ['class' => 'tala-head-enrollments-page'] : parent::getExtraBodyAttributes();
    }

    public function hasCurrentReservedProposal(): bool
    {
        if ($this->reservedInitialContext !== null) {
            return $this->reservedInitialContext;
        }
        $case = $this->getRecord();
        if ($case->canonical_outcome !== Enrollment::OutcomeInProgress || $case->currentProposalVersion === null) {
            return $this->reservedInitialContext = false;
        }
        try {
            app(RegistrationPlacementValidator::class)->assertCurrent($case, $case->currentProposalVersion, requireConfirmation: false);
            app(RegistrationReadinessQuery::class)->assertSourcesCurrent($case, $case->currentProposalVersion);

            return $this->reservedInitialContext = true;
        } catch (ValidationException) {
            return $this->reservedInitialContext = false;
        }
    }

    public function isAccountingWorkspace(): bool
    {
        return false;
    }

    public function focusedAccountingView(): ?string
    {
        if (! $this->actor()->hasRole(User::StaffRoleAccounting)) {
            return null;
        }
        $context = $this->accountingViewData();
        if ($this->enrollmentView === 'changes' || ($this->isAccountingWorkspace() && $this->enrollmentView === 'overview' && ($context['lifecycleStatus']['pending'] ?? 0) > 0)) {
            return 'accounting-lifecycle';
        }
        if ($this->enrollmentView === 'history' && ($context['account'] !== null || ($context['lifecycleStatus']['reviewed'] ?? 0) > 0)) {
            return 'accounting-history';
        }
        if (in_array($this->enrollmentView, ['overview', 'proof'], true) && $this->selectedPaymentProof() !== null) {
            return 'accounting-proof';
        }
        if ($context['assessment'] === null && $this->hasCurrentReservedProposal()) {
            return 'accounting-unassessed';
        }

        return $context['account'] !== null ? 'accounting-account' : 'accounting-awaiting-source';
    }

    /** @return array<string, array<string, mixed>> */
    public function accountingWorkspaceSections(): array
    {
        $context = $this->accountingViewData();
        $sections = [];
        if (($context['lifecycleStatus']['pending'] ?? 0) > 0 || $this->enrollmentView === 'changes') {
            $sections['accounting-lifecycle'] = $this->lifecycleReviewData();
        }
        if ($this->selectedPaymentProof() !== null) {
            $sections['accounting-proof'] = $this->paymentProofViewData();
        }
        if ($context['assessment'] === null && $this->hasCurrentReservedProposal()) {
            $sections['accounting-unassessed'] = [];
        } elseif ($context['account'] !== null && $context['reviewState'] !== 'ordinary') {
            $sections['accounting-account-review'] = $this->lifecycleReviewData();
        } elseif ($context['account'] === null && $sections === []) {
            $sections['accounting-awaiting-source'] = $this->lifecycleReviewData();
        }

        $focused = $this->focusedAccountingView();
        if (isset($sections[$focused])) {
            $sections = [$focused => $sections[$focused]] + $sections;
        }

        return $sections;
    }

    /** @return array<string, mixed> */
    public function accountingViewData(): array
    {
        abort_unless($this->actor()->hasRole(User::StaffRoleAccounting), 403);
        if ($this->accountingContext !== null) {
            return $this->accountingContext;
        }
        $case = $this->getRecord();
        $case->loadMissing([
            'credentialUser',
            'studentProfile.program',
            'admissionApplication.program',
            'term',
            'currentProposalVersion.confirmation',
            'currentProposalVersion.items.section',
            'currentProposalVersion.curriculumVersion.program',
            'currentCorVersion',
            'termAccount.enrollment',
            'termAccount.assessments.lines',
            'termAccount.assessments.obligations.paymentAllocations.payment',
            'termAccount.assessments.obligations.coverages',
            'termAccount.payments.verifier',
            'termAccount.payments.paymentEvidenceVersion',
            'termAccount.payments.reversals',
            'termAccount.payments.ledgerEntry',
            'termAccount.payments.allocations.assessmentObligation',
            'termAccount.coverages.obligation',
            'termAccount.paymentEvidenceVersions',
            'termAccount.financeExports',
        ]);
        $account = $case->termAccount;
        $assessment = $account?->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();
        $position = $account !== null ? app(TermAccountProjection::class)->forAccount($account, useLoadedRelations: true) : null;
        $requirement = app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case, $position, $assessment, useLoadedRelations: true);
        $sources = $this->individualAssessmentSources();
        $pending = $this->pendingAdjustment();
        $pending = $pending !== null && (int) $pending->enrollment_id === (int) $case->id ? $pending : null;
        $reviewState = match (true) {
            ! in_array($case->canonical_outcome, [Enrollment::OutcomeInProgress, Enrollment::OutcomeOfficiallyEnrolled], true) => 'ended',
            (bool) ($position['reconciliation_required'] ?? false) => 'reconciliation',
            $sources['course_drop'] !== null => 'drop',
            $pending !== null => 'adjustment',
            $position === null || $position['state'] === 'Unavailable' || $requirement['state'] === 'Unavailable' => 'unavailable',
            default => 'ordinary',
        };

        return $this->accountingContext = [
            'case' => $case, 'proposal' => $case->currentProposalVersion, 'account' => $account, 'assessment' => $assessment,
            'position' => $position, 'requirement' => $requirement, 'reviewState' => $reviewState, 'sources' => $sources,
            'lifecycleStatus' => app(LifecycleAccountingReview::class)->safeStatus($case),
            'recordedAssessment' => $assessment ?? $account?->assessments->sortByDesc('version')->first(),
            'pendingAdjustment' => $pending, 'change' => $pending !== null ? $this->adjustmentChange() : null,
            'adjustmentFinanceReady' => $pending !== null && $pending->state === RegistrationProposalVersion::StateConfirmed && $this->adjustmentFinanceBases() !== [],
            'plan' => $assessment === null ? $this->applicablePublishedFeePlan() : null,
            'hasTranscriptRequests' => $case->studentProfile !== null
                && TranscriptRequest::query()->where('student_profile_id', $case->studentProfile->id)->exists(),
        ];
    }

    /** @return array<string, mixed> */
    public function lifecycleReviewData(): array
    {
        abort_unless($this->isAccountingActor(), 403);
        $case = $this->getRecord();
        $reviews = app(LifecycleAccountingReview::class);

        return [
            'pendingReviews' => $reviews->forEnrollment($case)->paginate(10, pageName: 'changesPage'),
            'reviewHistory' => $reviews->history($case)->paginate(10, pageName: 'reviewHistoryPage'),
            'reviewAccountAvailable' => $reviews->accountMatches($case->termAccount, $case),
        ];
    }

    /**
     * @return array<string, array{title: string, recordLabel: string, amountLabel: string, icon: string, records: LengthAwarePaginator<int, array{kind: string, record: Model, at: mixed}>}>
     */
    public function accountingHistoryGroups(): array
    {
        $account = $this->accountingViewData()['account'];
        $groups = [];
        foreach ([
            'payment' => [$account?->payments, 'paid_at', 'Payments and reversals', 'Payment', 'Amount', 'heroicon-o-banknotes'],
            'proof' => [$account?->paymentEvidenceVersions, 'submitted_at', 'Receipts submitted', 'Receipt', 'Claimed amount', 'heroicon-o-document-magnifying-glass'],
            'assessment' => [$account?->assessments, 'created_at', 'Assessed charges', 'Assessment', 'Amount', 'heroicon-o-document-currency-dollar'],
            'coverage' => [$account?->coverages, 'approved_at', 'Approved coverage', 'Coverage', 'Amount', 'heroicon-o-shield-check'],
            'export' => [$account?->financeExports, 'generated_at', 'Exports', 'Export', 'Document', 'heroicon-o-arrow-down-tray'],
        ] as $kind => [$records, $dateAttribute, $title, $recordLabel, $amountLabel, $icon]) {
            $entries = collect($records ?? [])->map(fn (Model $record): array => [
                'kind' => $kind, 'record' => $record, 'at' => $record->{$dateAttribute} ?? $record->created_at,
            ])->sortByDesc(fn (array $entry): string => ($entry['at']?->format('Y-m-d H:i:s.u') ?? '').'-'.str_pad((string) $entry['record']->id, 20, '0', STR_PAD_LEFT))->values();
            if ($entries->isEmpty()) {
                continue;
            }
            $pageName = 'accountHistory'.Str::studly($kind).'Page';
            $page = min(max(1, (int) $this->getPage($pageName)), max(1, (int) ceil($entries->count() / 10)));
            $groups[$kind] = [
                'title' => $title, 'recordLabel' => $recordLabel, 'amountLabel' => $amountLabel, 'icon' => $icon,
                'records' => new LengthAwarePaginator($entries->forPage($page, 10)->values(), $entries->count(), 10, $page, ['pageName' => $pageName]),
            ];
        }

        return $groups;
    }

    public function focusedRegistrarView(): ?string
    {
        if (! $this->actor()->hasRole(User::StaffRoleRegistrar)) {
            return null;
        }

        $case = $this->getRecord();
        if (! in_array($case->canonical_outcome, [Enrollment::OutcomeOfficiallyEnrolled, Enrollment::OutcomeInProgress], true)) {
            return 'closed';
        }
        if ($this->openImpactReviewOptions() !== [] || $this->needsOverloadAuthority()) {
            return 'review';
        }
        if ($case->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled && $case->currentCorVersion !== null) {
            $proposal = $case->currentProposalVersion;
            $pendingChange = $proposal?->purpose === RegistrationProposalVersion::PurposeAdjustment
                && in_array($proposal->state, [RegistrationProposalVersion::StateDraft, RegistrationProposalVersion::StateIssued, RegistrationProposalVersion::StateConfirmed], true)
                && $case->currentCorVersion->registration_proposal_version_id !== $proposal->id;

            return $pendingChange && $this->enrollmentView !== 'official' ? 'adjustment' : 'official';
        }

        if ($case->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled) {
            return 'missing-cor';
        }

        if ($case->canonical_outcome === Enrollment::OutcomeInProgress && $case->currentProposalVersion === null) {
            return 'preparing';
        }

        $readiness = app(RegistrationReadinessQuery::class)->for($case);
        if (! $readiness['identity'] || ! $readiness['eligibility']) {
            return 'requirements';
        }

        if ($case->canonical_outcome === Enrollment::OutcomeInProgress
            && $case->currentProposalVersion?->state === RegistrationProposalVersion::StateDraft) {
            return 'draft';
        }

        if ($case->canonical_outcome === Enrollment::OutcomeInProgress
            && $readiness['ready']) {
            return 'ready';
        }

        if ($case->canonical_outcome === Enrollment::OutcomeInProgress
            && in_array($case->currentProposalVersion?->state, [RegistrationProposalVersion::StateIssued, RegistrationProposalVersion::StateConfirmed], true)) {
            if ($readiness['identity'] && $readiness['eligibility']) {
                try {
                    app(RegistrationPlacementValidator::class)->assertCurrent($case, $case->currentProposalVersion, requireConfirmation: false);
                } catch (ValidationException) {
                    return 'placement-recovery';
                }
                $finance = app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case);
                if ($finance['state'] === 'Unavailable') {
                    return 'assessment-recovery';
                }
                if ($case->currentProposalVersion->state === RegistrationProposalVersion::StateConfirmed && $finance['state'] !== 'Cleared') {
                    return 'payment-waiting';
                }
            }
        }

        return EnrollmentsTable::stage($case) === 'Waiting for learner' ? 'waiting' : 'requirements';
    }

    public function getHeading(): string
    {
        return ($this->focusedAccountingView() !== null || $this->usesEnrollmentRecordLayout() || $this->isHeadReader())
            ? ''
            : (string) parent::getHeading();
    }

    public function getTitle(): string
    {
        if ($this->isAccountingActor() && $this->enrollmentView === 'changes') {
            return 'Review student status changes';
        }
        if ($this->isHeadReader()) {
            return $this->getRecord()->credentialUser?->getFilamentName() ?? 'Enrollment record';
        }
        if ($this->focusedAccountingView() === 'accounting-history') {
            return 'Account history';
        }
        if ($this->focusedAccountingView() !== null) {
            return AccountingDisplay::learnerName($this->getRecord(), 'Student account');
        }

        if ($this->usesEnrollmentRecordLayout()) {
            return $this->enrollmentView === 'history' ? 'Enrollment history' : 'Enrollment record';
        }

        return $this->focusedRegistrarView() !== null
            ? ($this->enrollmentView === 'history' ? 'Enrollment history' : ($this->getRecord()->credentialUser?->getFilamentName() ?? 'Enrollment'))
            : parent::getTitle();
    }

    public function getBreadcrumbs(): array
    {
        if ($this->isHeadReader()) {
            return [
                ...$this->academicOversightBreadcrumb(),
                $this->enrollmentOversightReturnUrl() => 'Enrollment oversight',
                $this->getTitle(),
            ];
        }

        if ($this->focusedAccountingView() !== null) {
            $queue = $this->accountingOriginQueue();
            $returnParams = $this->accountingReturnParameters();
            $tabs = app(ListEnrollments::class)->getTabs();
            $queueLabel = isset($tabs[$queue]) ? (string) $tabs[$queue]->getLabel() : 'All student accounts';
            $studentName = AccountingDisplay::learnerName($this->getRecord(), 'Student account');

            return [
                EnrollmentResource::getUrl('index') => 'Overview',
                EnrollmentResource::getUrl('index', ['tab' => 'accounts', ...($queue === 'accounts' ? $returnParams : [])]) => 'Student accounts',
                ...($queue === 'accounts' ? [] : [
                    EnrollmentResource::getUrl('index', ['tab' => $queue, ...$returnParams]) => $queueLabel,
                ]),
                ...($this->isAccountingWorkspace()
                    ? [
                        $this->enrollmentUrl(['view' => 'account', 'queue' => $queue]) => $studentName,
                        ...(match ($this->focusedAccountingView()) {
                            'accounting-lifecycle' => ['Student status changes'],
                            'accounting-history' => ['Account history'],
                            'accounting-proof' => ['Review receipts'],
                            default => [],
                        }),
                    ]
                    : [$studentName]),
            ];
        }

        if ($this->usesEnrollmentRecordLayout()) {
            $studentName = AccountingDisplay::learnerName(
                $this->getRecord(),
                $this->getRecord()->studentProfile?->student_number ?? $this->getRecord()->case_reference,
            );

            return [
                EnrollmentResource::getUrl('index', array_filter(['tab' => $this->registrarReturnQueue()])) => 'Enrollment',
                $this->enrollmentUrl() => $studentName,
            ];
        }

        return $this->focusedRegistrarView() !== null || $this->focusedAccountingView() !== null ? [] : parent::getBreadcrumbs();
    }

    public function getSubheading(): ?string
    {
        return $this->isHeadReader() ? collect([
            $this->getRecord()->studentProfile?->student_number ?? $this->getRecord()->admissionApplication?->application_reference,
            $this->getRecord()->term?->label,
        ])->filter()->implode(' · ') : parent::getSubheading();
    }

    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), ...($this->focusedRegistrarView() !== null || $this->focusedAccountingView() !== null ? ['registrar-enrollment-detail'] : [])];
    }

    private function usesEnrollmentRecordLayout(): bool
    {
        return $this->actor()->hasRole(User::StaffRoleRegistrar)
            && $this->focusedAccountingView() === null
            && ($this->enrollmentView === 'history' || $this->focusedRegistrarView() !== null);
    }

    private function registrarReturnQueue(): ?string
    {
        if ($this->returnQueue === null || ! $this->actor()->hasRole(User::StaffRoleRegistrar)
            || $this->actor()->hasRole(User::StaffRoleAccounting)) {
            return null;
        }

        return in_array($this->returnQueue, ListEnrollments::REGISTRAR_TAB_KEYS, true) ? $this->returnQueue : null;
    }

    private function accountingOriginQueue(): string
    {
        foreach ([$this->fromTab, $this->returnQueue] as $candidate) {
            if (filled($candidate) && $candidate !== 'overview' && in_array($candidate, ListEnrollments::ACCOUNTING_TAB_KEYS, true)) {
                return $candidate;
            }
        }

        return 'accounts';
    }

    private function accountingOriginTermId(): ?int
    {
        if (filled($this->fromTerm) && ctype_digit($this->fromTerm)) {
            return (int) $this->fromTerm;
        }

        $filterTerm = data_get($this->returnFilters, 'term.value');
        if (filled($filterTerm) && ctype_digit((string) $filterTerm)) {
            return (int) $filterTerm;
        }

        return null;
    }

    private function accountingOriginProgramId(): ?int
    {
        if (filled($this->fromProgram) && ctype_digit($this->fromProgram)) {
            return (int) $this->fromProgram;
        }

        $filterProgram = data_get($this->returnFilters, 'program.value');
        if (filled($filterProgram) && ctype_digit((string) $filterProgram)) {
            return (int) $filterProgram;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function accountingReturnParameters(): array
    {
        $queue = $this->accountingOriginQueue();
        $filters = $this->returnFilters;
        if (($termId = $this->accountingOriginTermId()) !== null) {
            $filters['term'] = ['value' => (string) $termId];
        }
        if (($programId = $this->accountingOriginProgramId()) !== null) {
            $filters['program'] = ['value' => (string) $programId];
        }

        $search = $this->fromSearch ?? $this->returnSearch;

        return [
            ...($queue === 'accounts' && $this->fromTerm === 'all' ? ['scope' => 'all'] : []),
            ...(filled($search) ? ['search' => $search] : []),
            ...($filters !== [] ? ['filters' => $filters] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function accountingViewQueryParams(): array
    {
        $queue = $this->accountingOriginQueue();

        return array_filter([
            'from_tab' => $queue,
            'from_term' => $this->fromTerm ?? ($this->accountingOriginTermId() !== null ? (string) $this->accountingOriginTermId() : null),
            'from_program' => $this->fromProgram ?? ($this->accountingOriginProgramId() !== null ? (string) $this->accountingOriginProgramId() : null),
            'from_search' => $this->fromSearch ?? $this->returnSearch,
        ], fn (mixed $value): bool => filled($value));
    }

    private function accountingQueueBackLabel(string $queue): string
    {
        return match ($queue) {
            'assessment_required' => 'Back to Assessment reviews',
            'payment_proof' => 'Back to Review receipts',
            'awaiting_payment' => 'Back to Waiting for payment',
            'student_changes' => 'Back to Student status changes',
            default => 'Back to Student accounts',
        };
    }

    /** @return list<int> */
    private function accountingQueueIdsFor(string $kind): array
    {
        return app(ListEnrollments::class)->accountingCaseIds($kind);
    }

    private function nextAccountingQueueRecordId(): ?int
    {
        if ($this->nextQueueRecordResolved) {
            return $this->nextQueueRecordCache;
        }
        $this->nextQueueRecordResolved = true;

        $queue = $this->accountingOriginQueue();
        $kind = match ($queue) {
            'assessment_required' => 'assessment',
            'payment_proof' => 'proof',
            'awaiting_payment' => 'payment',
            'student_changes' => 'student_changes',
            default => null,
        };

        $query = Enrollment::query();
        if ($kind !== null) {
            $ids = $this->accountingQueueIdsFor($kind);
            if ($ids === []) {
                return $this->nextQueueRecordCache = null;
            }
            $query->whereIn('id', $ids);
        } else {
            $pendingLifecycleIds = app(LifecycleAccountingReview::class)->pendingEnrollmentIds();
            $query->where(fn (Builder $scope): Builder => $scope
                ->whereHas('termAccount')
                ->orWhere('canonical_outcome', Enrollment::OutcomeInProgress)
                ->orWhereIn('id', $pendingLifecycleIds));
        }

        if (($termId = $this->accountingOriginTermId()) !== null) {
            $query->where('term_id', $termId);
        }

        if (($programId = $this->accountingOriginProgramId()) !== null) {
            $query->where(fn (Builder $scope): Builder => $scope
                ->whereHas('admissionApplication', fn (Builder $application): Builder => $application->where('program_id', $programId))
                ->orWhereHas('studentProfile', fn (Builder $profile): Builder => $profile->where('program_id', $programId)));
        }

        $search = trim((string) ($this->fromSearch ?? $this->returnSearch ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $scope) use ($search): void {
                $scope->where('case_reference', 'like', "%{$search}%")
                    ->orWhereHas('credentialUser', fn (Builder $person): Builder => $person->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('studentProfile', fn (Builder $profile): Builder => $profile
                        ->where('student_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%"))
                    ->orWhereHas('admissionApplication', fn (Builder $application): Builder => $application->where('application_reference', 'like', "%{$search}%"));
            });
        }

        $orderedIds = $query->orderByDesc('updated_at')->orderByDesc('id')->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
        if ($orderedIds->isEmpty()) {
            return $this->nextQueueRecordCache = null;
        }

        $currentId = (int) $this->getRecord()->id;
        $position = $orderedIds->search($currentId, true);
        if ($position === false) {
            return $this->nextQueueRecordCache = $orderedIds->first();
        }

        $nextId = $orderedIds->get($position + 1) ?? ($orderedIds->count() > 1 ? $orderedIds->first() : null);

        return $this->nextQueueRecordCache = ($nextId !== null && $nextId !== $currentId ? $nextId : null);
    }

    /** @param array<string, mixed> $parameters */
    public function enrollmentUrl(array $parameters = []): string
    {
        if ($this->isAccountingActor() && $this->isAccountingWorkspace()) {
            $queue = $this->accountingOriginQueue();

            return EnrollmentResource::getUrl('index', [
                'tab' => $queue,
                'account' => $this->getRecord()->id,
                ...$this->accountingReturnParameters(),
                ...array_filter(['proof' => $this->paymentProofId], fn (?int $value): bool => $value !== null),
                'view' => $parameters['view'] ?? ($this->enrollmentView === 'overview' ? 'work' : $this->enrollmentView),
                ...Arr::except($parameters, ['record', 'queue', 'view']),
            ]);
        }

        if ($this->isAccountingActor()) {
            return EnrollmentResource::getUrl('view', [
                'record' => $this->getRecord(),
                ...$this->accountingViewQueryParams(),
                ...array_filter(['proof' => $this->paymentProofId], fn (?int $value): bool => $value !== null),
                ...Arr::except($parameters, ['record', 'queue']),
            ]);
        }

        $queue = $this->registrarReturnQueue();

        return EnrollmentResource::getUrl('view', [
            ...$parameters,
            'record' => $this->getRecord(),
            ...($queue === null ? [] : ['queue' => $queue]),
        ]);
    }

    public function setEnrollmentView(string $view): void
    {
        $this->enrollmentView = $view === 'history' ? 'history' : 'overview';
    }

    private function redirectToEnrollment(): void
    {
        $url = $this->enrollmentUrl();
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    private function enrollmentOversightReturnUrl(): string
    {
        return EnrollmentResource::getUrl('index', [
            ...$this->oversightQueryParameters(),
            'filters' => $this->returnFilters,
            'search' => $this->returnSearch,
        ]);
    }

    protected function enrollmentHeaderActions(): array
    {
        if ($this->isHeadReader()) {
            return [Action::make('backToEnrollmentOversight')->label('Back to enrollment oversight')->color('gray')
                ->url($this->enrollmentOversightReturnUrl())];
        }
        if ($this->focusedAccountingView() !== null) {
            if ($this->isAccountingWorkspace()) {
                return [];
            }

            $queue = $this->accountingOriginQueue();

            return [
                Action::make('backToAccountingQueue')
                    ->label($this->accountingQueueBackLabel($queue))
                    ->icon('heroicon-o-arrow-left')
                    ->color('gray')
                    ->url(fn (): string => EnrollmentResource::getUrl('index', [
                        'tab' => $queue,
                        ...$this->accountingReturnParameters(),
                    ])),
                Action::make('nextInAccountingQueue')
                    ->label('Next in queue')
                    ->icon('heroicon-o-arrow-right')
                    ->iconPosition('after')
                    ->color('gray')
                    ->visible(fn (): bool => $this->nextAccountingQueueRecordId() !== null)
                    ->url(fn (): ?string => ($nextId = $this->nextAccountingQueueRecordId()) !== null
                        ? EnrollmentResource::getUrl('view', ['record' => $nextId, ...$this->accountingViewQueryParams()])
                        : null),
            ];
        }
        $focusedView = $this->focusedRegistrarView();
        if ($focusedView !== null && $this->enrollmentView === 'history') {
            return [Action::make('backToEnrollment')->label('Back to enrollment')->icon('heroicon-o-arrow-left')->color('gray')
                ->url($this->enrollmentUrl())];
        }
        if (in_array($focusedView, ['closed', 'preparing', 'waiting', 'payment-waiting', 'assessment-recovery', 'placement-recovery', 'requirements', 'adjustment', 'missing-cor', 'review'], true)) {
            return [Action::make('backToEnrollment')->label('Enrollment')->icon('heroicon-o-arrow-left')->color('gray')
                ->url(EnrollmentResource::getUrl('index', array_filter(['tab' => $this->registrarReturnQueue()])))];
        }

        return [
            ...($focusedView !== null ? [Action::make('backToEnrollment')->label('Enrollment')->tooltip('Back to Enrollment')->icon('heroicon-o-arrow-left')->color('gray')
                ->url(EnrollmentResource::getUrl('index', array_filter(['tab' => $this->registrarReturnQueue()])))] : [$this->nextTaskAction()]),
            Action::make('resendOfficialEnrollmentEmail')
                ->label('Resend enrollment email')
                ->icon('heroicon-o-arrow-path')
                ->tooltip('Send the failed enrollment email again to the student.')
                ->authorize(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar)
                    && $this->failedOfficialEnrollmentNotification() instanceof OperationalEvent)
                ->visible(fn (): bool => $this->failedOfficialEnrollmentNotification() instanceof OperationalEvent)
                ->action(function (): void {
                    $event = $this->failedOfficialEnrollmentNotification();
                    if (! $event instanceof OperationalEvent) {
                        return;
                    }

                    try {
                        app(RegistrationNotificationLedger::class)->resend($event, $this->actor());
                        Notification::make()->title('Enrollment email queued again')->success()->send();
                    } catch (Throwable $exception) {
                        $this->failure('Enrollment email was not resent', $exception);
                    }
                }),
            $this->recordAcademicEvaluationAction()->color('gray'),
            ...(in_array($focusedView, ['preparing', 'draft'], true) ? [] : [$this->prepareProposalAction()]),
            $this->recordGraduatingOverloadAuthorityAction(),
            ...($focusedView === 'draft' ? [] : [$this->issueProposalAction()]),
            ...($focusedView === 'waiting' ? [] : [$this->recordAssistedConfirmationAction()]),
            ...($focusedView === 'draft' ? [] : [$this->placeProposalAction()]),
            $this->resolveImpactReviewAction(),
            $this->confirmNoAdditionalCostAction(),
            $this->adjustRegistrationAction(),
            $this->cancelCaseAction()->color('danger')->outlined(),
            $this->recordLateReopenAuthorityAction(),
            $this->reopenCaseAction(),
            Action::make('printCor')
                ->label('Print current COR / Save as PDF')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => route('cor.print', $this->getRecord()))
                ->openUrlInNewTab()
                ->visible(fn (): bool => $focusedView !== 'official' && $this->getRecord()->current_cor_version_id !== null),
            Action::make('printCorHistory')
                ->label('Certificate copies')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->outlined()
                ->visible(fn (): bool => $focusedView !== 'official' && $this->getRecord()->corVersions()->exists())
                ->url(fn (): string => $this->enrollmentUrl(['view' => 'history']).'#certificate-copies'),
        ];
    }

    private function nextTaskAction(): Action
    {
        $case = $this->getRecord();
        if ($this->actor()->hasRole(User::StaffRoleAccounting)) {
            $account = $case->termAccount;
            $assessment = $account?->assessments()->where('state', Assessment::StateActive)->latest('version')->first();
            if ($assessment === null) {
                return $case->selection_basis === Enrollment::SelectionIndividuallyAdvised
                    ? $this->recordIndividualAssessmentAction() : $this->createAssessmentAction();
            }
            if (app(TermAccountProjection::class)->forAccount($account)['reconciliation_required'] ?? false) {
                return $this->reconcileAssessmentEffectsAction();
            }
            if ($this->submittedEvidenceOptions() !== []) {
                return $this->verifyPaymentEvidenceAction();
            }

            return $this->recordApprovedCoverageAction();
        }
        if (! $this->actor()->hasRole(User::StaffRoleRegistrar) || $case->canonical_outcome !== Enrollment::OutcomeInProgress) {
            return $this->finalizeOfficialEnrollmentAction();
        }
        if ($case->currentProposalVersion === null) {
            if ($this->canSwitchBlockedRegularToAdvised()) {
                return $this->switchToAdvisedSubjectsAction();
            }

            return $this->prepareProposalAction();
        }
        if ($case->currentProposalVersion->state === RegistrationProposalVersion::StateDraft) {
            // #117: TALA finishes a stopped regular case itself once its blocker clears.
            if ($this->regularPreparationBlocker() !== null) {
                return app(RetryStandardRegistrationPreparation::class)->waitingForFeePlan($case)
                    ? Action::make('awaitFeePlan')->label('Waiting for the Fee Plan')->disabled()
                    : $this->retryAutomaticPreparationAction();
            }
            try {
                app(RegistrationPlacementValidator::class)->assertCurrent($case, $case->currentProposalVersion, requireConfirmation: false);
            } catch (ValidationException) {
                return $this->placeProposalAction();
            }
            if (app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case)['state'] === 'Unavailable') {
                return Action::make('awaitAssessment')->label('Waiting for Accounting assessment')->disabled();
            }

            return $this->issueProposalAction();
        }

        $stage = EnrollmentsTable::stage($case);
        if ($stage === 'Placement required') {
            return $this->placeProposalAction();
        }
        if (in_array($stage, ['Payment or fee review', 'Source review required'], true)) {
            return Action::make('awaitCurrentRequirement')->label($stage === 'Payment or fee review' ? 'Waiting for enrollment payment' : 'Current source review required')->disabled();
        }

        return $this->finalizeOfficialEnrollmentAction();
    }

    private function isAccountingActor(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->canAuthenticate() && $actor->hasRole(User::StaffRoleAccounting);
    }

    private function refreshAccountingState(?string $resetHistoryPage = null): void
    {
        $this->record = $this->getRecord()->refresh()->load('currentCorVersion');
        $this->accountingContext = null;
        $this->accountingMemo = [];
        $this->nextQueueRecordResolved = false;
        $this->nextQueueRecordCache = null;

        if ($resetHistoryPage !== null) {
            $this->resetPage($resetHistoryPage);
        }

        if ($this->isAccountingWorkspace()) {
            $this->dispatch('accounting-record-updated');
        }
    }

    private function money(mixed $amount): string
    {
        return AccountingDisplay::money($amount);
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function failure(string $title, Throwable $exception): void
    {
        SafeUserNotification::sendError($title, $exception);
    }

    private function failedOfficialEnrollmentNotification(): ?OperationalEvent
    {
        return OperationalEvent::query()
            ->where('event_domain', OperationalEvent::DomainNotifications)
            ->where('event_type', OperationalEvent::TypeOfficialEnrollmentEmail)
            ->where('related_record_type', Enrollment::class)
            ->where('related_record_id', $this->getRecord()->id)
            ->where('status', OperationalEvent::StatusFailed)
            ->latest('id')
            ->first();
    }

    /** @return array<int, string> */
    private function openImpactReviewOptions(): array
    {
        $events = $this->getRecord()->registrationEvents()
            ->where('event_type', 'like', '%ImpactReviewOpened')
            ->orderBy('sequence')
            ->get();

        return $events->reject(function (RegistrationCaseEvent $opened): bool {
            $resolvedType = str_replace('Opened', 'Resolved', (string) $opened->event_type);

            return $this->getRecord()->registrationEvents()
                ->where('event_type', $resolvedType)
                ->where('authority_reference', $opened->authority_reference)
                ->exists();
        })->mapWithKeys(fn (RegistrationCaseEvent $event): array => [
            $event->id => $event->event_type.' — '.$event->authority_reference,
        ])->all();
    }

    private function isTimetableImpactEvent(mixed $eventId): bool
    {
        return $eventId !== null
            && RegistrationCaseEvent::query()
                ->whereKey((int) $eventId)
                ->where('event_type', 'TimetableRevisionImpactReviewOpened')
                ->exists();
    }

    private function impactFingerprint(?int $eventId): string
    {
        $case = $this->getRecord()->fresh();
        $event = $case->registrationEvents()->find($eventId);
        if ($event === null) {
            return '';
        }
        $revision = $event->event_type === 'TimetableRevisionImpactReviewOpened' ? TimetableRevision::find((int) str($event->authority_reference)->after('timetable-revision:')->toString()) : null;

        return hash('sha256', json_encode([$event->getAttributes(), $case->current_proposal_version_id, $case->current_cor_version_id, $case->canonical_outcome, $revision?->getAttributes()], JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function registrarReviewData(?int $eventId = null): array
    {
        abort_unless($this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar), 403);
        $case = $this->getRecord()->fresh();
        $proposal = $case->currentProposalVersion;
        $options = $this->openImpactReviewOptions();
        $eventId ??= array_key_first($options);
        $event = $eventId !== null && array_key_exists($eventId, $options) ? $case->registrationEvents()->with('actor')->find($eventId) : null;
        $revision = $event?->event_type === 'TimetableRevisionImpactReviewOpened' ? TimetableRevision::with('sourceVersion.meetings')->find((int) str($event->authority_reference)->after('timetable-revision:')->toString()) : null;
        $load = [];
        if ($event === null && $proposal !== null) {
            try {
                $load = app(StudentUnitLoadService::class)->currentProposalLoad($case, $proposal);
            } catch (ValidationException) {
                $load = [];
            }
        }

        return ['case' => $case, 'proposal' => $proposal, 'event' => $event, 'revision' => $revision, 'load' => $load, 'kind' => $event === null ? 'overload' : ($revision !== null ? 'timetable' : 'academic'), 'options' => $options];
    }
}
