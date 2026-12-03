<?php

namespace App\Filament\Applicant\Pages;

use App\Actions\Admissions\AdmissionNotificationLedger;
use App\Actions\Admissions\ChangeAdmissionApplicationLifecycle;
use App\Actions\Admissions\ResolveAdmissionRequirementSet;
use App\Actions\Applicants\ApplicantEntryReadinessService;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Actions\Finance\StudentTermAccountPresenter;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionRequirement;
use App\Models\ApplicationCorrectionRequest;
use App\Models\DocumentEvidence;
use App\Models\Enrollment;
use App\Models\OperationalEvent;
use App\Models\PreliminaryEvidenceReview;
use App\Models\Program;
use App\Models\PublicNotice;
use App\Models\RegistrationProposalVersion;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use App\Support\AdmissionEvidenceViewer;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

class Dashboard extends BaseDashboard implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.applicant.pages.dashboard';

    #[Url(as: 'application')]
    public ?int $sourceApplicationId = null;

    public function getTitle(): string
    {
        return 'Application status';
    }

    protected function getHeaderActions(): array
    {
        // #94: Open enrollment now lives in the Home task card as its single primary action.
        return [];
    }

    public function resendFailedNotificationAction(): Action
    {
        return Action::make('resendFailedNotification')
            ->label('Resend failed update')
            ->icon('heroicon-o-paper-airplane')
            ->color('warning')
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('This sends the latest admissions email again. Your application status will not change.')
            ->visible(fn (): bool => $this->failedNotification() instanceof OperationalEvent)
            ->action(function (): void {
                $actor = Auth::user();
                $event = $this->failedNotification();
                abort_unless($actor instanceof User && $event instanceof OperationalEvent, 404);

                app(AdmissionNotificationLedger::class)->resend($event, $actor);
                Notification::make()
                    ->title('Admissions update queued again')
                    ->body('Your Application state was unchanged. Check your email or return here if delivery fails again.')
                    ->success()
                    ->send();
                $this->redirect(self::getUrl($this->sourceApplicationId !== null ? ['application' => $this->sourceApplicationId] : []));
            });
    }

    public function withdrawApplicationAction(): Action
    {
        return Action::make('withdrawApplication')
            ->label('Withdraw application')
            ->icon('heroicon-o-archive-box-x-mark')
            ->color('danger')
            ->link()
            ->requiresConfirmation()
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Your Application reference and submission history remain saved. Withdrawal is blocked once enrollment registration starts.')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason (optional)')
                    ->maxLength(500),
            ])
            ->visible(fn (): bool => $this->canWithdraw())
            ->action(function (array $data): void {
                $application = $this->currentApplication();
                $applicant = Auth::user();
                abort_unless($application instanceof AdmissionApplication && $applicant instanceof User, 404);

                try {
                    app(ChangeAdmissionApplicationLifecycle::class)->withdrawByApplicant(
                        $application,
                        $applicant,
                        filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                    );
                    Notification::make()->title('Application withdrawn')->success()->send();
                    $this->redirect(self::getUrl($this->sourceApplicationId !== null ? ['application' => $this->sourceApplicationId] : []));
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Application cannot be withdrawn')
                        ->body($exception->validator->errors()->first())
                        ->danger()
                        ->send();
                }
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => AdmissionApplication::query()
                ->canonical()
                ->with(['admissionCycle', 'program', 'currentSubmissionVersion'])
                ->where('user_id', Auth::id()))
            ->columns([
                TextColumn::make('application_reference')->label('Reference')->placeholder('Draft')->searchable()->copyable()->wrap(),
                TextColumn::make('scope')
                    ->label('Cycle / Program')
                    ->state(function (AdmissionApplication $record): string {
                        $cycle = $record->getRelation('admissionCycle');

                        return $cycle instanceof AdmissionCycle ? $cycle->label : 'Cycle unavailable';
                    })
                    ->description(function (AdmissionApplication $record): string {
                        $program = $record->getRelation('program');

                        return $program instanceof Program ? Program::applicantName($program->name) : 'Program not selected';
                    })
                    ->wrap(),
                TextColumn::make('application_path')
                    ->label('Student type')
                    ->formatStateUsing(fn (string $state): string => AdmissionCycle::studentTypeLabel($state)),
                TextColumn::make('application_state')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (string $state, AdmissionApplication $record): string => $this->homeStatusLabel($record))
                    ->color(fn (AdmissionApplication $record): string|array => $this->homeStatusColor($record)),
                TextColumn::make('updated_at')->label('Last activity')->dateTime('M j, Y, g:i A', config('app.display_timezone'))->sortable(),
            ])
            ->stackedOnMobile()
            ->extraAttributes(['class' => 'tala-applicant-history-table'])
            ->recordActions([
                Action::make('continue')
                    ->button()
                    ->label(fn (?AdmissionApplication $record): string => $record?->application_state === AdmissionApplication::StateDraft
                        && ! app(ReadyApplicantProjectionQuery::class)->draftCycleIsOpen($record)
                            ? 'Inspect saved draft' : 'Continue')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (AdmissionApplication $record): string => Application::getUrl(['application' => $record->id]))
                    ->visible(fn (AdmissionApplication $record): bool => in_array($record->application_state, [
                        AdmissionApplication::StateDraft,
                        AdmissionApplication::StateActionNeeded,
                    ], true) && $this->deadlineStatus($record)['status'] !== AdmissionDeadlineStatus::Closed),
                Action::make('receipt')
                    ->label('View receipt')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->url(fn (AdmissionApplication $record): string => SubmissionReceipt::getUrl([
                        'application' => $record->id,
                        'version' => $record->current_submission_version_id,
                    ], panel: 'applicant'))
                    ->visible(fn (AdmissionApplication $record): bool => $record->current_submission_version_id !== null),
                Action::make('acknowledgment')
                    ->label('Acknowledgment')
                    ->icon('heroicon-o-printer')
                    ->url(fn (AdmissionApplication $record): string => route('admissions.application.acknowledgment', [
                        'application' => $record,
                        'version' => $record->currentSubmissionVersion,
                    ]))
                    ->openUrlInNewTab()
                    ->visible(fn (AdmissionApplication $record): bool => $record->currentSubmissionVersion !== null),
            ])
            ->defaultSort('updated_at', 'desc')
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn (): string => filled($this->getTableSearch()) ? 'No matching applications' : 'No application yet')
            ->emptyStateDescription(fn (): string => filled($this->getTableSearch()) ? 'Try another reference or clear the search.' : 'Start one application while a published Admission Cycle is open.');
    }

    /**
     * Per-request memo for the heavy lookups Home reads many times in one render (#94 bug hunt); never serialized by Livewire.
     *
     * @var array<string, mixed>
     */
    protected array $requestCache = [];

    public function currentApplication(): ?AdmissionApplication
    {
        if (array_key_exists('currentApplication', $this->requestCache)) {
            return $this->requestCache['currentApplication'];
        }

        $query = AdmissionApplication::query()
            ->canonical()
            ->with([
                'admissionCycle.term',
                'program',
                'currentSubmissionVersion.requirementSet.requirements',
                'submissionVersions.requirementSet',
                'evidenceVersions.admissionRequirement',
                'evidenceVersions.preliminaryReviews',
                'credentialResults.requirement',
                'correctionRequests.items',
                'decisions',
                'events',
            ])
            ->where('user_id', Auth::id());

        if ($this->sourceApplicationId !== null) {
            return $this->requestCache['currentApplication'] = $query->findOrFail($this->sourceApplicationId);
        }

        $openCycleIds = Application::openAdmissionCyclesQuery()->pluck('id');

        if ($openCycleIds->isNotEmpty()) {
            $openApplication = (clone $query)
                ->whereIn('admission_cycle_id', $openCycleIds)
                ->orderByRaw('case when application_state in (?, ?) then 1 else 0 end', [
                    AdmissionApplication::StateNotAdmitted,
                    AdmissionApplication::StateWithdrawn,
                ])
                ->latest('updated_at')
                ->latest('id')
                ->first();

            if ($openApplication instanceof AdmissionApplication) {
                return $this->requestCache['currentApplication'] = $openApplication;
            }
        }

        return $this->requestCache['currentApplication'] = $query->latest('updated_at')->latest('id')->first();
    }

    public function registrationCase(): ?Enrollment
    {
        $application = $this->currentApplication();
        if (! $application instanceof AdmissionApplication) {
            return null;
        }

        if (array_key_exists('registrationCase', $this->requestCache)) {
            return $this->requestCache['registrationCase'];
        }

        return $this->requestCache['registrationCase'] = Enrollment::query()
            ->with(['currentProposalVersion.items.section', 'currentProposalVersion.confirmation', 'termAccount'])
            ->where('admission_application_id', $application->id)
            ->where('credential_user_id', $application->user_id)
            ->where('term_id', $application->term_id)
            ->whereNull('cancelled_at')
            ->whereIn('canonical_outcome', [Enrollment::OutcomeInProgress, Enrollment::OutcomeOfficiallyEnrolled])
            ->latest('id')
            ->first();
    }

    /** @return array<string, mixed>|null */
    public function registrationReadiness(): ?array
    {
        $case = $this->registrationCase();

        return $case instanceof Enrollment ? app(RegistrationReadinessQuery::class)->for($case) : null;
    }

    private function registrationProposalSummary(): string
    {
        $proposal = $this->registrationCase()?->currentProposalVersion;
        if (! $proposal instanceof RegistrationProposalVersion) {
            return 'The current proposal is unavailable. Refresh before confirming.';
        }

        return 'Confirm proposed subjects: '.$proposal->items
            ->map(fn ($item): string => collect([
                $item->course_code_snapshot,
                $item->section?->code,
                $item->units_snapshot.' units',
            ])->filter()->implode(' · '))
            ->implode('; ').'.';
    }

    /** @return array<string, mixed> */
    public function readinessProjection(AdmissionApplication $application): array
    {
        return $this->requestCache['readiness.'.$application->id] ??= app(ReadyApplicantProjectionQuery::class)->forApplication($application);
    }

    /**
     * The status banner's headline, sentence, badge and single permitted action (or waiting reason) for the current state.
     *
     * @return array{title: string, body: string, tone: string, badge: string, badgeColor: string, action: ?array{label: string, url: string}, open: bool}
     */
    public function nextPrompt(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return $this->admissionsAreOpen()
                ? ['title' => 'Start your application', 'body' => 'It takes about 15 minutes. Your answers are saved after each step, so you can finish later.', 'tone' => 'neutral', 'badge' => 'Your turn', 'badgeColor' => 'warning', 'action' => ['label' => 'Start my application', 'url' => Application::getUrl(panel: 'applicant')], 'open' => true]
                : ['title' => 'Applications are closed right now', 'body' => 'Check the school home page for the next admission period. Your account stays ready.', 'tone' => 'neutral', 'badge' => 'Closed', 'badgeColor' => 'gray', 'action' => null, 'open' => false];
        }

        $deadline = $this->deadlineStatus($application);
        $finalNotice = $this->finalNotice($application);
        if ($finalNotice !== null) {
            if ($deadline['status'] === AdmissionDeadlineStatus::Expired
                && $deadline['kind'] === AdmissionDeadlineStatus::KindPayment
                && $this->registrationCase()?->canonical_outcome === Enrollment::OutcomeInProgress) {
                return [
                    'title' => $finalNotice['title'],
                    'body' => $finalNotice['body'].' Your open enrollment stays accessible to view your assessment or submit late payment proof.',
                    'tone' => 'warning',
                    'badge' => 'Expired',
                    'badgeColor' => 'warning',
                    'action' => ['label' => 'Open enrollment', 'url' => \App\Filament\Applicant\Pages\Enrollment::getUrl(panel: 'applicant')],
                    'open' => true,
                ];
            }

            $nextCycle = $this->nextOpenCycleWithoutApplication();
            $newApplicationAction = $nextCycle instanceof AdmissionCycle
                ? ['label' => 'Start new application', 'url' => Application::getUrl(['new' => 1], panel: 'applicant')]
                : null;
            $nextCycleNote = $nextCycle instanceof AdmissionCycle
                ? " {$nextCycle->label} is now open — you can start a new application with this account."
                : '';

            return match (true) {
                $finalNotice['tone'] === 'danger' => ['title' => $finalNotice['title'], 'body' => $finalNotice['body'].$nextCycleNote, 'tone' => 'danger', 'badge' => 'Final', 'badgeColor' => 'danger', 'action' => $newApplicationAction, 'open' => $newApplicationAction !== null],
                $deadline['status'] === AdmissionDeadlineStatus::Expired => ['title' => $finalNotice['title'], 'body' => $finalNotice['body'].$nextCycleNote, 'tone' => 'warning', 'badge' => 'Expired', 'badgeColor' => 'warning', 'action' => $newApplicationAction, 'open' => $newApplicationAction !== null],
                default => ['title' => $finalNotice['title'], 'body' => $finalNotice['body'], 'tone' => 'warning', 'badge' => 'Closed', 'badgeColor' => 'gray', 'action' => $newApplicationAction, 'open' => $newApplicationAction !== null],
            };
        }

        if ($application->application_state === AdmissionApplication::StateWithdrawn) {
            $nextCycle = $this->nextOpenCycleWithoutApplication();
            $newApplicationAction = $nextCycle instanceof AdmissionCycle
                ? ['label' => 'Start new application', 'url' => Application::getUrl(['new' => 1], panel: 'applicant')]
                : null;
            $nextCycleNote = $nextCycle instanceof AdmissionCycle
                ? " {$nextCycle->label} is now open — you can start a new application with this account."
                : '';

            return ['title' => 'Application withdrawn', 'body' => $this->statusExplanation($application).$nextCycleNote, 'tone' => 'neutral', 'badge' => 'Withdrawn', 'badgeColor' => 'gray', 'action' => $newApplicationAction, 'open' => $newApplicationAction !== null];
        }

        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $clearance = $this->readinessProjection($application)['clearance_result'] ?? null;

            if ($clearance === 'ActionNeeded') {
                return ['title' => 'The Registrar needs something before enrollment', 'body' => $this->statusExplanation($application), 'tone' => 'warning', 'badge' => 'Action needed', 'badgeColor' => 'warning', 'action' => null, 'open' => false];
            }

            if ($this->canOpenEnrollment($application)) {
                $availability = $this->enrollmentAvailability($application);
                $windowOpen = $this->registrationCase() instanceof Enrollment || (bool) ($availability['available'] ?? false);
                $blockedBySetup = ! $this->registrationCase() instanceof Enrollment
                    && (($availability['missing_fee_plan'] ?? false) || ($availability['missing_timetable'] ?? false));

                return match (true) {
                    $windowOpen => ['title' => 'You can now enroll', 'body' => $this->nextAction($application), 'tone' => 'success', 'badge' => 'Your turn', 'badgeColor' => 'success', 'action' => ['label' => 'Open enrollment', 'url' => \App\Filament\Applicant\Pages\Enrollment::getUrl(panel: 'applicant')], 'open' => true],
                    $blockedBySetup => ['title' => 'Enrollment dates are open', 'body' => $this->nextAction($application), 'tone' => 'warning', 'badge' => 'Waiting for setup', 'badgeColor' => 'warning', 'action' => null, 'open' => false],
                    default => ['title' => 'You are ready for enrollment', 'body' => $this->nextAction($application), 'tone' => 'success', 'badge' => 'On track', 'badgeColor' => 'success', 'action' => ['label' => 'See enrollment details', 'url' => \App\Filament\Applicant\Pages\Enrollment::getUrl(panel: 'applicant')], 'open' => false],
                };
            }

            return [
                'title' => 'Bring your papers to the Registrar',
                'body' => "You are admitted. Bring the papers listed below to the Registrar's office so your enrollment clearance can be completed.",
                'tone' => 'warning',
                'badge' => 'In person',
                'badgeColor' => 'warning',
                'action' => ['label' => 'Open documents', 'url' => Requirements::getUrl(['application' => $application->id], panel: 'applicant')],
                'open' => false,
            ];
        }

        $formUrl = Application::getUrl(['application' => $application->id], panel: 'applicant');
        $flaggedCopies = $application->application_state === AdmissionApplication::StateSubmitted
            ? $this->copiesNeedingAction($application)
            : [];

        return match (true) {
            $application->application_state === AdmissionApplication::StateDraft && app(ReadyApplicantProjectionQuery::class)->draftCycleIsOpen($application) => ['title' => 'Finish your application', 'body' => 'Your answers are saved. Complete the remaining steps and submit before applications close.', 'tone' => 'neutral', 'badge' => 'Your turn', 'badgeColor' => 'warning', 'action' => ['label' => 'Continue my application', 'url' => $formUrl], 'open' => true],
            $application->application_state === AdmissionApplication::StateDraft => ['title' => 'This admission period has closed', 'body' => $this->nextAction($application), 'tone' => 'neutral', 'badge' => 'Closed', 'badgeColor' => 'gray', 'action' => ['label' => 'Look at my draft', 'url' => $formUrl], 'open' => false],
            $application->application_state === AdmissionApplication::StateActionNeeded => ['title' => 'Your application needs a correction', 'body' => 'Open your application, change only the marked parts, and send it back to the Registrar.', 'tone' => 'warning', 'badge' => 'Your turn', 'badgeColor' => 'warning', 'action' => ['label' => 'Fix my application', 'url' => $formUrl], 'open' => true],
            $application->allowsSubmittedEdit() && ! in_array($deadline['status'], [AdmissionDeadlineStatus::Closed, AdmissionDeadlineStatus::Expired], true) => ['title' => 'Your application is with the Registrar', 'body' => 'Review has not started yet, so you can still change your answers or copies.', 'tone' => 'neutral', 'badge' => 'Submitted', 'badgeColor' => 'gray', 'action' => ['label' => 'Change my answers', 'url' => $formUrl], 'open' => false],
            $flaggedCopies !== [] => ['title' => 'A copy needs attention', 'body' => 'The Registrar marked '.implode(', ', $flaggedCopies).' for correction. You can upload a replacement once the Registrar sends the correction request.', 'tone' => 'warning', 'badge' => 'Under review', 'badgeColor' => 'warning', 'action' => null, 'open' => false],
            default => ['title' => 'The Registrar is reviewing your application', 'body' => $this->statusExplanation($application), 'tone' => 'neutral', 'badge' => 'Under review', 'badgeColor' => 'gray', 'action' => null, 'open' => false],
        };
    }

    public function todoCount(?AdmissionApplication $application): int
    {
        return (int) ($this->nextPrompt($application)['open'] && $this->nextPrompt($application)['action'] !== null);
    }

    /** Opens an Applicant-owned copy in the shared document viewer sheet. */
    public function viewEvidenceAction(): Action
    {
        $resolveEvidence = function (array $arguments): ?DocumentEvidence {
            $evidenceId = (int) ($arguments['evidence'] ?? 0);
            $loaded = $this->currentApplication()?->evidenceVersions->firstWhere('id', $evidenceId);

            if ($loaded instanceof DocumentEvidence) {
                return $loaded;
            }

            return DocumentEvidence::query()
                ->with('admissionRequirement')
                ->whereKey($evidenceId)
                ->whereHas('admissionApplication', fn (Builder $query): Builder => $query->where('user_id', Auth::id()))
                ->first();
        };

        return AdmissionEvidenceViewer::privateCopyName(
            AdmissionEvidenceViewer::configure(Action::make('viewEvidence')->label('View')->link()->size('sm')->icon('heroicon-m-eye'), $resolveEvidence),
            $resolveEvidence,
        );
    }

    /**
     * Who is applying, as the Registrar will see it: admission qualification and, for minors, the guardian on file.
     *
     * @return array{qualification: ?string, isMinor: bool, guardian: ?string, priorCollege: ?string}
     */
    public function applicantProfileFacts(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return ['qualification' => null, 'isMinor' => false, 'guardian' => null, 'priorCollege' => null];
        }

        $qualification = filled($application->credential_basis) && filled($application->application_path)
            ? (AdmissionApplication::admissionQualificationOptions($application->application_path)[$application->credential_basis] ?? null)
            : null;
        $tz = (string) config('app.display_timezone');
        $isMinor = $application->birth_date !== null
            && Carbon::parse($application->birth_date->toDateString(), $tz)->diffInYears(Carbon::today($tz)) < 18;

        return [
            'qualification' => $qualification,
            'isMinor' => $isMinor,
            'guardian' => filled($application->guardian_full_name)
                ? trim($application->guardian_full_name.(filled($application->guardian_relationship) ? ' ('.$application->guardian_relationship.')' : ''))
                : null,
            'priorCollege' => $application->application_path === AdmissionApplication::PathTransferee && filled($application->prior_school_name)
                ? $application->prior_school_name
                : null,
        ];
    }

    /**
     * Real dates for the calendar leaves: upcoming first (nearest first), then past ones, at most four.
     *
     * @return list<array{label: string, at: CarbonInterface, past: bool}>
     */
    public function dateLeaves(?AdmissionApplication $application): array
    {
        $cycle = $application?->admissionCycle;
        if (! $application instanceof AdmissionApplication || $cycle === null) {
            return [];
        }

        $correction = $application->correctionRequests->where('state', ApplicationCorrectionRequest::StateActive)->sortByDesc('sequence')->first();
        $deadlines = app(AdmissionDeadlineStatus::class);

        $dates = collect([
            $correction?->due_at ? ['label' => 'Correction due', 'at' => $correction->due_at] : null,
            $cycle->opens_at ? ['label' => 'Applications open', 'at' => $cycle->opens_at] : null,
            $cycle->closes_at ? ['label' => 'Applications close', 'at' => $cycle->closes_at] : null,
            ($papers = $deadlines->requirementsDeadline($application)) ? ['label' => 'Bring your papers by', 'at' => $papers] : null,
            ($payment = $deadlines->paymentDeadline($application)) ? ['label' => 'Enrollment payment due', 'at' => $payment] : null,
            $cycle->period_ends_at ? ['label' => 'Admission period ends', 'at' => $cycle->period_ends_at] : null,
        ])->filter()->map(fn (array $date): array => [...$date, 'past' => $date['at']->isPast()]);

        return $dates->where('past', false)->sortBy(fn (array $date): int => $date['at']->getTimestamp())
            ->concat($dates->where('past', true)->sortByDesc(fn (array $date): int => $date['at']->getTimestamp()))
            ->take(4)
            ->values()
            ->all();
    }

    /**
     * One illustration icon and tone per application state for the status banner.
     *
     * @return array{icon: string, tone: string}
     */
    public function statusVisual(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return $this->admissionsAreOpen()
                ? ['icon' => 'heroicon-o-sparkles', 'tone' => 'brand']
                : ['icon' => 'heroicon-o-lock-closed', 'tone' => 'neutral'];
        }

        $deadline = $this->deadlineStatus($application)['status'];
        $blockedBySetup = false;
        if ($this->canOpenEnrollment($application) && ! $this->registrationCase() instanceof Enrollment) {
            $availability = $this->enrollmentAvailability($application);
            $blockedBySetup = ($availability['missing_fee_plan'] ?? false) || ($availability['missing_timetable'] ?? false);
        }

        return match (true) {
            $application->application_state === AdmissionApplication::StateNotAdmitted => ['icon' => 'heroicon-o-x-circle', 'tone' => 'danger'],
            $deadline === AdmissionDeadlineStatus::Closed => ['icon' => 'heroicon-o-lock-closed', 'tone' => 'warning'],
            $deadline === AdmissionDeadlineStatus::Expired => ['icon' => 'heroicon-o-clock', 'tone' => 'warning'],
            $application->application_state === AdmissionApplication::StateWithdrawn => ['icon' => 'heroicon-o-archive-box', 'tone' => 'neutral'],
            $application->application_state === AdmissionApplication::StateActionNeeded => ['icon' => 'heroicon-o-exclamation-triangle', 'tone' => 'warning'],
            $blockedBySetup => ['icon' => 'heroicon-o-clock', 'tone' => 'warning'],
            $this->canOpenEnrollment($application) => ['icon' => 'heroicon-o-academic-cap', 'tone' => 'success'],
            $application->application_state === AdmissionApplication::StateAdmitted => ['icon' => 'heroicon-o-clipboard-document-check', 'tone' => 'warning'],
            $application->application_state === AdmissionApplication::StateSubmitted && $this->copiesNeedingAction($application) !== [] => ['icon' => 'heroicon-o-magnifying-glass', 'tone' => 'warning'],
            $application->application_state === AdmissionApplication::StateSubmitted => ['icon' => $application->reviewHasStarted() ? 'heroicon-o-magnifying-glass' : 'heroicon-o-paper-airplane', 'tone' => 'brand'],
            $application->application_state === AdmissionApplication::StateDraft && ! app(ReadyApplicantProjectionQuery::class)->draftCycleIsOpen($application) => ['icon' => 'heroicon-o-clock', 'tone' => 'neutral'],
            default => ['icon' => 'heroicon-o-pencil-square', 'tone' => 'brand'],
        };
    }

    /**
     * Document tiles: uploaded copies with their current result and viewable copy, then papers to bring in person.
     *
     * @return list<array{label: string, state: string, tone: string, evidence: ?DocumentEvidence, note: ?string, onsite: bool}>
     */
    public function documentTiles(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return [];
        }

        $tone = fn (string $color): string => match ($color) {
            'success' => 'success', 'warning' => 'warning', default => 'neutral'
        };

        if ($application->currentSubmissionVersion === null) {
            return collect($this->requirementChecklist($application)['items'])->map(fn (array $item): array => [
                'label' => $item['label'],
                'state' => $item['badges'][0]['state'] ?? '',
                'tone' => $tone($item['color']),
                'evidence' => null,
                'note' => null,
                'onsite' => (bool) $item['onsite'],
            ])->values()->all();
        }

        $documents = app(Requirements::class);
        $inPerson = collect($this->cachedOnSiteItems($application))->keyBy('requirement_id');
        $uploads = collect($this->cachedPreliminaryRows($application));
        $uploadedIds = $uploads->map(fn (array $row): int => (int) $row['requirement']->id);

        // One tile per document: a paper that has an uploaded copy and an in-person original keeps one tile with an in-person note.
        return $uploads->map(fn (array $row): array => [
            'label' => $row['requirement']->label,
            'state' => $documents->resultLabel($row['result']),
            'tone' => $documents->resultTone($row['result']),
            'evidence' => $row['evidence'],
            'note' => collect([
                $row['result'] === PreliminaryEvidenceReview::ResultActionNeeded ? ($row['instruction'] ?: null) : null,
                $inPerson->has($row['requirement']->id) ? 'Also bring the original in person: '.mb_strtolower($inPerson->get($row['requirement']->id)['state']).'.' : null,
            ])->filter()->implode(' ') ?: null,
            'onsite' => false,
        ])->concat($inPerson->reject(fn (array $item): bool => $uploadedIds->contains((int) $item['requirement_id']))->map(fn (array $item): array => [
            'label' => $item['label'],
            'state' => $item['state'],
            'tone' => $tone($item['color']),
            'evidence' => null,
            'note' => null,
            'onsite' => true,
        ]))->values()->all();
    }

    /** True when the Applicant may open Enrollment now: an active registration case exists (not Closed) or admission is ready with no active expiry/closure. */
    public function canOpenEnrollment(AdmissionApplication $application): bool
    {
        $deadline = $this->deadlineStatus($application);

        if ($this->registrationCase() instanceof Enrollment) {
            return $deadline['status'] !== AdmissionDeadlineStatus::Closed;
        }

        return $deadline['status'] === null
            && (bool) ($this->readinessProjection($application)['ready'] ?? false);
    }

    /** @return array<int, array{requirement: AdmissionRequirement, evidence: ?DocumentEvidence, result: string, instruction: string, updated_at: mixed, action: string}> */
    private function cachedPreliminaryRows(AdmissionApplication $application): array
    {
        return $this->requestCache['preliminaryRows.'.$application->id] ??= app(Requirements::class)->preliminaryRows($application);
    }

    /** @return list<array{requirement_id: int, label: string, state: string, color: string, onsite: bool, due: string, instructions: ?string}> */
    private function cachedOnSiteItems(AdmissionApplication $application): array
    {
        return $this->requestCache['onSiteItems.'.$application->id] ??= app(Requirements::class)->onSiteItems($application);
    }

    private function nextOpenCycleWithoutApplication(): ?AdmissionCycle
    {
        if (array_key_exists('nextOpenCycleWithoutApplication', $this->requestCache)) {
            return $this->requestCache['nextOpenCycleWithoutApplication'];
        }

        $user = Auth::user();
        if (! $user instanceof User) {
            return $this->requestCache['nextOpenCycleWithoutApplication'] = null;
        }

        return $this->requestCache['nextOpenCycleWithoutApplication'] = Application::openCycleWithoutApplication($user);
    }

    public function admissionsAreOpen(): bool
    {
        return Application::openAdmissionCyclesQuery()->exists();
    }

    /**
     * Expired, Closed and Rejected (QA workflow) take precedence over the stored state on Home.
     *
     * @return array{status: string|null, kind: string|null, deadline: CarbonInterface|null, reason: string|null}
     */
    public function deadlineStatus(AdmissionApplication $application): array
    {
        return $this->requestCache['deadline.'.$application->id] ??= app(AdmissionDeadlineStatus::class)->for($application);
    }

    public function homeStatusLabel(AdmissionApplication $application): string
    {
        return match (true) {
            $this->deadlineStatus($application)['status'] === AdmissionDeadlineStatus::Closed => 'Application closed',
            $this->deadlineStatus($application)['status'] === AdmissionDeadlineStatus::Expired => 'Expired',
            $application->application_state === AdmissionApplication::StateNotAdmitted => 'Application rejected',
            default => $this->statusLabel($application->application_state),
        };
    }

    /** @return string|array<int|string, string> */
    public function homeStatusColor(AdmissionApplication $application): string|array
    {
        return match (true) {
            $this->deadlineStatus($application)['status'] === AdmissionDeadlineStatus::Closed => 'gray',
            $this->deadlineStatus($application)['status'] === AdmissionDeadlineStatus::Expired => AdmissionApplication::stateColor('Expired'),
            $application->application_state === AdmissionApplication::StateNotAdmitted => 'danger',
            default => $this->statusColor($application->application_state),
        };
    }

    /**
     * The Home notice for a final or expired application: what happened and what the Applicant can do.
     *
     * @return array{tone: string, title: string, body: string}|null
     */
    public function finalNotice(?AdmissionApplication $application): ?array
    {
        if (! $application instanceof AdmissionApplication) {
            return null;
        }

        $deadline = $this->deadlineStatus($application);

        if ($deadline['status'] === AdmissionDeadlineStatus::Closed) {
            $nextCycle = $this->nextOpenCycleWithoutApplication();
            $guidance = $nextCycle instanceof AdmissionCycle
                ? " {$nextCycle->label} is now open — you can start a new application with this account."
                : ' Sign in with this account when the next admission period opens to start a new application.';

            return ['tone' => 'neutral', 'title' => 'Application closed', 'body' => $deadline['reason'].' Applications cannot be moved to another term.'.$guidance];
        }

        if ($deadline['status'] === AdmissionDeadlineStatus::Expired) {
            return ['tone' => 'warning', 'title' => 'Application expired', 'body' => $deadline['reason'].' Contact Admissions support. The Registrar can set a new deadline while the admission period is open.'];
        }

        if ($application->application_state === AdmissionApplication::StateNotAdmitted) {
            $explanation = $application->decisions
                ->filter(fn ($decision): bool => $decision->successor === null)
                ->sortByDesc('decided_at')
                ->first()?->applicant_explanation;

            return ['tone' => 'danger', 'title' => 'Application rejected', 'body' => (filled($explanation) ? 'Reason from the Registrar: '.$explanation.' ' : '').'This decision is final. The application cannot be corrected or resubmitted.'];
        }

        return null;
    }

    public function statusLabel(string $state): string
    {
        return str($state)->headline()->toString();
    }

    /** @return string|array<int|string, string> */
    public function statusColor(string $state): string|array
    {
        return AdmissionApplication::stateColor($state);
    }

    /**
     * The five factual admission stages shown on Home, derived from existing records without new stored states.
     *
     * A stage may carry `statusText` to replace the generic status word, such as "Not started" before any application exists.
     *
     * @return list<array{label: string, status: 'completed'|'current'|'pending'|'unavailable', detail: string, statusText?: string}>
     */
    public function journeyStages(?AdmissionApplication $application): array
    {
        $labels = ['Application', 'Documents', 'Registrar review', 'Admission decision', 'Enrollment clearance'];

        if (! $application instanceof AdmissionApplication) {
            return collect($labels)->map(fn (string $label, int $index): array => $index === 0
                ? ['label' => $label, 'status' => 'current', 'detail' => 'Not started', 'statusText' => 'Not started']
                : ['label' => $label, 'status' => 'pending', 'detail' => 'Pending'])->all();
        }

        $projection = $this->readinessProjection($application);
        $query = app(ReadyApplicantProjectionQuery::class);
        $isSubmitted = $application->currentSubmissionVersion !== null;
        $currentDecision = $application->decisions->firstWhere('id', $projection['decision_id']);
        $isNotAdmitted = $application->application_state === AdmissionApplication::StateNotAdmitted;

        $completed = [
            $isSubmitted,
            $isSubmitted && $query->preliminaryReviewIsComplete($application),
            $currentDecision !== null,
            $currentDecision !== null,
            (bool) $projection['ready'],
        ];
        $details = [
            $isSubmitted ? 'Submitted' : 'Not submitted',
            $completed[1] ? 'Required copies accepted' : ($isSubmitted ? 'Registrar is checking your copies' : 'Upload with your application'),
            $currentDecision !== null ? 'Review complete' : ($isSubmitted ? ($application->reviewHasStarted() ? 'Registrar is reviewing' : 'Waiting for review') : 'After you submit'),
            $currentDecision !== null ? str($currentDecision->decision)->headline().' · '.$currentDecision->decided_at?->timezone(config('app.display_timezone'))->format('M j, Y') : 'Pending',
            $projection['clearance_result'] ? str($projection['clearance_result'])->headline()->toString() : 'Pending',
        ];

        $currentIndex = collect($completed)->search(false);
        $isClosed = $this->deadlineStatus($application)['status'] === AdmissionDeadlineStatus::Closed;
        $stops = $isClosed || in_array($application->application_state, [AdmissionApplication::StateNotAdmitted, AdmissionApplication::StateWithdrawn], true);

        return collect($labels)->map(function (string $label, int $index) use ($completed, $details, $currentIndex, $stops, $isNotAdmitted, $isClosed): array {
            $status = match (true) {
                $completed[$index] => 'completed',
                $stops => 'unavailable',
                $index === $currentIndex => 'current',
                default => 'pending',
            };

            return [
                'label' => $label,
                'status' => $status,
                'detail' => $status === 'unavailable' ? match (true) {
                    $isClosed => 'Closed',
                    $isNotAdmitted => 'Not applicable',
                    default => 'Stopped',
                } : $details[$index],
            ];
        })->all();
    }

    /**
     * The 1-based stage the Applicant is on: the stage in progress, the last completed stage when the journey stopped,
     * or the last stage when all are done.
     *
     * @param  list<array{label: string, status: string, detail: string}>  $stages
     */
    public function journeyStepNumber(array $stages): int
    {
        $stages = collect($stages);
        $current = $stages->search(fn (array $stage): bool => $stage['status'] === 'current');

        if ($current !== false) {
            return $current + 1;
        }

        $lastCompleted = $stages->keys()->filter(fn (int $index): bool => $stages[$index]['status'] === 'completed')->last();

        return $lastCompleted === null ? 1 : $lastCompleted + 1;
    }

    /**
     * One plain-language sentence naming the current situation and the office that acts next.
     */
    public function statusExplanation(AdmissionApplication $application): string
    {
        $query = app(ReadyApplicantProjectionQuery::class);
        $deadline = $this->deadlineStatus($application);

        if ($deadline['status'] === AdmissionDeadlineStatus::Closed) {
            $nextCycle = $this->nextOpenCycleWithoutApplication();

            return $nextCycle instanceof AdmissionCycle
                ? "The admission period ended before this application was finished. {$nextCycle->label} is now open — you can start a new application with this account."
                : 'The admission period ended before this application was finished. Sign in with this account when the next admission period opens to start a new application.';
        }

        if ($deadline['status'] === AdmissionDeadlineStatus::Expired) {
            return $deadline['reason'].' Contact Admissions support about a new deadline.';
        }

        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $projection = $this->readinessProjection($application);

            return match (true) {
                (bool) $projection['ready'] => 'You are admitted and cleared by the Registrar for enrollment.',
                $projection['clearance_result'] === 'ActionNeeded' => 'You are admitted. The Registrar needs something from you before enrollment clearance.',
                default => 'You are admitted. The Registrar is completing your enrollment clearance after the school\'s checks.',
            };
        }

        return match ($application->application_state) {
            AdmissionApplication::StateDraft => $query->draftCycleIsOpen($application)
                ? 'Not yet submitted. Finish and submit your application before applications close.'
                : 'Not submitted. This admission cycle is closed, so you can only inspect or discard this draft.',
            AdmissionApplication::StateSubmitted => $application->allowsSubmittedEdit()
                ? 'Awaiting Registrar review. You can still update your application until the Registrar starts reviewing it.'
                : 'The Registrar is reviewing your application.',
            AdmissionApplication::StateActionNeeded => 'The Registrar asked you to correct part of your application.',
            AdmissionApplication::StateNotAdmitted => 'The Registrar rejected this application. The decision is final.',
            AdmissionApplication::StateWithdrawn => 'This application was withdrawn. Contact the Registrar if it needs to be reopened.',
            default => 'Contact the Registrar about this application.',
        };
    }

    /**
     * Dates the Applicant can rely on, taken only from the Admission Cycle and an active correction.
     *
     * @return list<array{label: string, value: string}>
     */
    public function importantDates(AdmissionApplication $application): array
    {
        $format = fn ($instant): string => $instant->timezone(config('app.display_timezone'))->format('M j, Y, g:i A');
        $cycle = $application->admissionCycle;
        $correction = $application->correctionRequests
            ->where('state', ApplicationCorrectionRequest::StateActive)
            ->sortByDesc('sequence')
            ->first();

        return array_values(array_filter([
            $cycle?->opens_at ? ['label' => 'Applications open', 'value' => $format($cycle->opens_at)] : null,
            $cycle?->closes_at ? ['label' => 'Applications close', 'value' => $format($cycle->closes_at)] : null,
            $correction?->due_at ? ['label' => $correction->isOverdue() ? 'Correction overdue since' : 'Correction due', 'value' => $format($correction->due_at)] : null,
            ($papersDue = app(AdmissionDeadlineStatus::class)->requirementsDeadline($application)) ? ['label' => 'Physical papers due', 'value' => $format($papersDue)] : null,
            ($paymentDue = app(AdmissionDeadlineStatus::class)->paymentDeadline($application)) ? ['label' => 'Enrollment payment due', 'value' => $format($paymentDue)] : null,
            $cycle?->period_ends_at ? ['label' => 'Admission period ends', 'value' => $format($cycle->period_ends_at)] : null,
            ['label' => 'Decision', 'value' => 'The Registrar reviews submitted applications. You will get an email when there is an update.'],
        ]));
    }

    /**
     * True only for a real date-based fact (not the generic decision note), so an empty cycle/correction
     * does not force the login notice open on its own.
     */
    public function hasImportantDates(?AdmissionApplication $application): bool
    {
        if (! $application instanceof AdmissionApplication) {
            return false;
        }

        $cycle = $application->admissionCycle;
        $correction = $application->correctionRequests
            ->where('state', ApplicationCorrectionRequest::StateActive)
            ->sortByDesc('sequence')
            ->first();

        return $cycle?->opens_at !== null || $cycle?->closes_at !== null || $correction?->due_at !== null
            || $cycle?->requirements_due_at !== null || $cycle?->payment_due_at !== null || $cycle?->period_ends_at !== null
            || $application->requirements_due_at !== null || $application->payment_due_at !== null;
    }

    public function getHeading(): string
    {
        $firstName = Auth::user()?->first_name ?: $this->currentApplication()?->first_name;

        return filled($firstName) ? "Hi, {$firstName}!" : 'Hi there!';
    }

    /** The conversation header below already says what is happening; the greeting stands alone (#94). */
    public function getSubheading(): ?string
    {
        return null;
    }

    /**
     * Name, initials, photo, Program and Term for the Home identity card; works before any application exists.
     *
     * @return array{name: string, initials: string, photoUrl: ?string, program: ?string, term: ?string}
     */
    public function applicantIdentity(?AdmissionApplication $application): array
    {
        $user = Auth::user();
        $firstName = trim((string) ($user?->first_name ?: $application?->first_name));
        $lastName = trim((string) ($user?->last_name ?: $application?->last_name));
        $name = trim($firstName.' '.$lastName) ?: (string) ($user?->name ?: 'Applicant');
        $initials = mb_strtoupper(mb_substr($firstName ?: $name, 0, 1).mb_substr($lastName, 0, 1)) ?: 'AP';
        $program = $application?->program ? Program::applicantName($application->program->name) : ($application ? 'Program not selected' : null);
        $cycle = $application?->admissionCycle;

        return [
            'name' => $name,
            'initials' => $initials,
            'photoUrl' => $user instanceof User && filled($user->avatar_path) ? $user->getFilamentAvatarUrl() : null,
            'program' => $program,
            'term' => $cycle?->term?->label ?? $cycle?->label,
        ];
    }

    /**
     * The nearest deadline that applies to the Applicant now: an active correction, else the open intake's closing time.
     *
     * @return array{label: string, value: ?string, note: string}
     */
    public function applicationDeadline(?AdmissionApplication $application): array
    {
        $format = fn ($instant): string => $instant->timezone(config('app.display_timezone'))->format('M j, Y, g:i A');
        $deadlineStatus = $application instanceof AdmissionApplication ? $this->deadlineStatus($application) : ['status' => null, 'deadline' => null];
        if ($deadlineStatus['status'] === AdmissionDeadlineStatus::Closed) {
            return ['label' => 'Admission period ended', 'value' => $format($deadlineStatus['deadline']), 'note' => 'This application is closed.'];
        }
        if ($deadlineStatus['status'] === AdmissionDeadlineStatus::Expired) {
            return ['label' => 'Deadline passed', 'value' => $format($deadlineStatus['deadline']), 'note' => 'Contact Admissions support about a new deadline.'];
        }

        $correction = $application?->correctionRequests
            ->where('state', ApplicationCorrectionRequest::StateActive)
            ->sortByDesc('sequence')
            ->first();

        if ($correction?->due_at) {
            return [
                'label' => $correction->isOverdue() ? 'Correction overdue' : 'Correction due',
                'value' => $format($correction->due_at),
                'note' => $correction->isOverdue() ? 'Still accepted. Respond as soon as you can.' : null,
            ];
        }

        if (! $application instanceof AdmissionApplication) {
            $closesAt = AdmissionCycle::query()
                ->where('state', AdmissionCycle::StatePublished)
                ->where('opens_at', '<=', now())
                ->where('closes_at', '>', now())
                ->orderBy('closes_at')
                ->value('closes_at');

            return $closesAt
                ? ['label' => 'Applications close', 'value' => $format(Carbon::parse($closesAt)), 'note' => null]
                : ['label' => 'Applications close', 'value' => null, 'note' => 'No admission cycle is open right now.'];
        }

        if ($application->application_state === AdmissionApplication::StateDraft && $application->admissionCycle?->closes_at) {
            return app(ReadyApplicantProjectionQuery::class)->draftCycleIsOpen($application)
                ? ['label' => 'Applications close', 'value' => $format($application->admissionCycle->closes_at), 'note' => 'Submit before this time.']
                : ['label' => 'Applications closed', 'value' => $format($application->admissionCycle->closes_at), 'note' => 'This draft can no longer be submitted.'];
        }

        $closesAt = $application->admissionCycle?->closes_at;
        if ($application->application_state === AdmissionApplication::StateSubmitted && $closesAt?->isFuture()) {
            return ['label' => 'Applications close', 'value' => $format($closesAt), 'note' => $application->allowsSubmittedEdit()
                ? 'You can still update your application until review starts.'
                : null];
        }

        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $projection = $this->readinessProjection($application);
            $deadlines = app(AdmissionDeadlineStatus::class);
            $papersDue = $deadlines->requirementsDeadline($application);
            $paymentDue = $deadlines->paymentDeadline($application);

            if ($projection['clearance_result'] !== 'Cleared' && $papersDue?->isFuture()) {
                return ['label' => 'Physical papers due', 'value' => $format($papersDue), 'note' => 'Bring the papers listed in your checklist to the Registrar.'];
            }

            if ($projection['clearance_result'] === 'Cleared' && $paymentDue?->isFuture()) {
                return ['label' => 'Enrollment payment due', 'value' => $format($paymentDue), 'note' => 'Accounting must verify your payment by this time.'];
            }
        }

        return ['label' => 'Next deadline', 'value' => null, 'note' => 'Nothing is due from you right now.'];
    }

    /**
     * The preliminary copies the Applicant's requirement set asks for, with their current state, followed by the
     * official papers handed over on site. Submitted applications reuse the Requirements page rows so both pages agree.
     *
     * @return array{items: list<array{requirement_id: int, label: string, state: string, color: string, onsite: bool}>, url: ?string, linkLabel: string}
     */
    public function requirementChecklist(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return ['items' => [], 'url' => null, 'linkLabel' => ''];
        }

        if ($application->currentSubmissionVersion !== null) {
            $items = collect($this->cachedPreliminaryRows($application))
                ->map(fn (array $row): array => [
                    'requirement_id' => (int) $row['requirement']->id,
                    'label' => $row['requirement']->label,
                    'onsite' => false,
                    // The Registrar's remark for a copy that needs action, and where to fix it.
                    'note' => in_array($row['result'], [PreliminaryEvidenceReview::ResultActionNeeded, PreliminaryEvidenceReview::ResultUnderReview], true) && filled($row['instruction'])
                        ? (string) $row['instruction'] : null,
                    'fix_url' => ($row['action'] ?? false) ? Application::getUrl(['application' => $application->id]) : null,
                    ...match ($row['result']) {
                        PreliminaryEvidenceReview::ResultAccepted => ['state' => 'Accepted', 'color' => 'success'],
                        PreliminaryEvidenceReview::ResultActionNeeded => ['state' => 'Needs action', 'color' => 'warning'],
                        'NotSubmitted' => ['state' => 'Not submitted', 'color' => 'gray'],
                        default => ['state' => 'Submitted', 'color' => 'info'],
                    },
                ])->all();

            return [
                'items' => self::mergedChecklistItems([...$items, ...$this->cachedOnSiteItems($application)]),
                'url' => Requirements::getUrl(['application' => $application->id]),
                'linkLabel' => 'Open documents',
            ];
        }

        try {
            $allRequirements = app(ResolveAdmissionRequirementSet::class)->forApplication($application)->requirements
                ->sortBy('display_order');
        } catch (ValidationException) {
            $allRequirements = collect();
        }

        $items = $allRequirements->where('requires_preliminary_evidence', true)
            ->map(fn (AdmissionRequirement $requirement): array => [
                'requirement_id' => (int) $requirement->id,
                'label' => $requirement->label,
                'onsite' => false,
                ...($application->evidenceVersions->contains('admission_requirement_id', $requirement->id)
                    ? ['state' => 'Uploaded', 'color' => 'info']
                    : ['state' => 'Not uploaded', 'color' => 'gray']),
            ])->values()->all();
        $onSiteItems = $allRequirements->filter(fn (AdmissionRequirement $requirement): bool => $requirement->isOnSite())
            ->map(fn (AdmissionRequirement $requirement): array => [
                'requirement_id' => (int) $requirement->id,
                'label' => $requirement->label,
                'onsite' => true,
                'state' => 'To be passed on-site',
                'color' => 'info',
            ])->values()->all();

        return ['items' => self::mergedChecklistItems([...$items, ...$onSiteItems]), 'url' => Application::getUrl(['application' => $application->id]), 'linkLabel' => 'Upload in your application'];
    }

    /**
     * One checklist row per requirement: a paper with both an online copy and an on-site hand-over shows both
     * states as badges on the same row (e.g. Accepted / To be passed on-site) instead of listing the paper twice.
     *
     * @param  list<array{requirement_id: int, label: string, state: string, color: string, onsite: bool}>  $items
     * @return list<array{requirement_id: int, label: string, state: string, color: string, onsite: bool, pending_onsite: bool, badges: list<array{state: string, color: string}>}>
     */
    private static function mergedChecklistItems(array $items): array
    {
        return collect($items)
            ->groupBy('requirement_id')
            ->map(function (Collection $entries): array {
                $badges = $entries->map(fn (array $entry): array => ['state' => $entry['state'], 'color' => $entry['color']])->values()->all();
                $color = collect($badges)->contains('color', 'warning') ? 'warning' : end($badges)['color'];

                return [...$entries->first(), 'state' => end($badges)['state'], 'color' => $color, 'onsite' => (bool) $entries->every('onsite'), 'pending_onsite' => $entries->last()['onsite'] && end($badges)['color'] !== 'success', 'badges' => $badges];
            })
            ->values()
            ->all();
    }

    /**
     * Effective school announcements, read from the same source as the public site.
     *
     * @return Collection<int, PublicNotice>
     */
    public function schoolAnnouncements(): Collection
    {
        return PublicNotice::query()->effective()->orderBy('display_order')->orderBy('id')->limit(3)->get();
    }

    /**
     * The published support contact for the Applicant's cycle, or the open cycle when no application exists.
     *
     * @return array{text: string, href: ?string}|null
     */
    public function supportContact(?AdmissionApplication $application): ?array
    {
        $contact = trim((string) ($application?->admissionCycle?->support_contact ?? AdmissionCycle::query()
            ->where('state', AdmissionCycle::StatePublished)
            ->where('opens_at', '<=', now())
            ->where('closes_at', '>', now())
            ->value('support_contact')));

        if ($contact === '') {
            return null;
        }

        $dialable = preg_replace('/[\s()-]/', '', $contact);

        // AC10: the published contact is always a link; text that is not an address, phone or HTTPS link opens school support.
        return [
            'text' => $contact,
            'href' => match (true) {
                filter_var($contact, FILTER_VALIDATE_EMAIL) !== false => 'mailto:'.$contact,
                filter_var($contact, FILTER_VALIDATE_URL) !== false && str_starts_with($contact, 'https://') => $contact,
                preg_match('/^\+?\d{7,15}$/', (string) $dialable) === 1 => 'tel:'.$dialable,
                default => route('home', ['modal' => 'support']),
            },
        ];
    }

    public function responsibleParty(AdmissionApplication $application): string
    {
        return app(ReadyApplicantProjectionQuery::class)->responsibleParty($application);
    }

    /**
     * The school's public contact channels, shown in the in-panel Support modal so a signed-in
     * applicant never gets bounced out to the public site just to ask for help.
     *
     * @return array{support: ?string, support_phone: string, support_phone_uri: string}
     */
    public function officialReferences(): array
    {
        return app(ApplicantEntryReadinessService::class)->officialReferences();
    }

    /** Fix what the Registrar named, by the correction's due date. */
    private function correctionNextAction(AdmissionApplication $application): string
    {
        $correction = $application->correctionRequests()->where('state', ApplicationCorrectionRequest::StateActive)->latest('sequence')->first();
        if ($correction === null) {
            return 'Fix the items the Registrar named, then submit again.';
        }

        return 'Fix what the Registrar asked'.($correction->due_at ? ' by '.$correction->due_at->timezone(config('app.display_timezone'))->format('M j, Y, g:i A') : '').': '.$correction->applicant_instruction;
    }

    /** @return list<string> Labels of current copies whose latest review is Action needed. */
    private function copiesNeedingAction(AdmissionApplication $application): array
    {
        return collect($this->cachedPreliminaryRows($application))
            ->filter(fn (array $row): bool => $row['result'] === PreliminaryEvidenceReview::ResultActionNeeded)
            ->map(fn (array $row): string => (string) $row['requirement']->label)
            ->values()
            ->all();
    }

    public function nextAction(AdmissionApplication $application): string
    {
        $deadline = $this->deadlineStatus($application);
        if ($deadline['status'] === AdmissionDeadlineStatus::Closed) {
            $nextCycle = $this->nextOpenCycleWithoutApplication();

            return $nextCycle instanceof AdmissionCycle
                ? "Start a new application for {$nextCycle->label} using this account."
                : 'Sign in with this account when the next admission period opens to start a new application.';
        }
        if ($deadline['status'] === AdmissionDeadlineStatus::Expired) {
            return 'Contact Admissions support to ask the Registrar for a new deadline.';
        }

        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $projection = $this->readinessProjection($application);
            if ($projection['ready'] ?? false) {
                return app(ReadyApplicantProjectionQuery::class)->applicantEnrollmentNextAction($application);
            }

            return "Follow the Registrar's instructions for your school papers. The Registrar then records your enrollment clearance.";
        }

        return match ($application->application_state) {
            AdmissionApplication::StateDraft => app(ReadyApplicantProjectionQuery::class)->draftNextAction($application),
            AdmissionApplication::StateActionNeeded => $this->correctionNextAction($application),
            AdmissionApplication::StateSubmitted => match (true) {
                $application->allowsSubmittedEdit() => 'Use Update application to change your answers or copies before review starts.',
                $this->copiesNeedingAction($application) !== [] => 'The Registrar marked '.implode(', ', $this->copiesNeedingAction($application)).' for correction. You can upload a new copy once the Registrar sends the correction.',
                default => 'The Registrar is reviewing your application.',
            },
            AdmissionApplication::StateNotAdmitted => 'Read the Registrar\'s reason. This decision is final.',
            AdmissionApplication::StateWithdrawn => 'Contact the Registrar only if an authorized reopening is needed.',
            default => 'Review the current Application record.',
        };
    }

    public function enrollmentAvailability(?AdmissionApplication $application = null): array
    {
        $application ??= $this->currentApplication();

        return $application instanceof AdmissionApplication
            ? app(ReadyApplicantProjectionQuery::class)->enrollmentAvailability($application)
            : ['available' => false, 'status' => 'unavailable', 'explanation' => 'Term enrollment window is not available.', 'opens_at' => null, 'closes_at' => null];
    }

    public function canWithdraw(): bool
    {
        $application = $this->currentApplication();

        if (! $application instanceof AdmissionApplication
            || ! in_array($application->application_state, [
                AdmissionApplication::StateSubmitted,
                AdmissionApplication::StateActionNeeded,
                AdmissionApplication::StateAdmitted,
            ], true)) {
            return false;
        }

        return ! app(ReadyApplicantProjectionQuery::class)->registrationHasStarted($application)
            && $this->deadlineStatus($application)['status'] !== AdmissionDeadlineStatus::Closed;
    }

    public function failedNotification(): ?OperationalEvent
    {
        $application = $this->currentApplication();

        if (! $application instanceof AdmissionApplication) {
            return null;
        }

        return OperationalEvent::query()
            ->where('event_domain', OperationalEvent::DomainNotifications)
            ->where('related_record_type', AdmissionApplication::class)
            ->where('related_record_id', $application->id)
            ->where('status', OperationalEvent::StatusFailed)
            ->latest('failed_at')
            ->first();
    }

    /** @return array<string, mixed> */
    private function financeContext(): array
    {
        $actor = Auth::user();

        return $actor instanceof User
            ? app(StudentTermAccountPresenter::class)->forUser($actor)
            : ['available' => false];
    }
}
