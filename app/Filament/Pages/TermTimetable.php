<?php

namespace App\Filament\Pages;

use App\Actions\Scheduling\AdjustCandidateMeeting;
use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\GenerateSchedulingDemand;
use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Actions\Scheduling\OpenExternallyArrangedClasses;
use App\Actions\Scheduling\PublishedScheduleRevisionService;
use App\Actions\Scheduling\RevertCandidateRun;
use App\Actions\Scheduling\ReviewTimetableCandidate;
use App\Actions\Scheduling\ScheduleGenerationService;
use App\Actions\Scheduling\TermCoverageProjection;
use App\Actions\Scheduling\TimetableConflictDiagnosticService;
use App\Actions\Scheduling\TimetableFailureLanguage;
use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Resources\AdmissionCycles\AdmissionCycleResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource;
use App\Filament\Resources\ScheduleGenerationRuns\Schemas\PublishedScheduleRevisionForm;
use App\Models\AcademicYear;
use App\Models\AdmissionCycle;
use App\Models\CalendarEvent;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseSpecification;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultySubstitution;
use App\Models\FacultyTermLoadOverride;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\ScheduleRevisionEvent;
use App\Models\SchedulingCommitment;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\TimetableRevision;
use App\Models\User;
use App\Support\PlanningTableRecords;
use App\Support\SafeUserNotification;
use App\Support\TermPlanningStepState;
use App\Support\TimetablePresentation;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class TermTimetable extends TermPlanningWorkbench implements HasTable
{
    use InteractsWithTable;

    private const SearchableMeetingFields = ['courseTitle', 'courseCode', 'class', 'dayLabel', 'time', 'faculty', 'room', 'component', 'status'];

    protected static ?string $cluster = TermPlanningCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static ?string $navigationLabel = 'Timetable';

    protected static ?string $title = 'Timetable';

    protected static ?string $slug = 'timetable';

    protected static ?int $navigationSort = 4;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static bool $shouldRegisterNavigation = true;

    protected static string $planningTab = 'generate';

    protected string $view = 'filament.pages.term-timetable';

    /** @var array<string, array<string, mixed>> */
    private array $meetingDetailsViewData = [];

    #[Url]
    public ?int $meetingId = null;

    #[Url]
    public ?string $meetingIds = null;

    #[Url]
    public string $timetableState = 'draft';

    #[Url]
    public string $timetableView = 'section';

    #[Url]
    public string $timetableFormat = 'week';

    #[Url]
    public ?string $viewFilter = null;

    #[Url]
    public ?string $programFilter = null;

    #[Url]
    public ?string $yearFilter = null;

    #[Url]
    public ?int $subFacultyId = null;

    #[Url]
    public ?string $subStartsOn = null;

    #[Url]
    public ?string $subEndsOn = null;

    #[Locked]
    public ?int $watchingPendingRunId = null;

    #[Locked]
    public int $serverFilterSyncVersion = 0;

    /** @return array<string, array<string, mixed>> */
    protected function queryString(): array
    {
        return ['tableSearch' => ['except' => '']];
    }

    public function mount(): void
    {
        parent::mount();
        abort_unless(in_array($this->timetableState, ['draft', 'official'], true), 404);
        abort_unless(in_array($this->timetableView, ['whole', 'section', 'faculty', 'room', 'list'], true), 404);
        abort_unless(in_array($this->timetableFormat, ['week', 'list'], true), 404);
        if ($this->timetableView === 'list') {
            $this->timetableView = 'whole';
            if (! request()->query->has('timetableFormat')) {
                $this->timetableFormat = 'list';
            }
        } elseif ($this->timetableView === 'whole' && ! request()->query->has('timetableFormat')) {
            $this->timetableFormat = 'list';
        }
        if ($this->selectedVersionId !== null) {
            $this->timetableState = 'official';
        } elseif ($this->selectedRunId !== null) {
            $this->timetableState = 'draft';
        } elseif ($this->termId !== null && ! request()->query->has('timetableState')) {
            $hasPublishedVersion = PublishedTimetableVersion::query()
                ->where('term_id', $this->termId)
                ->where('state', PublishedTimetableVersion::StatePublished)
                ->exists();
            $hasActiveDraft = ScheduleGenerationRun::query()
                ->where('term_id', $this->termId)
                ->whereIn('status', [
                    ScheduleGenerationRun::StatusQueued,
                    ScheduleGenerationRun::StatusDispatching,
                    ScheduleGenerationRun::StatusUnderReview,
                ])
                ->where(function ($query): void {
                    $query->whereNull('candidate_state')
                        ->orWhereNotIn('candidate_state', ['Stale', 'Superseded', 'Rejected']);
                })
                ->exists();

            if ($hasPublishedVersion && ! $hasActiveDraft) {
                $this->timetableState = 'official';
            }
        }
        $this->autoSyncTermSchedulingDemands();
    }

    private function autoSyncTermSchedulingDemands(): void
    {
        $actor = auth()->user();
        if ($this->termId === null || ! $actor instanceof User || ! $actor->can('create', SchedulingDemand::class)) {
            return;
        }

        $term = $this->selectedTerm();
        if (! $term instanceof Term || $term->state !== Term::StateActive) {
            return;
        }

        $hasConfirmedClassesWithOfferings = Section::query()
            ->whereHas('calendarPackage', fn ($query) => $query->where('term_id', $term->id)->where('state', TermCalendarPackage::StateActive))
            ->whereNotNull('confirmed_at')
            ->whereNotIn('state', [Section::StateClosed, Section::StateCancelled])
            ->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id)->whereIn('state', [TermOffering::StatePendingScheduling, TermOffering::StateScheduled]))
            ->whereHas('deliveryGroups')
            ->exists();

        if (! $hasConfirmedClassesWithOfferings) {
            return;
        }

        $demands = SchedulingDemand::query()->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id));
        if (! (clone $demands)->exists()
            || (clone $demands)->where('validation_state', '!=', SchedulingDemand::ValidationReadyForReview)->exists()) {
            app(GenerateSchedulingDemand::class)->forTerm($actor, $term);
        }
    }

    public function clearViewFilters(): void
    {
        $this->programFilter = null;
        $this->yearFilter = null;
        $this->viewFilter = null;
        $this->resetTableSearch();
        $this->resetTable();
        $this->serverFilterSyncVersion++;
    }

    public function generateTimetableAction(): Action
    {
        return parent::generateTimetableAction()
            ->modalContent(fn (): HtmlString => $this->renderGenerationScopeContent())
            ->visible(fn (): bool => (bool) auth()->user()?->hasRole(User::StaffRoleRegistrar)
                && $this->termId !== null
                && ! $this->isTermClosed()
                && ! $this->isStepLocked('timetable')
                && ! ($this->hasPublishedTimetable() && $this->hasOfficialStudentEnrollments())
                && $this->retainedCandidateNextStep() === null
                && ($this->timetableState === 'official' || ! $this->canRecoverActiveRun()))
            ->before(fn (): mixed => $this->assertStepUnlocked('timetable'))
            ->hidden(fn (): bool => $this->isTermClosed());
    }

    public function openExternallyArrangedClassesAction(): Action
    {
        return Action::make('openExternallyArrangedClasses')
            ->label('Open classes for enrollment')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Open externally arranged classes for enrollment?')
            ->modalDescription(function (): string {
                $base = 'All confirmed classes in this term are externally arranged (OJT / practicum) and do not need a weekly classroom timetable. Opening them marks their offerings scheduled and sections open so students and the Registrar can enroll.';
                if ($this->termId === null) {
                    return $base;
                }
                $term = $this->selectedTerm();

                $unassigned = Section::query()
                    ->whereHas('termOffering', fn ($query) => $query
                        ->where('term_id', $term->id)
                        ->where('state', '!=', TermOffering::StateCancelled))
                    ->whereNotNull('confirmed_at')
                    ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                    ->externallyArranged()
                    ->whereDoesntHave('teachingAssignments', fn ($query) => $query
                        ->where('state', ClassOfferingTeachingAssignment::StateActive)
                        ->where('role', ClassOfferingTeachingAssignment::RoleDesignated))
                    ->with(['courseRevision.course', 'termOffering.curriculumEntry.courseSpecification.course'])
                    ->get();

                if ($unassigned->isEmpty()) {
                    return $base;
                }

                $labels = $unassigned
                    ->take(4)
                    ->map(function (Section $section): string {
                        $spec = $section->courseRevision;
                        if (! $spec instanceof CourseSpecification && $section->termOffering instanceof TermOffering) {
                            $spec = $section->termOffering->courseSpecification();
                        }
                        $course = $spec?->course;
                        $code = $course instanceof Course ? (string) $course->code : 'OJT';

                        return "{$code} ({$section->code})";
                    })
                    ->implode(', ');
                $suffix = $unassigned->count() > 4 ? ' +'.($unassigned->count() - 4).' more' : '';

                return $base.' Note: '.$unassigned->count().' '.Str::plural('class', $unassigned->count())." still has no Practicum Adviser assigned ({$labels}{$suffix}). You can open enrollment now and assign advisers in 2. Sections & classes before grade entry opens.";
            })
            ->modalSubmitActionLabel('Open for enrollment')
            ->visible(function (): bool {
                $actor = auth()->user();
                $term = $this->selectedTerm();

                if (! $actor instanceof User
                    || ! $actor->hasRole(User::StaffRoleRegistrar)
                    || ! $term instanceof Term
                    || $this->isTermClosed($term)
                    || $this->isStepLocked('timetable', $term)) {
                    return false;
                }

                $state = $this->stepState($term);

                return (bool) ($state['has_only_externally_arranged_classes'] ?? false)
                    && ! (bool) ($state['all_externally_arranged_opened'] ?? false);
            })
            ->action(function (): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                Gate::forUser($actor)->authorize('manage-schedules');

                $term = Term::query()->findOrFail($this->termId);
                $this->assertStepUnlocked('timetable', $term);

                if ($this->isTermClosed($term)) {
                    throw ValidationException::withMessages([
                        'term' => 'Closed terms cannot open classes for enrollment.',
                    ]);
                }

                $result = app(OpenExternallyArrangedClasses::class)->execute($term, $actor);
                $openedCount = $result['opened_count'];

                if ($result['version'] instanceof PublishedTimetableVersion) {
                    $this->selectedVersionId = $result['version']->id;
                    $this->timetableState = 'official';
                }

                $this->resetPlanningRuntimeCaches();
                $this->meetingDetailsViewData = [];
                $this->resetTable();

                Notification::make()
                    ->title('Classes opened for enrollment')
                    ->body($openedCount.' externally arranged '.Str::plural('class', $openedCount).' '.($openedCount === 1 ? 'is' : 'are').' now open for student enrollment.')
                    ->success()
                    ->send();
            });
    }

    private function renderGenerationScopeContent(): HtmlString
    {
        $coverage = $this->termId !== null
            ? app(TermCoverageProjection::class)->forTerm(Term::query()->findOrFail($this->termId))
            : null;

        if (! is_array($coverage)) {
            return new HtmlString('');
        }

        $summary = $coverage['summary'];
        $classLabel = $summary['class_count'] === 1 ? 'class' : 'classes';
        $sectionLabel = $summary['section_count'] === 1 ? 'student section' : 'student sections';
        $meetingLabel = $summary['meeting_count'] === 1 ? 'meeting' : 'meetings';
        $allRows = array_merge($coverage['rows'], $coverage['additional']);
        $programCount = collect($allRows)
            ->pluck('program_name')
            ->filter()
            ->unique()
            ->count();

        $rows = collect($allRows)
            ->map(function (array $row): string {
                $programCode = trim((string) ($row['program_code'] ?? ''));
                $programName = trim((string) ($row['program_name'] ?? ''));
                $programCell = $programCode !== '' && strcasecmp($programCode, $programName) !== 0
                    ? '<span class="font-semibold text-gray-900 dark:text-white">'.e($programCode).'</span>'
                        .'<span class="block truncate text-xs font-normal text-gray-500 dark:text-gray-400" title="'.e($programName).'">'.e($programName).'</span>'
                    : '<span class="block truncate font-medium text-gray-900 dark:text-white" title="'.e($programName).'">'.e($programName).'</span>';

                $curriculumLabel = trim((string) ($row['curriculum_label'] ?? ''));
                $batchLabel = trim((string) ($row['batch_label'] ?? ''));
                $batchCell = $curriculumLabel !== ''
                    ? '<span class="block truncate text-xs font-medium text-gray-700 dark:text-gray-300" title="'.e($curriculumLabel).'">'.e($curriculumLabel).'</span>'
                    : ($batchLabel !== ''
                        ? '<span class="block truncate text-xs font-medium text-gray-700 dark:text-gray-300">'.e($batchLabel).'</span>'
                        : '<span class="text-xs text-gray-500 dark:text-gray-400">—</span>');

                $rawYear = (string) ($row['year_level'] ?? '');
                $yearLabel = $rawYear !== '' && $rawYear !== 'Year not associated'
                    ? e($rawYear)
                    : '<span class="text-gray-500 dark:text-gray-400">Shared / unassigned</span>';
                $classCount = (int) ($row['class_count'] ?? 0);
                $meetingCount = (int) ($row['meeting_count'] ?? 0);

                $rawStatus = (string) ($row['status'] ?? '');
                $isPrepared = $rawStatus === 'Prepared';
                $statusLabel = match ($rawStatus) {
                    'Prepared' => 'Prepared',
                    'Needs association', 'Association unresolved' => 'Advisory',
                    default => $rawStatus !== '' ? $rawStatus : 'Advisory',
                };
                $pillClass = $isPrepared
                    ? 'tala-scope-pill is-prepared'
                    : 'tala-scope-pill is-advisory';

                $emptyNote = $classCount === 0
                    ? '<span class="ml-1.5 text-xs text-gray-500 dark:text-gray-400">No classes</span>'
                    : '';

                return '<tr class="border-t border-gray-200 dark:border-white/10">'
                    .'<th scope="row" class="max-w-[16rem] px-3 py-2 text-left">'.$programCell.'</th>'
                    .'<td class="max-w-[16rem] px-3 py-2 text-left">'.$batchCell.'</td>'
                    .'<td class="whitespace-nowrap px-3 py-2 text-center tabular-nums text-gray-700 dark:text-gray-300">'.$yearLabel.'</td>'
                    .'<td class="whitespace-nowrap px-3 py-2 text-right tabular-nums font-medium text-gray-900 dark:text-white">'.$classCount.'</td>'
                    .'<td class="whitespace-nowrap px-3 py-2 text-right tabular-nums font-medium text-gray-900 dark:text-white">'.$meetingCount.'</td>'
                    .'<td class="whitespace-nowrap px-3 py-2 text-left"><span class="'.$pillClass.'">'.e($statusLabel).'</span>'.$emptyNote.'</td>'
                    .'</tr>';
            })
            ->implode('');

        $programSummary = $programCount > 0
            ? sprintf(' across %d %s', $programCount, Str::plural('program', $programCount))
            : '';

        return new HtmlString(<<<HTML
            <div class="tala-generation-content space-y-3 text-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-semibold text-gray-900 dark:text-white">Whole-term generation scope</p>
                    <p class="text-xs font-medium text-gray-600 dark:text-gray-300 tabular-nums">{$summary['class_count']} {$classLabel} · {$summary['section_count']} {$sectionLabel} · {$summary['meeting_count']} weekly {$meetingLabel}{$programSummary}</p>
                </div>
                <div class="tala-data-table-scroll tala-record-table tala-generation-scope-scroll rounded-lg border border-gray-200 dark:border-white/10" tabindex="0" role="region" aria-label="Whole-term generation scope. Scroll to view all programs and columns.">
                    <table class="tala-data-table tala-planning-table tala-generation-scope w-full border-collapse text-sm">
                        <caption class="sr-only">Whole-term generation scope</caption>
                        <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-600 dark:bg-zinc-900 dark:text-gray-300">
                            <tr>
                                <th scope="col" class="px-3 py-2 text-left">Program</th>
                                <th scope="col" class="px-3 py-2 text-left">Batch / Curriculum</th>
                                <th scope="col" class="px-3 py-2 text-center">Year</th>
                                <th scope="col" class="px-3 py-2 text-right">Classes</th>
                                <th scope="col" class="px-3 py-2 text-right">Meetings</th>
                                <th scope="col" class="px-3 py-2 text-left">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-transparent">
                            {$rows}
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Shared classes count once. Display filters do not narrow this scope. Rows without classes remain advisory.</p>
            </div>
            HTML);
    }

    public function acceptCandidateAction(): Action
    {
        return parent::acceptCandidateAction()
            ->visible(fn (): bool => (bool) auth()->user()?->hasRole(User::StaffRoleRegistrar)
                && ! $this->isStepLocked('timetable')
                && $this->canReviewActiveRun()
                && $this->activeScheduleRun()?->candidate_state !== 'Accepted')
            ->before(fn (): mixed => $this->assertStepUnlocked('timetable'))
            ->hidden(fn (): bool => $this->isTermClosed());
    }

    public function canReviewActiveRun(): bool
    {
        $actor = auth()->user();
        $run = $this->activeScheduleRun();

        return $actor instanceof User
            && ! $this->isTermClosed()
            && $run instanceof ScheduleGenerationRun
            && $run->status === ScheduleGenerationRun::StatusUnderReview
            && ! in_array($run->candidate_state, ['Rejected', 'Stale', 'Superseded'], true)
            && ($run->candidate_state !== 'Accepted'
                || ($run->published_at === null && ! $run->timetableVersions()->exists()))
            && Gate::forUser($actor)->allows('reviewCandidates', $run);
    }

    public function rejectCandidateAction(): Action
    {
        return parent::rejectCandidateAction()
            ->before(fn (): mixed => $this->assertStepUnlocked('timetable'))
            ->hidden(fn (): bool => $this->isTermClosed());
    }

    public function retrySolverRunAction(): Action
    {
        return parent::retrySolverRunAction()
            ->before(fn (): mixed => $this->assertStepUnlocked('timetable'))
            ->hidden(fn (): bool => $this->isTermClosed());
    }

    public function publishOfficialTimetableAction(): Action
    {
        return parent::publishOfficialTimetableAction()
            ->label('Publish official')
            ->before(fn (): mixed => $this->assertStepUnlocked('timetable'))
            ->hidden(fn (): bool => $this->isTermClosed() || ($this->hasPublishedTimetable() && $this->hasOfficialStudentEnrollments()));
    }

    public function cancelActiveRunAction(): Action
    {
        return Action::make('cancelActiveRun')
            ->label('Cancel generation')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->outlined()
            ->size('sm')
            ->requiresConfirmation()
            ->modalIconColor('danger')
            ->modalHeading('Cancel timetable generation?')
            ->modalDescription('Stops waiting for this attempt and marks it cancelled so you can edit sources or start a fresh run. Any existing official timetable remains unaffected.')
            ->modalSubmitActionLabel('Cancel generation')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->visible(function (): bool {
                $actor = auth()->user();
                $run = $this->activeScheduleRun();

                return $actor instanceof User
                    && $actor->hasRole(User::StaffRoleRegistrar)
                    && ! $this->isTermClosed()
                    && $run instanceof ScheduleGenerationRun
                    && in_array($run->status, [
                        ScheduleGenerationRun::StatusQueued,
                        ScheduleGenerationRun::StatusDispatching,
                    ], true);
            })
            ->action(function (): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar) && ! $this->isTermClosed(), 403);
                $activeRun = $this->activeScheduleRun();

                if (! $activeRun instanceof ScheduleGenerationRun
                    || ! in_array($activeRun->status, [
                        ScheduleGenerationRun::StatusQueued,
                        ScheduleGenerationRun::StatusDispatching,
                    ], true)) {
                    return;
                }

                $cancelledRun = DB::transaction(function () use ($activeRun, $actor): ?ScheduleGenerationRun {
                    $run = ScheduleGenerationRun::query()
                        ->whereKey($activeRun->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $run instanceof ScheduleGenerationRun
                        || ! in_array($run->status, [
                            ScheduleGenerationRun::StatusQueued,
                            ScheduleGenerationRun::StatusDispatching,
                        ], true)) {
                        return null;
                    }

                    $diagnostics = is_array($run->diagnostics) ? $run->diagnostics : [];
                    $dispatch = is_array($diagnostics['solver_dispatch'] ?? null) ? $diagnostics['solver_dispatch'] : [];
                    $diagnostics['solver_dispatch'] = [
                        ...$dispatch,
                        'status' => 'cancelled',
                        'latest_outcome' => 'cancelled',
                        'cancelled_at' => now()->toIso8601String(),
                        'cancelled_by' => $actor->id,
                        'failure' => [
                            'code' => 'CANCELLED_BY_REGISTRAR',
                            'message' => 'Timetable generation was cancelled by '.$actor->name.'.',
                            'retryable' => true,
                            'final' => true,
                            'failed_at' => now()->toIso8601String(),
                        ],
                    ];

                    $run->forceFill([
                        'status' => ScheduleGenerationRun::StatusFailed,
                        'candidate_state' => null,
                        'candidate_review_reason' => 'Cancelled while in progress by '.$actor->name.'.',
                        'diagnostics' => $diagnostics,
                    ])->save();

                    activity()
                        ->performedOn($run)
                        ->causedBy($actor)
                        ->event('schedule_generation_cancelled')
                        ->withProperties(['term_id' => $run->term_id])
                        ->log('Cancelled in-progress timetable generation');

                    return $run;
                });

                if (! $cancelledRun instanceof ScheduleGenerationRun) {
                    return;
                }

                $this->selectedRunId = null;

                Notification::make()
                    ->title('Timetable generation cancelled')
                    ->body('You can adjust sources or start a new timetable run anytime.')
                    ->success()
                    ->send();
            });
    }

    public function chooseTimetable(string $selection): void
    {
        [$state, $id] = array_pad(explode(':', $selection, 2), 2, null);
        if ($state === 'official') {
            $this->selectPublishedVersion((int) $id);
            $this->timetableState = 'official';
        } elseif ($state === 'draft') {
            $this->selectRun((int) $id);
            $this->timetableState = 'draft';
        }
        $this->viewFilter = null;
        $this->programFilter = null;
        $this->yearFilter = null;
        $this->resetTableSearch();
        $this->resetTable();
        $this->serverFilterSyncVersion++;
        $this->resetPlanningRuntimeCaches();
        $this->dispatch('close-modal', id: 'timetable-review-details');
    }

    public function openGenerateFromDetails(): void
    {
        $this->dispatch('close-modal', id: 'timetable-review-details');

        $readiness = $this->generationReadiness();
        if (! ($readiness['ready'] ?? false)) {
            $blockers = is_array($readiness['blockers'] ?? null) ? $readiness['blockers'] : [];
            $firstBlocker = $blockers[0] ?? null;
            $reason = trim((string) (is_array($firstBlocker) ? $firstBlocker['reason'] : ($readiness['reason'] ?? 'Complete the remaining term prerequisites before generating a new draft.')));
            $extraCount = max(0, count($blockers) - 1);
            $body = $extraCount > 0
                ? "{$reason} (+{$extraCount} more ".Str::plural('item', $extraCount).' to review.)'
                : $reason;

            $notification = Notification::make()
                ->title('Cannot start a new draft yet')
                ->body($body)
                ->warning()
                ->persistent();

            if (is_array($firstBlocker) && filled($firstBlocker['url']) && filled($firstBlocker['label'])) {
                $notification->actions([
                    Action::make('resolveDraftBlocker')
                        ->label('Open '.(string) $firstBlocker['label'])
                        ->url((string) $firstBlocker['url'])
                        ->button(),
                ]);
            }

            $notification->send();

            return;
        }

        $this->mountAction('generateTimetable');
    }

    public function showTimetableView(string $view): void
    {
        abort_unless(in_array($view, ['whole', 'section', 'faculty', 'room', 'list'], true), 404);
        if ($view === 'list') {
            $this->timetableView = 'whole';
            $this->timetableFormat = 'list';
            $this->programFilter = null;
            $this->yearFilter = null;
            $this->viewFilter = null;
            $this->resetTable();
            $this->serverFilterSyncVersion++;

            return;
        }

        $previousView = $this->timetableView;
        $this->timetableView = $view;
        $this->programFilter = null;
        $this->yearFilter = null;
        $this->viewFilter = null;

        if ($view === 'whole') {
            $this->timetableFormat = 'list';
        } elseif ($previousView === 'whole') {
            $this->timetableFormat = 'week';
        }

        $this->resetTable();
        $this->serverFilterSyncVersion++;
    }

    public function showTimetableFormat(string $format): void
    {
        abort_unless(in_array($format, ['week', 'list'], true), 404);
        $this->timetableFormat = $format;
        $this->resetTable();
        $this->serverFilterSyncVersion++;
    }

    public function updatedProgramFilter(): void
    {
        $this->clearInvalidSectionViewFilter();
        $this->resetPage();
    }

    public function updatedYearFilter(): void
    {
        $this->clearInvalidSectionViewFilter();
        $this->resetPage();
    }

    public function updatedViewFilter(): void
    {
        $this->resetPage();
    }

    private function clearInvalidSectionViewFilter(): void
    {
        if ($this->timetableView !== 'section') {
            return;
        }
    }

    /** @return array<string, mixed> */
    private function timetableSourceData(): array
    {
        $term = $this->termId !== null ? $this->selectedTerm() : null;

        if (! $term) {
            return [...parent::getViewData(), 'showOfficial' => true];
        }

        $versions = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)->latest('version')->get();
        $currentVersion = $versions->firstWhere('state', PublishedTimetableVersion::StatePublished);
        $selectedVersion = $versions->firstWhere('id', $this->selectedVersionId);

        if ($this->selectedVersionId !== null && ! $selectedVersion) {
            $this->selectedVersionId = null;
        }

        $selectedVersion ??= $currentVersion ?? $versions->first();
        $activeRun = $this->activeScheduleRun();
        $official = $this->timetableState === 'official' || ! $activeRun
            || ($activeRun->status === ScheduleGenerationRun::StatusPublished && $selectedVersion);
        $relations = [
            'faculty', 'room',
            'schedulingDemand.courseComponent.courseSpecification.course',
            'schedulingDemand.sectionDeliveryGroup.section.cohorts.program',
            'schedulingDemand.sectionDeliveryGroup.section.cohorts.entryAcademicYear',
            'schedulingDemand.sectionDeliveryGroup.section.cohorts.curriculumVersion.academicYears',
            'schedulingDemand.sectionDeliveryGroup.section.cohorts.curriculumVersion.entries.courseSpecification',
            'schedulingDemand.termOffering.curriculumEntry.curriculumVersion.program',
            'schedulingDemand.termOffering.curriculumEntry.curriculumVersion.academicYears',
            'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
        ];
        $presentation = null;

        if ($official && $selectedVersion) {
            $selectedVersion->loadMissing('scheduleRun');
            $meetings = $selectedVersion->meetings()->with([
                ...$relations,
                'classOffering.courseRevision.course',
                'classOffering.cohorts.program',
                'classOffering.cohorts.entryAcademicYear',
                'classOffering.cohorts.curriculumVersion.academicYears',
                'classOffering.cohorts.curriculumVersion.entries.courseSpecification',
            ])->orderBy('day_of_week')->orderBy('starts_at')->get();
            $presentation = TimetablePresentation::forPublished($selectedVersion, $meetings);
        } elseif (! $official && $activeRun) {
            $meetings = $activeRun->candidateRows()->with($relations)
                ->orderBy('day_of_week')->orderBy('starts_at')->orderBy('id')->get();
            $presentation = TimetablePresentation::forCandidate($activeRun, $meetings);
        }

        $diagnostics = is_array($activeRun?->diagnostics) ? $activeRun->diagnostics : [];
        $pendingDraftRevision = $official && $selectedVersion instanceof PublishedTimetableVersion
            ? TimetableRevision::query()
                ->where('source_version_id', $selectedVersion->id)
                ->where('state', TimetableRevision::StateDraft)
                ->latest('id')
                ->first()
            : null;

        $allRuns = ScheduleGenerationRun::query()
            ->where('term_id', $term->id)
            ->get(['id', 'term_id', 'status', 'candidate_state', 'diagnostics', 'created_at'])
            ->sortByDesc('id')
            ->values();

        $nonPublishedRuns = $allRuns
            ->where('status', '!=', ScheduleGenerationRun::StatusPublished)
            ->filter(fn (ScheduleGenerationRun $run): bool => ($activeRun?->id === $run->id)
                || ! RevertCandidateRun::isIntermediateAdjustmentSnapshot($run))
            ->values();

        $activeDraftOptions = [];
        $pastAttemptOptions = [];

        foreach ($nonPublishedRuns as $run) {
            $statusLabel = $this->plainAttemptStatusLabel($run);
            $isActiveDraft = in_array($run->status, [
                ScheduleGenerationRun::StatusQueued,
                ScheduleGenerationRun::StatusDispatching,
                ScheduleGenerationRun::StatusUnderReview,
            ], true) && ! in_array($run->candidate_state, ['Stale', 'Superseded', 'Rejected'], true);
            $editCount = $isActiveDraft ? RevertCandidateRun::manualEditCount($run) : 0;

            if ($isActiveDraft) {
                $label = in_array($run->status, [
                    ScheduleGenerationRun::StatusQueued,
                    ScheduleGenerationRun::StatusDispatching,
                ], true)
                    ? sprintf('Generating · Attempt #%d', $run->id)
                    : ($editCount > 0
                        ? sprintf('Current draft · Attempt #%d (%d %s)', $run->id, $editCount, Str::plural('edit', $editCount))
                        : sprintf('Current draft · Attempt #%d', $run->id));

                $activeDraftOptions[] = [
                    'id' => (int) $run->id,
                    'label' => $label,
                ];
            } else {
                $pastAttemptOptions[] = [
                    'id' => (int) $run->id,
                    'label' => sprintf('Attempt #%d · %s', $run->id, $statusLabel),
                ];
            }
        }

        // Keep the switcher crisp: show at most the 3 most recent past attempts (plus the currently viewed one if older).
        $visiblePastAttempts = array_slice($pastAttemptOptions, 0, 3);
        if (! $official && $activeRun instanceof ScheduleGenerationRun) {
            $activeInVisible = collect($activeDraftOptions)->contains('id', (int) $activeRun->id)
                || collect($visiblePastAttempts)->contains('id', (int) $activeRun->id);
            if (! $activeInVisible) {
                $matched = collect($pastAttemptOptions)->firstWhere('id', (int) $activeRun->id);
                if ($matched !== null) {
                    $visiblePastAttempts[] = $matched;
                }
            }
        }

        $attemptSelectorOptions = [...$activeDraftOptions, ...$visiblePastAttempts];
        $isLatestStaleDraft = ! $official
            && $this->isLatestStaleDraftRun($activeRun, $term, $nonPublishedRuns, $activeDraftOptions !== []);

        return [
            'term' => $term,
            'activeRun' => $activeRun,
            'allRuns' => $allRuns,
            'nonPublishedRuns' => $nonPublishedRuns,
            'attemptSelectorOptions' => $attemptSelectorOptions,
            'activeDraftOptions' => $activeDraftOptions,
            'pastAttemptOptions' => $visiblePastAttempts,
            'isLatestStaleDraft' => $isLatestStaleDraft,
            'canStartNewDraftAttempt' => $this->canStartNewDraftAttempt($term, $activeRun, $activeDraftOptions !== []),
            'hasOfficialEnrollmentsBlockingRegen' => $this->hasOfficialStudentEnrollments($term),
            'activeManualEditCount' => $activeRun instanceof ScheduleGenerationRun
                ? RevertCandidateRun::manualEditCount($activeRun)
                : 0,
            'currentVersion' => $currentVersion,
            'versions' => $versions,
            'selectedVersion' => $selectedVersion,
            'pendingDraftRevision' => $pendingDraftRevision,
            'showOfficial' => $official,
            'candidatePresentation' => $official ? null : $presentation,
            'publishedPresentation' => $official ? $presentation : null,
            'readOnly' => $this->isReadOnlyOversight(),
            'solverFailure' => $official ? [] : ($activeRun?->finalSolverFailure() ?? []),
            'solverOutcome' => $official ? [] : (array) ($diagnostics['solver_outcome'] ?? $diagnostics['solver_result'] ?? []),
        ];
    }

    protected function getViewData(): array
    {
        if (count($this->mountedActions ?? []) !== 1 || ($this->mountedActions[0]['name'] ?? null) !== 'viewMeeting') {
            return $this->buildTimetableViewData();
        }

        $scope = serialize([
            $this->termId, $this->selectedRunId, $this->selectedVersionId,
            $this->timetableState, $this->timetableView, $this->viewFilter,
            $this->programFilter, $this->yearFilter, $this->getTableSearch(),
        ]);

        return $this->meetingDetailsViewData[$scope] ??= $this->buildTimetableViewData();
    }

    public function acknowledgeSolverSettled(?int $runId = null): void
    {
        if ($runId === null || $this->watchingPendingRunId === $runId) {
            $this->watchingPendingRunId = null;
        }
    }

    /** @return array<string, mixed> */
    private function buildTimetableViewData(): array
    {
        $data = $this->timetableSourceData();
        $activeRunForWatch = $data['activeRun'] ?? null;
        $isPendingNow = $activeRunForWatch instanceof ScheduleGenerationRun
            && in_array($activeRunForWatch->status, [
                ScheduleGenerationRun::StatusQueued,
                ScheduleGenerationRun::StatusDispatching,
            ], true);

        $justCompletedSolverRun = false;

        if ($isPendingNow) {
            $this->watchingPendingRunId = (int) $activeRunForWatch->id;
        } elseif ($this->watchingPendingRunId !== null) {
            $watchedId = $this->watchingPendingRunId;
            $watchedStillPending = ScheduleGenerationRun::query()
                ->whereKey($watchedId)
                ->whereIn('status', [
                    ScheduleGenerationRun::StatusQueued,
                    ScheduleGenerationRun::StatusDispatching,
                ])
                ->exists();

            if (! $watchedStillPending) {
                $justCompletedSolverRun = $activeRunForWatch instanceof ScheduleGenerationRun
                    && (int) $activeRunForWatch->id === $watchedId
                    && $activeRunForWatch->status === ScheduleGenerationRun::StatusUnderReview;
                $this->watchingPendingRunId = null;
                $this->dispatch('databaseNotificationsSent');
            }
        }

        $official = $data['showOfficial'];
        $presentation = $official ? $data['publishedPresentation'] : $data['candidatePresentation'];
        $allMeetings = $presentation['meetings'] ?? [];
        $term = $data['term'] ?? null;

        if ($allMeetings !== []) {
            $activeRunForSnapshot = $data['activeRun'] ?? null;
            $selectedVersionForSnapshot = $data['selectedVersion'] ?? null;
            $snapshot = [];
            if ($activeRunForSnapshot instanceof ScheduleGenerationRun) {
                $loadedSnapshot = $activeRunForSnapshot->input_snapshot;
                $snapshot = is_array($loadedSnapshot)
                    ? $loadedSnapshot
                    : (ScheduleGenerationRun::query()->whereKey($activeRunForSnapshot->id)->first(['id', 'input_snapshot'])?->input_snapshot ?? []);
            } elseif ($selectedVersionForSnapshot instanceof PublishedTimetableVersion
                && $selectedVersionForSnapshot->scheduleRun
                && is_array($selectedVersionForSnapshot->scheduleRun->input_snapshot)) {
                $snapshot = $selectedVersionForSnapshot->scheduleRun->input_snapshot;
            }

            $capturedCapacities = collect($snapshot['scheduling_demands'] ?? [])
                ->mapWithKeys(fn (array $demand): array => [
                    (int) ($demand['scheduling_demand_id'] ?? 0) => (int) ($demand['expected_count'] ?? $demand['required_capacity'] ?? $demand['section_capacity'] ?? 0),
                ]);

            $capturedUnits = collect($snapshot['scheduling_demands'] ?? [])
                ->mapWithKeys(fn (array $demand): array => [
                    (int) ($demand['scheduling_demand_id'] ?? 0) => (float) ($demand['load_units'] ?? $demand['credit_units'] ?? 0),
                ]);

            $capturedSectionIds = collect($snapshot['scheduling_demands'] ?? [])
                ->mapWithKeys(fn (array $demand): array => [
                    (int) ($demand['scheduling_demand_id'] ?? 0) => isset($demand['section_id']) ? (int) $demand['section_id'] : null,
                ]);

            $capturedSameFaculty = collect($snapshot['scheduling_demands'] ?? [])
                ->mapWithKeys(fn (array $demand): array => [
                    (int) ($demand['scheduling_demand_id'] ?? 0) => array_key_exists('same_faculty_required', $demand)
                        ? (bool) $demand['same_faculty_required']
                        : null,
                ]);

            $capturedDeliveryGroupIds = collect($snapshot['scheduling_demands'] ?? [])
                ->mapWithKeys(fn (array $demand): array => [
                    (int) ($demand['scheduling_demand_id'] ?? 0) => isset($demand['section_delivery_group_id'])
                        ? (int) $demand['section_delivery_group_id']
                        : null,
                ]);

            $missingDemandIds = collect($allMeetings)
                ->map(fn (array $meeting): int => (int) ($meeting['schedulingDemandId'] ?? 0))
                ->filter(fn (int $id): bool => $id > 0 && (
                    (int) $capturedCapacities->get($id, 0) <= 0
                    || (float) $capturedUnits->get($id, 0.0) <= 0.0
                    || $capturedSameFaculty->get($id) === null
                    || $capturedDeliveryGroupIds->get($id) === null
                ))
                ->unique()
                ->values()
                ->all();

            $fallbackDemands = $missingDemandIds !== []
                ? SchedulingDemand::query()
                    ->whereIn('id', $missingDemandIds)
                    ->with([
                        'sectionDeliveryGroup:id,section_id,expected_count',
                        'sectionDeliveryGroup.section:id,capacity',
                        'courseComponent.courseSpecification:id,credit_units',
                        'termOffering.curriculumEntry.courseSpecification:id,credit_units',
                    ])
                    ->get()
                    ->keyBy('id')
                : collect();

            foreach ($allMeetings as &$meeting) {
                $demandId = (int) ($meeting['schedulingDemandId'] ?? 0);
                /** @var SchedulingDemand|null $fallbackDemand */
                $fallbackDemand = $demandId > 0 ? $fallbackDemands->get($demandId) : null;

                if (! isset($meeting['requiredCapacity']) || (int) $meeting['requiredCapacity'] <= 0) {
                    $fallbackCapacity = $fallbackDemand instanceof SchedulingDemand
                        ? (int) (
                            $fallbackDemand->sectionDeliveryGroup?->expected_count
                            ?? data_get($fallbackDemand->source_snapshot, 'expected_count')
                            ?? $fallbackDemand->sectionDeliveryGroup?->section?->capacity
                            ?? 0
                        )
                        : 0;
                    $meeting['requiredCapacity'] = (int) ($capturedCapacities->get($demandId, 0) ?: $fallbackCapacity);
                }

                if (! isset($meeting['sectionId']) || $meeting['sectionId'] === null) {
                    $meeting['sectionId'] = $capturedSectionIds->get($demandId)
                        ?? ($fallbackDemand?->sectionDeliveryGroup?->section_id !== null
                            ? (int) $fallbackDemand->sectionDeliveryGroup->section_id
                            : null);
                }

                $capturedSame = $capturedSameFaculty->get($demandId);
                $meeting['sameFacultyRequired'] = $capturedSame !== null
                    ? (bool) $capturedSame
                    : (bool) ($fallbackDemand?->same_faculty_required ?? false);

                $capturedGroupId = $capturedDeliveryGroupIds->get($demandId);
                $meeting['sectionDeliveryGroupId'] = $capturedGroupId !== null
                    ? (int) $capturedGroupId
                    : ($fallbackDemand?->section_delivery_group_id !== null
                        ? (int) $fallbackDemand->section_delivery_group_id
                        : null);

                $units = (float) $capturedUnits->get($demandId, 0.0);
                if ($units <= 0.0 && $fallbackDemand instanceof SchedulingDemand) {
                    $units = (float) (
                        $fallbackDemand->courseComponent?->courseSpecification?->credit_units
                        ?? $fallbackDemand->termOffering?->curriculumEntry?->courseSpecification?->credit_units
                        ?? data_get($fallbackDemand->source_snapshot, 'load_units')
                        ?? data_get($fallbackDemand->source_snapshot, 'credit_units')
                        ?? 0.0
                    );
                }
                $meeting['creditUnits'] = round(max(0.0, $units), 2);
            }
            unset($meeting);
        }

        if ($this->termId !== null && $allMeetings !== []) {
            $commitments = SchedulingCommitment::query()
                ->where('term_id', $this->termId)
                ->get(['section_id', 'day_of_week', 'starts_at', 'authority_reference', 'reason']);

            if ($commitments->isNotEmpty()) {
                foreach ($allMeetings as &$meeting) {
                    if ($meeting['isPinned'] ?? false) {
                        continue;
                    }

                    $sectionId = $meeting['sectionId'] ?? null;
                    $startsAt = $meeting['startsAt'] ?? null;
                    $day = $meeting['day'] ?? null;
                    $demandId = $meeting['demandId'] ?? null;
                    $meetingSequence = $meeting['meetingSequence'] ?? null;

                    $matched = $commitments->contains(function (SchedulingCommitment $commitment) use ($sectionId, $day, $startsAt, $demandId, $meetingSequence): bool {
                        $scope = GenerateSchedulingDemand::parseCommitmentScope($commitment);
                        if ($scope['demand_id'] !== null && $demandId !== null && $scope['demand_id'] !== (int) $demandId) {
                            return false;
                        }
                        if ($scope['meeting_sequence'] !== null && $meetingSequence !== null && $scope['meeting_sequence'] !== (int) $meetingSequence) {
                            return false;
                        }
                        if ($commitment->section_id !== null && (int) $commitment->section_id !== (int) $sectionId) {
                            return false;
                        }
                        if ($commitment->day_of_week !== null && (int) $commitment->day_of_week !== (int) $day) {
                            return false;
                        }

                        return $commitment->starts_at === null || substr((string) $commitment->starts_at, 0, 5) === (string) $startsAt;
                    });

                    if ($matched) {
                        $meeting['isPinned'] = true;
                    }
                }
                unset($meeting);
            }
        }

        $availabilityProjection = $term instanceof Term
            ? app(FacultyAvailabilityStatusProjection::class)->forTerm($term, includeOfficialAssignments: $official)
            : null;
        /** @var TermCalendarPackage|null $preloadedActivePackage */
        $preloadedActivePackage = $availabilityProjection['active_calendar_package'] ?? null;
        if ($preloadedActivePackage instanceof TermCalendarPackage) {
            $preloadedActivePackage->loadMissing(['teachingGridRows', 'datedExceptions']);
        }
        $lateImpactMeetingIdLookup = $official && is_array($availabilityProjection)
            ? collect($availabilityProjection['unresolved_late_impacts'] ?? [])
                ->flatMap(fn (array $impact): array => $impact['affected_meeting_ids'] ?? [])
                ->map(fn (mixed $id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->flip()
                ->all()
            : [];

        if ($official
            && ($data['selectedVersion'] ?? null) instanceof PublishedTimetableVersion
            && $data['selectedVersion']->schedule_run_id !== null
            && $allMeetings !== []) {
            $activeSectionMeetings = SectionMeeting::query()
                ->where('schedule_run_id', $data['selectedVersion']->schedule_run_id)
                ->where('state', SectionMeeting::StateActive)
                ->get(['id', 'scheduling_demand_id', 'meeting_sequence'])
                ->keyBy(fn (SectionMeeting $sectionMeeting): string => $sectionMeeting->scheduling_demand_id.':'.$sectionMeeting->meeting_sequence);

            foreach ($allMeetings as &$meeting) {
                $demandId = (int) ($meeting['schedulingDemandId'] ?? 0);
                $sequence = (int) ($meeting['meetingSequence'] ?? 1);
                $matchedSectionMeeting = $demandId > 0
                    ? $activeSectionMeetings->get($demandId.':'.$sequence)
                    : null;
                $sectionMeetingId = $matchedSectionMeeting instanceof SectionMeeting
                    ? (int) $matchedSectionMeeting->id
                    : null;
                $meeting['sectionMeetingId'] = $sectionMeetingId;
                $meeting['isLateImpact'] = $sectionMeetingId !== null && isset($lateImpactMeetingIdLookup[$sectionMeetingId]);
            }
            unset($meeting);
        } else {
            foreach ($allMeetings as &$meeting) {
                $meeting['isLateImpact'] = false;
            }
            unset($meeting);
        }

        $allMeetings = self::enrichMeetingsWithScopeMetadata($allMeetings, $this->termId);

        $courseColors = collect($allMeetings)->pluck('courseCode')->unique()->sort()->values()
            ->mapWithKeys(fn (string $code, int $index): array => [$code => ($index % 4) + 1])->all();
        $groups = [];
        foreach ($allMeetings as $meeting) {
            foreach ($meeting['sections'] ?? [] as $section) {
                $key = $section['id'];
                $groups[$key] ??= [...$section, 'meetings' => []];
                $groups[$key]['meetings'][] = $meeting;
                $groups[$key]['years'] = array_values(array_unique(array_merge($groups[$key]['years'] ?? [], $section['years'] ?? [])));
                if (blank($groups[$key]['batchLabel'] ?? null) && filled($section['batchLabel'] ?? null)) {
                    $groups[$key]['batchLabel'] = (string) $section['batchLabel'];
                }
                if (blank($groups[$key]['curriculumLabel'] ?? null) && filled($section['curriculumLabel'] ?? null)) {
                    $groups[$key]['curriculumLabel'] = (string) $section['curriculumLabel'];
                }
            }
        }
        $allSectionGroups = collect($groups)
            ->sortBy(fn (array $group): string => $group['program'].' '.$group['label'])
            ->map(function (array $group): array {
                $baseLabel = (string) $group['label'];
                $batchLabel = trim((string) ($group['batchLabel'] ?? ''));
                $selectorLabel = $batchLabel !== '' ? "{$baseLabel} · {$batchLabel}" : $baseLabel;

                return [
                    'id' => (string) $group['id'],
                    'label' => $selectorLabel,
                    'rawLabel' => $baseLabel,
                    'batchLabel' => $batchLabel,
                    'curriculumLabel' => (string) ($group['curriculumLabel'] ?? ''),
                    'program' => (string) $group['program'],
                    'programCode' => (string) ($group['programCode'] ?? ''),
                    'years' => array_values(array_unique($group['years'] ?? [])),
                ];
            })
            ->values()
            ->all();
        $observedGroupYears = collect($groups)
            ->flatMap(fn (array $group): array => $group['years'])
            ->filter(fn (mixed $year): bool => is_string($year) && trim($year) !== '' && $year !== 'Year not associated')
            ->unique()
            ->values();

        // Ensure Year Level filter includes ALL year levels present across cohorts, sections, and multi-batch offerings.
        $useNumericYearStyle = $observedGroupYears->isNotEmpty()
            && $observedGroupYears->every(fn (string $y): bool => ctype_digit(trim($y)));

        /** @var array<string, string> $yearsByKey */
        $yearsByKey = [];
        foreach ($observedGroupYears as $yearStr) {
            $parsed = TermCohort::parseYearLevelValue($yearStr);
            $bucketKey = $parsed !== null ? 'num:'.$parsed : 'raw:'.$yearStr;
            $yearsByKey[$bucketKey] ??= $yearStr;
        }

        $termCohorts = collect();
        $offeringYearLabels = collect();
        if ($term instanceof Term) {
            $termCohorts = TermCohort::query()
                ->where('term_id', $term->id)
                ->with('classOfferings.termOffering.curriculumEntry')
                ->get();
            $termCohortYearLevels = $termCohorts
                ->map(fn (TermCohort $cohort): ?int => $cohort->year_level ?? $cohort->resolvedYearLevel())
                ->filter(fn (?int $level): bool => $level !== null && $level > 0);

            foreach ($termCohortYearLevels as $level) {
                $bucketKey = 'num:'.$level;
                if (! isset($yearsByKey[$bucketKey])) {
                    $yearsByKey[$bucketKey] = $useNumericYearStyle ? (string) $level : self::yearLevelLabel($level);
                }
            }

            $offeringYearLabels = TermOffering::query()
                ->where('term_id', $term->id)
                ->where('state', '!=', TermOffering::StateCancelled)
                ->whereHas('sections', fn ($q) => $q->whereNotIn('state', [Section::StateCancelled, Section::StateClosed]))
                ->with('curriculumEntry:id,year_level')
                ->get()
                ->map(fn (TermOffering $offering): string => trim((string) ($offering->curriculumEntry?->year_level ?? '')))
                ->filter(fn (string $year): bool => $year !== '' && $year !== 'Year not associated');

            foreach ($offeringYearLabels as $rawOfferingYear) {
                $parsed = TermCohort::parseYearLevelValue($rawOfferingYear);
                $bucketKey = $parsed !== null ? 'num:'.$parsed : 'raw:'.$rawOfferingYear;
                if (! isset($yearsByKey[$bucketKey])) {
                    $yearsByKey[$bucketKey] = $parsed !== null
                        ? ($useNumericYearStyle ? (string) $parsed : self::yearLevelLabel($parsed))
                        : $rawOfferingYear;
                }
            }
        }

        $years = collect(array_values($yearsByKey))
            ->sortBy(fn (string $year): array => [TermCohort::parseYearLevelValue($year) ?? 99, $year])
            ->values()
            ->all();
        $programs = collect($groups)
            ->pluck('program')
            ->filter(fn (mixed $program): bool => is_string($program) && trim($program) !== '' && $program !== 'Program not associated')
            ->unique()
            ->sort()
            ->values()
            ->all();
        $groups = collect($groups)->sortBy(fn (array $group): string => $group['program'].' '.$group['label'])
            ->filter(fn (array $group): bool => (! $this->programFilter || $group['program'] === $this->programFilter) && (! $this->yearFilter || self::sectionMatchesYearFilter($group['years'] ?? [], $this->yearFilter)))->values()->all();
        if ($this->timetableView === 'section') {
            $matchingGroupIds = array_map(static fn (array $group): string => (string) $group['id'], $groups);
            $matchingGroupLabels = array_map(static fn (array $group): string => (string) $group['label'], $groups);
            if ($this->viewFilter === null || $this->viewFilter === '' || (! in_array((string) $this->viewFilter, $matchingGroupIds, true) && ! in_array((string) $this->viewFilter, $matchingGroupLabels, true))) {
                $this->viewFilter = $groups !== [] ? (string) $groups[0]['id'] : null;
            }
        }
        $options = match ($this->timetableView) {
            'section' => collect($groups)->mapWithKeys(function (array $group): array {
                $baseLabel = (string) $group['label'];
                $batchLabel = trim((string) ($group['batchLabel'] ?? ''));

                return [$group['id'] => $batchLabel !== '' ? "{$baseLabel} · {$batchLabel}" : $baseLabel];
            })->all(),
            'faculty', 'room' => collect($allMeetings)->pluck($this->timetableView)->filter(fn (string $value): bool => $value !== '')->unique()->sort()->mapWithKeys(fn (string $value): array => [$value => $value])->all(),
            default => [],
        };
        $filtered = collect($allMeetings)
            ->filter(fn (array $meeting): bool => self::meetingMatchesCriteria(
                $meeting,
                $this->timetableView,
                $this->viewFilter,
                $this->programFilter,
                $this->yearFilter,
                $this->getTableSearch(),
            ))
            ->values()
            ->all();
        $visibleIds = array_column($filtered, 'id');
        $groups = collect($groups)->map(function (array $group) use ($visibleIds): array {
            $group['meetings'] = array_values(array_filter($group['meetings'], fn (array $meeting): bool => in_array($meeting['id'], $visibleIds, true)));

            return $group;
        })->filter(fn (array $group): bool => $group['meetings'] !== [])->values()->all();
        if ($presentation) {
            $presentation['meetings'] = $filtered;
            $presentation['allMeetings'] = $allMeetings;
            $presentation['courseColors'] = $courseColors;
        }

        $interactiveContext = $this->buildInteractiveContext(
            $data,
            $presentation,
            $allMeetings,
            $allSectionGroups,
            $programs,
            $years,
            $preloadedActivePackage,
        );

        $readiness = $this->generationReadiness($official ? null : $availabilityProjection);
        $stepperData = [];

        if ($term instanceof Term) {
            $activePackage = $preloadedActivePackage;
            $draftPackages = TermCalendarPackage::query()
                ->where('term_id', $term->id)
                ->where('state', TermCalendarPackage::StateDraft)
                ->when(
                    $activePackage instanceof TermCalendarPackage,
                    fn ($query) => $query->where('version', '>', $activePackage->version),
                )
                ->get(['id', 'term_id', 'state']);
            $sourceClasses = Section::query()
                ->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))
                ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                ->with([
                    'termOffering:id,term_id,state,modality,curriculum_entry_id',
                    'termOffering.curriculumEntry.courseSpecification:id,course_id,scheduling_treatment',
                    'courseRevision:id,course_id,scheduling_treatment',
                    'deliveryGroups.schedulingDemands:id,section_delivery_group_id,validation_state',
                    'calendarPackage.teachingGridRows',
                    'calendarPackage.datedExceptions',
                ])
                ->get(['id', 'term_offering_id', 'term_calendar_package_id', 'course_specification_id', 'delivery_mode', 'confirmed_at', 'state']);
            $contextClasses = $sourceClasses->filter(
                fn (Section $section): bool => $activePackage instanceof TermCalendarPackage
                    && $section->calendarPackage instanceof TermCalendarPackage
                    && $section->calendarPackage->isActivatedCoreSource()
                    && $section->calendarPackage->coreSignature() === $activePackage->coreSignature(),
            );
            $cohorts = $termCohorts;
            $demands = SchedulingDemand::query()
                ->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))
                ->get(['id']);
            $activeRooms = collect($interactiveContext['rooms'] ?? [])->map(fn (array $r): object => (object) ['id' => $r['id']]);
            $offerings = TermOffering::query()
                ->where('term_id', $term->id)
                ->where('state', '!=', TermOffering::StateCancelled)
                ->with(['curriculumEntry.courseSpecification:id,course_id,scheduling_treatment', 'sections:id,term_offering_id,state,confirmed_at'])
                ->get();
            $isLiveTerm = $this->hasPublishedTimetable($term);
            $missingQualifications = TermPlanningStepState::missingQualificationsCount($term, $isLiveTerm);
            $availabilityProjection ??= app(FacultyAvailabilityStatusProjection::class)->forTerm($term, includeOfficialAssignments: $official);

            $stepState = $this->stepState($term, [
                'activePackage' => $activePackage,
                'draftPackages' => $draftPackages,
                'currentVersion' => $data['currentVersion'] ?? null,
                'allRuns' => $data['allRuns'] ?? collect(),
                'offerings' => $offerings,
                'sourceClasses' => $sourceClasses,
                'contextClasses' => $contextClasses,
                'cohorts' => $cohorts,
                'demands' => $demands,
                'rooms' => $activeRooms,
                'missingQualifications' => $missingQualifications,
                'availabilityProjection' => $availabilityProjection,
                'readiness' => $readiness,
            ]);

            $allExternallyArranged = (bool) ($stepState['has_only_externally_arranged_classes'] ?? false);
            $allExternallyArrangedOpened = (bool) ($stepState['all_externally_arranged_opened'] ?? false);

            $stepperData = [
                'readiness' => $readiness,
                'stepState' => $stepState,
                'activePackage' => $activePackage,
                'draftPackages' => $draftPackages,
                'offerings' => $offerings,
                'sourceClasses' => $sourceClasses,
                'contextClasses' => $contextClasses,
                'cohorts' => $cohorts,
                'demands' => $demands,
                'rooms' => $activeRooms,
                'missingQualifications' => $missingQualifications,
                'availabilityProjection' => $availabilityProjection,
                'allExternallyArranged' => $allExternallyArranged,
                'allExternallyArrangedOpened' => $allExternallyArrangedOpened,
                'viewTab' => $this->viewTab,
            ];
        }

        $conflictDiagnosis = [
            'has_conflicts' => false,
            'summary' => '',
            'items' => [],
        ];

        $activeRunForDiagnosis = $data['activeRun'] ?? null;
        if (! $official && $activeRunForDiagnosis instanceof ScheduleGenerationRun) {
            $diagEvidence = $activeRunForDiagnosis->reviewEvidence();
            $isHumanRejectedFeasible = $this->isHumanRejectedFeasibleRun($activeRunForDiagnosis);
            $diagHasSolverIssue = ! $isHumanRejectedFeasible && (
                ! empty($data['solverFailure'])
                || ! empty($data['solverOutcome']['message'])
                || in_array($diagEvidence['outcome'] ?? '', ['Infeasible', 'Unknown', 'ModelInvalid', 'TechnicalFailure'], true)
                || in_array($activeRunForDiagnosis->status, [
                    ScheduleGenerationRun::StatusBlocked,
                    ScheduleGenerationRun::StatusFailed,
                ], true)
            );
            $diagDraftConflictCount = (int) ($activeRunForDiagnosis->publicationSummary()['conflicts'] ?? 0);
            $diagIsStale = $activeRunForDiagnosis->candidate_state === 'Stale';

            if ($diagHasSolverIssue || $diagDraftConflictCount > 0 || $diagIsStale) {
                $conflictDiagnosis = app(TimetableConflictDiagnosticService::class)->diagnose(
                    $activeRunForDiagnosis,
                    $term instanceof Term ? $term : null,
                );
            }
        }

        $activeSubstitutions = collect();
        $selectedOfficialVersion = $official && ($data['selectedVersion'] ?? null) instanceof PublishedTimetableVersion
            ? $data['selectedVersion']
            : null;
        if ($selectedOfficialVersion instanceof PublishedTimetableVersion) {
            $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
            $isCurrentPublishedVersion = $selectedOfficialVersion->state === PublishedTimetableVersion::StatePublished;
            $activeSubstitutions = FacultySubstitution::query()
                ->when(
                    $isCurrentPublishedVersion,
                    fn ($query) => $query->where('term_id', $selectedOfficialVersion->term_id),
                    fn ($query) => $query->where('published_timetable_version_id', $selectedOfficialVersion->id),
                )
                ->currentOrUpcoming($today)
                ->with([
                    'section.courseRevision.course',
                    'section.termOffering.curriculumEntry.courseSpecification.course',
                    'originalFaculty:id,name',
                    'substituteFaculty:id,name',
                ])
                ->orderBy('starts_on')
                ->orderBy('id')
                ->get();

            if ($activeSubstitutions->isNotEmpty() && is_array($presentation) && is_array($presentation['meetings'] ?? null)) {
                $subsBySection = $activeSubstitutions->groupBy('section_id');
                $presentation['meetings'] = array_map(function (array $meeting) use ($subsBySection, $today): array {
                    $secId = isset($meeting['sectionId']) ? (int) $meeting['sectionId'] : 0;
                    /** @var FacultySubstitution|null $sub */
                    $sub = $secId > 0 ? $subsBySection->get($secId)?->first() : null;
                    if ($sub instanceof FacultySubstitution) {
                        $subFac = $sub->substituteFaculty;
                        $origFac = $sub->originalFaculty;
                        $meeting['activeSubstitution'] = [
                            'id' => (int) $sub->id,
                            'substitute_name' => $subFac instanceof User ? (string) $subFac->name : 'Substitute',
                            'original_name' => $origFac instanceof User ? (string) $origFac->name : '',
                            'date_range' => $sub->dateRangeLabel(),
                            'is_active_today' => $sub->isCurrentlyActive($today),
                            'reason' => (string) $sub->reason,
                        ];
                    }

                    return $meeting;
                }, $presentation['meetings']);
            }
        }

        return [...$data, ...$stepperData, 'showOfficial' => $official, 'timetablePresentation' => $presentation,
            'activeSubstitutions' => $activeSubstitutions,
            'masterGroups' => $groups, 'programOptions' => $programs, 'yearOptions' => $years, 'viewOptions' => $options,
            'scopeMeetingCount' => count($allMeetings), 'generationReadiness' => $readiness,
            'interactiveContext' => $interactiveContext, 'conflictDiagnosis' => $conflictDiagnosis,
            'serverFilterSyncVersion' => $this->serverFilterSyncVersion,
            'justCompletedSolverRun' => $justCompletedSolverRun && ! $official && $allMeetings !== []];
    }

    private function isHumanRejectedFeasibleRun(ScheduleGenerationRun $run): bool
    {
        if ($run->candidate_state !== 'Rejected') {
            return false;
        }

        $isLocalAdjustment = data_get($run->diagnostics, 'candidate_origin') === 'LocalAdjustment';
        $solverStatus = strtolower((string) data_get($run->diagnostics, 'solver_result.solver_status', ''));
        $summary = (array) data_get(
            $run->diagnostics,
            $isLocalAdjustment ? 'current_revalidation.summary' : 'solver_result.summary',
            [],
        );
        $summaryStatus = strtolower((string) ($summary['status'] ?? ''));

        $validOrigin = $isLocalAdjustment
            ? $summaryStatus === 'accepted'
            : (in_array($solverStatus, ['feasible', 'optimal'], true)
                && ! in_array($summaryStatus, ['blocked', 'failed', 'rejected'], true));

        return $validOrigin
            && (int) ($summary['unassigned_count'] ?? 0) === 0
            && (int) ($summary['hard_violation_count'] ?? 0) === 0
            && (int) ($summary['conflict_count'] ?? 0) === 0;
    }

    public function canEditActiveCandidate(): bool
    {
        $actor = auth()->user();
        $run = $this->activeScheduleRun();

        return $actor instanceof User
            && ! $this->isTermClosed()
            && $run instanceof ScheduleGenerationRun
            && $this->timetableState !== 'official'
            && $run->status === ScheduleGenerationRun::StatusUnderReview
            && ! in_array($run->candidate_state, ['Rejected', 'Stale', 'Superseded'], true)
            && Gate::forUser($actor)->allows('reviewCandidates', $run);
    }

    public function canUndoLastChange(): bool
    {
        if (! $this->canEditActiveCandidate()) {
            return false;
        }

        $run = $this->activeScheduleRun();
        if (! $run instanceof ScheduleGenerationRun || ! RevertCandidateRun::isLocalAdjustment($run)) {
            return false;
        }

        $parentId = RevertCandidateRun::parentRunId($run);
        if ($parentId === null) {
            return false;
        }

        return ScheduleGenerationRun::query()
            ->where('term_id', $run->term_id)
            ->whereKey($parentId)
            ->exists();
    }

    public function canResetToSolverDraft(): bool
    {
        if (! $this->canUndoLastChange()) {
            return false;
        }

        $run = $this->activeScheduleRun();

        return $run instanceof ScheduleGenerationRun
            && RevertCandidateRun::rootSolverRun($run) instanceof ScheduleGenerationRun;
    }

    public function activeManualEditCount(): int
    {
        $run = $this->activeScheduleRun();

        return $run instanceof ScheduleGenerationRun
            ? RevertCandidateRun::manualEditCount($run)
            : 0;
    }

    public function undoLastChangeAction(): Action
    {
        return Action::make('undoLastChange')
            ->label('Undo last change')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->canUndoLastChange())
            ->action(function (): void {
                $this->performUndoLastChange();
            });
    }

    #[On('timetable-undo-last-change')]
    public function undoLastChangeFromNotification(?int $runId = null): void
    {
        if (! $this->canUndoLastChange()) {
            return;
        }

        $activeRun = $this->activeScheduleRun();
        if ($runId !== null && (! $activeRun instanceof ScheduleGenerationRun || (int) $activeRun->id !== $runId)) {
            return;
        }

        $this->performUndoLastChange();
    }

    public function resetToSolverDraftAction(): Action
    {
        return Action::make('resetToSolverDraft')
            ->label('Reset to solver draft')
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('warning')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading('Reset to solver draft?')
            ->modalDescription(function (): string {
                $run = $this->activeScheduleRun();
                $editCount = $run instanceof ScheduleGenerationRun ? RevertCandidateRun::manualEditCount($run) : 0;
                $rootRun = $run instanceof ScheduleGenerationRun ? RevertCandidateRun::rootSolverRun($run) : null;
                $editsText = $editCount > 0
                    ? sprintf('%d manual %s', $editCount, Str::plural('edit', $editCount))
                    : 'your manual edits';
                $targetText = $rootRun instanceof ScheduleGenerationRun
                    ? sprintf(' (Attempt #%d)', $rootRun->id)
                    : '';

                return "This will undo {$editsText} and restore the original solver draft{$targetText}. Previous edits stay recorded in audit history.";
            })
            ->modalSubmitActionLabel('Reset to solver draft')
            ->visible(fn (): bool => $this->canResetToSolverDraft())
            ->action(function (): void {
                $run = $this->activeScheduleRun();
                if (! $run instanceof ScheduleGenerationRun) {
                    return;
                }

                $rootRun = RevertCandidateRun::rootSolverRun($run);
                if (! $rootRun instanceof ScheduleGenerationRun) {
                    return;
                }

                $this->performRevertToRun(
                    targetRun: $rootRun,
                    event: RevertCandidateRun::EventRevertedToSolver,
                    successTitle: 'Draft reset to solver schedule',
                    successBody: 'Restored the original solver draft with zero conflicts.',
                );
            });
    }

    public function regenerateTimetableAction(): Action
    {
        return Action::make('regenerateTimetable')
            ->label('Regenerate draft')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading('Regenerate draft timetable?')
            ->modalDescription(function (): string {
                $run = $this->activeScheduleRun();
                $attemptText = $run instanceof ScheduleGenerationRun ? "Attempt #{$run->id}" : 'this draft';
                $lockedCount = $this->termId !== null
                    ? SchedulingCommitment::query()->where('term_id', $this->termId)->count()
                    : 0;

                if ($lockedCount > 0) {
                    return sprintf(
                        'Discards %s and immediately generates a fresh whole-term draft. Your %d locked %s will be preserved.',
                        $attemptText,
                        $lockedCount,
                        Str::plural('slot', $lockedCount),
                    );
                }

                return "Discards {$attemptText} and immediately generates a fresh whole-term draft. Any existing official timetable remains unaffected.";
            })
            ->modalSubmitActionLabel('Regenerate draft')
            ->visible(function (): bool {
                $actor = auth()->user();

                return $actor instanceof User
                    && $actor->hasRole(User::StaffRoleRegistrar)
                    && $this->termId !== null
                    && ! $this->isTermClosed()
                    && ! ($this->hasPublishedTimetable() && $this->hasOfficialStudentEnrollments())
                    && $this->timetableState !== 'official'
                    && ($this->canReviewActiveRun() || $this->canRegenerateStaleActiveRun());
            })
            ->action(function (): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

                try {
                    $term = Term::query()->findOrFail($this->termId);

                    if ($this->isTermClosed($term)) {
                        throw ValidationException::withMessages([
                            'term' => 'This term is closed and cannot generate a new timetable.',
                        ]);
                    }

                    if ($this->hasPublishedTimetable($term) && $this->hasOfficialStudentEnrollments($term)) {
                        throw ValidationException::withMessages([
                            'term' => 'Full timetable regeneration is blocked because active official student enrollments exist. Use Revise official schedule instead.',
                        ]);
                    }

                    $currentRun = $this->activeScheduleRun();
                    if ($currentRun instanceof ScheduleGenerationRun
                        && $currentRun->status === ScheduleGenerationRun::StatusUnderReview
                        && ! in_array($currentRun->candidate_state, ['Rejected', 'Stale', 'Superseded'], true)
                        && ($currentRun->candidate_state !== 'Accepted'
                            || ($currentRun->published_at === null && ! $currentRun->timetableVersions()->exists()))) {
                        app(ReviewTimetableCandidate::class)->reject(
                            $currentRun,
                            $actor,
                            'Discarded by Registrar to regenerate a fresh draft timetable.',
                        );
                    }

                    $newRun = app(ScheduleGenerationService::class)->generate($term, $actor);

                    $this->selectedRunId = $newRun->id;
                    $this->timetableState = 'draft';
                    $this->viewFilter = null;
                    $this->programFilter = null;
                    $this->yearFilter = null;
                    $this->meetingDetailsViewData = [];
                    $this->resetPlanningRuntimeCaches();
                    $this->resetTable();

                    if (! in_array($newRun->status, [
                        ScheduleGenerationRun::StatusQueued,
                        ScheduleGenerationRun::StatusDispatching,
                    ], true)) {
                        $this->dispatch('databaseNotificationsSent');
                    }

                    $lockedCount = SchedulingCommitment::query()->where('term_id', $term->id)->count();
                    $body = $lockedCount > 0
                        ? sprintf('Attempt #%d is queued. %d locked %s preserved.', $newRun->id, $lockedCount, Str::plural('slot', $lockedCount))
                        : "Attempt #{$newRun->id} is queued. Status refreshes automatically.";

                    Notification::make()
                        ->title('Regenerating draft timetable')
                        ->body($body)
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    $message = collect($exception->errors())->flatten()->first();
                    $rawMessage = is_string($message) ? $message : '';
                    $plain = TimetableFailureLanguage::forBlockedGeneration($rawMessage);
                    $blockingRun = $rawMessage === 'Review or reject the retained candidate, or change its source facts before generating again.'
                        && isset($term) && $term instanceof Term
                        ? $this->undecidedDraftRun($term)
                        : null;

                    $this->generationFailure = [
                        'title' => $plain['title'],
                        'explanation' => $plain['explanation'],
                        'nextStep' => $plain['nextStep'],
                        'technical' => is_string($message) ? $message : 'Review the Schedule Requirement findings and try again.',
                        'blockingRunId' => $blockingRun?->id,
                    ];
                    $this->dispatch('open-modal', id: 'timetable-generation-failure');
                } catch (Throwable $exception) {
                    report($exception);
                    $plain = TimetableFailureLanguage::fallback();

                    $this->generationFailure = [
                        'title' => $plain['title'],
                        'explanation' => $plain['explanation'],
                        'nextStep' => $plain['nextStep'],
                        'technical' => null,
                    ];
                    $this->dispatch('open-modal', id: 'timetable-generation-failure');
                }
            });
    }

    private function performUndoLastChange(): void
    {
        $run = $this->activeScheduleRun();
        if (! $run instanceof ScheduleGenerationRun) {
            return;
        }

        $parentId = RevertCandidateRun::parentRunId($run);
        if ($parentId === null) {
            return;
        }

        $targetRun = ScheduleGenerationRun::query()
            ->where('term_id', $run->term_id)
            ->whereKey($parentId)
            ->first();

        if (! $targetRun instanceof ScheduleGenerationRun) {
            return;
        }

        $this->performRevertToRun(
            targetRun: $targetRun,
            event: RevertCandidateRun::EventUndo,
            successTitle: 'Last change undone',
            successBody: 'Restored the previous draft timetable with zero conflicts.',
        );
    }

    private function performRevertToRun(
        ScheduleGenerationRun $targetRun,
        string $event,
        string $successTitle,
        string $successBody,
    ): void {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        if ($this->timetableState === 'official' || ! $this->canEditActiveCandidate()) {
            Notification::make()
                ->title('Cannot revert this timetable')
                ->body('Only an active editable draft candidate can be reverted.')
                ->danger()
                ->send();

            return;
        }

        $currentRun = $this->activeScheduleRun();
        abort_unless($currentRun instanceof ScheduleGenerationRun, 404);

        $pinCommitments = SchedulingCommitment::query()
            ->where('term_id', $currentRun->term_id)
            ->where(function ($query): void {
                $query->where('authority_reference', 'REGISTRAR-PIN')
                    ->orWhere('authority_reference', 'like', 'REGISTRAR-PIN:%');
            })
            ->get()
            ->map(fn (SchedulingCommitment $c): array => $c->only([
                'term_id', 'section_id', 'faculty_user_id', 'room_id', 'day_of_week',
                'starts_at', 'ends_at', 'authority_reference', 'reason', 'recorded_by',
            ]))
            ->all();

        try {
            $reverted = DB::transaction(function () use ($currentRun, $targetRun, $actor, $event, $pinCommitments): ScheduleGenerationRun {
                if ($pinCommitments !== []) {
                    SchedulingCommitment::query()
                        ->where('term_id', $currentRun->term_id)
                        ->where(function ($query): void {
                            $query->where('authority_reference', 'REGISTRAR-PIN')
                                ->orWhere('authority_reference', 'like', 'REGISTRAR-PIN:%');
                        })
                        ->delete();
                }

                $reverted = app(RevertCandidateRun::class)->execute(
                    currentRun: $currentRun,
                    targetRun: $targetRun,
                    actor: $actor,
                    event: $event,
                );

                $revertedRows = $reverted->candidateRows()->with('schedulingDemand.sectionDeliveryGroup')->get();

                foreach ($pinCommitments as $commitmentPayload) {
                    $matchedRow = $revertedRows->first(function ($row) use ($commitmentPayload): bool {
                        $ref = (string) ($commitmentPayload['authority_reference'] ?? '');
                        if (preg_match('/^REGISTRAR-PIN:D(\d+):M(\d+)$/', $ref, $matches) === 1) {
                            return (int) $row->scheduling_demand_id === (int) $matches[1]
                                && (int) $row->meeting_sequence === (int) $matches[2];
                        }

                        $rowSectionId = $row->schedulingDemand?->sectionDeliveryGroup?->section_id
                            ?? data_get($row->schedulingDemand?->source_snapshot, 'section_id');

                        return $commitmentPayload['section_id'] !== null
                            && (int) $rowSectionId === (int) $commitmentPayload['section_id'];
                    });

                    if ($matchedRow !== null) {
                        $commitmentPayload['day_of_week'] = (int) $matchedRow->day_of_week;
                        $commitmentPayload['starts_at'] = (string) $matchedRow->starts_at;
                        $commitmentPayload['ends_at'] = (string) $matchedRow->ends_at;
                        $commitmentPayload['faculty_user_id'] = (int) $matchedRow->faculty_user_id;
                        $commitmentPayload['room_id'] = $matchedRow->room_id !== null ? (int) $matchedRow->room_id : null;
                    }

                    SchedulingCommitment::query()->create($commitmentPayload);
                }

                return $reverted;
            });

            $this->selectedRunId = $reverted->id;
            $this->timetableState = 'draft';
            $this->meetingDetailsViewData = [];
            $this->resetPlanningRuntimeCaches();
            $this->resetTable();

            Notification::make()
                ->title($successTitle)
                ->body($successBody)
                ->success()
                ->send();
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();

            SafeUserNotification::sendValidationError(
                title: 'Cannot revert draft timetable',
                body: is_string($message) ? $message : 'The previous draft could not be restored.',
                exception: $exception,
            );

            throw $exception;
        }
    }

    public function moveCandidateMeeting(int $rowId, int $dayOfWeek, string $startsAt): void
    {
        $this->executeCandidateUpdate(
            rowId: $rowId,
            dayOfWeek: $dayOfWeek,
            startsAt: $startsAt,
            roomId: null,
            facultyUserId: null,
            preserveRoomAndFaculty: true,
            successTitle: 'Meeting slot updated',
            successBody: 'The draft timetable meeting was moved and validated with zero conflicts.',
            failureTitle: 'Cannot move meeting to this slot',
        );
    }

    public function updateCandidateMeeting(
        int $rowId,
        int $dayOfWeek,
        string $startsAt,
        ?int $roomId = null,
        ?int $facultyUserId = null,
        bool $expandTeacherAvailability = false,
        ?string $availabilityExpansionReason = null,
    ): void {
        $this->executeCandidateUpdate(
            rowId: $rowId,
            dayOfWeek: $dayOfWeek,
            startsAt: $startsAt,
            roomId: $roomId,
            facultyUserId: $facultyUserId,
            preserveRoomAndFaculty: false,
            successTitle: $expandTeacherAvailability
                ? 'Meeting moved & teacher availability expanded'
                : 'Meeting schedule updated',
            successBody: $expandTeacherAvailability
                ? 'The draft meeting was moved, the teacher\'s availability was expanded monotonically, and the teacher was notified.'
                : 'The draft meeting assignment was updated and validated.',
            failureTitle: 'Cannot update meeting schedule',
            expandTeacherAvailability: $expandTeacherAvailability,
            availabilityExpansionReason: $availabilityExpansionReason,
        );
    }

    public function moveAndExpandTeacherAvailability(
        int $rowId,
        int $dayOfWeek,
        string $startsAt,
        ?int $roomId = null,
        ?int $facultyUserId = null,
        string $reason = '',
    ): void {
        $this->executeCandidateUpdate(
            rowId: $rowId,
            dayOfWeek: $dayOfWeek,
            startsAt: $startsAt,
            roomId: $roomId,
            facultyUserId: $facultyUserId,
            preserveRoomAndFaculty: false,
            successTitle: 'Meeting moved & teacher availability expanded',
            successBody: 'The draft meeting was moved, the teacher\'s availability was expanded monotonically, and the teacher was notified.',
            failureTitle: 'Cannot move meeting and expand availability',
            expandTeacherAvailability: true,
            availabilityExpansionReason: $reason,
        );
    }

    public function togglePinMeeting(int $rowId): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        if ($this->timetableState === 'official' || ! $this->canEditActiveCandidate()) {
            Notification::make()
                ->title('Official timetable is locked')
                ->body('Published timetables are locked. Use Revise official schedule for authorized mid-semester changes.')
                ->danger()
                ->send();

            throw ValidationException::withMessages([
                'timetable' => 'Official timetable is locked. Use Revise official schedule for authorized mid-semester changes.',
            ]);
        }

        $run = $this->activeScheduleRun();
        abort_unless($run instanceof ScheduleGenerationRun, 404);

        $row = $run->candidateRows()
            ->with(['schedulingDemand.sectionDeliveryGroup.section'])
            ->findOrFail($rowId);

        $sectionId = $row->schedulingDemand?->sectionDeliveryGroup?->section_id
            ?? data_get($row->schedulingDemand?->source_snapshot, 'section_id');
        $sectionId = is_numeric($sectionId) && (int) $sectionId > 0 ? (int) $sectionId : null;

        $demand = $row->schedulingDemand;
        $demandId = (int) ($demand?->id ?? $row->scheduling_demand_id);
        $componentId = (int) ($demand?->course_component_id ?? 0);
        $meetingSequence = max(1, (int) ($row->meeting_sequence ?: 1));
        $sectionDemandCount = $demand instanceof SchedulingDemand
            ? SchedulingDemand::query()
                ->where('section_delivery_group_id', $demand->section_delivery_group_id)
                ->count()
            : 1;
        $requiresScopedAuthority = $demand instanceof SchedulingDemand
            && ((int) $demand->meeting_count > 1 || $meetingSequence > 1 || $sectionDemandCount > 1);
        $authorityReference = $requiresScopedAuthority
            ? sprintf('REGISTRAR-PIN:D%d:M%d', $demandId, $meetingSequence)
            : 'REGISTRAR-PIN';
        $reason = $demandId > 0
            ? sprintf('Pinned by Registrar during timetable review. [D%d:C%d:M%d]', $demandId, $componentId, $meetingSequence)
            : 'Pinned by Registrar during timetable review.';

        $existingCommitmentQuery = SchedulingCommitment::query()
            ->where('term_id', $run->term_id)
            ->when($sectionId !== null, fn ($query) => $query->where('section_id', $sectionId))
            ->where(function ($query) use ($row, $demandId, $meetingSequence): void {
                $query->where(function ($q) use ($row): void {
                    $q->where('day_of_week', (int) $row->day_of_week)
                        ->where('starts_at', (string) $row->starts_at);
                });
                if ($demandId > 0) {
                    $query->orWhere('authority_reference', sprintf('REGISTRAR-PIN:D%d:M%d', $demandId, $meetingSequence));
                }
            });

        $isCurrentlyPinned = (bool) data_get($row->scores, 'pinned', false)
            || $row->change_type === 'Pinned'
            || (clone $existingCommitmentQuery)->exists();

        $scores = is_array($row->scores) ? $row->scores : [];

        if ($isCurrentlyPinned) {
            unset($scores['pinned']);
            $row->update([
                'scores' => $scores,
                'change_type' => $row->change_type === 'Pinned' ? 'Unchanged' : $row->change_type,
            ]);
            (clone $existingCommitmentQuery)->delete();

            Notification::make()
                ->title('Slot unlocked')
                ->body('This meeting slot is now unlocked and can move if you regenerate.')
                ->info()
                ->send();

            return;
        }

        $scores['pinned'] = true;
        $row->update([
            'scores' => $scores,
        ]);

        if ($demandId > 0) {
            SchedulingCommitment::query()
                ->where('term_id', (int) $run->term_id)
                ->where('authority_reference', sprintf('REGISTRAR-PIN:D%d:M%d', $demandId, $meetingSequence))
                ->delete();
        }

        SchedulingCommitment::query()->updateOrCreate(
            [
                'term_id' => (int) $run->term_id,
                'section_id' => $sectionId,
                'day_of_week' => (int) $row->day_of_week,
                'starts_at' => (string) $row->starts_at,
            ],
            [
                'faculty_user_id' => (int) $row->faculty_user_id,
                'room_id' => $row->room_id !== null ? (int) $row->room_id : null,
                'ends_at' => (string) $row->ends_at,
                'authority_reference' => $authorityReference,
                'reason' => $reason,
                'recorded_by' => (int) $actor->id,
            ],
        );

        Notification::make()
            ->title('Slot locked')
            ->body('This meeting slot is locked to this day, time, room, and teacher.')
            ->success()
            ->send();
    }

    private function executeCandidateUpdate(
        int $rowId,
        int $dayOfWeek,
        string $startsAt,
        ?int $roomId,
        ?int $facultyUserId,
        bool $preserveRoomAndFaculty,
        string $successTitle,
        string $successBody,
        string $failureTitle,
        bool $expandTeacherAvailability = false,
        ?string $availabilityExpansionReason = null,
    ): void {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        if ($this->timetableState === 'official' || ! $this->canEditActiveCandidate()) {
            Notification::make()
                ->title('Official timetable is locked')
                ->body('Published timetables are locked. Use Revise official schedule for authorized mid-semester changes.')
                ->danger()
                ->send();

            throw ValidationException::withMessages([
                'timetable' => 'Official timetable is locked. Use Revise official schedule for authorized mid-semester changes.',
            ]);
        }

        $run = $this->activeScheduleRun();
        abort_unless($run instanceof ScheduleGenerationRun, 404);

        $row = $run->candidateRows()
            ->with(['schedulingDemand.courseComponent', 'schedulingDemand.sectionDeliveryGroup.section'])
            ->findOrFail($rowId);

        $normalizedStart = substr(trim($startsAt), 0, 5);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $normalizedStart, $parts) !== 1) {
            Notification::make()
                ->title($failureTitle)
                ->body('Select a valid start time.')
                ->danger()
                ->send();

            throw ValidationException::withMessages(['starts_at' => 'Select a valid start time.']);
        }

        $startMinutes = ((int) $parts[1] * 60) + (int) $parts[2];
        $rowStartMinutes = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at);
        $rowEndMinutes = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at);
        $durationMinutes = ($rowStartMinutes !== null && $rowEndMinutes !== null && $rowEndMinutes > $rowStartMinutes)
            ? ($rowEndMinutes - $rowStartMinutes)
            : max(30, (int) ($row->schedulingDemand?->required_duration_minutes ?? 60));

        $endMinutes = $startMinutes + $durationMinutes;
        $startsAtFormatted = sprintf('%02d:%02d:00', intdiv($startMinutes, 60), $startMinutes % 60);
        $endsAtFormatted = sprintf('%02d:%02d:00', intdiv($endMinutes, 60), $endMinutes % 60);

        $effectiveFacultyId = $preserveRoomAndFaculty || $facultyUserId === null || $facultyUserId <= 0
            ? (int) $row->faculty_user_id
            : $facultyUserId;
        $effectiveRoomId = $preserveRoomAndFaculty
            ? ($row->room_id !== null ? (int) $row->room_id : null)
            : ($roomId !== null && $roomId > 0 ? $roomId : ($row->room_id !== null ? (int) $row->room_id : null));

        $sectionId = $row->schedulingDemand?->sectionDeliveryGroup?->section_id
            ?? data_get($row->schedulingDemand?->source_snapshot, 'section_id');
        $sectionId = is_numeric($sectionId) && (int) $sectionId > 0 ? (int) $sectionId : null;
        $oldDay = (int) $row->day_of_week;
        $oldStart = (string) $row->starts_at;

        $pinCommitments = SchedulingCommitment::query()
            ->where('term_id', $run->term_id)
            ->where(function ($query): void {
                $query->where('authority_reference', 'REGISTRAR-PIN')
                    ->orWhere('authority_reference', 'like', 'REGISTRAR-PIN:%');
            })
            ->get()
            ->map(fn (SchedulingCommitment $c): array => $c->only([
                'term_id', 'section_id', 'faculty_user_id', 'room_id', 'day_of_week',
                'starts_at', 'ends_at', 'authority_reference', 'reason', 'recorded_by',
            ]))
            ->all();

        try {
            $successor = DB::transaction(function () use (
                $run,
                $row,
                $actor,
                $effectiveFacultyId,
                $effectiveRoomId,
                $dayOfWeek,
                $startsAtFormatted,
                $endsAtFormatted,
                $pinCommitments,
                $sectionId,
                $oldDay,
                $oldStart,
                $expandTeacherAvailability,
                $availabilityExpansionReason,
            ): ScheduleGenerationRun {
                if ($pinCommitments !== []) {
                    SchedulingCommitment::query()
                        ->where('term_id', $run->term_id)
                        ->where(function ($query): void {
                            $query->where('authority_reference', 'REGISTRAR-PIN')
                                ->orWhere('authority_reference', 'like', 'REGISTRAR-PIN:%');
                        })
                        ->delete();
                }

                $successor = app(AdjustCandidateMeeting::class)->execute(
                    requestedRow: $row,
                    actor: $actor,
                    assignment: [
                        'faculty_user_id' => $effectiveFacultyId,
                        'room_id' => $effectiveRoomId,
                        'day_of_week' => $dayOfWeek,
                        'starts_at' => $startsAtFormatted,
                        'ends_at' => $endsAtFormatted,
                    ],
                    reason: $expandTeacherAvailability && filled($availabilityExpansionReason)
                        ? trim((string) $availabilityExpansionReason)
                        : 'Registrar interactive draft adjustment',
                    authority: 'Registrar draft adjustment',
                    expandTeacherAvailability: $expandTeacherAvailability,
                    availabilityExpansionReason: $availabilityExpansionReason,
                );

                foreach ($pinCommitments as $commitmentPayload) {
                    if ((int) ($commitmentPayload['section_id'] ?? 0) === (int) $sectionId
                        && (int) ($commitmentPayload['day_of_week'] ?? 0) === $oldDay
                        && (string) ($commitmentPayload['starts_at'] ?? '') === $oldStart) {
                        $commitmentPayload['day_of_week'] = $dayOfWeek;
                        $commitmentPayload['starts_at'] = $startsAtFormatted;
                        $commitmentPayload['ends_at'] = $endsAtFormatted;
                        $commitmentPayload['faculty_user_id'] = $effectiveFacultyId;
                        $commitmentPayload['room_id'] = $effectiveRoomId;
                    }
                    SchedulingCommitment::query()->create($commitmentPayload);
                }

                return $successor;
            });

            $this->selectedRunId = $successor->id;
            $this->timetableState = 'draft';
            $this->meetingDetailsViewData = [];
            $this->resetPlanningRuntimeCaches();

            Notification::make()
                ->title($successTitle)
                ->body($successBody)
                ->success()
                ->actions([
                    Action::make('undo')
                        ->label('Undo')
                        ->button()
                        ->color('gray')
                        ->dispatch('timetable-undo-last-change', ['runId' => $successor->id])
                        ->close(),
                ])
                ->send();
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();

            SafeUserNotification::sendValidationError(
                title: $failureTitle,
                body: is_string($message) ? $message : 'The selected assignment violates a hard scheduling rule.',
                exception: $exception,
            );

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $presentation
     * @param  list<array<string, mixed>>  $allMeetings
     * @param  list<array<string, mixed>>  $allSectionGroups
     * @param  list<string>  $programs
     * @param  list<string>  $years
     * @return array<string, mixed>
     */
    private function buildInteractiveContext(
        array $data,
        ?array $presentation,
        array $allMeetings,
        array $allSectionGroups,
        array $programs,
        array $years,
        ?TermCalendarPackage $preloadedActivePackage = null,
    ): array {
        $official = (bool) ($data['showOfficial'] ?? false);
        $readOnly = (bool) ($data['readOnly'] ?? false);
        $activeRun = $data['activeRun'] ?? null;
        $selectedVersion = $data['selectedVersion'] ?? null;
        $term = $data['term'] ?? null;

        $editable = ! $official
            && ! $readOnly
            && $activeRun instanceof ScheduleGenerationRun
            && $activeRun->status === ScheduleGenerationRun::StatusUnderReview
            && ! in_array($activeRun->candidate_state, ['Rejected', 'Stale', 'Superseded'], true);

        $canReviseOfficial = $official
            && ! $readOnly
            && ! $this->isTermClosed()
            && $selectedVersion instanceof PublishedTimetableVersion
            && $selectedVersion->state === PublishedTimetableVersion::StatePublished
            && $selectedVersion->scheduleRun?->isPublished()
            && Gate::allows('revise', SectionMeeting::class);

        $reviseOfficialUrl = null;
        if ($canReviseOfficial) {
            $reviseOfficialUrl = self::getUrl([
                'termId' => $selectedVersion->term_id,
                'timetableState' => 'official',
                'selectedVersionId' => $selectedVersion->id,
                'action' => 'revisePublishedSchedule',
            ]);
        }

        $snapshot = $activeRun instanceof ScheduleGenerationRun && is_array($activeRun->input_snapshot)
            ? $activeRun->input_snapshot
            : ($selectedVersion?->scheduleRun && is_array($selectedVersion->scheduleRun->input_snapshot)
                ? $selectedVersion->scheduleRun->input_snapshot
                : []);
        $termSnapshot = is_array($snapshot['term'] ?? null) ? $snapshot['term'] : [];
        $gridRows = is_array($termSnapshot['teaching_grid_rows'] ?? null) ? $termSnapshot['teaching_grid_rows'] : [];

        if ($gridRows === [] && $term instanceof Term) {
            $activePackage = $preloadedActivePackage ?? TermCalendarPackage::query()
                ->where('term_id', $term->id)
                ->where('state', TermCalendarPackage::StateActive)
                ->with('teachingGridRows')
                ->first();
            if ($activePackage) {
                $gridRows = $activePackage->teachingGridRows
                    ->map(fn ($row): array => [
                        'day_of_week' => (int) $row->day_of_week,
                        'starts_at' => (string) $row->starts_at,
                        'ends_at' => (string) $row->ends_at,
                    ])
                    ->all();
            }
        }

        $teachingGrid = [];
        foreach ($gridRows as $row) {
            $day = (int) ($row['day_of_week'] ?? 0);
            $start = FacultyAvailabilityDeclaration::clockToMinutes((string) ($row['starts_at'] ?? ''));
            $end = FacultyAvailabilityDeclaration::clockToMinutes((string) ($row['ends_at'] ?? ''));
            if ($day >= 1 && $day <= 7 && $start !== null && $end !== null && $end > $start) {
                $teachingGrid[$day][] = [
                    'start' => $start,
                    'end' => $end,
                    'startsAt' => substr((string) $row['starts_at'], 0, 5),
                    'endsAt' => substr((string) $row['ends_at'], 0, 5),
                ];
            }
        }

        if ($teachingGrid === [] && $presentation) {
            $fallbackStart = (int) ($presentation['axisStart'] ?? 420);
            $fallbackEnd = (int) ($presentation['axisEnd'] ?? 1140);
            foreach ($presentation['days'] ?? [] as $dayItem) {
                $teachingGrid[(int) $dayItem['number']] = [[
                    'start' => $fallbackStart,
                    'end' => $fallbackEnd,
                    'startsAt' => sprintf('%02d:%02d', intdiv($fallbackStart, 60), $fallbackStart % 60),
                    'endsAt' => sprintf('%02d:%02d', intdiv($fallbackEnd, 60), $fallbackEnd % 60),
                ]];
            }
        }

        $dayOptions = collect($presentation['days'] ?? [])
            ->map(fn (array $day): array => ['value' => (int) $day['number'], 'label' => (string) $day['label']])
            ->values()
            ->all();

        $timeSlotOptions = collect($presentation['gridSlots'] ?? [])
            ->map(fn (array $slot): array => [
                'value' => (string) $slot['startsAt'],
                'label' => (string) $slot['label'],
                'minutes' => (int) $slot['start'],
            ])
            ->values()
            ->all();

        $rooms = [];
        $qualifiedTeachersByCourse = [];
        $teacherAvailability = [];
        $teacherLoadLimits = [];
        $calendarEventBlocks = [];
        $defaultMaxUnits = ($term instanceof Term && $term->default_max_units !== null)
            ? round((float) $term->default_max_units, 2)
            : null;

        if ($term instanceof Term) {
            $rooms = Room::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'room_type', 'capacity'])
                ->map(fn (Room $room): array => [
                    'id' => (int) $room->id,
                    'code' => (string) $room->code,
                    'name' => (string) $room->name,
                    'roomType' => (string) $room->room_type,
                    'roomTypeLabel' => Room::typeOptions()[$room->room_type] ?? (string) $room->room_type,
                    'capacity' => (int) $room->capacity,
                ])
                ->values()
                ->all();

            $declarations = FacultyAvailabilityDeclaration::query()
                ->where('term_id', $term->id)
                ->orderBy('faculty_user_id')
                ->orderByDesc('version')
                ->get()
                ->unique('faculty_user_id');

            $declarationsByFaculty = $declarations->keyBy('faculty_user_id');

            $cannotTeachFacultyIds = $declarations
                ->filter(fn (FacultyAvailabilityDeclaration $declaration): bool => $declaration->effectiveMode() === FacultyAvailabilityDeclaration::ModeCannotTeach)
                ->pluck('faculty_user_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $activeLoadOverrides = FacultyTermLoadOverride::query()
                ->where('term_id', $term->id)
                ->where('is_active', true)
                ->latest('id')
                ->get()
                ->unique('faculty_user_id')
                ->keyBy('faculty_user_id');

            $zeroUnitOverrideFacultyIds = $activeLoadOverrides
                ->filter(fn (FacultyTermLoadOverride $override): bool => $override->allowedLoadUnits() <= 0.0)
                ->keys()
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $zeroUnitLookup = array_fill_keys($zeroUnitOverrideFacultyIds, true);
            $excludedTeacherIds = array_fill_keys([...$cannotTeachFacultyIds, ...$zeroUnitOverrideFacultyIds], true);

            $statusFromDeclaration = static function (?FacultyAvailabilityDeclaration $declaration): string {
                if (! $declaration instanceof FacultyAvailabilityDeclaration) {
                    return 'NoResponse';
                }

                return match ($declaration->effectiveMode()) {
                    FacultyAvailabilityDeclaration::ModeWindows => 'ModeWindows',
                    FacultyAvailabilityDeclaration::ModeAnyApproved => 'ModeAnyApproved',
                    FacultyAvailabilityDeclaration::ModeCannotTeach => 'ModeCannotTeach',
                    default => 'ModeLegacyUnavailability',
                };
            };

            $courseIds = collect($allMeetings)->pluck('courseId')->filter()->unique()->values()->all();
            $qualifications = FacultyQualification::query()
                ->active()
                ->when($courseIds !== [], fn ($q) => $q->whereIn('course_id', $courseIds))
                ->with(['faculty:id,name', 'course:id,code'])
                ->get();

            $allRelevantFacultyIds = [];

            foreach ($qualifications as $qualification) {
                $code = (string) ($qualification->course?->code ?? '');
                $faculty = $qualification->faculty;
                if ($code !== '' && $faculty instanceof User && ! isset($excludedTeacherIds[(int) $faculty->id])) {
                    $decl = $declarationsByFaculty->get((int) $faculty->id);
                    $qualifiedTeachersByCourse[$code][$faculty->id] = [
                        'id' => (int) $faculty->id,
                        'name' => (string) $faculty->name,
                        'hasDeclaration' => $decl instanceof FacultyAvailabilityDeclaration,
                        'availabilityStatus' => $statusFromDeclaration($decl),
                    ];
                    $allRelevantFacultyIds[(int) $faculty->id] = true;
                }
            }

            foreach ($allMeetings as $meeting) {
                $code = (string) ($meeting['courseCode'] ?? '');
                $fId = $meeting['facultyId'] ?? null;
                $fName = (string) ($meeting['faculty'] ?? '');
                if ($fId !== null && (int) $fId > 0) {
                    $allRelevantFacultyIds[(int) $fId] = true;
                }
                if ($code !== '' && $fId !== null && $fName !== '' && $fName !== 'Faculty unassigned' && ! isset($excludedTeacherIds[(int) $fId])) {
                    $decl = $declarationsByFaculty->get((int) $fId);
                    $qualifiedTeachersByCourse[$code][(int) $fId] ??= [
                        'id' => (int) $fId,
                        'name' => $fName,
                        'hasDeclaration' => $decl instanceof FacultyAvailabilityDeclaration,
                        'availabilityStatus' => $statusFromDeclaration($decl),
                    ];
                }
            }

            foreach ($declarations as $declaration) {
                $allRelevantFacultyIds[(int) $declaration->faculty_user_id] = true;
            }

            foreach ($activeLoadOverrides as $facultyId => $override) {
                $allRelevantFacultyIds[(int) $facultyId] = true;
            }

            foreach (array_keys($allRelevantFacultyIds) as $facultyId) {
                /** @var FacultyTermLoadOverride|null $override */
                $override = $activeLoadOverrides->get($facultyId);
                $teacherLoadLimits[$facultyId] = [
                    'limit' => $override instanceof FacultyTermLoadOverride
                        ? round($override->allowedLoadUnits(), 2)
                        : $defaultMaxUnits,
                    'hasOverride' => $override instanceof FacultyTermLoadOverride,
                ];
            }

            $qualifiedTeachersByCourse = collect($qualifiedTeachersByCourse)
                ->map(fn (array $teachers): array => collect($teachers)->sortBy('name')->values()->all())
                ->all();

            $activePackageForAvailability = $preloadedActivePackage ?? TermCalendarPackage::query()
                ->where('term_id', $term->id)
                ->where('state', TermCalendarPackage::StateActive)
                ->with('teachingGridRows')
                ->first();

            $breaksByDay = [];
            if ($activePackageForAvailability instanceof TermCalendarPackage) {
                foreach ($activePackageForAvailability->teachingGridRows as $gridRow) {
                    $gDay = (int) $gridRow->day_of_week;
                    foreach (is_array($gridRow->breaks) ? $gridRow->breaks : [] as $break) {
                        if (! is_array($break)) {
                            continue;
                        }
                        $bStart = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['starts_at'] ?? ''));
                        $bEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['ends_at'] ?? ''));
                        if ($bStart !== null && $bEnd !== null && $bStart < $bEnd) {
                            $breaksByDay[$gDay][] = ['start' => $bStart, 'end' => $bEnd];
                        }
                    }
                }
            }

            $busyMeetingsByFacultyDay = [];
            foreach ($allMeetings as $meeting) {
                $fId = isset($meeting['facultyId']) && is_numeric($meeting['facultyId']) ? (int) $meeting['facultyId'] : 0;
                $mDay = (int) ($meeting['day'] ?? 0);
                $mStart = isset($meeting['startMinutes']) ? (int) $meeting['startMinutes'] : FacultyAvailabilityDeclaration::clockToMinutes((string) ($meeting['startsAt'] ?? ''));
                $mEnd = isset($meeting['endMinutes']) ? (int) $meeting['endMinutes'] : FacultyAvailabilityDeclaration::clockToMinutes((string) ($meeting['endsAt'] ?? ''));
                if ($fId > 0 && $mDay >= 1 && $mDay <= 7 && $mStart !== null && $mEnd !== null && $mStart < $mEnd) {
                    $busyMeetingsByFacultyDay[$fId][$mDay][] = ['start' => $mStart, 'end' => $mEnd];
                }
            }

            $dayShort = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
            $formatMinutesLabel = static function (int $startMin, int $endMin): string {
                $fmt = static function (int $minutes): string {
                    $hour = intdiv($minutes, 60);
                    $minute = $minutes % 60;
                    $meridiem = $hour >= 12 ? 'PM' : 'AM';
                    $hour12 = $hour % 12;
                    if ($hour12 === 0) {
                        $hour12 = 12;
                    }

                    return sprintf('%d:%02d %s', $hour12, $minute, $meridiem);
                };

                return $fmt($startMin).'–'.$fmt($endMin);
            };

            foreach (array_keys($allRelevantFacultyIds) as $facultyId) {
                /** @var FacultyAvailabilityDeclaration|null $declaration */
                $declaration = $declarationsByFaculty->get($facultyId);

                if (! $declaration instanceof FacultyAvailabilityDeclaration) {
                    $teacherAvailability[$facultyId] = [
                        'mode' => 'no_response',
                        'status' => 'NoResponse',
                        'hasDeclaration' => false,
                        'canExpand' => false,
                        'declaredSummary' => 'No response yet for this term',
                        'windows' => [],
                        'unavailability' => [],
                        'freeWindowsByDay' => [],
                        'freeSummary' => 'Record availability in Faculty & rooms first',
                    ];

                    continue;
                }

                $mode = $declaration->effectiveMode();
                $status = $statusFromDeclaration($declaration);
                $windows = collect($declaration->normalizedTeachingWindows())
                    ->map(function (array $w) use ($formatMinutesLabel): array {
                        $startMin = (int) (FacultyAvailabilityDeclaration::clockToMinutes($w['start_time']) ?? 0);
                        $endMin = (int) (FacultyAvailabilityDeclaration::clockToMinutes($w['end_time']) ?? 0);

                        return [
                            'day' => (int) $w['day_of_week'],
                            'start' => $startMin,
                            'end' => $endMin,
                            'label' => $formatMinutesLabel($startMin, $endMin),
                        ];
                    })
                    ->values()
                    ->all();

                $unavailability = collect(is_array($declaration->hard_unavailability) ? $declaration->hard_unavailability : [])
                    ->filter(fn (mixed $u): bool => is_array($u))
                    ->map(fn (array $u): array => [
                        'day' => (int) ($u['day_of_week'] ?? 0),
                        'start' => (int) (FacultyAvailabilityDeclaration::clockToMinutes((string) ($u['starts_at'] ?? $u['start_time'] ?? '')) ?? 0),
                        'end' => (int) (FacultyAvailabilityDeclaration::clockToMinutes((string) ($u['ends_at'] ?? $u['end_time'] ?? '')) ?? 0),
                    ])
                    ->filter(fn (array $u): bool => $u['day'] >= 1 && $u['end'] > $u['start'])
                    ->values()
                    ->all();

                $declaredSummary = match ($mode) {
                    FacultyAvailabilityDeclaration::ModeCannotTeach => FacultyAvailabilityDeclaration::canonicalModeLabel(FacultyAvailabilityDeclaration::ModeCannotTeach),
                    FacultyAvailabilityDeclaration::ModeAnyApproved => FacultyAvailabilityDeclaration::canonicalModeLabel(FacultyAvailabilityDeclaration::ModeAnyApproved),
                    FacultyAvailabilityDeclaration::ModeWindows => collect($windows)
                        ->map(fn (array $w): string => ($dayShort[$w['day']] ?? "Day {$w['day']}").' '.$w['label'])
                        ->implode(', ') ?: 'No teaching windows declared',
                    default => 'Available except '.collect($unavailability)
                        ->map(fn (array $u): string => ($dayShort[$u['day']] ?? "Day {$u['day']}").' '.$formatMinutesLabel($u['start'], $u['end']))
                        ->implode(', '),
                };

                $openByDay = [];
                if ($mode === FacultyAvailabilityDeclaration::ModeWindows) {
                    foreach ($windows as $w) {
                        $openByDay[$w['day']][] = ['start' => $w['start'], 'end' => $w['end']];
                    }
                } elseif ($mode !== FacultyAvailabilityDeclaration::ModeCannotTeach) {
                    foreach ($teachingGrid as $gDay => $gridIntervals) {
                        foreach ($gridIntervals as $interval) {
                            $openByDay[(int) $gDay][] = ['start' => (int) $interval['start'], 'end' => (int) $interval['end']];
                        }
                    }
                }

                $unavailByDay = [];
                if ($mode === FacultyAvailabilityDeclaration::ModeLegacyUnavailability) {
                    foreach ($unavailability as $u) {
                        $unavailByDay[$u['day']][] = ['start' => $u['start'], 'end' => $u['end']];
                    }
                }

                $freeWindowsByDay = [];
                $freeSummaryParts = [];
                ksort($openByDay);
                foreach ($openByDay as $day => $intervals) {
                    $blocked = array_merge(
                        $breaksByDay[$day] ?? [],
                        $unavailByDay[$day] ?? [],
                        $busyMeetingsByFacultyDay[$facultyId][$day] ?? [],
                    );
                    $free = FacultyAvailabilityDeclaration::subtractIntervals(
                        FacultyAvailabilityDeclaration::mergeIntervals($intervals),
                        $blocked,
                    );
                    $dayFreeList = [];
                    foreach ($free as $seg) {
                        if (($seg['end'] - $seg['start']) < 30) {
                            continue;
                        }
                        $lbl = $formatMinutesLabel($seg['start'], $seg['end']);
                        $dayFreeList[] = [
                            'start' => $seg['start'],
                            'end' => $seg['end'],
                            'label' => $lbl,
                        ];
                        $freeSummaryParts[] = ($dayShort[$day] ?? "Day {$day}").' '.$lbl;
                    }
                    if ($dayFreeList !== []) {
                        $freeWindowsByDay[$day] = $dayFreeList;
                    }
                }

                $freeSummary = $mode === FacultyAvailabilityDeclaration::ModeCannotTeach
                    ? 'None'
                    : ($freeSummaryParts === []
                        ? 'No remaining free blocks inside declared hours'
                        : (count($freeSummaryParts) > 6
                            ? implode(', ', array_slice($freeSummaryParts, 0, 6)).' (+'.(count($freeSummaryParts) - 6).' more)'
                            : implode(', ', $freeSummaryParts)));

                $teacherAvailability[$facultyId] = [
                    'mode' => $mode,
                    'status' => $status,
                    'hasDeclaration' => true,
                    'canExpand' => in_array($mode, [
                        FacultyAvailabilityDeclaration::ModeWindows,
                        FacultyAvailabilityDeclaration::ModeLegacyUnavailability,
                    ], true) && ! isset($zeroUnitLookup[$facultyId]),
                    'declaredSummary' => $declaredSummary,
                    'windows' => $windows,
                    'unavailability' => $unavailability,
                    'freeWindowsByDay' => $freeWindowsByDay,
                    'freeSummary' => $freeSummary,
                ];
            }

            $calendarEventBlocks = CalendarEvent::query()
                ->where('term_id', $term->id)
                ->where('state', CalendarEvent::StateActive)
                ->where('blocks_scheduling', true)
                ->whereIn('scope_type', [
                    CalendarEvent::ScopeInstitution,
                    CalendarEvent::ScopeRoom,
                    CalendarEvent::ScopeFaculty,
                ])
                ->whereNotNull('day_of_week')
                ->whereNotNull('starts_at')
                ->whereNotNull('ends_at')
                ->orderBy('day_of_week')
                ->orderBy('starts_at')
                ->get(['id', 'event_type', 'scope_type', 'room_id', 'faculty_user_id', 'day_of_week', 'starts_at', 'ends_at', 'authority'])
                ->map(function (CalendarEvent $event) use ($formatMinutesLabel): ?array {
                    $startStr = $event->starts_at instanceof \DateTimeInterface
                        ? $event->starts_at->format('H:i')
                        : substr((string) $event->starts_at, 0, 5);
                    $endStr = $event->ends_at instanceof \DateTimeInterface
                        ? $event->ends_at->format('H:i')
                        : substr((string) $event->ends_at, 0, 5);
                    $startMin = FacultyAvailabilityDeclaration::clockToMinutes($startStr);
                    $endMin = FacultyAvailabilityDeclaration::clockToMinutes($endStr);
                    if ($startMin === null || $endMin === null || $endMin <= $startMin) {
                        return null;
                    }

                    $typeLabel = CalendarEvent::recurringBlockTypeOptions()[$event->event_type] ?? Str::headline((string) $event->event_type);
                    $scopeLabel = match ($event->scope_type) {
                        CalendarEvent::ScopeInstitution => 'School block',
                        CalendarEvent::ScopeRoom => 'Room block',
                        CalendarEvent::ScopeFaculty => 'Teacher calendar block',
                        default => 'Calendar block',
                    };
                    $authority = trim((string) ($event->authority ?? ''));
                    $label = $authority !== ''
                        ? "{$scopeLabel}: {$typeLabel} ({$authority}) · {$formatMinutesLabel($startMin, $endMin)}"
                        : "{$scopeLabel}: {$typeLabel} · {$formatMinutesLabel($startMin, $endMin)}";

                    return [
                        'id' => (int) $event->id,
                        'scopeType' => (string) $event->scope_type,
                        'roomId' => $event->room_id !== null ? (int) $event->room_id : null,
                        'facultyId' => $event->faculty_user_id !== null ? (int) $event->faculty_user_id : null,
                        'day' => (int) $event->day_of_week,
                        'start' => $startMin,
                        'end' => $endMin,
                        'label' => $label,
                    ];
                })
                ->filter()
                ->values()
                ->all();
        }

        $isTermClosed = $this->isTermClosed($term instanceof Term ? $term : null);
        $isSupersededVersion = $official
            && $selectedVersion instanceof PublishedTimetableVersion
            && $selectedVersion->state !== PublishedTimetableVersion::StatePublished;
        $activeDraftOptions = is_array($data['activeDraftOptions'] ?? null) ? $data['activeDraftOptions'] : [];
        $activeDraftFirst = $activeDraftOptions[0] ?? null;
        $isLatestStaleDraft = ! $official && (bool) ($data['isLatestStaleDraft'] ?? false);

        $versionNumber = $selectedVersion instanceof PublishedTimetableVersion
            ? (int) ($selectedVersion->version ?: 1)
            : (int) ($data['activeRun']?->publication_version ?: 1);
        $activeRunId = ($data['activeRun'] ?? null) instanceof ScheduleGenerationRun
            ? (int) $data['activeRun']->id
            : null;

        return [
            'editable' => $editable,
            'isStaleDraft' => $isLatestStaleDraft,
            'isOfficial' => $official,
            'readOnly' => $readOnly,
            'isTermClosed' => $isTermClosed,
            'isSupersededVersion' => $isSupersededVersion,
            'hasOfficialEnrollmentsBlockingRegen' => (bool) ($data['hasOfficialEnrollmentsBlockingRegen'] ?? false),
            'canStartNewDraftAttempt' => (bool) ($data['canStartNewDraftAttempt'] ?? false),
            'activeDraftId' => is_array($activeDraftFirst) && isset($activeDraftFirst['id']) ? (int) $activeDraftFirst['id'] : null,
            'activeDraftLabel' => is_array($activeDraftFirst) && isset($activeDraftFirst['label']) ? (string) $activeDraftFirst['label'] : null,
            'statusPillLabel' => $official
                ? ($isTermClosed
                    ? "Official Rev {$versionNumber} · Archived"
                    : ($isSupersededVersion ? "Official Rev {$versionNumber} · Historical" : "Official Rev {$versionNumber} · Active"))
                : ($editable
                    ? ($activeRunId !== null ? "Draft #{$activeRunId} · Ready to publish" : 'Draft · Ready to publish')
                    : ($isLatestStaleDraft
                        ? 'Sources changed · Regeneration needed'
                        : ($activeRunId !== null ? 'Past attempt · Read-only' : null))),
            'statusPillTone' => $official
                ? ($isTermClosed || $isSupersededVersion ? 'neutral' : 'official')
                : ($editable ? 'draft' : ($isLatestStaleDraft ? 'warning' : 'neutral')),
            'canReviseOfficial' => $canReviseOfficial,
            'reviseOfficialUrl' => $reviseOfficialUrl,
            'teachingGrid' => $teachingGrid,
            'dayOptions' => $dayOptions,
            'timeSlotOptions' => $timeSlotOptions,
            'rooms' => $rooms,
            'qualifiedTeachersByCourse' => $qualifiedTeachersByCourse,
            'teacherAvailability' => $teacherAvailability,
            'teacherLoadLimits' => $teacherLoadLimits,
            'calendarEventBlocks' => $calendarEventBlocks,
            'defaultMaxUnits' => $defaultMaxUnits,
            'sectionOptions' => $allSectionGroups,
            'facultyOptions' => collect($allMeetings)->pluck('faculty')->filter(fn (string $v): bool => $v !== '' && $v !== 'Faculty unassigned')->unique()->sort()->values()->all(),
            'roomOptions' => collect($allMeetings)->pluck('room')->filter(fn (string $v): bool => $v !== '' && $v !== 'Room unassigned')->unique()->sort()->values()->all(),
            'programOptions' => $programs,
            'yearOptions' => $years,
        ];
    }

    public function timetableReviewUrl(?int $runId): ?string
    {
        if ($runId === null) {
            return null;
        }

        return ScheduleGenerationRunResource::getUrl('view', [
            'record' => $runId, 'termId' => $this->termId,
            'timetableContext' => $this->reviewReturnContext(),
        ]);
    }

    public function plainAttemptStatusLabel(ScheduleGenerationRun $run): string
    {
        if ($run->status === ScheduleGenerationRun::StatusSuperseded) {
            return 'Replaced';
        }

        if ($run->status === ScheduleGenerationRun::StatusFailed) {
            if (
                strtolower((string) data_get($run->diagnostics, 'solver_dispatch.status', '')) === 'cancelled'
                || strtoupper((string) data_get($run->diagnostics, 'solver_dispatch.failure.code', '')) === 'CANCELLED_BY_REGISTRAR'
            ) {
                return 'Cancelled';
            }

            return 'Cannot publish';
        }

        if ($run->status === ScheduleGenerationRun::StatusBlocked) {
            return in_array($run->candidate_state, ['Stale', 'Superseded', 'Rejected'], true)
                ? 'Outdated'
                : 'Cannot publish';
        }

        if (in_array($run->candidate_state, ['Stale', 'Superseded', 'Rejected'], true)) {
            return 'Outdated';
        }

        return ScheduleGenerationRun::statusOptions()[$run->status] ?? $run->status;
    }

    private function canRegenerateStaleActiveRun(): bool
    {
        if ($this->termId === null || $this->timetableState === 'official') {
            return false;
        }

        $term = Term::query()->find($this->termId);
        $run = $this->activeScheduleRun();

        if (! $term instanceof Term || ! $run instanceof ScheduleGenerationRun) {
            return false;
        }

        if ($this->isTermClosed($term) || ($this->hasPublishedTimetable($term) && $this->hasOfficialStudentEnrollments($term))) {
            return false;
        }

        if ($run->candidate_state !== 'Stale' || in_array($run->status, [
            ScheduleGenerationRun::StatusQueued,
            ScheduleGenerationRun::StatusDispatching,
            ScheduleGenerationRun::StatusPublished,
        ], true)) {
            return false;
        }

        return ! ScheduleGenerationRun::query()
            ->where('term_id', $term->id)
            ->where('status', '!=', ScheduleGenerationRun::StatusPublished)
            ->where('id', '>', $run->id)
            ->exists();
    }

    /**
     * @param  Collection<int, ScheduleGenerationRun>  $nonPublishedRuns
     */
    private function isLatestStaleDraftRun(
        ?ScheduleGenerationRun $run,
        ?Term $term,
        Collection $nonPublishedRuns,
        bool $hasActiveDraft,
    ): bool {
        if (! $run instanceof ScheduleGenerationRun || ! $term instanceof Term || $hasActiveDraft) {
            return false;
        }

        if ($this->isTermClosed($term) || ($this->hasPublishedTimetable($term) && $this->hasOfficialStudentEnrollments($term))) {
            return false;
        }

        if ($run->candidate_state !== 'Stale' || in_array($run->status, [
            ScheduleGenerationRun::StatusQueued,
            ScheduleGenerationRun::StatusDispatching,
            ScheduleGenerationRun::StatusPublished,
        ], true)) {
            return false;
        }

        return $nonPublishedRuns->first()?->id === $run->id;
    }

    private function canStartNewDraftAttempt(Term $term, ?ScheduleGenerationRun $activeRun, bool $hasActiveDraft = false): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->hasRole(User::StaffRoleRegistrar)) {
            return false;
        }

        if ($this->isTermClosed($term)) {
            return false;
        }

        if ($this->hasPublishedTimetable($term) && $this->hasOfficialStudentEnrollments($term)) {
            return false;
        }

        if ($hasActiveDraft) {
            return false;
        }

        if ($activeRun instanceof ScheduleGenerationRun && in_array($activeRun->status, [
            ScheduleGenerationRun::StatusQueued,
            ScheduleGenerationRun::StatusDispatching,
        ], true)) {
            return false;
        }

        return $this->retainedCandidateNextStep() === null;
    }

    /**
     * @return list<array{label: string, url: string, icon: string}>
     */
    public function postPublishHandoffLinks(): array
    {
        if ($this->termId === null || $this->isTermClosed()) {
            return [];
        }

        $activePackage = TermCalendarPackage::query()
            ->where('term_id', $this->termId)
            ->where('state', TermCalendarPackage::StateActive)
            ->with('windows')
            ->first();

        $hasEnrollmentWindow = $activePackage?->windows->contains('window_type', TermCalendarWindow::TypeEnrollment) ?? false;
        $hasGradeEntryWindow = $activePackage?->windows->contains('window_type', TermCalendarWindow::TypeGradeEntry) ?? false;
        $missingCalendarWindows = ! $hasEnrollmentWindow || ! $hasGradeEntryWindow;

        $hasPublishedAdmissionCycle = AdmissionCycle::query()
            ->where('term_id', $this->termId)
            ->where('state', AdmissionCycle::StatePublished)
            ->exists();

        $hasEnrollments = Enrollment::query()
            ->where('term_id', $this->termId)
            ->exists();

        if (! $missingCalendarWindows && $hasPublishedAdmissionCycle && $hasEnrollments) {
            return [];
        }

        $links = [];

        if ($missingCalendarWindows && TermCalendar::canAccess()) {
            $links[] = [
                'label' => 'Enrollment & grading dates',
                'url' => TermCalendar::getUrl(['termId' => $this->termId]),
                'icon' => 'heroicon-o-calendar-days',
            ];
        }

        if (! $hasPublishedAdmissionCycle && AdmissionCycleResource::canAccess()) {
            $links[] = [
                'label' => 'Admission cycles',
                'url' => AdmissionCycleResource::getUrl('index'),
                'icon' => 'heroicon-o-user-plus',
            ];
        }

        if (EnrollmentResource::canAccess() && ($hasEnrollmentWindow || $links !== [])) {
            $links[] = [
                'label' => 'Students & Enrollment',
                'url' => EnrollmentResource::getUrl('index'),
                'icon' => 'heroicon-o-clipboard-document-list',
            ];
        }

        return $links;
    }

    /** @return array<string, int|string|null> */
    private function reviewReturnContext(): array
    {
        $data = $this->getViewData();

        return [
            'timetableView' => $this->timetableView, 'timetableFormat' => $this->timetableFormat,
            'viewFilter' => $this->viewFilter, 'programFilter' => $this->programFilter,
            'yearFilter' => $this->yearFilter, 'tableSearch' => $this->getTableSearch(),
            'selectedVersionId' => $data['showOfficial'] ? $data['selectedVersion']?->id : null,
        ];
    }

    public function table(Table $table): Table
    {
        return $table->stackedOnMobile()->records(fn (?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage): LengthAwarePaginator => PlanningTableRecords::paginate(collect($this->getViewData()['timetablePresentation']['meetings'] ?? [])->keyBy('id')->all(), self::SearchableMeetingFields, null, $sortColumn, $sortDirection, $page, $recordsPerPage))
            ->columns([
                TextColumn::make('day')->label('Day & time')->formatStateUsing(fn (array $record): string => $record['dayLabel'])->description(fn (array $record): string => $record['time'])->icon(Heroicon::OutlinedClock)->weight(FontWeight::Medium)->width('11rem')->extraAttributes(['class' => 'tala-planning-meeting-when'])->sortable(),
                TextColumn::make('courseTitle')->label('Subject & student sections')->description(fn (array $record): string => collect($record['sections'] ?? [])->pluck('label')->filter()->unique()->implode(' · ') ?: $record['class'])->weight(FontWeight::SemiBold)->width('38%')->extraAttributes(['class' => 'tala-planning-meeting-course'])->sortable()->wrap(),
                TextColumn::make('faculty')->label('Teacher & room')->description(fn (array $record): string => $record['room'])->width('26%')->extraAttributes(['class' => 'tala-planning-meeting-teacher'])->sortable()->wrap(),
            ])->recordActions([Action::make('viewMeeting')->modal()->label('Meeting details')->icon(Heroicon::OutlinedEye)->button()->color('gray')->modalHeading('Class meeting')->modalWidth(Width::Large)->stickyModalHeader()->stickyModalFooter()->modalSubmitAction(false)->modalCancelActionLabel('Close')->extraModalFooterActions(fn (array $record): array => $this->meetingRevisionActions($record))->modalContent(fn (array $record): View => view('filament.components.faculty-meeting-details', ['meeting' => $record, 'showFaculty' => true]))])->defaultSort('day')->emptyState(view('filament.partials.collection-empty-state'))->emptyStateHeading('No meetings in this view')->emptyStateDescription('Choose a timetable version or clear the view filters.');
    }

    /** @return array<string, mixed>|null */
    protected function resolveTableRecord(?string $key): ?array
    {
        if ($key === null) {
            return null;
        }

        $meeting = collect($this->getViewData()['timetablePresentation']['meetings'] ?? [])->first(
            fn (array $meeting): bool => (string) $meeting['id'] === $key,
        );

        return $meeting === null ? null : [...$meeting, '__key' => $key];
    }

    /** @param array<string, mixed> $record
     * @return list<Action>
     */
    private function meetingRevisionActions(array $record): array
    {
        $data = $this->getViewData();
        if (! $data['showOfficial']) {
            return [];
        }

        if (! $this->canReviseOfficialSchedule()) {
            return [];
        }

        $version = $data['selectedVersion'] ?? null;
        if (! $version instanceof PublishedTimetableVersion
            || $version->state !== PublishedTimetableVersion::StatePublished
            || ! $version->scheduleRun?->isPublished()) {
            return [];
        }

        $published = $version->meetings()->find($record['id']);
        if ($published === null) {
            return [];
        }
        $meeting = SectionMeeting::query()->where('schedule_run_id', $version->schedule_run_id)
            ->where('scheduling_demand_id', $published->scheduling_demand_id)
            ->where('meeting_sequence', $published->meeting_sequence)
            ->where('state', SectionMeeting::StateActive)->first();
        if ($meeting === null) {
            return [];
        }

        $meetingId = (int) $meeting->id;

        return [
            Action::make('changeThisMeeting')
                ->label('Revise this class')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->action(fn () => $this->replaceMountedAction('revisePublishedSchedule', ['meeting' => $meetingId])),
            Action::make('cancelThisClass')
                ->label('Cancel this class')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->action(fn () => $this->replaceMountedAction('cancelPublishedClass', ['meeting' => $meetingId])),
        ];
    }

    public function publishPendingRevisionAction(): Action
    {
        return Action::make('publishPendingRevision')
            ->label('Publish pending revision')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Publish pending timetable revision')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(function (): string {
                $draft = $this->pendingDraftRevisionForOfficial();
                if (! $draft instanceof TimetableRevision) {
                    return 'No pending draft timetable revision exists for this published schedule.';
                }

                $caseIds = collect($draft->impact_snapshot['affected_registration_case_ids'] ?? [])->map(fn (mixed $id): int => (int) $id);
                $sourceReference = 'timetable-revision:'.$draft->id;
                $resolvedCount = $caseIds->isEmpty()
                    ? 0
                    : RegistrationCaseEvent::query()
                        ->whereIn('enrollment_id', $caseIds)
                        ->where('event_type', 'TimetableRevisionImpactReviewResolved')
                        ->where('authority_reference', $sourceReference)
                        ->distinct('enrollment_id')
                        ->count('enrollment_id');
                $remaining = max(0, $caseIds->count() - $resolvedCount);

                return sprintf(
                    'Revision #%d (%s): "%s". %d of %d affected enrollment cases resolved (%d remaining). Publishing creates the successor timetable version and reissues affected CORs.',
                    $draft->id,
                    $draft->change_type,
                    (string) $draft->reason,
                    $resolvedCount,
                    $caseIds->count(),
                    $remaining,
                );
            })
            ->modalSubmitActionLabel('Publish pending revision')
            ->visible(fn (): bool => $this->canReviseOfficialSchedule() && $this->pendingDraftRevisionForOfficial() instanceof TimetableRevision)
            ->action(function (): void {
                $actor = auth()->user();
                if (! $actor instanceof User || ! $this->canReviseOfficialSchedule()) {
                    abort(403);
                }

                $run = $this->officialPublishedRun();
                $draft = $this->pendingDraftRevisionForOfficial();

                if (! $run instanceof ScheduleGenerationRun || ! $draft instanceof TimetableRevision) {
                    Notification::make()
                        ->title('No pending revision found')
                        ->warning()
                        ->send();

                    return;
                }

                try {
                    $events = app(PublishedScheduleRevisionService::class)->publishDraftRevision($run, $draft, $actor);

                    $latestVersion = PublishedTimetableVersion::query()
                        ->where('term_id', $run->term_id)
                        ->where('state', PublishedTimetableVersion::StatePublished)
                        ->latest('version')
                        ->first();
                    if ($latestVersion instanceof PublishedTimetableVersion) {
                        $this->selectedVersionId = $latestVersion->id;
                    }
                    $this->timetableState = 'official';
                    $this->meetingDetailsViewData = [];
                    $this->resetTable();

                    Notification::make()
                        ->title('Official timetable updated')
                        ->body($latestVersion instanceof PublishedTimetableVersion
                            ? "Official timetable updated (Rev {$latestVersion->version}). Affected teachers and students will be notified."
                            : 'Official timetable updated. Affected teachers and students will be notified.')
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    if ($this->isPendingImpactReviewBlock($exception)) {
                        $this->notifyPendingImpactReview();

                        return;
                    }

                    Notification::make()
                        ->title('Published schedule revision blocked')
                        ->body($this->revisionValidationMessage($exception))
                        ->danger()
                        ->persistent()
                        ->send();

                    throw $exception;
                }
            });
    }

    public function recordFacultySubstitutionAction(): Action
    {
        return Action::make('recordFacultySubstitution')
            ->label('Record substitution')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->size('sm')
            ->modalHeading('Record temporary teacher substitution')
            ->modalDescription('Assign a qualified substitute teacher for a specific date range without altering the official base timetable version. The schedule automatically reverts when the end date passes or when you click End now.')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Save substitution')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (): bool => $this->canReviseOfficialSchedule() && $this->currentPublishedVersionForTerm() instanceof PublishedTimetableVersion)
            ->fillForm(function (): array {
                $term = $this->selectedTerm();
                $version = $this->currentPublishedVersionForTerm();
                $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
                $start = $today->lt($term->starts_on)
                    ? $term->starts_on
                    : $today;
                $end = $start->addDays(2);

                if (filled($this->subStartsOn)) {
                    try {
                        $parsedStart = CarbonImmutable::parse((string) $this->subStartsOn);
                        if ($parsedStart->gte($term->starts_on) && $parsedStart->lte($term->ends_on)) {
                            $start = $parsedStart;
                            $end = $parsedStart;
                        }
                    } catch (Throwable) {
                    }
                }

                if (filled($this->subEndsOn)) {
                    try {
                        $parsedEnd = CarbonImmutable::parse((string) $this->subEndsOn);
                        if ($parsedEnd->gte($start) && $parsedEnd->lte($term->ends_on)) {
                            $end = $parsedEnd;
                        }
                    } catch (Throwable) {
                    }
                }

                if ($end->gt($term->ends_on)) {
                    $end = $term->ends_on;
                }
                if ($end->lt($start)) {
                    $end = $start;
                }

                $prefillFacultyId = null;
                $prefillAssignments = [];
                if ($version instanceof PublishedTimetableVersion
                    && $this->subFacultyId !== null
                    && $this->subFacultyId > 0
                    && array_key_exists($this->subFacultyId, $this->publishedFacultyOptionsForVersion($version))) {
                    $prefillFacultyId = $this->subFacultyId;
                    $prefillAssignments = $this->publishedClassesForFacultyInVersion($version, $prefillFacultyId);
                }

                return [
                    'original_faculty_user_id' => $prefillFacultyId,
                    'starts_on' => $start->toDateString(),
                    'ends_on' => $end->toDateString(),
                    'assignments' => $prefillAssignments,
                    'confirm_overload' => false,
                    'access_mode' => FacultySubstitution::AccessModeCoverageOnly,
                ];
            })
            ->schema(function (): array {
                $version = $this->currentPublishedVersionForTerm();
                $term = $this->selectedTerm();

                return [
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        Select::make('original_faculty_user_id')
                            ->label('Original professor')
                            ->placeholder('Select professor…')
                            ->options(fn (): array => $version instanceof PublishedTimetableVersion
                                ? $this->publishedFacultyOptionsForVersion($version)
                                : [])
                            ->native(true)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, mixed $state) use ($version): void {
                                if (! $version instanceof PublishedTimetableVersion || ! is_numeric($state) || (int) $state <= 0) {
                                    $set('assignments', []);

                                    return;
                                }

                                $set('assignments', $this->publishedClassesForFacultyInVersion($version, (int) $state));
                                $set('confirm_overload', false);
                            }),
                        DatePicker::make('starts_on')
                            ->label('Start date')
                            ->native(true)
                            ->minDate($term->starts_on->toDateString())
                            ->maxDate($term->ends_on->toDateString())
                            ->required()
                            ->live(),
                        DatePicker::make('ends_on')
                            ->label('End date')
                            ->native(true)
                            ->minDate(fn (Get $get): string => filled($get('starts_on')) ? (string) $get('starts_on') : $term->starts_on->toDateString())
                            ->maxDate($term->ends_on->toDateString())
                            ->required()
                            ->live(),
                    ]),
                    TextInput::make('reason')
                        ->label('Reason for substitution')
                        ->placeholder('e.g., Medical leave, official seminar, emergency absence')
                        ->maxLength(500)
                        ->required(),
                    Repeater::make('assignments')
                        ->label('Affected subjects & substitute teachers')
                        ->helperText('Choose a qualified, conflict-free substitute for each class that needs coverage (leave blank for classes not being substituted).')
                        ->visible(fn (Get $get): bool => filled($get('original_faculty_user_id')))
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->columns(['default' => 1, 'md' => 12])
                        ->extraAttributes(['class' => 'tala-substitution-assignments-repeater'])
                        ->schema([
                            Hidden::make('section_id'),
                            Hidden::make('course_code'),
                            Hidden::make('course_title'),
                            Hidden::make('section_code'),
                            Hidden::make('schedule_slots'),
                            Hidden::make('location_label'),
                            Hidden::make('class_label'),
                            Placeholder::make('class_summary')
                                ->hiddenLabel()
                                ->columnSpan(['default' => 1, 'md' => 7])
                                ->content(function (Get $get): HtmlString {
                                    $code = trim((string) ($get('course_code') ?? ''));
                                    $title = trim((string) ($get('course_title') ?? ''));
                                    $sectionCode = trim((string) ($get('section_code') ?? ''));
                                    $slots = trim((string) ($get('schedule_slots') ?? ''));
                                    $location = trim((string) ($get('location_label') ?? ''));

                                    if ($code === '' && $sectionCode === '') {
                                        return new HtmlString(
                                            '<div class="text-sm font-semibold text-zinc-950 dark:text-white">'.e((string) ($get('class_label') ?? 'Class')).'</div>'
                                        );
                                    }

                                    $headline = $title !== '' ? "{$code} · {$title}" : $code;
                                    $metaParts = array_values(array_filter([$slots, $location], fn (string $v): bool => $v !== ''));
                                    $metaLine = implode(' · ', $metaParts);

                                    return new HtmlString(
                                        '<div class="space-y-1">'
                                        .'<div class="flex flex-wrap items-center gap-1.5">'
                                        .'<span class="text-sm font-semibold leading-snug text-zinc-950 dark:text-white">'.e($headline).'</span>'
                                        .($sectionCode !== ''
                                            ? '<span class="inline-flex items-center rounded-md border border-zinc-200 bg-zinc-50 px-1.5 py-0.5 text-[11px] font-semibold tabular-nums text-zinc-700 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300">'.e($sectionCode).'</span>'
                                            : '')
                                        .'</div>'
                                        .($metaLine !== ''
                                            ? '<p class="text-xs leading-normal tabular-nums text-zinc-600 dark:text-zinc-400">'.e($metaLine).'</p>'
                                            : '')
                                        .'</div>'
                                    );
                                }),
                            Select::make('substitute_faculty_user_id')
                                ->hiddenLabel()
                                ->placeholder('Keep original teacher')
                                ->native(true)
                                ->columnSpan(['default' => 1, 'md' => 5])
                                ->options(function (Get $get) use ($version): array {
                                    if (! $version instanceof PublishedTimetableVersion) {
                                        return [];
                                    }
                                    $sectionId = (int) ($get('section_id') ?? 0);
                                    $origId = (int) ($get('../../original_faculty_user_id') ?? 0);
                                    if ($sectionId <= 0 || $origId <= 0) {
                                        return [];
                                    }

                                    try {
                                        $starts = filled($get('../../starts_on')) ? CarbonImmutable::parse((string) $get('../../starts_on')) : null;
                                        $ends = filled($get('../../ends_on')) ? CarbonImmutable::parse((string) $get('../../ends_on')) : null;
                                    } catch (Throwable) {
                                        $starts = null;
                                        $ends = null;
                                    }

                                    return app(ManageFacultySubstitution::class)->availableSubstitutesForSection(
                                        $version,
                                        $sectionId,
                                        $origId,
                                        $starts,
                                        $ends,
                                    );
                                })
                                ->live(),
                            Placeholder::make('unavailable_substitutes_notice')
                                ->hiddenLabel()
                                ->columnSpanFull()
                                ->visible(function (Get $get) use ($version): bool {
                                    if (! $version instanceof PublishedTimetableVersion) {
                                        return false;
                                    }
                                    $sectionId = (int) ($get('section_id') ?? 0);
                                    $origId = (int) ($get('../../original_faculty_user_id') ?? 0);
                                    if ($sectionId <= 0 || $origId <= 0) {
                                        return false;
                                    }

                                    try {
                                        $starts = filled($get('../../starts_on')) ? CarbonImmutable::parse((string) $get('../../starts_on')) : null;
                                        $ends = filled($get('../../ends_on')) ? CarbonImmutable::parse((string) $get('../../ends_on')) : null;
                                    } catch (Throwable) {
                                        $starts = null;
                                        $ends = null;
                                    }

                                    return app(ManageFacultySubstitution::class)->unavailableSubstitutesForSection(
                                        $version,
                                        $sectionId,
                                        $origId,
                                        $starts,
                                        $ends,
                                    ) !== [];
                                })
                                ->content(function (Get $get) use ($version): HtmlString {
                                    if (! $version instanceof PublishedTimetableVersion) {
                                        return new HtmlString('');
                                    }
                                    $sectionId = (int) ($get('section_id') ?? 0);
                                    $origId = (int) ($get('../../original_faculty_user_id') ?? 0);
                                    if ($sectionId <= 0 || $origId <= 0) {
                                        return new HtmlString('');
                                    }

                                    try {
                                        $starts = filled($get('../../starts_on')) ? CarbonImmutable::parse((string) $get('../../starts_on')) : null;
                                        $ends = filled($get('../../ends_on')) ? CarbonImmutable::parse((string) $get('../../ends_on')) : null;
                                    } catch (Throwable) {
                                        $starts = null;
                                        $ends = null;
                                    }

                                    $unavailable = app(ManageFacultySubstitution::class)->unavailableSubstitutesForSection(
                                        $version,
                                        $sectionId,
                                        $origId,
                                        $starts,
                                        $ends,
                                    );

                                    if ($unavailable === []) {
                                        return new HtmlString('');
                                    }

                                    $visible = array_slice($unavailable, 0, 5);
                                    $remainingCount = count($unavailable) - count($visible);
                                    $items = collect($visible)
                                        ->map(fn (array $entry): string => '<li><span class="font-medium">'.e($entry['teacher_name']).'</span> — '.e($entry['reason']).'</li>')
                                        ->implode('');
                                    $moreNote = $remainingCount > 0
                                        ? '<li class="text-amber-800/80 dark:text-amber-300/80">+'.e((string) $remainingCount).' more qualified '.e(Str::plural('teacher', $remainingCount)).' unavailable due to schedule conflicts.</li>'
                                        : '';

                                    return new HtmlString(
                                        '<div class="rounded-md border border-amber-200/80 bg-amber-50/70 px-2.5 py-1.5 text-xs text-amber-950 dark:border-amber-500/25 dark:bg-amber-500/10 dark:text-amber-200">'
                                        .'<p class="font-semibold">Unavailable qualified '.e(Str::plural('teacher', count($unavailable))).':</p>'
                                        .'<ul class="mt-0.5 space-y-0.5">'.$items.$moreNote.'</ul>'
                                        .'</div>'
                                    );
                                }),
                        ]),
                    Placeholder::make('overload_warning_banner')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $this->substitutionOverloadWarnings($version, $get) !== [])
                        ->content(function (Get $get) use ($version): HtmlString {
                            $warnings = $this->substitutionOverloadWarnings($version, $get);

                            return new HtmlString(
                                '<div class="tala-revision-status is-blocked" role="status">'
                                .'<strong>Temporary teaching load warning (CHED 24-unit cap)</strong>'
                                .'<span>'.e(implode(' ', $warnings)).'</span>'
                                .'</div>',
                            );
                        }),
                    Checkbox::make('confirm_overload')
                        ->label('Confirm temporary overload for short-term relief coverage')
                        ->helperText('Required only when a substitute temporarily exceeds their term unit cap during these dates.')
                        ->visible(fn (Get $get): bool => $this->substitutionOverloadWarnings($version, $get) !== [])
                        ->default(false),
                    Radio::make('access_mode')
                        ->label('Class list & grade access')
                        ->options(FacultySubstitution::accessModeOptions())
                        ->descriptions(FacultySubstitution::accessModeDescriptions())
                        ->default(FacultySubstitution::AccessModeCoverageOnly)
                        ->required()
                        ->live(),
                    Placeholder::make('delegate_grades_impact_warning')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $get('access_mode') === FacultySubstitution::AccessModeDelegateGrades)
                        ->content(function (Get $get): HtmlString {
                            $rows = collect($get('assignments') ?? [])
                                ->filter(fn (mixed $row): bool => is_array($row) && filled($row['section_id'] ?? null));
                            $selectedRows = $rows->filter(fn (array $row): bool => filled($row['substitute_faculty_user_id'] ?? null));
                            $targetRows = $selectedRows->isNotEmpty() ? $selectedRows : $rows;
                            $sectionIds = $targetRows
                                ->map(fn (array $row): int => (int) $row['section_id'])
                                ->values()
                                ->all();

                            $impact = app(ManageFacultySubstitution::class)->gradeDelegationImpactForSections($sectionIds);

                            if ($impact['submitted_unreleased'] !== []) {
                                $labels = collect($impact['submitted_unreleased'])->pluck('label')->implode(', ');

                                return new HtmlString(
                                    '<div class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 dark:border-amber-500/35 dark:bg-amber-500/10 dark:text-amber-200" role="status">'
                                    .'<p class="font-semibold">Submitted grade roster warning</p>'
                                    .'<p class="mt-0.5">Delegating grade encoding for <strong>'.e($labels).'</strong> will invalidate the current un-released submission and return the roster to <strong>Draft</strong> so the substitute can review and resubmit. Existing grade entries are preserved.</p>'
                                    .'</div>'
                                );
                            }

                            return new HtmlString(
                                '<div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3.5 py-2.5 text-xs text-zinc-700 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300">'
                                .'<p class="font-semibold text-zinc-900 dark:text-white">Single designated submitter</p>'
                                .'<p class="mt-0.5">Transfers sole designated grade-encoding ownership to the substitute via official teaching assignment. When coverage ends early, you can return designated ownership to the original professor from <strong>End now</strong>.</p>'
                                .'</div>'
                            );
                        }),
                ];
            })
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $this->canReviseOfficialSchedule(), 403);
                $version = $this->currentPublishedVersionForTerm();
                if (! $version instanceof PublishedTimetableVersion) {
                    throw ValidationException::withMessages(['version' => 'No active published timetable version found.']);
                }

                $assignments = collect($data['assignments'] ?? [])
                    ->filter(fn (mixed $row): bool => is_array($row) && filled($row['section_id'] ?? null) && filled($row['substitute_faculty_user_id'] ?? null))
                    ->map(fn (array $row): array => [
                        'section_id' => (int) $row['section_id'],
                        'substitute_faculty_user_id' => (int) $row['substitute_faculty_user_id'],
                    ])
                    ->values()
                    ->all();

                $accessMode = filled($data['access_mode'] ?? null)
                    ? (string) $data['access_mode']
                    : ((bool) ($data['add_co_faculty'] ?? false)
                        ? FacultySubstitution::AccessModeCoFaculty
                        : FacultySubstitution::AccessModeCoverageOnly);

                $created = app(ManageFacultySubstitution::class)->createBatch(
                    version: $version,
                    actor: $actor,
                    originalFacultyId: (int) ($data['original_faculty_user_id'] ?? 0),
                    startsOn: CarbonImmutable::parse((string) ($data['starts_on'] ?? now()->toDateString())),
                    endsOn: CarbonImmutable::parse((string) ($data['ends_on'] ?? now()->toDateString())),
                    reason: (string) ($data['reason'] ?? ''),
                    sectionSubstitutes: $assignments,
                    confirmOverload: (bool) ($data['confirm_overload'] ?? false),
                    accessMode: $accessMode,
                );

                $this->dispatch('close-modal', id: 'timetable-substitutions');

                $accessSummary = match ($accessMode) {
                    FacultySubstitution::AccessModeDelegateGrades => ' Sole designated grade-encoding ownership was delegated to the substitute.',
                    FacultySubstitution::AccessModeCoFaculty => ' Temporary read-only class list access (co-faculty) was granted.',
                    default => '',
                };

                Notification::make()
                    ->title('Temporary substitution recorded')
                    ->body($created->count().' '.Str::plural('class', $created->count()).' covered.'.$accessSummary.' Affected teachers and enrolled students have been notified.')
                    ->success()
                    ->send();
            });
    }

    public function endFacultySubstitutionAction(): Action
    {
        return Action::make('endFacultySubstitution')
            ->label('End now')
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('warning')
            ->size('xs')
            ->modalHeading('End temporary substitution now?')
            ->modalDescription('The original professor will immediately resume teaching this class on the official schedule, and affected teachers and students will be notified.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('End substitution now')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (): bool => $this->canReviseOfficialSchedule())
            ->fillForm(function (array $arguments): array {
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $sub = $subId > 0 ? FacultySubstitution::query()->find($subId) : null;

                if (! $sub instanceof FacultySubstitution || ! $sub->hasDelegatedGradeEncoding()) {
                    return [
                        'restore_original_grade_owner' => false,
                    ];
                }

                $service = app(ManageFacultySubstitution::class);
                $isStillDesignated = $service->isSubstituteCurrentlyDesignated($sub);
                if (! $isStillDesignated) {
                    return [
                        'restore_original_grade_owner' => false,
                    ];
                }

                $impact = $service->gradeDelegationImpactForSections([(int) $sub->section_id]);

                return [
                    'restore_original_grade_owner' => $impact['submitted_unreleased'] === [],
                ];
            })
            ->schema(function (array $arguments): array {
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $sub = $subId > 0
                    ? FacultySubstitution::query()
                        ->with(['section.courseRevision.course', 'originalFaculty:id,name', 'substituteFaculty:id,name'])
                        ->find($subId)
                    : null;

                if (! $sub instanceof FacultySubstitution) {
                    return [];
                }

                $service = app(ManageFacultySubstitution::class);
                $origName = $sub->originalFaculty instanceof User ? (string) $sub->originalFaculty->name : 'Original professor';
                $subName = $sub->substituteFaculty instanceof User ? (string) $sub->substituteFaculty->name : 'Substitute professor';
                $sectionCode = $sub->section instanceof Section ? (string) $sub->section->code : '#'.$sub->section_id;
                $canRestoreGradeOwner = $sub->hasDelegatedGradeEncoding() && $service->isSubstituteCurrentlyDesignated($sub);
                $impact = $canRestoreGradeOwner
                    ? $service->gradeDelegationImpactForSections([(int) $sub->section_id])
                    : ['submitted_unreleased' => [], 'released' => []];
                $hasSubmittedUnreleased = $impact['submitted_unreleased'] !== [];
                $hasReleased = $impact['released'] !== [];

                $fields = [
                    Placeholder::make('end_substitution_summary')
                        ->hiddenLabel()
                        ->content(function () use ($sub, $origName, $subName, $sectionCode): HtmlString {
                            $coFacultyNote = $sub->hasCoFacultyAccess()
                                ? '<p class="mt-1 text-zinc-600 dark:text-zinc-300">Temporary read-only co-faculty class list access granted by this substitution will be automatically revoked.</p>'
                                : '';

                            return new HtmlString(
                                '<div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3.5 py-2.5 text-xs dark:border-white/10 dark:bg-white/5">'
                                .'<p class="font-semibold text-zinc-950 dark:text-white">'.e($sectionCode).' · '.e($sub->dateRangeLabel()).'</p>'
                                .'<p class="mt-0.5 text-zinc-600 dark:text-zinc-300">Original: <strong>'.e($origName).'</strong> · Substitute: <strong>'.e($subName).'</strong></p>'
                                .'<p class="mt-0.5 text-zinc-600 dark:text-zinc-300">Access mode: <strong>'.e($sub->accessModeLabel()).'</strong></p>'
                                .$coFacultyNote
                                .'</div>'
                            );
                        }),
                ];

                if ($canRestoreGradeOwner) {
                    if ($hasSubmittedUnreleased) {
                        $fields[] = Placeholder::make('end_submitted_roster_warning')
                            ->hiddenLabel()
                            ->content(new HtmlString(
                                '<div class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 dark:border-amber-500/35 dark:bg-amber-500/10 dark:text-amber-200" role="status">'
                                .'<p class="font-semibold">Submitted grade roster warning</p>'
                                .'<p class="mt-0.5">This class has a submitted, un-released grade roster. Returning designated grade submission to <strong>'.e($origName).'</strong> will invalidate the current submission and return the roster to <strong>Draft</strong> for review and resubmission (saved grade entries are preserved). Leave unchecked to keep the submission ready for Registrar release.</p>'
                                .'</div>'
                            ));
                    }

                    $fields[] = Checkbox::make('restore_original_grade_owner')
                        ->label("Return designated grade-encoding ownership to {$origName}")
                        ->helperText($hasSubmittedUnreleased
                            ? 'Unchecked by default to protect the submitted un-released roster. Check only if you want to return the roster to Draft under the original professor.'
                            : ($hasReleased
                                ? 'Released grades stay intact; returning ownership lets the original professor handle future INC completions or grade-change requests.'
                                : 'Transfers sole designated grade submission back to the original professor via official teaching assignment. Saved draft grades are preserved.'))
                        ->default(! $hasSubmittedUnreleased);
                }

                return $fields;
            })
            ->action(function (array $data, array $arguments): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $this->canReviseOfficialSchedule(), 403);
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $substitution = FacultySubstitution::query()->findOrFail($subId);
                $restoreOriginalGradeOwner = (bool) ($data['restore_original_grade_owner'] ?? false);

                app(ManageFacultySubstitution::class)->endEarly(
                    substitution: $substitution,
                    actor: $actor,
                    restoreOriginalGradeOwner: $restoreOriginalGradeOwner,
                );

                $body = 'The original professor has resumed teaching this class.';
                if ($substitution->hasDelegatedGradeEncoding()) {
                    $body .= $restoreOriginalGradeOwner
                        ? ' Designated grade-encoding ownership was returned to the original professor.'
                        : ' Designated grade-encoding ownership remains with the substitute until reassigned.';
                }
                $body .= ' Affected teachers and students were notified.';

                Notification::make()
                    ->title('Substitution ended early')
                    ->body($body)
                    ->success()
                    ->send();
            });
    }

    public function replaceFacultySubstitutionAction(): Action
    {
        return Action::make('replaceFacultySubstitution')
            ->label('Replace')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->size('xs')
            ->modalHeading('Replace temporary substitute')
            ->modalDescription('Assign a different qualified, conflict-free substitute for the remaining coverage window. The previous substitution record is preserved in history.')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save replacement')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (): bool => $this->canReviseOfficialSchedule() && $this->currentPublishedVersionForTerm() instanceof PublishedTimetableVersion)
            ->fillForm(function (array $arguments): array {
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $sub = $subId > 0 ? FacultySubstitution::query()->find($subId) : null;
                $defaultMode = $sub instanceof FacultySubstitution
                    ? $sub->resolvedAccessMode()
                    : FacultySubstitution::AccessModeCoverageOnly;

                $defaultRestore = false;
                if ($sub instanceof FacultySubstitution && $sub->hasDelegatedGradeEncoding()) {
                    $service = app(ManageFacultySubstitution::class);
                    if ($service->isSubstituteCurrentlyDesignated($sub)) {
                        $impact = $service->gradeDelegationImpactForSections([(int) $sub->section_id]);
                        $defaultRestore = $impact['submitted_unreleased'] === [];
                    }
                }

                return [
                    'substitution_id' => $subId,
                    'substitute_faculty_user_id' => null,
                    'reason' => '',
                    'confirm_overload' => false,
                    'access_mode' => $defaultMode,
                    'restore_original_grade_owner' => $defaultRestore,
                ];
            })
            ->schema(function (array $arguments): array {
                $version = $this->currentPublishedVersionForTerm();
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $sub = $subId > 0
                    ? FacultySubstitution::query()->with(['section.courseRevision.course', 'originalFaculty:id,name', 'substituteFaculty:id,name'])->find($subId)
                    : null;

                $service = app(ManageFacultySubstitution::class);
                $previousSubHoldsDesignated = $sub instanceof FacultySubstitution
                    && $sub->hasDelegatedGradeEncoding()
                    && $service->isSubstituteCurrentlyDesignated($sub);
                $gradeImpact = $sub instanceof FacultySubstitution
                    ? $service->gradeDelegationImpactForSections([(int) $sub->section_id])
                    : ['submitted_unreleased' => [], 'released' => []];
                $hasSubmittedUnreleased = $gradeImpact['submitted_unreleased'] !== [];

                return [
                    Hidden::make('substitution_id'),
                    Placeholder::make('current_substitution_summary')
                        ->hiddenLabel()
                        ->content(function () use ($sub): HtmlString {
                            if (! $sub instanceof FacultySubstitution) {
                                return new HtmlString('<p class="text-sm text-zinc-500">Selected substitution could not be loaded.</p>');
                            }

                            $origName = $sub->originalFaculty instanceof User ? (string) $sub->originalFaculty->name : 'Original professor';
                            $currSubName = $sub->substituteFaculty instanceof User ? (string) $sub->substituteFaculty->name : 'Current substitute';
                            $sectionCode = $sub->section instanceof Section ? (string) $sub->section->code : '#'.$sub->section_id;

                            return new HtmlString(
                                '<div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3.5 py-2.5 text-xs dark:border-white/10 dark:bg-white/5">'
                                .'<p class="font-semibold text-zinc-950 dark:text-white">'.e($sectionCode).' · '.e($sub->dateRangeLabel()).'</p>'
                                .'<p class="mt-0.5 text-zinc-600 dark:text-zinc-300">Original: <strong>'.e($origName).'</strong> · Current substitute: <strong>'.e($currSubName).'</strong></p>'
                                .'<p class="mt-0.5 text-zinc-600 dark:text-zinc-300">Current access: <strong>'.e($sub->accessModeLabel()).'</strong></p>'
                                .'</div>'
                            );
                        }),
                    Select::make('substitute_faculty_user_id')
                        ->label('New substitute teacher')
                        ->placeholder('Select qualified substitute…')
                        ->native(true)
                        ->required()
                        ->live()
                        ->options(function () use ($version, $sub): array {
                            if (! $version instanceof PublishedTimetableVersion || ! $sub instanceof FacultySubstitution) {
                                return [];
                            }

                            return app(ManageFacultySubstitution::class)->availableSubstitutesForSection(
                                version: $version,
                                sectionId: (int) $sub->section_id,
                                originalFacultyId: (int) $sub->original_faculty_user_id,
                                startsOn: $sub->starts_on,
                                endsOn: $sub->ends_on,
                                excludeSubstitutionId: (int) $sub->id,
                                excludeFacultyId: (int) $sub->substitute_faculty_user_id,
                            );
                        }),
                    Placeholder::make('replace_unavailable_substitutes_notice')
                        ->hiddenLabel()
                        ->visible(function () use ($version, $sub): bool {
                            if (! $version instanceof PublishedTimetableVersion || ! $sub instanceof FacultySubstitution) {
                                return false;
                            }

                            return app(ManageFacultySubstitution::class)->unavailableSubstitutesForSection(
                                version: $version,
                                sectionId: (int) $sub->section_id,
                                originalFacultyId: (int) $sub->original_faculty_user_id,
                                startsOn: $sub->starts_on,
                                endsOn: $sub->ends_on,
                                excludeSubstitutionId: (int) $sub->id,
                                excludeFacultyId: (int) $sub->substitute_faculty_user_id,
                            ) !== [];
                        })
                        ->content(function () use ($version, $sub): HtmlString {
                            if (! $version instanceof PublishedTimetableVersion || ! $sub instanceof FacultySubstitution) {
                                return new HtmlString('');
                            }

                            $unavailable = app(ManageFacultySubstitution::class)->unavailableSubstitutesForSection(
                                version: $version,
                                sectionId: (int) $sub->section_id,
                                originalFacultyId: (int) $sub->original_faculty_user_id,
                                startsOn: $sub->starts_on,
                                endsOn: $sub->ends_on,
                                excludeSubstitutionId: (int) $sub->id,
                                excludeFacultyId: (int) $sub->substitute_faculty_user_id,
                            );

                            if ($unavailable === []) {
                                return new HtmlString('');
                            }

                            $visible = array_slice($unavailable, 0, 5);
                            $remainingCount = count($unavailable) - count($visible);
                            $items = collect($visible)
                                ->map(fn (array $entry): string => '<li><span class="font-medium">'.e($entry['teacher_name']).'</span> — '.e($entry['reason']).'</li>')
                                ->implode('');
                            $moreNote = $remainingCount > 0
                                ? '<li class="text-amber-800/80 dark:text-amber-300/80">+'.e((string) $remainingCount).' more qualified '.e(Str::plural('teacher', $remainingCount)).' unavailable due to schedule conflicts.</li>'
                                : '';

                            return new HtmlString(
                                '<div class="rounded-md border border-amber-200/80 bg-amber-50/70 px-2.5 py-1.5 text-xs text-amber-950 dark:border-amber-500/25 dark:bg-amber-500/10 dark:text-amber-200">'
                                .'<p class="font-semibold">Unavailable qualified '.e(Str::plural('teacher', count($unavailable))).':</p>'
                                .'<ul class="mt-0.5 space-y-0.5">'.$items.$moreNote.'</ul>'
                                .'</div>'
                            );
                        }),
                    Placeholder::make('replace_overload_warning')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $this->replaceSubstitutionOverloadWarnings($version, $sub, $get) !== [])
                        ->content(function (Get $get) use ($version, $sub): HtmlString {
                            $warnings = $this->replaceSubstitutionOverloadWarnings($version, $sub, $get);

                            return new HtmlString(
                                '<div class="tala-revision-status is-blocked" role="status">'
                                .'<strong>Temporary teaching load warning (CHED 24-unit cap)</strong>'
                                .'<span>'.e(implode(' ', $warnings)).'</span>'
                                .'</div>'
                            );
                        }),
                    Checkbox::make('confirm_overload')
                        ->label('Confirm temporary overload for short-term relief coverage')
                        ->visible(fn (Get $get): bool => $this->replaceSubstitutionOverloadWarnings($version, $sub, $get) !== [])
                        ->default(false),
                    TextInput::make('reason')
                        ->label('Reason for replacement')
                        ->placeholder('e.g., Previous substitute became unavailable')
                        ->maxLength(500)
                        ->required(),
                    Radio::make('access_mode')
                        ->label('Class list & grade access')
                        ->options(FacultySubstitution::accessModeOptions())
                        ->descriptions(FacultySubstitution::accessModeDescriptions())
                        ->default($sub instanceof FacultySubstitution ? $sub->resolvedAccessMode() : FacultySubstitution::AccessModeCoverageOnly)
                        ->required()
                        ->live(),
                    Placeholder::make('replace_delegate_grades_warning')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $get('access_mode') === FacultySubstitution::AccessModeDelegateGrades)
                        ->content(function () use ($hasSubmittedUnreleased): HtmlString {
                            if ($hasSubmittedUnreleased) {
                                return new HtmlString(
                                    '<div class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 dark:border-amber-500/35 dark:bg-amber-500/10 dark:text-amber-200" role="status">'
                                    .'<p class="font-semibold">Submitted grade roster warning</p>'
                                    .'<p class="mt-0.5">Transferring designated grade encoding to the replacement substitute will invalidate the current un-released submission and return the roster to <strong>Draft</strong> for review and resubmission. Existing grade entries are preserved.</p>'
                                    .'</div>'
                                );
                            }

                            return new HtmlString(
                                '<div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3.5 py-2.5 text-xs text-zinc-700 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300">'
                                .'<p class="font-semibold text-zinc-900 dark:text-white">Single designated submitter</p>'
                                .'<p class="mt-0.5">The replacement substitute becomes the sole designated grading faculty for this class via official teaching assignment.</p>'
                                .'</div>'
                            );
                        }),
                    Placeholder::make('replace_previous_delegation_warning')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $previousSubHoldsDesignated && $hasSubmittedUnreleased && $get('access_mode') !== FacultySubstitution::AccessModeDelegateGrades)
                        ->content(function () use ($sub): HtmlString {
                            $origName = $sub instanceof FacultySubstitution && $sub->originalFaculty instanceof User
                                ? (string) $sub->originalFaculty->name
                                : 'the original professor';

                            return new HtmlString(
                                '<div class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 dark:border-amber-500/35 dark:bg-amber-500/10 dark:text-amber-200" role="status">'
                                .'<p class="font-semibold">Submitted grade roster warning</p>'
                                .'<p class="mt-0.5">The outgoing substitute holds designated grading ownership on a submitted, un-released roster. Returning ownership to <strong>'.e($origName).'</strong> will return the roster to <strong>Draft</strong>.</p>'
                                .'</div>'
                            );
                        }),
                    Checkbox::make('restore_original_grade_owner')
                        ->label(function () use ($sub): string {
                            $origName = $sub instanceof FacultySubstitution && $sub->originalFaculty instanceof User
                                ? (string) $sub->originalFaculty->name
                                : 'the original professor';

                            return "Return designated grade-encoding ownership to {$origName}";
                        })
                        ->helperText($hasSubmittedUnreleased
                            ? 'Unchecked by default to protect the submitted un-released roster.'
                            : 'The outgoing substitute currently holds delegated grade encoding. Check to return sole designated ownership to the original professor.')
                        ->visible(fn (Get $get): bool => $previousSubHoldsDesignated && $get('access_mode') !== FacultySubstitution::AccessModeDelegateGrades)
                        ->default(! $hasSubmittedUnreleased),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $this->canReviseOfficialSchedule(), 403);
                $version = $this->currentPublishedVersionForTerm();
                if (! $version instanceof PublishedTimetableVersion) {
                    throw ValidationException::withMessages(['version' => 'No active published timetable version found.']);
                }

                $subId = (int) ($data['substitution_id'] ?? $arguments['substitutionId'] ?? 0);
                $substitution = FacultySubstitution::query()->findOrFail($subId);

                $accessMode = filled($data['access_mode'] ?? null)
                    ? (string) $data['access_mode']
                    : ((bool) ($data['add_co_faculty'] ?? false)
                        ? FacultySubstitution::AccessModeCoFaculty
                        : FacultySubstitution::AccessModeCoverageOnly);

                app(ManageFacultySubstitution::class)->replace(
                    substitution: $substitution,
                    version: $version,
                    actor: $actor,
                    newSubstituteFacultyId: (int) ($data['substitute_faculty_user_id'] ?? 0),
                    reason: (string) ($data['reason'] ?? ''),
                    confirmOverload: (bool) ($data['confirm_overload'] ?? false),
                    accessMode: $accessMode,
                    restoreOriginalGradeOwner: (bool) ($data['restore_original_grade_owner'] ?? false),
                );

                Notification::make()
                    ->title('Substitute replaced')
                    ->body('Replacement substitute recorded. Affected teachers and enrolled students were notified.')
                    ->success()
                    ->send();
            });
    }

    public function convertSubstitutionToTakeoverAction(): Action
    {
        return Action::make('convertSubstitutionToTakeover')
            ->label('Make permanent')
            ->icon(Heroicon::OutlinedArrowRightCircle)
            ->color('primary')
            ->size('xs')
            ->modalHeading('Convert temporary substitution to permanent takeover')
            ->modalDescription('Publishes an official timetable revision permanently reassigning this class to the current substitute, transferring designated grade-roster ownership, and closing the temporary substitution.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Convert to permanent takeover')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (): bool => $this->canReviseOfficialSchedule() && $this->currentPublishedVersionForTerm() instanceof PublishedTimetableVersion)
            ->fillForm(fn (array $arguments): array => [
                'substitution_id' => (int) ($arguments['substitutionId'] ?? 0),
                'reason' => '',
            ])
            ->schema(function (array $arguments): array {
                $subId = (int) ($arguments['substitutionId'] ?? 0);
                $sub = $subId > 0
                    ? FacultySubstitution::query()->with(['section', 'originalFaculty:id,name', 'substituteFaculty:id,name'])->find($subId)
                    : null;

                return [
                    Hidden::make('substitution_id'),
                    Placeholder::make('takeover_summary')
                        ->hiddenLabel()
                        ->content(function () use ($sub): HtmlString {
                            if (! $sub instanceof FacultySubstitution) {
                                return new HtmlString('<p class="text-sm text-zinc-500">Selected substitution could not be loaded.</p>');
                            }

                            $origName = $sub->originalFaculty instanceof User ? (string) $sub->originalFaculty->name : 'Original professor';
                            $subName = $sub->substituteFaculty instanceof User ? (string) $sub->substituteFaculty->name : 'Substitute professor';
                            $sectionCode = $sub->section instanceof Section ? (string) $sub->section->code : '#'.$sub->section_id;

                            return new HtmlString(
                                '<div class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">'
                                .'<p class="font-semibold">'.e($sectionCode).' · '.e($origName).' &rarr; '.e($subName).'</p>'
                                .'<p class="mt-0.5">This creates a new immutable published timetable version and transfers designated grade-submission ownership to <strong>'.e($subName).'</strong>.</p>'
                                .'</div>'
                            );
                        }),
                    Textarea::make('reason')
                        ->label('Approved operational reason')
                        ->placeholder('e.g., Original professor on extended leave for remainder of term — approved by Academic Head')
                        ->rows(3)
                        ->maxLength(2000)
                        ->required(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $this->canReviseOfficialSchedule(), 403);
                $run = $this->officialPublishedRun();
                if (! $run instanceof ScheduleGenerationRun) {
                    throw ValidationException::withMessages(['run' => 'No active published schedule run was found for this term.']);
                }

                $subId = (int) ($data['substitution_id'] ?? $arguments['substitutionId'] ?? 0);
                $substitution = FacultySubstitution::query()->findOrFail($subId);

                if ($substitution->status !== FacultySubstitution::StatusActive) {
                    throw ValidationException::withMessages(['status' => 'Only active or upcoming substitutions can be converted to permanent takeover.']);
                }

                $meetingIds = SectionMeeting::query()
                    ->where('schedule_run_id', $run->id)
                    ->where('state', SectionMeeting::StateActive)
                    ->whereHas('schedulingDemand.sectionDeliveryGroup', fn ($query) => $query->where('section_id', $substitution->section_id))
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();

                if ($meetingIds === []) {
                    throw ValidationException::withMessages(['section_meetings' => 'No active published meetings were found for this class.']);
                }

                $changes = array_map(fn (int $meetingId): array => [
                    'section_meeting_id' => $meetingId,
                    'faculty_user_id' => (int) $substitution->substitute_faculty_user_id,
                ], $meetingIds);

                try {
                    app(PublishedScheduleRevisionService::class)->revise(
                        run: $run,
                        actor: $actor,
                        changeType: ScheduleRevisionEvent::ChangeFacultyReassignment,
                        changes: $changes,
                        reason: (string) ($data['reason'] ?? ''),
                        reassignmentScope: PublishedScheduleRevisionForm::ScopePermanentTakeover,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Permanent takeover blocked')
                        ->body($this->revisionValidationMessage($exception))
                        ->danger()
                        ->persistent()
                        ->send();

                    throw $exception;
                }

                Notification::make()
                    ->title('Converted to permanent takeover')
                    ->body('Official timetable revised, grade-roster ownership transferred, and temporary substitution closed.')
                    ->success()
                    ->send();
            });
    }

    /** @return list<string> */
    private function replaceSubstitutionOverloadWarnings(?PublishedTimetableVersion $version, ?FacultySubstitution $sub, Get $get): array
    {
        if (! $version instanceof PublishedTimetableVersion || ! $sub instanceof FacultySubstitution) {
            return [];
        }

        $newSubId = (int) ($get('substitute_faculty_user_id') ?? 0);
        if ($newSubId <= 0) {
            return [];
        }

        $term = $this->selectedTerm();

        $overlapping = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->whereKeyNot($sub->id)
            ->overlappingRange($sub->starts_on, $sub->ends_on)
            ->get();

        return app(ManageFacultySubstitution::class)->projectedOverloadWarnings(
            version: $version,
            term: $term,
            batchSectionsBySubstitute: [$newSubId => [(int) $sub->section_id]],
            overlappingSubstitutions: $overlapping,
        );
    }

    private function currentPublishedVersionForTerm(): ?PublishedTimetableVersion
    {
        if ($this->termId === null) {
            return null;
        }

        return PublishedTimetableVersion::query()
            ->where('term_id', $this->termId)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->first();
    }

    /** @return array<int, string> */
    private function publishedFacultyOptionsForVersion(PublishedTimetableVersion $version): array
    {
        $facultyIds = PublishedTimetableMeeting::query()
            ->where('published_timetable_version_id', $version->id)
            ->whereNotNull('faculty_user_id')
            ->distinct()
            ->pluck('faculty_user_id');

        return User::query()
            ->whereKey($facultyIds)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return list<array{section_id: int, class_label: string, substitute_faculty_user_id: null}>
     */
    private function publishedClassesForFacultyInVersion(PublishedTimetableVersion $version, int $facultyId): array
    {
        $meetings = PublishedTimetableMeeting::query()
            ->where('published_timetable_version_id', $version->id)
            ->where('faculty_user_id', $facultyId)
            ->with([
                'room',
                'classOffering.courseRevision.course',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
            ])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->get();

        return $meetings
            ->groupBy('section_id')
            ->map(function (Collection $group, mixed $sectionId): array {
                /** @var PublishedTimetableMeeting $first */
                $first = $group->first();
                $spec = $first->schedulingDemand?->courseComponent?->courseSpecification;
                if (! $spec instanceof CourseSpecification) {
                    $spec = $first->classOffering?->courseRevision;
                }
                if (! $spec instanceof CourseSpecification) {
                    $spec = $first->schedulingDemand?->termOffering?->courseSpecification();
                }
                $course = $spec?->course;
                $code = $course instanceof Course ? (string) $course->code : 'Subject';
                $title = $spec instanceof CourseSpecification ? trim((string) $spec->title) : '';
                $classOffering = $first->classOffering;
                $sectionCode = $classOffering instanceof Section ? (string) $classOffering->code : '#'.$sectionId;
                $slots = $group->map(function (PublishedTimetableMeeting $m): string {
                    $day = substr(SectionMeeting::dayOptions()[(int) $m->day_of_week] ?? 'Day', 0, 3);
                    $start = CarbonImmutable::parse((string) $m->starts_at)->format('g:i A');
                    $end = CarbonImmutable::parse((string) $m->ends_at)->format('g:i A');

                    return "{$day} · {$start}–{$end}";
                })->implode(', ');

                $roomCode = $first->room instanceof Room ? trim((string) $first->room->code) : '';
                $locationLabel = $first->modality === TermOffering::ModalityOnline
                    ? 'Online'
                    : ($roomCode !== '' ? $roomCode : trim((string) ($first->location_label ?? 'Face-to-face')));

                $subjectPart = $title !== '' ? "{$code} · {$title}" : $code;

                return [
                    'section_id' => (int) $sectionId,
                    'course_code' => $code,
                    'course_title' => $title,
                    'section_code' => $sectionCode,
                    'schedule_slots' => $slots,
                    'location_label' => $locationLabel,
                    'class_label' => "{$subjectPart} ({$sectionCode}) — {$slots}",
                    'substitute_faculty_user_id' => null,
                ];
            })
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function substitutionOverloadWarnings(?PublishedTimetableVersion $version, Get $get): array
    {
        if (! $version instanceof PublishedTimetableVersion) {
            return [];
        }

        $term = $this->selectedTerm();

        $batch = [];
        foreach ((array) ($get('assignments') ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $secId = (int) ($row['section_id'] ?? 0);
            $subId = (int) ($row['substitute_faculty_user_id'] ?? 0);
            if ($secId > 0 && $subId > 0) {
                $batch[$subId][] = $secId;
            }
        }

        if ($batch === []) {
            return [];
        }

        $starts = filled($get('starts_on')) ? CarbonImmutable::parse((string) $get('starts_on')) : CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $ends = filled($get('ends_on')) ? CarbonImmutable::parse((string) $get('ends_on')) : $starts;
        $overlapping = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->overlappingRange($starts, $ends)
            ->get();

        return app(ManageFacultySubstitution::class)->projectedOverloadWarnings($version, $term, $batch, $overlapping);
    }

    public function revisePublishedScheduleAction(): Action
    {
        return $this->publishedRevisionAction(false);
    }

    public function cancelPublishedClassAction(): Action
    {
        return $this->publishedRevisionAction(true);
    }

    private function publishedRevisionAction(bool $cancelClass): Action
    {
        $action = Action::make($cancelClass ? 'cancelPublishedClass' : 'revisePublishedSchedule')
            ->label($cancelClass ? 'Cancel class' : 'Revise official schedule')
            ->icon($cancelClass ? Heroicon::OutlinedXCircle : Heroicon::OutlinedPencilSquare)
            ->color($cancelClass ? 'danger' : 'primary')
            ->modalHeading($cancelClass ? 'Cancel a class' : 'Revise official schedule')
            ->modalDescription($cancelClass
                ? 'Cancels the whole class and all its official meetings. Affected student registrations must be resolved before publication; earlier versions stay in history.'
                : 'Update a live class without regenerating the whole term. TALA checks conflicts and notifies affected teachers and students.')
            ->modalSubmitActionLabel($cancelClass ? 'Cancel class' : 'Publish revision')
            ->modalSubmitAction(fn (Action $action): Action => $action->color($cancelClass ? 'danger' : 'primary'))
            ->modalWidth($cancelClass ? Width::TwoExtraLarge : Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->fillForm(fn (array $arguments): array => [
                ...$this->officialRevisionTarget($arguments, $cancelClass),
                'change_type' => $cancelClass ? ScheduleRevisionEvent::ChangeSectionCancellation : null,
                'replacement_room_id' => null,
                'replacement_faculty_user_id' => null,
                'day_of_week' => null,
                'starts_at' => null,
                'ends_at' => null,
                'reason' => null,
                'authority_reference' => null,
            ])
            ->visible(fn (): bool => $this->canReviseOfficialSchedule())
            ->action(function (array $data) use ($cancelClass): void {
                $actor = auth()->user();
                if (! $actor instanceof User || ! $this->canReviseOfficialSchedule()) {
                    abort(403);
                }

                $run = $this->officialPublishedRun();
                abort_unless($run instanceof ScheduleGenerationRun, 404);

                $changeType = $cancelClass ? ScheduleRevisionEvent::ChangeSectionCancellation : (string) ($data['change_type'] ?? '');
                $reason = (string) ($data['reason'] ?? '');

                if (! $cancelClass && $changeType === ScheduleRevisionEvent::ChangeSectionCancellation) {
                    throw ValidationException::withMessages(['change_type' => 'Use Cancel class to cancel the whole class and its meetings.']);
                }

                try {
                    $events = $changeType === ScheduleRevisionEvent::ChangeSectionCancellation
                        ? app(PublishedScheduleRevisionService::class)->cancelSection(
                            $run,
                            PublishedScheduleRevisionForm::section($run, $data),
                            $actor,
                            $reason,
                            (string) ($data['authority_reference'] ?? ''),
                        )
                        : app(PublishedScheduleRevisionService::class)->revise(
                            $run,
                            $actor,
                            $changeType,
                            PublishedScheduleRevisionForm::changes($run, $data),
                            $reason,
                            (string) ($data['authority_reference'] ?? ''),
                            expandTeacherAvailability: (bool) ($data['expand_availability'] ?? false),
                        );

                    $latestVersion = PublishedTimetableVersion::query()
                        ->where('term_id', $run->term_id)
                        ->where('state', PublishedTimetableVersion::StatePublished)
                        ->latest('version')
                        ->first();
                    if ($latestVersion instanceof PublishedTimetableVersion) {
                        $this->selectedVersionId = $latestVersion->id;
                    }
                    $this->timetableState = 'official';
                    $this->meetingId = null;
                    $this->meetingIds = null;
                    $this->meetingDetailsViewData = [];
                    $this->resetTable();

                    Notification::make()
                        ->title('Official timetable updated')
                        ->body($latestVersion instanceof PublishedTimetableVersion
                            ? "Official timetable updated (Rev {$latestVersion->version}). Affected teachers and students will be notified."
                            : 'Official timetable updated. Affected teachers and students will be notified.')
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    if ($this->isPendingImpactReviewBlock($exception)) {
                        $this->notifyPendingImpactReview();
                        $this->meetingDetailsViewData = [];

                        return;
                    }

                    Notification::make()
                        ->title('Published schedule revision blocked')
                        ->body($this->revisionValidationMessage($exception))
                        ->danger()
                        ->persistent()
                        ->send();

                    throw $exception;
                }
            });

        if ($cancelClass) {
            return $action->schema(function (): array {
                $run = $this->officialPublishedRun();

                return $run instanceof ScheduleGenerationRun
                    ? PublishedScheduleRevisionForm::schema($run, true)
                    : [];
            });
        }

        return $action
            ->startOnStep(function (array $arguments): int {
                $hasSingle = filled($arguments['section_meeting_id'] ?? $arguments['meeting'] ?? $this->meetingId ?? null);
                $hasMultiple = ! empty($arguments['section_meeting_ids'] ?? null)
                    || filled($arguments['meetingIds'] ?? $this->meetingIds ?? null);

                return ($hasSingle || $hasMultiple) ? 2 : 1;
            })
            ->steps(function (): array {
                $run = $this->officialPublishedRun();

                return $run instanceof ScheduleGenerationRun
                    ? PublishedScheduleRevisionForm::wizardSteps($run)
                    : [];
            });
    }

    /**
     * Maps solver failure / outcome diagnostics into plain-language guidance without
     * swallowing infeasibility or solver-status messages as "Something went wrong".
     *
     * @param  array<string, mixed>  $solverFailure
     * @param  array<string, mixed>  $solverOutcome
     * @param  array<string, mixed>|null  $reviewEvidence
     * @return array{explanation: string, nextStep: string, technical: string}
     */
    public function plainSolverFailureSummary(array $solverFailure, array $solverOutcome, ?array $reviewEvidence = null): array
    {
        $rawCode = strtoupper(trim((string) ($solverFailure['code'] ?? '')));
        $rawMessage = trim((string) ($solverFailure['message'] ?? $solverOutcome['message'] ?? ''));
        $rawStatus = strtolower(trim((string) ($solverOutcome['solver_status'] ?? '')));
        $evidenceOutcome = (string) ($reviewEvidence['outcome'] ?? '');

        if ($rawCode === 'CANCELLED_BY_REGISTRAR' || str_contains(strtolower($rawMessage), 'was cancelled by')) {
            return [
                'explanation' => 'This generation attempt was cancelled before a timetable was created.',
                'nextStep' => 'Your schedule data was not changed. Click Generate timetable whenever you are ready to run it again.',
                'technical' => $rawMessage !== '' ? $rawMessage : 'Cancelled by Registrar.',
            ];
        }

        $mappedOutcome = match ($rawStatus) {
            'infeasible' => 'Infeasible',
            'unknown' => 'Unknown',
            'model_invalid' => 'ModelInvalid',
            'technical_failure' => 'TechnicalFailure',
            default => in_array($evidenceOutcome, ['Infeasible', 'Unknown', 'ModelInvalid', 'TechnicalFailure'], true)
                ? $evidenceOutcome
                : null,
        };

        if ($rawMessage !== '') {
            $transport = TimetableFailureLanguage::forSolverFailureMessage($rawMessage);
            $fallback = TimetableFailureLanguage::fallback();
            if ($transport['explanation'] !== $fallback['explanation']) {
                return [
                    'explanation' => $transport['explanation'],
                    'nextStep' => $transport['nextStep'],
                    'technical' => $rawMessage,
                ];
            }
        }

        if ($mappedOutcome !== null) {
            $outcomeText = TimetableFailureLanguage::forOutcome($mappedOutcome);
            $nextStep = match ($mappedOutcome) {
                'Infeasible' => 'Review conflicting class, room, or faculty availability requirements, then generate a new draft.',
                'Unknown' => 'Try generating again or loosen tight constraints before retrying.',
                'ModelInvalid' => 'Contact your system administrator to inspect the schedule data.',
                default => 'Try again. If this keeps happening, contact your system administrator.',
            };

            return [
                'explanation' => $outcomeText['explanation'],
                'nextStep' => $nextStep,
                'technical' => $rawMessage !== '' ? $rawMessage : ($outcomeText['label'].($rawStatus !== '' ? " ({$rawStatus})" : '')),
            ];
        }

        if ($rawMessage !== '' && (str_contains(strtolower($rawMessage), 'infeasible') || str_contains(strtolower($rawMessage), 'conflict'))) {
            $infeasible = TimetableFailureLanguage::forOutcome('Infeasible');

            return [
                'explanation' => $infeasible['explanation'],
                'nextStep' => 'Review conflicting class, room, or faculty availability requirements, then generate a new draft.',
                'technical' => $rawMessage,
            ];
        }

        $fallback = TimetableFailureLanguage::fallback();

        return [
            'explanation' => $fallback['explanation'],
            'nextStep' => $fallback['nextStep'],
            'technical' => $rawMessage,
        ];
    }

    private function officialPublishedRun(): ?ScheduleGenerationRun
    {
        if ($this->termId === null) {
            return null;
        }

        $versionQuery = PublishedTimetableVersion::query()
            ->where('term_id', $this->termId)
            ->where('state', PublishedTimetableVersion::StatePublished);

        $version = $this->selectedVersionId !== null
            ? (clone $versionQuery)->whereKey($this->selectedVersionId)->with('scheduleRun')->first()
            : $versionQuery->latest('version')->with('scheduleRun')->first();

        if (! $version instanceof PublishedTimetableVersion) {
            return null;
        }

        $run = $version->scheduleRun;

        return $run instanceof ScheduleGenerationRun && $run->isPublished() ? $run : null;
    }

    public function canReviseOfficialSchedule(): bool
    {
        $actor = auth()->user();
        $run = $this->officialPublishedRun();

        return $actor instanceof User
            && ! $this->isReadOnlyOversight()
            && ! $this->isTermClosed()
            && $run instanceof ScheduleGenerationRun
            && Gate::forUser($actor)->allows('revise', SectionMeeting::class);
    }

    private function pendingDraftRevisionForOfficial(): ?TimetableRevision
    {
        $run = $this->officialPublishedRun();
        if (! $run instanceof ScheduleGenerationRun) {
            return null;
        }

        $versionId = PublishedTimetableVersion::query()
            ->where('schedule_run_id', $run->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->value('id');

        if ($versionId === null) {
            return null;
        }

        return TimetableRevision::query()
            ->where('source_version_id', $versionId)
            ->where('state', TimetableRevision::StateDraft)
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{section_meeting_ids: list<int>, section_id: int|null}
     */
    private function officialRevisionTarget(array $arguments, bool $cancelClass): array
    {
        $rawMultiple = array_key_exists('section_meeting_ids', $arguments)
            ? $arguments['section_meeting_ids']
            : (array_key_exists('meetingIds', $arguments)
                ? $arguments['meetingIds']
                : (! array_key_exists('section_meeting_id', $arguments)
                    && ! array_key_exists('meeting', $arguments)
                    ? $this->meetingIds
                    : null));

        if ($rawMultiple !== null && $rawMultiple !== '' && $rawMultiple !== []) {
            abort_unless($this->canReviseOfficialSchedule(), 403);

            $tokens = is_array($rawMultiple)
                ? $rawMultiple
                : explode(',', (string) $rawMultiple);

            $parsedIds = [];
            foreach ($tokens as $token) {
                $trimmed = is_string($token) ? trim($token) : $token;
                if ($trimmed === '' || $trimmed === null) {
                    continue;
                }
                $meetingId = filter_var($trimmed, FILTER_VALIDATE_INT);
                abort_unless($meetingId !== false && $meetingId > 0, 404);
                $parsedIds[(int) $meetingId] = (int) $meetingId;
            }

            if ($parsedIds === []) {
                return ['section_meeting_ids' => [], 'section_id' => null];
            }

            $run = $this->officialPublishedRun();
            abort_unless($run instanceof ScheduleGenerationRun, 404);

            $orderedIds = array_values($parsedIds);
            $meetings = SectionMeeting::query()
                ->where('schedule_run_id', $run->id)
                ->where('state', SectionMeeting::StateActive)
                ->whereIn('id', $orderedIds)
                ->with('schedulingDemand.sectionDeliveryGroup')
                ->get()
                ->keyBy('id');

            abort_unless($meetings->count() === count($orderedIds), 404);

            $firstMeeting = $meetings->get($orderedIds[0]);

            return [
                'section_meeting_ids' => $cancelClass ? [] : $orderedIds,
                'section_id' => $cancelClass ? (int) $firstMeeting?->schedulingDemand?->sectionDeliveryGroup?->section_id : null,
            ];
        }

        $rawMeeting = array_key_exists('section_meeting_id', $arguments)
            ? $arguments['section_meeting_id']
            : (array_key_exists('meeting', $arguments)
                ? $arguments['meeting']
                : $this->meetingId);

        if ($rawMeeting === null || $rawMeeting === '') {
            return ['section_meeting_ids' => [], 'section_id' => null];
        }

        abort_unless($this->canReviseOfficialSchedule(), 403);
        $meetingId = filter_var($rawMeeting, FILTER_VALIDATE_INT);
        abort_unless($meetingId !== false && $meetingId > 0, 404);

        $run = $this->officialPublishedRun();
        abort_unless($run instanceof ScheduleGenerationRun, 404);

        $meeting = SectionMeeting::query()
            ->where('schedule_run_id', $run->id)
            ->where('state', SectionMeeting::StateActive)
            ->with('schedulingDemand.sectionDeliveryGroup')
            ->findOrFail($meetingId);

        return [
            'section_meeting_ids' => $cancelClass ? [] : [(int) $meeting->id],
            'section_id' => $cancelClass ? (int) $meeting->schedulingDemand->sectionDeliveryGroup->section_id : null,
        ];
    }

    private function isPendingImpactReviewBlock(ValidationException $exception): bool
    {
        return str_contains(
            $this->revisionValidationMessage($exception),
            'Resolve every affected enrollment registration placement',
        );
    }

    private function notifyPendingImpactReview(): void
    {
        Notification::make()
            ->title('Pending revision saved: student impact review required')
            ->body('The revision is saved as a pending Draft and the current timetable stays in use. Resolve the affected student reviews in Enrollments, then click "Publish pending revision".')
            ->warning()
            ->persistent()
            ->send();
    }

    private function revisionValidationMessage(ValidationException $exception): string
    {
        $message = collect($exception->errors())->flatten()->first();

        return is_string($message) ? $message : 'The complete replacement schedule failed current hard-constraint validation.';
    }

    /**
     * Enrich projected timetable meetings with resolved program, year level, and formatted section labels.
     *
     * @param  list<array<string, mixed>>  $meetings
     * @return list<array<string, mixed>>
     */
    public static function enrichMeetingsWithScopeMetadata(array $meetings, ?int $termId): array
    {
        if ($meetings === []) {
            return [];
        }

        $term = $termId !== null
            ? Term::query()->with('academicYear')->find($termId)
            : null;
        $termStartYear = $term?->academicYear instanceof AcademicYear
            ? CurriculumVersion::extractAcademicYearStart($term->academicYear)
            : $term?->starts_on?->year;

        $termCohorts = $termId !== null
            ? TermCohort::query()
                ->where('term_id', $termId)
                ->with([
                    'program:id,code,name',
                    'entryAcademicYear',
                    'curriculumVersion.academicYears',
                    'curriculumVersion.program:id,code,name',
                ])
                ->get()
                ->keyBy('id')
            : collect();

        $sectionIds = collect($meetings)
            ->pluck('sectionId')
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $sectionsById = $sectionIds !== []
            ? Section::query()
                ->whereIn('id', $sectionIds)
                ->with([
                    'cohorts.program:id,code,name',
                    'cohorts.entryAcademicYear',
                    'cohorts.curriculumVersion.academicYears',
                    'cohorts.curriculumVersion.program:id,code,name',
                    'deliveryGroups:id,section_id,name',
                    'termOffering.curriculumEntry.curriculumVersion.program:id,code,name',
                    'termOffering.curriculumEntry.curriculumVersion.academicYears',
                ])
                ->get()
                ->keyBy('id')
            : collect();

        $deliveryGroupIds = collect($meetings)
            ->flatMap(function (array $meeting) use ($termCohorts): array {
                $ids = [];
                if (isset($meeting['sectionDeliveryGroupId']) && is_numeric($meeting['sectionDeliveryGroupId']) && (int) $meeting['sectionDeliveryGroupId'] > 0) {
                    $ids[] = (int) $meeting['sectionDeliveryGroupId'];
                }
                foreach (is_array($meeting['sections'] ?? null) ? $meeting['sections'] : [] as $sec) {
                    $secId = isset($sec['id']) && is_numeric($sec['id']) ? (int) $sec['id'] : 0;
                    if ($secId > 0 && ! $termCohorts->has($secId)) {
                        $ids[] = $secId;
                    }
                }

                return $ids;
            })
            ->unique()
            ->values()
            ->all();

        $deliveryGroupsById = $deliveryGroupIds !== []
            ? SectionDeliveryGroup::query()
                ->whereIn('id', $deliveryGroupIds)
                ->get(['id', 'section_id', 'name'])
                ->keyBy('id')
            : collect();

        $observedSectionYears = collect($meetings)
            ->flatMap(fn (array $m): array => is_array($m['sections'] ?? null) ? $m['sections'] : [])
            ->flatMap(fn (array $s): array => is_array($s['years'] ?? null) ? $s['years'] : [])
            ->filter(fn (mixed $y): bool => is_string($y) && trim($y) !== '' && $y !== 'Year not associated')
            ->unique()
            ->values();
        $preferNumericYear = $observedSectionYears->isNotEmpty()
            && $observedSectionYears->every(fn (string $y): bool => ctype_digit(trim($y)));

        $resolveCohortBatchMeta = static function (?TermCohort $cohort, ?int $yearInt) use ($termStartYear): array {
            if (! $cohort instanceof TermCohort) {
                return ['batchLabel' => '', 'curriculumLabel' => ''];
            }

            $cv = $cohort->curriculumVersion;
            $batchAy = $cohort->entryAcademicYear;

            if (! $batchAy instanceof AcademicYear && $cv instanceof CurriculumVersion) {
                $cv->loadMissing('academicYears');
                $resolvedYear = $yearInt ?? $cohort->year_level ?? $cohort->resolvedYearLevel();

                if ($termStartYear !== null && $resolvedYear !== null) {
                    $targetStartYear = $termStartYear - ($resolvedYear - 1);
                    $batchAy = $cv->academicYears->first(
                        fn (AcademicYear $ay): bool => CurriculumVersion::extractAcademicYearStart($ay) === $targetStartYear,
                    );
                }

                if (! $batchAy instanceof AcademicYear && $cv->academicYears->count() === 1) {
                    $batchAy = $cv->academicYears->first();
                }
            }

            $batchLabel = $batchAy instanceof AcademicYear
                ? 'Batch '.CurriculumVersion::formatBatchShort($batchAy)
                : '';
            $curriculumLabel = ($cv instanceof CurriculumVersion && $batchAy instanceof AcademicYear)
                ? $cv->formatBatchOptionLabel($batchAy, includeProgram: false)
                : ($cv instanceof CurriculumVersion ? $cv->batchLabel() : '');

            return ['batchLabel' => $batchLabel, 'curriculumLabel' => $curriculumLabel];
        };

        foreach ($meetings as &$meeting) {
            $sectionId = isset($meeting['sectionId']) && is_numeric($meeting['sectionId'])
                ? (int) $meeting['sectionId']
                : null;
            /** @var Section|null $sectionModel */
            $sectionModel = $sectionId !== null ? $sectionsById->get($sectionId) : null;
            $offeringProgram = $sectionModel?->termOffering?->curriculumEntry?->curriculumVersion?->program;
            $offeringYear = trim((string) ($sectionModel?->termOffering?->curriculumEntry?->year_level ?? ''));

            $rawSections = is_array($meeting['sections'] ?? null) ? $meeting['sections'] : [];
            $isOnlyUnassociated = $rawSections !== []
                && collect($rawSections)->every(fn (array $sec): bool => str_starts_with((string) ($sec['id'] ?? ''), 'unassociated-'));

            if (($rawSections === [] || $isOnlyUnassociated) && $sectionModel instanceof Section && $sectionModel->cohorts->isNotEmpty()) {
                $rawSections = $sectionModel->cohorts->map(function (TermCohort $cohort) use ($offeringProgram, $offeringYear, $preferNumericYear, $resolveCohortBatchMeta): array {
                    $cohortLevel = $cohort->year_level ?? $cohort->resolvedYearLevel();
                    $resolvedYear = $offeringYear !== ''
                        ? $offeringYear
                        : ($cohortLevel !== null ? ($preferNumericYear ? (string) $cohortLevel : self::yearLevelLabel($cohortLevel)) : '');
                    $years = $resolvedYear !== '' ? [$resolvedYear] : [];

                    if ($cohortLevel !== null && ! collect($years)->contains(fn (string $y): bool => TermCohort::parseYearLevelValue($y) === $cohortLevel)) {
                        $years[] = $preferNumericYear ? (string) $cohortLevel : self::yearLevelLabel($cohortLevel);
                    }

                    $batchMeta = $resolveCohortBatchMeta($cohort, $cohortLevel);

                    return [
                        'id' => (string) $cohort->id,
                        'label' => self::formatSectionDisplayLabel((string) $cohort->reference),
                        'program' => (string) ($cohort->program?->name ?? $offeringProgram?->name ?? 'Program not associated'),
                        'programCode' => (string) ($cohort->program?->code ?? $offeringProgram?->code ?? ''),
                        'batchLabel' => $batchMeta['batchLabel'],
                        'curriculumLabel' => $batchMeta['curriculumLabel'],
                        'years' => $years,
                        'year' => count($years) === 1 ? $years[0] : ($years === [] ? 'Year not associated' : 'Multiple curriculum years'),
                    ];
                })->values()->all();
            } else {
                foreach ($rawSections as &$sec) {
                    $cohortId = isset($sec['id']) && is_numeric($sec['id']) ? (int) $sec['id'] : null;
                    /** @var TermCohort|null $cohort */
                    $cohort = $cohortId !== null ? $termCohorts->get($cohortId) : null;

                    $rawLabel = trim((string) ($sec['label'] ?? ''));
                    $isFallbackPlaceholder = $rawLabel === ''
                        || str_contains($rawLabel, 'student group not captured')
                        || str_starts_with($rawLabel, 'Captured student group #');

                    if (! $isFallbackPlaceholder) {
                        $sec['label'] = self::formatSectionDisplayLabel($rawLabel);
                    } elseif ($cohort instanceof TermCohort && filled($cohort->reference)) {
                        $sec['label'] = self::formatSectionDisplayLabel((string) $cohort->reference);
                    } else {
                        $deliveryGroup = ($cohortId !== null ? $deliveryGroupsById->get($cohortId) : null)
                            ?? (isset($meeting['sectionDeliveryGroupId']) && is_numeric($meeting['sectionDeliveryGroupId'])
                                ? $deliveryGroupsById->get((int) $meeting['sectionDeliveryGroupId'])
                                : null)
                            ?? ($sectionModel instanceof Section && $sectionModel->deliveryGroups->count() === 1
                                ? $sectionModel->deliveryGroups->first()
                                : null);

                        $groupName = $deliveryGroup instanceof SectionDeliveryGroup
                            ? trim((string) $deliveryGroup->name)
                            : '';
                        $isGenericGroupName = $groupName === ''
                            || in_array(strtolower($groupName), ['whole class', 'default', 'main', 'synthetic whole class'], true)
                            || preg_match('/^Delivery Group \d+$/i', $groupName) === 1;

                        $sectionRef = $sectionModel instanceof Section
                            ? trim((string) ($sectionModel->class_reference ?: $sectionModel->code ?: ''))
                            : trim((string) ($meeting['class'] ?? ''));
                        $sectionRef = $sectionRef !== 'Class unavailable' ? $sectionRef : '';

                        $resolvedFallback = ! $isGenericGroupName
                            ? $groupName
                            : ($sectionRef !== '' ? $sectionRef : $groupName);

                        if ($resolvedFallback !== '') {
                            $sec['label'] = self::formatSectionDisplayLabel($resolvedFallback);
                        }
                    }

                    $programName = trim((string) ($sec['program'] ?? ''));
                    if ($programName === '' || $programName === 'Program not associated') {
                        $resolvedProgramName = (string) ($cohort?->program?->name ?? $offeringProgram?->name ?? '');
                        if ($resolvedProgramName !== '') {
                            $sec['program'] = $resolvedProgramName;
                        }
                    }

                    $programCode = trim((string) ($sec['programCode'] ?? ''));
                    if ($programCode === '') {
                        $sec['programCode'] = (string) ($cohort?->program?->code ?? $offeringProgram?->code ?? '');
                    }

                    $existingYears = collect(is_array($sec['years'] ?? null) ? $sec['years'] : [])
                        ->filter(fn (mixed $year): bool => is_string($year) && trim($year) !== '' && $year !== 'Year not associated')
                        ->values()
                        ->all();

                    $cohortLevel = $cohort instanceof TermCohort ? ($cohort->year_level ?? $cohort->resolvedYearLevel()) : null;

                    if ($existingYears === []) {
                        $fallbackYear = $offeringYear !== ''
                            ? $offeringYear
                            : ($cohortLevel !== null ? ($preferNumericYear ? (string) $cohortLevel : self::yearLevelLabel($cohortLevel)) : '');

                        if ($fallbackYear !== '') {
                            $existingYears = [$fallbackYear];
                        }
                    }

                    if ($cohortLevel !== null && ! collect($existingYears)->contains(fn (string $y): bool => TermCohort::parseYearLevelValue($y) === $cohortLevel)) {
                        $existingYears[] = $preferNumericYear ? (string) $cohortLevel : self::yearLevelLabel($cohortLevel);
                    }

                    $sec['years'] = array_values(array_unique($existingYears));
                    if ($sec['years'] !== []) {
                        $sec['year'] = count($sec['years']) === 1 ? $sec['years'][0] : 'Multiple curriculum years';
                    }

                    $batchMeta = $resolveCohortBatchMeta($cohort, $cohortLevel);
                    if (blank($sec['batchLabel'] ?? null) && $batchMeta['batchLabel'] !== '') {
                        $sec['batchLabel'] = $batchMeta['batchLabel'];
                    }
                    if (blank($sec['curriculumLabel'] ?? null) && $batchMeta['curriculumLabel'] !== '') {
                        $sec['curriculumLabel'] = $batchMeta['curriculumLabel'];
                    }
                }
                unset($sec);
            }

            $meeting['sections'] = $rawSections;

            $displayLabels = collect($rawSections)
                ->map(function (array $sec): string {
                    $label = trim((string) ($sec['label'] ?? ''));
                    if ($label === ''
                        || str_contains($label, 'student group not captured')
                        || str_starts_with($label, 'Captured student group #')) {
                        return '';
                    }

                    $programCode = trim((string) ($sec['programCode'] ?? ''));
                    if ($programCode !== '' && ! str_contains(strtoupper($label), strtoupper($programCode))) {
                        return strtoupper($programCode).' '.$label;
                    }

                    return $label;
                })
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($displayLabels === []) {
                $rawClass = trim((string) ($meeting['class'] ?? ''));
                $rawCode = trim((string) ($meeting['courseCode'] ?? ''));
                $cleanClass = ($rawClass !== '' && $rawClass !== 'Class unavailable' && strcasecmp($rawClass, $rawCode) !== 0)
                    ? trim((string) preg_replace('/^'.preg_quote($rawCode, '/').'\s*[·\-:]\s*/iu', '', $rawClass))
                    : '';
                $compactPrefix = '/^'.preg_quote(str_replace(' ', '', $rawCode), '/').'[-_\s]+/i';
                $shortClass = $cleanClass !== '' ? trim((string) preg_replace($compactPrefix, '', $cleanClass)) : '';
                $formattedFallback = self::formatSectionDisplayLabel($shortClass !== '' ? $shortClass : $cleanClass);

                if ($formattedFallback !== '') {
                    $displayLabels[] = $formattedFallback;
                } elseif (filled($offeringProgram?->code)) {
                    $displayLabels[] = strtoupper((string) $offeringProgram->code);
                }
            }

            $meeting['sectionDisplay'] = implode(' · ', $displayLabels);
        }
        unset($meeting);

        return $meetings;
    }

    /**
     * Evaluate whether a projected meeting matches the active scope, program, year, and search criteria.
     *
     * @param  array<string, mixed>  $meeting
     */
    public static function meetingMatchesCriteria(
        array $meeting,
        string $timetableView,
        ?string $viewFilter,
        ?string $programFilter,
        ?string $yearFilter,
        ?string $search,
        ?string $subjectFilter = null,
    ): bool {
        if ($subjectFilter !== null && trim($subjectFilter) !== '') {
            $targetCourse = mb_strtolower(trim($subjectFilter));
            $meetingCourse = mb_strtolower(trim((string) ($meeting['courseCode'] ?? '')));
            if ($meetingCourse !== $targetCourse) {
                return false;
            }
        }

        if ($search !== null && trim($search) !== '') {
            $needle = mb_strtolower(trim($search));
            $searchable = [...self::SearchableMeetingFields, 'sectionDisplay'];
            if (! collect($searchable)->contains(fn (string $field): bool => str_contains(mb_strtolower((string) ($meeting[$field] ?? '')), $needle))) {
                return false;
            }
        }

        if (($programFilter !== null && $programFilter !== '') || ($yearFilter !== null && $yearFilter !== '')) {
            $matchesProgramYear = collect($meeting['sections'] ?? [])->contains(
                fn (array $section): bool => ($programFilter === null || $programFilter === '' || ($section['program'] ?? null) === $programFilter)
                    && ($yearFilter === null || $yearFilter === '' || self::sectionMatchesYearFilter($section['years'] ?? [], $yearFilter)),
            );

            if (! $matchesProgramYear) {
                return false;
            }
        }

        if (
            $viewFilter === null
            || $viewFilter === ''
            || $timetableView === 'whole'
        ) {
            return true;
        }

        if ($timetableView === 'section') {
            return collect($meeting['sections'] ?? [])->contains(
                fn (array $section): bool => (string) ($section['id'] ?? '') === $viewFilter
                    || (string) ($section['label'] ?? '') === $viewFilter,
            ) || ($meeting['class'] ?? null) === $viewFilter;
        }

        return ($meeting[$timetableView] ?? null) === $viewFilter;
    }

    public static function formatSectionDisplayLabel(string $label): string
    {
        $trimmed = trim($label);
        if ($trimmed === '' || $trimmed === 'Class unavailable') {
            return '';
        }

        if (preg_match('/^([a-zA-Z]{2,8})(\d{1,2}(?:-[a-zA-Z0-9]{1,3}|[a-zA-Z]{1,2})?)$/', $trimmed, $matches) === 1) {
            return strtoupper($matches[1]).' '.strtoupper($matches[2]);
        }

        if (preg_match('/^([a-z]{2,8})([\s-]+)(\d{1,2}(?:-[a-zA-Z0-9]{1,3}|[a-zA-Z]{1,2})?)$/', $trimmed, $matches) === 1) {
            return strtoupper($matches[1]).$matches[2].strtoupper($matches[3]);
        }

        return $trimmed;
    }

    /** @param list<string> $sectionYears */
    private static function sectionMatchesYearFilter(array $sectionYears, string $yearFilter): bool
    {
        if (in_array($yearFilter, $sectionYears, true)) {
            return true;
        }

        $filterNumeric = TermCohort::parseYearLevelValue($yearFilter);
        if ($filterNumeric === null) {
            return false;
        }

        foreach ($sectionYears as $sectionYear) {
            if (TermCohort::parseYearLevelValue($sectionYear) === $filterNumeric) {
                return true;
            }
        }

        return false;
    }

    private static function yearLevelLabel(int $level): string
    {
        return match ($level) {
            1 => 'First Year',
            2 => 'Second Year',
            3 => 'Third Year',
            4 => 'Fourth Year',
            5 => 'Fifth Year',
            default => 'Year '.$level,
        };
    }
}
