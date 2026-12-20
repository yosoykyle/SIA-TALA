<?php

namespace App\Filament\Resources\Enrollments\Pages\Concerns;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Actions\Enrollment\ApplyRegistrationAdjustment;
use App\Actions\Enrollment\CancelRegistrationCase;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordCourseDrop;
use App\Actions\Enrollment\RecordLateEnrollmentReopenAuthority;
use App\Actions\Enrollment\RecordRegistrationLateAuthority;
use App\Actions\Enrollment\ReopenRegistrationCase;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Models\Assessment;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationAdjustmentFinanceConfirmation;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationLateAuthority;
use App\Models\RegistrationProposalItem;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\User;
use App\Support\DisplayDate;
use App\Support\RegistrationSchedulePresentation;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

trait InteractsWithEnrollmentAdjustmentsAndLateAuthority
{
    public function adjustRegistrationAction(): Action
    {
        return Action::make('adjustRegistration')->label('Apply change')->icon('heroicon-o-arrows-right-left')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->actor()->hasRole(User::StaffRoleRegistrar)
                && $this->pendingAdjustment() !== null
                && $this->pendingAdjustment()->state === RegistrationProposalVersion::StateConfirmed
                && $this->adjustmentFinanceBases() !== [])
            ->modalHeading('Apply the confirmed change')->modalSubmitActionLabel('Apply change')->modalCancelActionLabel('Keep current registration')->modalWidth(Width::TwoExtraLarge)->stickyModalHeader()->stickyModalFooter()
            ->modalDescription('This applies the confirmed change and issues an updated certificate. Earlier registration and certificate records remain in history.')
            ->fillForm(function (): array {
                $options = $this->adjustmentLateAuthorities();
                $this->reviewedRegistrationLateAuthorities = $this->adjustmentWindowOpen()
                    ? []
                    : $this->registrationLateAuthoritySnapshot('adjustment', $this->adjustmentLateAuthorityContext(), $options);

                return [
                    'reviewed_proposal_id' => $this->pendingAdjustment()?->id,
                    'financial_basis' => count($this->adjustmentFinanceBases()) === 1 ? array_key_first($this->adjustmentFinanceBases()) : null,
                    'late_authority_id' => ! $this->adjustmentWindowOpen() && count($options) === 1 ? array_key_first($options) : null,
                ];
            })
            ->schema(function (): array {
                $options = $this->adjustmentLateAuthorities();

                return [
                    Hidden::make('reviewed_proposal_id')->required()->in([$this->pendingAdjustment()?->id]),
                    SchemaView::make('filament.admin.enrollments.adjustment-context')->viewData($this->adjustmentViewData()),
                    ...(count($this->adjustmentFinanceBases()) === 1 ? [Hidden::make('financial_basis')->required()->in(array_keys($this->adjustmentFinanceBases()))]
                        : [Select::make('financial_basis')->label('Recorded Accounting source')->options($this->adjustmentFinanceBases())->required()->in(array_keys($this->adjustmentFinanceBases()))]),
                    ...($this->adjustmentWindowOpen()
                        ? []
                        : match (count($options)) {
                            1 => [
                                Hidden::make('late_authority_id')->required()->in(array_keys($options)),
                                Text::make(fn (): string => $this->lateAuthoritySourceLabel(RegistrationLateAuthority::query()->findOrFail((int) array_key_first($options))))
                                    ->color('neutral')->weight('semibold'),
                            ],
                            0 => [
                                Text::make('No unused approval matches this confirmed change. Record the exact approval from this change before applying it.')->color('warning'),
                                Hidden::make('late_authority_id')->required(),
                            ],
                            default => [
                                Select::make('late_authority_id')->label('Exact late-adjustment approval')
                                    ->options($this->lateAuthoritySourceOptions($options))
                                    ->required()->in(array_keys($options)),
                            ],
                        }),
                ];
            })
            ->modalSubmitAction(fn (Action $action): Action|bool => ! $this->adjustmentWindowOpen() && $this->adjustmentLateAuthorities() === [] ? false : $action)
            ->extraModalFooterActions(fn (): array => ! $this->adjustmentWindowOpen() && $this->adjustmentLateAuthorities() === []
                ? [$this->recordLateAuthorityAction()->label('Record approval')->arguments(['action_type' => RegistrationLateAuthority::ActionAdjustment])]
                : [])
            ->action(function (array $data): void {
                try {
                    DB::transaction(function () use ($data): void {
                        $case = Enrollment::query()->lockForUpdate()->findOrFail($this->getRecord()->id);
                        $this->record = $case;
                        $proposal = $this->pendingAdjustment();
                        if ($proposal === null || $proposal->id !== (int) $data['reviewed_proposal_id'] || ! array_key_exists($data['financial_basis'], $this->adjustmentFinanceBases())) {
                            throw ValidationException::withMessages(['financial_basis' => 'The confirmed change or Accounting source changed. Review the current record.']);
                        }
                        [$kind, $id] = explode(':', $data['financial_basis']);
                        $lateAuthority = null;
                        if (! $this->adjustmentWindowOpen()) {
                            $options = $this->adjustmentLateAuthorities();
                            $lateAuthority = $this->assertReviewedRegistrationLateAuthority(
                                'adjustment',
                                $this->adjustmentLateAuthorityContext(),
                                $options,
                                $data['late_authority_id'] ?? null,
                            );
                        }
                        app(ApplyRegistrationAdjustment::class)->execute($case, $proposal, $this->actor(), $kind === 'confirmation' ? 'NoAdditionalCost' : 'Increase', $lateAuthority?->authority_reference ?? '',
                            $kind === 'assessment' ? Assessment::findOrFail($id) : null,
                            $lateAuthority,
                            $kind === 'confirmation' ? RegistrationAdjustmentFinanceConfirmation::findOrFail($id) : null);
                    });
                    Notification::make()->title('Official registration adjusted')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Registration was not adjusted', $exception);
                }
            });
    }

    /** @param array<int, string> $options @return array<int, string> */
    private function lateAuthoritySourceOptions(array $options): array
    {
        $ids = array_map('intval', array_keys($options));

        return RegistrationLateAuthority::query()
            ->where('enrollment_id', $this->getRecord()->id)
            ->whereKey($ids)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (RegistrationLateAuthority $authority): array => [
                $authority->id => $this->lateAuthoritySourceLabel($authority),
            ])
            ->all();
    }

    /** @param array<int, string> $options @param array<string, mixed> $context @return array<string, mixed> */
    private function registrationLateAuthoritySnapshot(string $workflow, array $context, array $options): array
    {
        $sources = [];
        if ($options !== []) {
            $ids = array_map('intval', array_keys($options));
            $authorities = RegistrationLateAuthority::query()
                ->where('enrollment_id', $context['case_id'])
                ->whereKey($ids)
                ->orderBy('id')
                ->get();

            foreach ($authorities as $authority) {
                $sources[(string) $authority->id] = $this->registrationLateAuthorityFingerprint($authority);
            }
        }

        ksort($sources);

        return ['workflow' => $workflow, 'context' => $context, 'sources' => $sources];
    }

    private function registrationLateAuthorityFingerprint(RegistrationLateAuthority $authority): string
    {
        return hash('sha256', json_encode([
            $authority->id,
            $authority->enrollment_id,
            $authority->term_id,
            $authority->action_type,
            $authority->before_course_enrollment_id,
            $authority->after_section_id,
            $authority->approving_office,
            $authority->authority_reference,
            $authority->authority_date?->toDateString(),
            $authority->reason,
            $authority->effective_at?->toIso8601String(),
            $authority->learner_acknowledgement_basis,
            $authority->source_academic_decision,
            $authority->consumed_at?->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $context @param array<int, string> $options */
    private function assertReviewedRegistrationLateAuthority(string $workflow, array $context, array $options, mixed $sourceId): RegistrationLateAuthority
    {
        $reviewed = $this->reviewedRegistrationLateAuthorities;
        $id = is_numeric($sourceId) ? (string) (int) $sourceId : '';

        if ($id === ''
            || ($reviewed['workflow'] ?? null) !== $workflow
            || ($reviewed['context'] ?? null) !== $context
            || ! array_key_exists($id, $reviewed['sources'] ?? [])
            || ! array_key_exists((int) $id, $options)) {
            throw ValidationException::withMessages([
                'late_authority_id' => 'The exact late approval or reviewed subject changed. Reopen this action and review the current source.',
            ]);
        }

        $authority = RegistrationLateAuthority::query()
            ->where('enrollment_id', $context['case_id'])
            ->lockForUpdate()
            ->findOrFail((int) $id);

        if ($this->registrationLateAuthorityFingerprint($authority) !== $reviewed['sources'][$id]) {
            throw ValidationException::withMessages([
                'late_authority_id' => 'The exact late approval changed or was used. Reopen this action and review the current source.',
            ]);
        }

        return $authority;
    }

    /** @return array<string, mixed> */
    private function adjustmentLateAuthorityContext(): array
    {
        $proposal = $this->pendingAdjustment();
        $change = $this->adjustmentChange();

        return [
            'case_id' => (int) $this->getRecord()->id,
            'term_id' => (int) $this->getRecord()->term_id,
            'cor_id' => $this->getRecord()->current_cor_version_id,
            'proposal_id' => $proposal?->id,
            'proposal_hash' => $proposal?->content_hash,
            'confirmation_id' => $proposal?->confirmation?->id,
            'before_course_enrollment_id' => $change['before']?->id,
            'after_section_id' => $change['after']?->section_id,
        ];
    }

    /** @return array<string, mixed> */
    private function dropLateAuthorityContext(?int $courseId): array
    {
        return [
            'case_id' => (int) $this->getRecord()->id,
            'term_id' => (int) $this->getRecord()->term_id,
            'cor_id' => $this->getRecord()->current_cor_version_id,
            'course_enrollment_id' => $courseId,
        ];
    }

    /** @return array<int, array{reference:string,fingerprint:string}> */
    private function eligibleLateReopenAuthorities(): array
    {
        $events = $this->getRecord()->registrationEvents()->orderBy('id')->get();
        $outcome = $this->getRecord()->canonical_outcome;
        $eligible = [];

        foreach ($events->where('event_type', RecordLateEnrollmentReopenAuthority::EventType) as $authority) {
            $hasLaterOutcomeChange = $events->contains(fn (RegistrationCaseEvent $event): bool => $event->id > $authority->id
                && $event->from_outcome !== null
                && $event->to_outcome !== null
                && $event->from_outcome !== $event->to_outcome);
            $hasBeenUsed = $events->contains(fn (RegistrationCaseEvent $event): bool => $event->event_type === 'Reopened'
                && $event->id > $authority->id
                && $event->authority_reference === $authority->authority_reference);

            if ($authority->from_outcome !== $outcome
                || $authority->to_outcome !== $outcome
                || $hasLaterOutcomeChange
                || $hasBeenUsed
                || blank($authority->authority_reference)) {
                continue;
            }

            $fingerprint = hash('sha256', json_encode([
                $authority->id,
                $authority->enrollment_id,
                $authority->from_outcome,
                $authority->to_outcome,
                $authority->authority_reference,
                $authority->reason,
            ], JSON_THROW_ON_ERROR));
            $eligible[(int) $authority->id] = ['reference' => $authority->authority_reference, 'fingerprint' => $fingerprint];
        }

        krsort($eligible);

        return $eligible;
    }

    /** @return array<string, mixed> */
    private function lateReopenAuthoritySnapshot(): array
    {
        return [
            'context' => [
                'case_id' => (int) $this->getRecord()->id,
                'term_id' => (int) $this->getRecord()->term_id,
                'lock_version' => (int) $this->getRecord()->lock_version,
                'outcome' => $this->getRecord()->canonical_outcome,
            ],
            'sources' => $this->eligibleLateReopenAuthorities(),
        ];
    }

    private function assertReviewedLateReopenCase(): int
    {
        $reviewed = $this->reviewedLateReopenAuthorities['context'] ?? [];
        $current = Enrollment::query()->findOrFail($this->getRecord()->id);
        $currentContext = [
            'case_id' => (int) $current->id,
            'term_id' => (int) $current->term_id,
            'lock_version' => (int) $current->lock_version,
            'outcome' => $current->canonical_outcome,
        ];

        if ($reviewed === [] || $reviewed !== $currentContext) {
            throw ValidationException::withMessages([
                'case' => 'The Registration Case changed. Reopen this review before continuing.',
            ]);
        }

        $this->record = $current;

        return (int) $reviewed['lock_version'];
    }

    private function assertReviewedLateReopenAuthority(mixed $sourceId): RegistrationCaseEvent
    {
        $id = is_numeric($sourceId) ? (int) $sourceId : 0;
        $reviewed = $this->reviewedLateReopenAuthorities;
        $current = $this->lateReopenAuthoritySnapshot();
        $source = $reviewed['sources'][$id] ?? null;
        $this->assertReviewedLateReopenCase();

        if ($id < 1
            || ($reviewed['context'] ?? null) !== ($current['context'] ?? null)
            || ! is_array($source)) {
            throw ValidationException::withMessages([
                'late_authority_event_id' => 'The exact recorded approval or case changed. Reopen this review and select a current unused source.',
            ]);
        }

        $authority = $this->getRecord()->registrationEvents()
            ->where('event_type', RecordLateEnrollmentReopenAuthority::EventType)
            ->lockForUpdate()
            ->findOrFail($id);

        if ($source['fingerprint'] !== ($this->eligibleLateReopenAuthorities()[$id]['fingerprint'] ?? null)) {
            throw ValidationException::withMessages([
                'late_authority_event_id' => 'The selected approval changed or was used. Reopen this review and select a current unused source.',
            ]);
        }

        return $authority;
    }

    private function lateAuthoritySourceLabel(RegistrationLateAuthority $authority): string
    {
        return $authority->authority_reference.' · '.$authority->approving_office.' · '.$authority->authority_date?->format('j M Y');
    }

    private function lateReopenAuthoritySourceLabel(int $id): string
    {
        return $this->eligibleLateReopenAuthorities()[$id]['reference'] ?? '';
    }

    private function pendingAdjustment(): ?RegistrationProposalVersion
    {
        $case = $this->getRecord();
        $proposal = $case->currentProposalVersion;

        return $case->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled && $case->currentCorVersion !== null
            && $proposal?->purpose === RegistrationProposalVersion::PurposeAdjustment
            && in_array($proposal->state, [RegistrationProposalVersion::StateDraft, RegistrationProposalVersion::StateIssued, RegistrationProposalVersion::StateConfirmed], true)
            && $case->currentCorVersion->registration_proposal_version_id !== $proposal->id ? $proposal : null;
    }

    /** @return array<int,string> */
    private function adjustmentSectionOptions(string $type, ?int $beforeId = null): array
    {
        $current = $this->getRecord()->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)->with('termOffering.curriculumEntry.courseSpecification')->get();
        $before = $current->firstWhere('id', $beforeId);
        $remaining = $type === 'Replace' ? $current->reject(fn (CourseEnrollment $course): bool => $course->id === $before?->id) : $current;
        $registeredCourseIds = $remaining->map(fn (CourseEnrollment $course): ?int => $course->termOffering?->curriculumEntry?->courseSpecification?->course_id);
        if ($type === 'Replace' && $before === null) {
            return [];
        }
        $descriptions = $this->sectionDescriptions();

        return $this->classChoices()['sections']->filter(fn (Section $section): bool => $section->id !== $before?->section_id
            && ! $registeredCourseIds->contains($section->termOffering?->curriculumEntry?->courseSpecification?->course_id))
            ->mapWithKeys(fn (Section $section): array => [$section->id => ($this->sectionOptions()[$section->id] ?? $section->code).' - '.($descriptions[$section->id] ?? '')])->all();
    }

    /** @return array{before:?CourseEnrollment,after:?RegistrationProposalItem,valid:bool} */
    private function adjustmentChange(): array
    {
        $current = $this->getRecord()->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)->with('termOffering.curriculumEntry.courseSpecification')->get();
        $items = $this->pendingAdjustment()?->items()->with('termOffering.curriculumEntry.courseSpecification')->get() ?? collect();
        $removed = $current->whereNotIn('section_id', $items->pluck('section_id'))->values();
        $added = $items->whereNotIn('section_id', $current->pluck('section_id'))->values();

        return ['before' => $removed->first(), 'after' => $added->first(), 'valid' => $removed->count() <= 1 && $added->count() === 1];
    }

    /** @return array<string,string> */
    private function adjustmentFinanceBases(): array
    {
        $proposal = $this->pendingAdjustment();
        $change = $this->adjustmentChange();
        if ($proposal === null || ! $change['valid']) {
            return [];
        }
        $options = RegistrationAdjustmentFinanceConfirmation::query()->where('enrollment_id', $this->getRecord()->id)
            ->where('current_course_enrollment_id', $change['before']?->id)->where('replacement_section_id', $change['after']->section_id)
            ->where('financial_effect', RegistrationAdjustmentFinanceConfirmation::EffectNoAdditionalCost)->whereNull('consumed_at')->get()
            ->mapWithKeys(fn (RegistrationAdjustmentFinanceConfirmation $source): array => ['confirmation:'.$source->id => str_starts_with($source->authority_reference, 'accounting-no-cost:')
                ? 'No additional cost — Accounting confirmed'
                : 'No additional cost - '.$source->authority_reference])->all();
        $assessment = $this->getRecord()->termAccount?->assessments()->where('state', Assessment::StateActive)->latest('version')->first();
        if ($assessment !== null && $assessment->id !== $this->getRecord()->currentCorVersion?->assessment_id
            && $assessment->source_proposal_version_id === $proposal->id
            && app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($this->getRecord())['state'] === 'Cleared') {
            $options['assessment:'.$assessment->id] = 'Cleared updated assessment'.(filled($assessment->authority_reference) ? ' - '.$assessment->authority_reference : '');
        }

        return $options;
    }

    private function adjustmentWindowOpen(): bool
    {
        try {
            app(CalendarPhaseGateService::class)->assertEnrollmentAdjustmentWindowOpen($this->getRecord()->term_id);

            return true;
        } catch (CalendarGateViolation) {
            return false;
        }
    }

    /** @return array<int,string> */
    private function adjustmentLateAuthorities(): array
    {
        $change = $this->adjustmentChange();

        return RegistrationLateAuthority::query()->where('enrollment_id', $this->getRecord()->id)->where('term_id', $this->getRecord()->term_id)
            ->where('action_type', RegistrationLateAuthority::ActionAdjustment)->where('before_course_enrollment_id', $change['before']?->id)
            ->where('after_section_id', $change['after']?->section_id)->whereNull('consumed_at')
            ->where(fn (Builder $query): Builder => $query->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->pluck('authority_reference', 'id')->all();
    }

    /** @return array<string,mixed> */
    public function adjustmentViewData(): array
    {
        abort_unless($this->actor()->hasRole(User::StaffRoleRegistrar), 403);
        $case = $this->getRecord();
        $proposal = $this->pendingAdjustment();
        $change = $this->adjustmentChange();
        $bases = $this->adjustmentFinanceBases();
        $window = $this->adjustmentWindowOpen();
        $sourceCurrent = $proposal !== null && $proposal->published_timetable_version_id === PublishedTimetableVersion::where('term_id', $case->term_id)->where('state', PublishedTimetableVersion::StatePublished)->latest('version')->value('id');

        return ['case' => $case, 'proposal' => $proposal, 'change' => $change, 'financialBases' => $bases, 'windowOpen' => $window, 'sourceCurrent' => $sourceCurrent,
            'taskTitle' => ! $sourceCurrent || ! $change['valid'] ? 'Review the proposed change source' : match ($proposal?->state) {
                RegistrationProposalVersion::StateDraft => 'Review the proposed class change',
                RegistrationProposalVersion::StateIssued => 'Waiting for learner confirmation',
                default => $bases === [] ? 'Waiting for Accounting review' : (! $window && $this->adjustmentLateAuthorities() === [] ? 'Adjustment window needs authority' : 'Apply the confirmed class change'),
            },
            'officialSchedule' => app(RegistrationSchedulePresentation::class)->currentForEnrollment($case)];
    }

    public function prepareAdjustmentProposalAction(): Action
    {
        return Action::make('prepareAdjustmentProposal')->label('Add a subject')->icon('heroicon-o-document-plus')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled && $this->getRecord()->currentCorVersion !== null && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->modalHeading(fn (array $arguments): string => ($arguments['change_type'] ?? 'Add') === 'Replace' ? 'Change class' : 'Add a subject')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Prepare one change for learner confirmation. Current official registration and the certificate stay unchanged. A revised selection needs a new confirmation.')
            ->modalSubmitActionLabel('Prepare change')->modalCancelActionLabel('Keep current registration')
            ->modalSubmitAction(function (Action $action): Action|bool {
                $reviewed = $this->reviewedAdjustmentRequest;
                if ($reviewed === null) {
                    return false;
                }

                $options = $this->adjustmentSectionOptions($reviewed['change_type'], $reviewed['current_course_enrollment_id']);
                $hasUnboundOpenProposal = $reviewed['pending_adjustment_id'] !== null
                    && $reviewed['revise_proposal_id'] !== $reviewed['pending_adjustment_id'];

                return $options === [] || $hasUnboundOpenProposal ? false : $action;
            })
            ->fillForm(function (array $arguments): array {
                $changeType = ($arguments['change_type'] ?? 'Add') === 'Replace' ? 'Replace' : 'Add';
                $currentCourseId = $changeType === 'Replace' && filled($arguments['current_course_enrollment_id'] ?? null)
                    ? (int) $arguments['current_course_enrollment_id'] : null;
                $pendingAdjustment = $this->pendingAdjustment();
                $reviseProposalId = filled($arguments['revise_proposal_id'] ?? null)
                    && (int) $arguments['revise_proposal_id'] === (int) ($pendingAdjustment?->id ?? 0)
                    ? $pendingAdjustment->id : null;
                $change = $this->adjustmentChange();
                $isSameReviewedChange = $currentCourseId !== null && (int) ($change['before']?->id ?? 0) === $currentCourseId;
                $this->reviewedAdjustmentRequest = [
                    'change_type' => $changeType,
                    'current_course_enrollment_id' => $currentCourseId,
                    'cor_id' => (int) $this->getRecord()->current_cor_version_id,
                    'lock_version' => (int) $this->getRecord()->lock_version,
                    'pending_adjustment_id' => $pendingAdjustment?->id,
                    'revise_proposal_id' => $reviseProposalId,
                ];

                return ['reviewed_lock_version' => $this->getRecord()->lock_version, 'current_course_enrollment_id' => $currentCourseId,
                    'reviewed_change_type' => $changeType,
                    'replacement_section_id' => $isSameReviewedChange ? $change['after']?->section_id : null];
            })
            ->schema([
                Hidden::make('reviewed_lock_version')->required(),
                Hidden::make('reviewed_change_type')->required(),
                Hidden::make('current_course_enrollment_id')->in(fn (): array => [null, ...array_keys($this->currentCourseOptions())]),
                SchemaView::make('filament.admin.enrollments.subject-action-context')
                    ->visible(fn (Get $get): bool => filled($get('current_course_enrollment_id')))
                    ->viewData(function (Get $get): array {
                        $courseId = filled($get('current_course_enrollment_id')) ? (int) $get('current_course_enrollment_id') : null;
                        $fallback = $courseId !== null ? ($this->currentCourseOptions()[$courseId] ?? 'Subject unavailable') : 'Subject unavailable';

                        return [
                            'course' => $courseId !== null
                                ? $this->getRecord()->courseEnrollments()->with(['proposalItem', 'section', 'termOffering.curriculumEntry.courseSpecification.course'])->find($courseId)
                                : null,
                            'eyebrow' => 'Current official subject',
                            'tone' => 'primary',
                            'srSummary' => 'Current official subject: '.$fallback,
                            'fallbackTitle' => $fallback,
                        ];
                    }),
                Text::make('No eligible additional classes are available for this registration. Review the current offerings.')
                    ->visible(fn (Get $get): bool => $get('current_course_enrollment_id') === null && $this->adjustmentSectionOptions('Add') === [] && $this->pendingAdjustment() === null),
                Text::make('No eligible replacement classes are available for this subject. Review current offerings.')
                    ->visible(fn (Get $get): bool => filled($get('current_course_enrollment_id'))
                        && $this->adjustmentSectionOptions('Replace', (int) $get('current_course_enrollment_id')) === []),
                Text::make('A proposed change is already open. Review or revise that change before adding another subject.')
                    ->visible(fn (Get $get): bool => $get('current_course_enrollment_id') === null
                        && $this->pendingAdjustment() !== null
                        && ($this->reviewedAdjustmentRequest['revise_proposal_id'] ?? null) !== ($this->reviewedAdjustmentRequest['pending_adjustment_id'] ?? null)),
                Select::make('replacement_section_id')->label(fn (Get $get): string => $get('current_course_enrollment_id') === null ? 'New subject class' : 'Replacement class')
                    ->visible(fn (Get $get): bool => $get('current_course_enrollment_id') === null
                        ? ($this->pendingAdjustment() === null || ($this->reviewedAdjustmentRequest['revise_proposal_id'] ?? null) === ($this->reviewedAdjustmentRequest['pending_adjustment_id'] ?? null))
                            && $this->adjustmentSectionOptions('Add') !== []
                        : $this->adjustmentSectionOptions('Replace', (int) $get('current_course_enrollment_id')) !== [])
                    ->options(fn (Get $get): array => $this->adjustmentSectionOptions($get('current_course_enrollment_id') === null ? 'Add' : 'Replace', filled($get('current_course_enrollment_id')) ? (int) $get('current_course_enrollment_id') : null))
                    ->helperText('Use an eligible class on the current published timetable. Eligibility is checked again before the proposal is prepared.')
                    ->searchable()
                    ->required(fn (Get $get): bool => $get('current_course_enrollment_id') === null
                        ? ($this->pendingAdjustment() === null || ($this->reviewedAdjustmentRequest['revise_proposal_id'] ?? null) === ($this->reviewedAdjustmentRequest['pending_adjustment_id'] ?? null))
                            && $this->adjustmentSectionOptions('Add') !== []
                        : $this->adjustmentSectionOptions('Replace', (int) $get('current_course_enrollment_id')) !== [])
                    ->in(fn (Get $get): array => array_keys($this->adjustmentSectionOptions($get('current_course_enrollment_id') === null ? 'Add' : 'Replace', filled($get('current_course_enrollment_id')) ? (int) $get('current_course_enrollment_id') : null))),
            ])
            ->action(function (array $data, array $arguments): void {
                try {
                    $reviewed = $this->reviewedAdjustmentRequest;
                    $case = $this->getRecord()->fresh();
                    $this->record = $case;
                    if ($reviewed === null || ($arguments['change_type'] ?? 'Add') !== $reviewed['change_type']
                        || ($arguments['current_course_enrollment_id'] ?? null) !== $reviewed['current_course_enrollment_id']
                        || (filled($arguments['revise_proposal_id'] ?? null) ? (int) $arguments['revise_proposal_id'] : null) !== $reviewed['revise_proposal_id']
                        || ($data['reviewed_change_type'] ?? null) !== $reviewed['change_type']
                        || (filled($data['current_course_enrollment_id'] ?? null) ? (int) $data['current_course_enrollment_id'] : null) !== $reviewed['current_course_enrollment_id']
                        || (int) $data['reviewed_lock_version'] !== $reviewed['lock_version']
                        || (int) $case->lock_version !== $reviewed['lock_version']
                        || (int) $case->current_cor_version_id !== $reviewed['cor_id']
                        || (int) ($this->pendingAdjustment()?->id ?? 0) !== (int) ($reviewed['pending_adjustment_id'] ?? 0)
                        || ($reviewed['pending_adjustment_id'] !== null && $reviewed['revise_proposal_id'] !== $reviewed['pending_adjustment_id'])) {
                        throw ValidationException::withMessages(['replacement_section_id' => 'The reviewed official registration changed. Reopen the current registration before preparing this change.']);
                    }
                    $currentCourseId = $reviewed['current_course_enrollment_id'];
                    $changeType = $reviewed['change_type'];
                    if (! array_key_exists((int) $data['replacement_section_id'], $this->adjustmentSectionOptions($changeType, $currentCourseId))) {
                        throw ValidationException::withMessages(['replacement_section_id' => 'Select a current eligible class that changes this registration.']);
                    }
                    $currentCourses = CourseEnrollment::query()
                        ->where('enrollment_id', $this->getRecord()->id)
                        ->where('is_current', true)
                        ->where('status', CourseEnrollment::StatusActive)
                        ->get();
                    $sectionIds = $currentCourses->pluck('section_id');
                    if ($changeType === 'Replace') {
                        $before = $currentCourses->firstWhere('id', $currentCourseId);
                        if (! $before instanceof CourseEnrollment) {
                            throw ValidationException::withMessages([
                                'current_course_enrollment_id' => 'The selected official subject changed. Reopen the current registration before preparing a class change.',
                            ]);
                        }
                        $sectionIds = $sectionIds->reject(fn (mixed $id): bool => (int) $id === (int) $before->section_id);
                    }
                    $sectionIds->push((int) $data['replacement_section_id']);
                    app(PrepareRegistrationProposal::class)->execute(
                        $case,
                        $this->actor(),
                        $sectionIds->unique()->values()->all(),
                        $reviewed['lock_version'],
                        RegistrationProposalVersion::PurposeAdjustment,
                    );
                    $this->record = $this->getRecord()->refresh();
                    Notification::make()->title('Proposed change prepared')->body('Send this selection for learner confirmation before applying the change.')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Adjustment proposal was not prepared', $exception);
                }
            });
    }

    public function dropCourseAction(): Action
    {
        return Action::make('dropCourse')->label('Record Course Drop')->icon('heroicon-o-minus-circle')->color('danger')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled && $this->getRecord()->currentCorVersion !== null && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->modalHeading(fn (): string => $this->courseDropWindowOpen() ? 'Record the approved Course Drop' : 'Record a late Course Drop')
            ->modalDescription('Remove one selected subject from current registration and issue an updated certificate. Earlier registration remains in history. Accounting review follows; no refund is decided or recorded here.')
            ->modalSubmitActionLabel('Record Course Drop')->modalCancelActionLabel('Keep current registration')->modalWidth(Width::TwoExtraLarge)->stickyModalHeader()->stickyModalFooter()
            ->fillForm(function (array $arguments): array {
                $courseId = filled($arguments['course_enrollment_id'] ?? null) ? (int) $arguments['course_enrollment_id'] : null;
                $options = $this->dropLateAuthorities($courseId);
                $this->reviewedRegistrationLateAuthorities = $this->courseDropWindowOpen()
                    ? []
                    : $this->registrationLateAuthoritySnapshot('drop', $this->dropLateAuthorityContext($courseId), $options);

                return [
                    'reviewed_cor_id' => $this->getRecord()->current_cor_version_id,
                    'course_enrollment_id' => $courseId,
                    'reason' => filled($arguments['reason'] ?? null) ? (string) $arguments['reason'] : null,
                    'late_authority_id' => ! $this->courseDropWindowOpen() && count($options) === 1 ? array_key_first($options) : null,
                ];
            })
            ->schema(function (array $arguments): array {
                $rowCourseId = filled($arguments['course_enrollment_id'] ?? null) ? (int) $arguments['course_enrollment_id'] : null;

                return [
                    Hidden::make('reviewed_cor_id')->required()->in(fn (): array => [$this->getRecord()->current_cor_version_id]),
                    Hidden::make('course_enrollment_id')->required()->in(fn (): array => array_keys($this->currentCourseOptions()))
                        ->visible(fn (): bool => $rowCourseId !== null),
                    Select::make('course_enrollment_id')->label('Current official subject')->options(fn (): array => $this->currentCourseOptions())
                        ->live()->required()->in(fn (): array => array_keys($this->currentCourseOptions()))
                        ->visible(fn (): bool => $rowCourseId === null)
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            $courseId = filled($state) ? (int) $state : null;
                            $options = $this->courseDropWindowOpen() ? [] : $this->dropLateAuthorities($courseId);
                            $this->reviewedRegistrationLateAuthorities = $this->courseDropWindowOpen()
                                ? []
                                : $this->registrationLateAuthoritySnapshot('drop', $this->dropLateAuthorityContext($courseId), $options);
                            $set('late_authority_id', count($options) === 1 ? array_key_first($options) : null);
                        }),
                    SchemaView::make('filament.admin.enrollments.course-drop-context')->viewData(fn (Get $get): array => ['case' => $this->getRecord(), 'course' => $this->getRecord()->courseEnrollments()->with(['proposalItem', 'section', 'termOffering.curriculumEntry.courseSpecification.course'])->find($get('course_enrollment_id')), 'remaining' => count($this->currentCourseOptions()) - 1]),
                    Textarea::make('reason')->label('Reason for Course Drop')->required()->maxLength(2000),
                    Hidden::make('late_authority_id')->required()
                        ->in(fn (Get $get): array => array_keys($this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null)))
                        ->visible(fn (Get $get): bool => ! $this->courseDropWindowOpen()
                            && count($this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null)) <= 1),
                    Text::make(function (Get $get): string {
                        $sourceId = array_key_first($this->dropLateAuthorities(
                            filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null,
                        ));
                        $authority = $sourceId === null ? null : RegistrationLateAuthority::query()->find($sourceId);

                        return $authority instanceof RegistrationLateAuthority ? $this->lateAuthoritySourceLabel($authority) : '';
                    })
                        ->color('neutral')->weight('semibold')
                        ->visible(fn (Get $get): bool => ! $this->courseDropWindowOpen()
                            && count($this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null)) === 1),
                    Select::make('late_authority_id')->label('Exact late-drop approval')
                        ->options(fn (Get $get): array => $this->lateAuthoritySourceOptions(
                            $this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null),
                        ))
                        ->required()
                        ->in(fn (Get $get): array => array_keys($this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null)))
                        ->visible(fn (Get $get): bool => ! $this->courseDropWindowOpen()
                            && count($this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null)) > 1),
                    Text::make(fn (Get $get): string => blank($get('course_enrollment_id'))
                        ? 'Select a subject to check its exact late-drop approval.'
                        : 'No unused approval matches this subject. Record the exact approval from this selected Course Drop before continuing.')
                        ->color('warning')
                        ->visible(fn (Get $get): bool => ! $this->courseDropWindowOpen()
                            && $this->dropLateAuthorities(filled($get('course_enrollment_id')) ? (int) $get('course_enrollment_id') : null) === []),
                ];
            })
            ->modalSubmitAction(function (Action $action): Action|bool {
                if ($this->courseDropWindowOpen()) {
                    return $action;
                }

                $courseId = filled($this->mountedActions[0]['data']['course_enrollment_id'] ?? null)
                    ? (int) $this->mountedActions[0]['data']['course_enrollment_id']
                    : null;

                return $courseId === null || $this->dropLateAuthorities($courseId) === [] ? false : $action;
            })
            ->extraModalFooterActions(function (Action $action): array {
                $courseId = filled($action->getRawData()['course_enrollment_id'] ?? null) ? (int) $action->getRawData()['course_enrollment_id'] : null;
                if ($this->courseDropWindowOpen() || $courseId === null || $this->dropLateAuthorities($courseId) !== []) {
                    return [];
                }

                return [$this->recordLateAuthorityAction()->label('Record late approval')
                    ->arguments(['action_type' => RegistrationLateAuthority::ActionCourseDrop, 'before_course_enrollment_id' => $courseId, 'reason' => $action->getRawData()['reason'] ?? null])];
            })
            ->action(function (array $data, array $arguments): void {
                try {
                    $rowCourseId = filled($arguments['course_enrollment_id'] ?? null) ? (int) $arguments['course_enrollment_id'] : null;
                    if ($rowCourseId !== null && (int) $data['course_enrollment_id'] !== $rowCourseId) {
                        throw ValidationException::withMessages(['course_enrollment_id' => 'The selected subject changed. Reopen its Course Drop action.']);
                    }
                    DB::transaction(function () use ($data): void {
                        $case = Enrollment::query()->lockForUpdate()->findOrFail($this->getRecord()->id);
                        if ($case->current_cor_version_id !== (int) $data['reviewed_cor_id']) {
                            throw ValidationException::withMessages(['reviewed_cor_id' => 'The official registration changed. Review the current subjects before recording a Course Drop.']);
                        }
                        $course = $case->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)
                            ->findOrFail((int) $data['course_enrollment_id']);
                        $late = null;
                        if (! $this->courseDropWindowOpen()) {
                            $courseId = (int) $course->id;
                            $late = $this->assertReviewedRegistrationLateAuthority(
                                'drop',
                                $this->dropLateAuthorityContext($courseId),
                                $this->dropLateAuthorities($courseId),
                                $data['late_authority_id'] ?? null,
                            );
                        }
                        app(RecordCourseDrop::class)->execute($case, $course, $this->actor(), $data['reason'], $late?->authority_reference ?? '', $late);
                    });
                    Notification::make()->title('Course Drop recorded')->body('Accounting review is now required; earlier registration and certificate records remain in history.')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Course Drop was not recorded', $exception);
                }
            });
    }

    private function courseDropWindowOpen(): bool
    {
        try {
            app(CalendarPhaseGateService::class)->assertCourseDropWindowOpen($this->getRecord()->term_id);

            return true;
        } catch (CalendarGateViolation) {
            return false;
        }
    }

    /** @return array<int,string> */
    private function dropLateAuthorities(?int $courseId): array
    {
        return RegistrationLateAuthority::query()->where('enrollment_id', $this->getRecord()->id)->where('term_id', $this->getRecord()->term_id)
            ->where('action_type', RegistrationLateAuthority::ActionCourseDrop)->where('before_course_enrollment_id', $courseId)->whereNull('after_section_id')->whereNull('consumed_at')
            ->where(fn (Builder $query): Builder => $query->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->pluck('authority_reference', 'id')->all();
    }

    public function cancelCaseAction(): Action
    {
        return Action::make('cancelCase')
            ->label('Cancel enrollment')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel enrollment?')
            ->modalAlignment(Alignment::Start)
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalDescription('Release the temporary class places and stop this enrollment. Existing payments and history remain recorded. Cancellation does not issue a refund.')
            ->modalContent(fn () => view('filament.admin.enrollments.recovery-context', ['case' => $this->getRecord()]))
            ->modalSubmitActionLabel('Cancel enrollment')
            ->modalCancelActionLabel('Keep enrollment')
            ->fillForm(fn (): array => ['reviewed_lock_version' => $this->getRecord()->lock_version])
            ->visible(fn (): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeInProgress
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->schema([
                Hidden::make('reviewed_lock_version')->required(),
                Textarea::make('reason')->label('Reason for cancellation')->required()->maxLength(2000)->rows(3)
                    ->helperText('Your name and the time are recorded automatically.'),
            ])
            ->action(function (array $data): void {
                try {
                    $this->record = app(CancelRegistrationCase::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        $data['reason'],
                        (int) $data['reviewed_lock_version'],
                        null,
                    );
                    Notification::make()->title('Registration cancelled')->body('Reserved seats were released. Payments and history remain recorded.')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Registration Case was not cancelled', $exception);
                }
            });
    }

    public function recordLateAuthorityAction(): Action
    {
        return Action::make('recordLateAuthority')->label('Record late approval')->icon('heroicon-o-shield-check')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->visible(fn (array $arguments): bool => $this->getRecord()->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled
                && $this->getRecord()->currentCorVersion !== null
                && $this->actor()->hasRole(User::StaffRoleRegistrar)
                && $this->lateActionContext($arguments) !== [])
            ->modalHeading('Record late approval')->modalSubmitActionLabel('Record approval')->modalCancelActionLabel('Keep current registration')->stickyModalHeader()->stickyModalFooter()
            ->modalWidth(Width::Large)->modalAlignment(Alignment::Start)
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalDescription('Record the school’s approval; apply the change separately.')
            ->fillForm(function (array $arguments): array {
                $context = $this->lateActionContext($arguments);
                $this->reviewedLateChange = $context === [] ? [] : $this->lateChangeReview($context);

                return [];
            })
            ->schema(function (array $arguments): array {
                $context = $this->lateActionContext($arguments);
                if ($context === []) {
                    return [];
                }
                $proposal = $context['action_type'] === RegistrationLateAuthority::ActionAdjustment ? $this->pendingAdjustment() : null;
                $confirmation = $proposal?->state === RegistrationProposalVersion::StateConfirmed ? $proposal->confirmation : null;

                return [
                    SchemaView::make('filament.admin.enrollments.late-change-context')->viewData([
                        'case' => $this->getRecord(), 'context' => $context,
                        'before' => $context['before_course_enrollment_id'] ? $this->getRecord()->courseEnrollments()->with('proposalItem', 'section')->find($context['before_course_enrollment_id']) : null,
                        'after' => $context['after_section_id'] ? Section::query()->find($context['after_section_id']) : null,
                        'afterTitle' => $proposal?->items->firstWhere('section_id', $context['after_section_id'])?->course_title_snapshot,
                        'confirmation' => $confirmation,
                    ]),
                    TextInput::make('approving_office')->label('External approving office')->required()->maxLength(120),
                    Grid::make(2)->schema([
                        TextInput::make('authority_reference')->label('External approval memo or reference')->placeholder('e.g., Memo 2026-014 or approving office')->required()->maxLength(255),
                        DatePicker::make('authority_date')
                            ->label('External approval date')
                            ->required()
                            ->maxDate(fn (): string => DisplayDate::todayString())
                            ->validationMessages([
                                'before_or_equal' => 'External approval date cannot be in the future.',
                            ]),
                    ]),
                    TextInput::make('learner_acknowledgement_basis')->label('Student acknowledgement')
                        ->visible($confirmation === null)->required($confirmation === null)->maxLength(255)
                        ->helperText('Reference to the student’s request for this change.'),
                    SchemaSection::make('Additional details (optional)')->collapsible()->collapsed()->schema([
                        Textarea::make('reason')->label('Additional note')->rows(2)->maxLength(2000),
                        TextInput::make('source_academic_decision')->label('Separate academic decision')->maxLength(255)
                            ->helperText('Only when a separate academic approval applies.'),
                    ]),
                    SchemaView::make('filament.components.auto-attribution-strip')
                        ->viewData(['actionLabel' => 'Recorded automatically by']),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                try {
                    DB::transaction(function () use ($data, $arguments): void {
                        $this->record = Enrollment::query()->whereKey($this->getRecord()->id)->lockForUpdate()->firstOrFail();
                        $context = $this->lateActionContext($arguments);
                        if ($context === [] || $this->reviewedLateChange === [] || $this->reviewedLateChange !== $this->lateChangeReview($context)) {
                            throw ValidationException::withMessages(['late_authority' => 'The reviewed registration or subjects changed. Reopen the approval form and review them again.']);
                        }
                        $confirmationId = $this->reviewedLateChange['confirmation_id'];
                        $acknowledgement = $confirmationId !== null
                            ? 'Student confirmation #'.$confirmationId.' for proposal #'.$this->reviewedLateChange['proposal_id']
                            : (string) ($data['learner_acknowledgement_basis'] ?? '');
                        app(RecordRegistrationLateAuthority::class)->execute(
                            $this->getRecord(),
                            $context['before_course_enrollment_id'] ? $this->getRecord()->courseEnrollments()->findOrFail($context['before_course_enrollment_id']) : null,
                            $context['after_section_id'] ? Section::query()->findOrFail($context['after_section_id']) : null,
                            $this->actor(), $context['action_type'],
                            (string) $data['approving_office'], (string) $data['authority_reference'],
                            DisplayDate::parseDate((string) $data['authority_date']),
                            filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            null, $acknowledgement,
                            filled($data['source_academic_decision'] ?? null) ? (string) $data['source_academic_decision'] : null,
                        );
                    });
                    Notification::make()->title('Late approval recorded')->body('Review the updated task and apply the change separately.')->success()->send();
                    if (($arguments['action_type'] ?? null) === RegistrationLateAuthority::ActionCourseDrop) {
                        $this->replaceMountedAction('dropCourse', [
                            'course_enrollment_id' => (int) $arguments['before_course_enrollment_id'],
                            'reason' => filled($arguments['reason'] ?? null) ? (string) $arguments['reason'] : null,
                        ]);
                    } else {
                        $this->replaceMountedAction('adjustRegistration');
                    }
                } catch (Throwable $exception) {
                    $this->failure('Late approval was not recorded', $exception);
                }
            });
    }

    /** @param array<string, mixed> $context @return array<string, mixed> */
    private function lateChangeReview(array $context): array
    {
        $proposal = $context['action_type'] === RegistrationLateAuthority::ActionAdjustment ? $this->pendingAdjustment() : null;
        $confirmation = $proposal?->state === RegistrationProposalVersion::StateConfirmed ? $proposal->confirmation : null;

        return [...$context, 'cor_id' => $this->getRecord()->current_cor_version_id,
            'proposal_id' => $proposal?->id, 'proposal_hash' => $proposal?->content_hash,
            'confirmation_id' => $confirmation?->id];
    }

    /** @param array<string,mixed> $arguments @return array<string,mixed> */
    private function lateActionContext(array $arguments): array
    {
        if (($arguments['action_type'] ?? null) === RegistrationLateAuthority::ActionCourseDrop && filled($arguments['before_course_enrollment_id'] ?? null)) {
            $course = $this->getRecord()->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)->findOrFail($arguments['before_course_enrollment_id']);

            return ['action_type' => RegistrationLateAuthority::ActionCourseDrop, 'before_course_enrollment_id' => $course->id, 'after_section_id' => null];
        }
        $change = $this->adjustmentChange();

        return $this->pendingAdjustment() !== null && $change['valid'] ? ['action_type' => RegistrationLateAuthority::ActionAdjustment, 'before_course_enrollment_id' => $change['before']?->id, 'after_section_id' => $change['after']->section_id] : [];
    }

    public function reopenCaseAction(): Action
    {
        return Action::make('reopenCase')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->label('Reopen enrollment')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('primary')
            ->modalHeading(fn (): string => $this->reopenRequiresLateAuthority() ? 'Reopen after the final cutoff' : 'Reopen enrollment')
            ->modalAlignment(Alignment::Start)
            ->modalWidth(Width::Large)
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalContent(fn () => view('filament.admin.enrollments.recovery-context', ['case' => $this->getRecord(), 'reopening' => true]))
            ->modalSubmitActionLabel('Reopen enrollment')
            ->modalCancelActionLabel('Keep current record')
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->visible(fn (): bool => in_array($this->getRecord()->canonical_outcome, Enrollment::reopenableOutcomes(), true)
                && $this->actor()->can('confirmPlacement', $this->getRecord()))
            ->disabled(fn (): bool => $this->reopenCutoff() === null)
            ->fillForm(function (array $arguments): array {
                $this->reviewedLateReopenAuthorities = $this->lateReopenAuthoritySnapshot();
                $options = $this->lateReopenAuthorityOptions();
                $requested = filled($arguments['late_authority_event_id'] ?? null) ? (int) $arguments['late_authority_event_id'] : null;
                $this->continuedLateReopenAuthorityId = $requested !== null && array_key_exists($requested, $options) ? $requested : null;
                $sourceId = $this->continuedLateReopenAuthorityId ?? (count($options) === 1 ? (int) array_key_first($options) : null);

                return ['reviewed_lock_version' => $this->getRecord()->lock_version, 'late_authority_event_id' => $sourceId];
            })
            ->schema(function (): array {
                $options = $this->lateReopenAuthorityOptions();
                $continuedId = $this->continuedLateReopenAuthorityId;

                return [
                    Hidden::make('reviewed_lock_version')->required(),
                    ...(! $this->reopenRequiresLateAuthority()
                        ? []
                        : ($continuedId !== null && array_key_exists($continuedId, $options)
                            ? [
                                Hidden::make('late_authority_event_id')->required()->in([$continuedId]),
                                Text::make('Recorded approval · '.$this->lateReopenAuthoritySourceLabel($continuedId))
                                    ->color('neutral')->weight('semibold'),
                            ]
                            : match (count($options)) {
                                1 => [
                                    Hidden::make('late_authority_event_id')->required()->in(array_keys($options)),
                                    Text::make('Recorded approval · '.$this->lateReopenAuthoritySourceLabel((int) array_key_first($options)))
                                        ->color('neutral')->weight('semibold'),
                                ],
                                0 => [
                                    Text::make('No unused approval matches this case and Term. Record the approval for this case before reopening.')->color('warning'),
                                    Hidden::make('late_authority_event_id')->required(),
                                ],
                                default => [
                                    Select::make('late_authority_event_id')->label('Recorded late-enrollment approval')
                                        ->options($options)->required()->in(array_keys($options)),
                                ],
                            })),
                    Textarea::make('reason')->label('Reason for reopening')->required()->maxLength(2000)->rows(3)
                        ->helperText('Explain why enrollment should resume. Your name and the time are recorded automatically.'),
                ];
            })
            ->modalSubmitAction(fn (Action $action): Action|bool => $this->reopenRequiresLateAuthority() && $this->lateReopenAuthorityOptions() === [] ? false : $action)
            ->extraModalFooterActions(fn (): array => $this->reopenRequiresLateAuthority() && $this->lateReopenAuthorityOptions() === []
                ? [$this->recordLateReopenAuthorityAction()->label('Record late-enrollment approval')]
                : [])
            ->modalDescription('Resume this enrollment using current subjects and eligibility.')
            ->action(function (array $data): void {
                try {
                    $reviewedLockVersion = $this->assertReviewedLateReopenCase();
                    $lateAuthority = null;
                    if ($this->reopenRequiresLateAuthority()) {
                        $lateAuthority = $this->assertReviewedLateReopenAuthority(
                            $data['late_authority_event_id'] ?? null,
                        );
                    }
                    $this->record = app(ReopenRegistrationCase::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        $data['reason'],
                        $lateAuthority?->authority_reference,
                        $reviewedLockVersion,
                        $lateAuthority,
                    );
                    Notification::make()->title('Registration reopened')->body('Prepare current subjects and recheck enrollment requirements.')->success()->send();
                    $this->redirectToEnrollment();
                } catch (Throwable $exception) {
                    $this->failure('Registration Case was not reopened', $exception);
                }
            });
    }

    public function recordLateReopenAuthorityAction(): Action
    {
        return Action::make('recordLateReopenAuthority')
            ->authorize(fn (): bool => $this->actor()->canAuthenticate() && $this->actor()->hasRole(User::StaffRoleRegistrar))
            ->label('Record late-enrollment approval')
            ->icon('heroicon-o-shield-check')
            ->modalHeading('Record late-enrollment approval')
            ->modalAlignment(Alignment::Start)
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(['class' => 'registrar-enrollment-entry-modal'])
            ->modalContent(fn () => view('filament.admin.enrollments.recovery-context', ['case' => $this->getRecord()]))
            ->modalSubmitActionLabel('Record and continue')
            ->modalCancelActionLabel('Keep current record')
            ->fillForm(function (): array {
                $this->reviewedLateReopenAuthorities = $this->lateReopenAuthoritySnapshot();

                return ['reviewed_lock_version' => $this->getRecord()->lock_version];
            })
            ->visible(fn (): bool => in_array($this->getRecord()->canonical_outcome, Enrollment::reopenableOutcomes(), true)
                && $this->actor()->can('confirmPlacement', $this->getRecord()) && $this->reopenRequiresLateAuthority())
            ->schema([
                Hidden::make('reviewed_lock_version')->required(),
                TextInput::make('authority_reference')->label('External approval memo or reference')->placeholder('e.g., Memo 2026-014 or approving office')->required()->maxLength(255),
            ])
            ->modalDescription('Record the actual approval received for this student, case and Term. This does not reopen enrollment.')
            ->action(function (array $data): void {
                try {
                    $reviewedLockVersion = $this->assertReviewedLateReopenCase();
                    $authority = app(RecordLateEnrollmentReopenAuthority::class)->execute(
                        $this->getRecord(),
                        $this->actor(),
                        (string) $data['authority_reference'],
                        null,
                        $reviewedLockVersion,
                    );
                    Notification::make()->title('Late-enrollment approval recorded')->success()->send();
                    $this->replaceMountedAction('reopenCase', ['late_authority_event_id' => $authority->id]);
                } catch (Throwable $exception) {
                    $this->failure('Late-enrollment approval was not recorded', $exception);
                }
            });
    }

    public function reopenCutoff(): ?CarbonImmutable
    {
        try {
            return app(CalendarPhaseGateService::class)->finalEnrollmentCutoff((int) $this->getRecord()->term_id);
        } catch (CalendarGateViolation) {
            return null;
        }
    }

    public function reopenRequiresLateAuthority(): bool
    {
        $cutoff = $this->reopenCutoff();

        return $cutoff === null || now()->isAfter($cutoff);
    }

    public function lateReopenAuthorityOptions(): array
    {
        return collect($this->eligibleLateReopenAuthorities())
            ->mapWithKeys(fn (array $source, int $id): array => [$id => $source['reference']])
            ->all();
    }
}
