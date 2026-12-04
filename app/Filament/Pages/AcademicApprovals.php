<?php

namespace App\Filament\Pages;

use App\Actions\Academics\ExaminationPeriodProjection;
use App\Actions\AcademicSetup\AcademicReadinessService;
use App\Actions\Admissions\AdmissionCycleReadinessService;
use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\TermCalendarPackageReadinessService;
use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Filament\Resources\Programs\ProgramResource;
use App\Filament\Resources\StudentLifecycleChanges\StudentLifecycleChangeResource;
use App\Models\AdmissionCycle;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\User;
use App\Queries\Academics\ActiveTermResolver;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;

class AcademicApprovals extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Academic Oversight';

    protected static ?string $title = 'Academic Oversight';

    protected string $view = 'filament.pages.academic-approvals';

    /** @var array<string, string> */
    protected array $extraBodyAttributes = ['class' => 'tala-academic-oversight-page'];

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.academic-oversight-header');
    }

    #[Url(history: true)]
    public ?int $termId = null;

    public function mount(): void
    {
        if ($this->termId !== null) {
            abort_unless(Term::query()->whereKey($this->termId)->exists(), 404);
        }
        if ($this->termId === null) {
            $this->termId = ActiveTermResolver::resolveOperational()?->id;
        }
    }

    public function rendering(): void
    {
        \Filament\Support\original_request()->attributes->set('tala.selected_term_id', $this->termId);
    }

    public function selectTerm(int|string|null $termId): void
    {
        $selectedId = filled($termId) ? (int) $termId : null;
        abort_unless($selectedId === null || Term::query()->whereKey($selectedId)->exists(), 404);
        $this->termId = $selectedId;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $term = $this->termId !== null ? Term::query()->with('academicYear')->find($this->termId) : null;
        $calendar = $term?->calendarPackages()->with('windows')->where('state', TermCalendarPackage::StateActive)->latest('version')->first();
        $calendarReadiness = $calendar ? app(TermCalendarPackageReadinessService::class)->for($calendar) : null;
        $availability = $term ? app(FacultyAvailabilityStatusProjection::class)->forTerm($term) : null;
        $gradeSummary = $this->gradeSummary($term);
        $timetable = $term ? PublishedTimetableVersion::query()->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)->withCount('meetings')->latest('version')->first() : null;
        $hasDraftTimetable = $term !== null && $timetable === null
            && ScheduleGenerationRun::query()
                ->where('term_id', $term->id)
                ->whereIn('status', [
                    ScheduleGenerationRun::StatusQueued,
                    ScheduleGenerationRun::StatusDispatching,
                    ScheduleGenerationRun::StatusUnderReview,
                ])
                ->exists();
        $readiness = app(AcademicReadinessService::class);
        $programs = Program::query()->with([
            'curriculumVersions.entries.courseSpecification.components',
            'curriculumVersions.entries.courseSpecification.course',
        ])->orderBy('code')->get();
        $authorityRows = $programs->map(function (Program $program) use ($readiness): array {
            $curriculum = $readiness->currentCurriculum($program);
            $successorDraft = $readiness->successorDraft($program);
            $programReadiness = $readiness->programReadiness($program);

            return [
                'program' => $program,
                'curriculum' => $curriculum,
                'successorDraft' => $successorDraft,
                'successorReadiness' => $programReadiness['successor_draft'],
                'successorUrl' => $successorDraft
                    ? CurriculumVersionResource::getUrl('review', ['record' => $successorDraft, 'oversightTermId' => $this->termId])
                    : null,
                'readiness' => $programReadiness,
                'url' => $curriculum
                    ? CurriculumVersionResource::getUrl('review', ['record' => $curriculum, 'oversightTermId' => $this->termId])
                    : ProgramResource::getUrl('view', ['record' => $program, 'oversightTermId' => $this->termId]),
            ];
        });
        $attention = [];
        $calendarUrl = TermCalendar::getUrl(['termId' => $this->termId]);
        $timetableUrl = TermTimetable::getUrl([
            'termId' => $this->termId,
            ...($timetable ? ['timetableState' => 'official', 'selectedVersionId' => $timetable->id] : []),
        ]);
        if ($term && ! $calendar) {
            $attention[] = ['title' => 'Active term calendar unavailable', 'detail' => 'No active term calendar is recorded for this term.', 'owner' => 'Registrar', 'next_step' => 'Record and activate the approved calendar.', 'url' => $calendarUrl, 'action' => 'View calendar', 'scope' => 'Selected term'];
        }
        foreach ($calendarReadiness['blockers'] ?? [] as $blocker) {
            $attention[] = ['title' => $blocker['source'], 'detail' => $blocker['reason'], 'owner' => $blocker['owner'], 'next_step' => $blocker['next_action'], 'url' => $calendarUrl, 'action' => 'View calendar', 'scope' => 'Selected term'];
        }
        $examination = app(ExaminationPeriodProjection::class)->forTerm($term);
        if ($term && $examination['status'] === 'Unavailable') {
            $attention[] = ['title' => 'Exam period unavailable', 'detail' => $examination['message'], 'owner' => $examination['owner'], 'next_step' => 'Check the approved examination dates.', 'url' => $calendarUrl, 'action' => 'View calendar', 'scope' => 'Selected term'];
        }
        if ($term instanceof Term) {
            array_push($attention, ...$this->selectedTermOperationalFindings($term, $timetable, $gradeSummary, $availability));
        }
        foreach ($authorityRows as $row) {
            if ($row['readiness']['status'] !== 'Active') {
                $attention[] = [
                    'title' => $row['program']->code.' · '.$row['readiness']['status'],
                    'detail' => $row['readiness']['blocker'],
                    'owner' => 'Registrar',
                    'next_step' => 'Review the program’s curriculum requirements.',
                    'action' => 'View source',
                    'url' => $row['url'],
                    'scope' => 'Institution-wide',
                ];
            } elseif ($row['successorDraft'] !== null && $row['successorReadiness'] !== null && $row['successorUrl'] !== null) {
                $attention[] = [
                    'title' => $row['program']->code.' · Successor draft · '.$row['successorReadiness']['status'],
                    'detail' => 'Active curriculum remains in effect. Successor draft "'.$row['successorDraft']->name.'": '.$row['successorReadiness']['blocker'],
                    'owner' => 'Registrar',
                    'next_step' => 'Review the successor draft’s outstanding requirements.',
                    'action' => 'View draft',
                    'url' => $row['successorUrl'],
                    'scope' => 'Institution-wide',
                ];
            }
        }

        $hasClasses = $term && Section::query()->where('state', '!=', Section::StateCancelled)
            ->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))->exists();
        $hasCohorts = $term && TermCohort::query()->where('term_id', $term->id)->exists();
        $admissionCycleReadiness = $this->admissionCycleReadiness($term);
        $feePlanReadiness = $this->feePlanReadiness($term);

        if ($term instanceof Term && $term->state !== Term::StateClosed) {
            foreach ($admissionCycleReadiness['cycles'] as $cycleInfo) {
                if ($cycleInfo['blocker_count'] > 0) {
                    $attention[] = [
                        'title' => 'Admission cycle readiness blocked · '.$cycleInfo['code'],
                        'detail' => $cycleInfo['first_blocker'] ?? 'This admission cycle has unresolved setup blockers.',
                        'owner' => 'Registrar',
                        'next_step' => 'Resolve the cycle readiness blockers before publishing or opening applications.',
                        'action' => 'View programs',
                        'url' => CatalogCurriculaWorkbench::getUrl(['oversightTermId' => $term->id]),
                        'scope' => 'Selected term',
                    ];
                }
            }

            if ($feePlanReadiness['missing_count'] > 0
                && ($timetable !== null || $hasClasses || $admissionCycleReadiness['published_count'] > 0)) {
                $missingCodes = collect($feePlanReadiness['missing_programs'])
                    ->pluck('code')
                    ->take(5)
                    ->implode(', ');
                $extraCount = max(0, $feePlanReadiness['missing_count'] - 5);
                $programList = $missingCodes.($extraCount > 0 ? " (+{$extraCount} more)" : '');

                $attention[] = [
                    'title' => $feePlanReadiness['missing_count'].' '.str('program')->plural($feePlanReadiness['missing_count']).' missing published Fee Plan',
                    'detail' => 'Accounting has not published a fee plan for: '.$programList.'. Enrollment start will be blocked for these programs.',
                    'owner' => 'Accounting',
                    'next_step' => 'Coordinate with Accounting to publish fee plans for offered programs.',
                    'action' => 'View enrollment cases',
                    'url' => EnrollmentResource::getUrl('index', [
                        'oversightTermId' => $term->id,
                        'filters' => ['term' => ['value' => $term->id]],
                    ]),
                    'scope' => 'Selected term',
                ];
            }
        }
        $termLinks = $term instanceof Term ? [
            [
                'label' => 'Calendar',
                'icon' => 'heroicon-o-calendar',
                'url' => $calendarUrl,
                'status' => $calendar === null ? 'Calendar missing' : ($calendarReadiness['ready'] ? 'Recorded' : 'Needs review'),
                'color' => ($calendarReadiness['ready'] ?? false) ? 'success' : 'warning',
            ],
            [
                'label' => 'Sections & classes',
                'icon' => 'heroicon-o-rectangle-group',
                'url' => TermClasses::getUrl(['termId' => $term->id]),
                'status' => $hasClasses || $hasCohorts ? 'Records available' : 'No records yet',
                'color' => $hasClasses || $hasCohorts ? 'success' : 'gray',
            ],
            [
                'label' => 'Faculty & rooms',
                'icon' => 'heroicon-o-users',
                'url' => TermResources::getUrl(['termId' => $term->id]),
                'status' => match (true) {
                    $availability['late_impact_count'] > 0 => 'Conflict reported',
                    $availability['needs_review_count'] > 0 => 'Availability needs review',
                    $availability['replied_count'] > 0 => 'Availability recorded',
                    default => 'No availability responses',
                },
                'color' => ($availability['late_impact_count'] > 0 || $availability['needs_review_count'] > 0) ? 'warning' : 'gray',
            ],
            [
                'label' => 'Timetable',
                'icon' => 'heroicon-o-table-cells',
                'url' => $timetableUrl,
                'status' => $timetable
                    ? 'Official version '.$timetable->version.' · '.$timetable->meetings_count.' '.str('meeting')->plural($timetable->meetings_count)
                    : ($hasDraftTimetable ? 'Draft timetable' : 'Unpublished'),
                'color' => $timetable ? 'success' : ($hasDraftTimetable ? 'warning' : 'gray'),
            ],
        ] : [];

        return compact('term', 'calendar', 'timetable', 'termLinks', 'authorityRows', 'attention', 'examination', 'gradeSummary') + [
            'terms' => Term::query()->with('academicYear')->latest('starts_on')->get(),
            'checkedAt' => now('Asia/Manila'),
            'enrollmentSummary' => $this->enrollmentSummary($term),
            'admissionCycleReadiness' => $admissionCycleReadiness,
            'feePlanReadiness' => $feePlanReadiness,
            'curriculumSummary' => [
                'total' => $authorityRows->count(),
                'ready' => $authorityRows->where('readiness.status', 'Active')->count(),
                'successor_drafts' => $authorityRows->whereNotNull('successorDraft')->count(),
            ],
            'calendarTimeline' => $this->calendarTimeline($calendar, $examination, $calendarUrl),
        ];
    }

    /**
     * @param  array<string, mixed>  $gradeSummary
     * @param  array<string, mixed>  $availability
     * @return list<array{title: string, detail: string, owner: string, next_step: string, url: string, action: string, scope: string}>
     */
    private function selectedTermOperationalFindings(Term $term, ?PublishedTimetableVersion $timetable, array $gradeSummary, array $availability): array
    {
        $findings = [];

        $returnedCount = $gradeSummary['returned'];
        if ($returnedCount > 0) {
            $findings[] = [
                'title' => $returnedCount.' returned '.str('class roster')->plural($returnedCount),
                'detail' => 'Faculty correction and resubmission are pending.',
                'owner' => 'Faculty',
                'next_step' => 'Correct and resubmit the affected rosters for Registrar review.',
                'action' => 'View class rosters',
                'url' => GradeRosterResource::getUrl('index', [
                    'oversightTermId' => $term->id,
                    'filters' => [
                        'term' => ['value' => $term->id],
                        'state' => ['value' => GradeRoster::StateReturned],
                    ],
                ]),
                'scope' => 'Selected term',
            ];
        }

        $overdueCount = $gradeSummary['overdue'];
        if ($overdueCount > 0) {
            $findings[] = [
                'title' => $overdueCount.' overdue '.str('class roster')->plural($overdueCount),
                'detail' => 'Grade entry closed without submission.',
                'owner' => 'Faculty · Registrar',
                'next_step' => 'Registrar reviews whether to authorize late entry for Faculty.',
                'action' => 'View class rosters',
                'url' => GradeRosterResource::getUrl('index', [
                    'oversightTermId' => $term->id,
                    'filters' => [
                        'term' => ['value' => $term->id],
                        'state' => ['value' => GradeRoster::StateLateNotSubmitted],
                    ],
                ]),
                'scope' => 'Selected term',
            ];
        }

        $latestRunId = ScheduleGenerationRun::query()
            ->where('term_id', $term->id)
            ->max('id');

        $latestRun = $latestRunId !== null
            ? ScheduleGenerationRun::query()->find($latestRunId)
            : null;

        if ($latestRun instanceof ScheduleGenerationRun
            && in_array($latestRun->status, [ScheduleGenerationRun::StatusFailed, ScheduleGenerationRun::StatusBlocked], true)) {
            $evidence = $latestRun->reviewEvidence();
            $statusLabel = $latestRun->status === ScheduleGenerationRun::StatusBlocked ? 'blocked' : 'failed';
            $findings[] = [
                'title' => 'Latest timetable generation run '.$statusLabel,
                'detail' => $evidence['meaning'],
                'owner' => $evidence['outcome'] === 'ModelInvalid' ? 'System Administrator' : 'Registrar',
                'next_step' => 'Review the generation run and its recorded diagnostics.',
                'action' => 'View timetable',
                'url' => TermTimetable::getUrl(['termId' => $term->id]),
                'scope' => 'Selected term',
            ];
        }

        if (($availability['late_impact_count'] ?? 0) > 0) {
            $officialRevisionUrl = TermTimetable::getUrl([
                'termId' => $term->id,
                'timetableState' => 'official',
                ...($timetable ? ['selectedVersionId' => $timetable->id] : []),
            ]);

            foreach ($availability['unresolved_late_impacts'] ?? [] as $impact) {
                $meetingCount = count($impact['affected_meetings'] ?? []);
                $findings[] = [
                    'title' => 'Faculty availability conflict with published schedule · '.$impact['faculty_name'],
                    'detail' => $meetingCount.' official '.str('meeting')->plural($meetingCount)
                        .' '.($meetingCount === 1 ? 'conflicts' : 'conflict')
                        .' with updated availability ('.$impact['mode_label'].'). Official timetable revision is pending.',
                    'owner' => 'Registrar',
                    'next_step' => 'Review the affected meetings for a timetable revision.',
                    'action' => 'View timetable',
                    'url' => $officialRevisionUrl,
                    'scope' => 'Selected term',
                ];
            }
        }

        return $findings;
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole(User::StaffRoleAcademicHead) ?? false;
    }

    /** @return array<string, mixed> */
    public function examinationPeriod(): array
    {
        $term = $this->termId !== null ? Term::query()->find($this->termId) : null;

        return app(ExaminationPeriodProjection::class)->forTerm($term);
    }

    /** @return array<string, mixed> */
    private function enrollmentSummary(?Term $term): array
    {
        $summary = ['total' => null, 'official' => null, 'in_progress' => null, 'closed' => null, 'unknown' => null, 'url' => null];
        if ($term === null) {
            return $summary;
        }

        $counts = Enrollment::query()->where('term_id', $term->id)->select('canonical_outcome')
            ->selectRaw('COUNT(*) AS aggregate')->groupBy('canonical_outcome')->pluck('aggregate', 'canonical_outcome');
        $summary['total'] = (int) $counts->sum();
        $summary['official'] = (int) $counts->get(Enrollment::OutcomeOfficiallyEnrolled, 0);
        $summary['in_progress'] = (int) $counts->get(Enrollment::OutcomeInProgress, 0);
        $summary['closed'] = (int) $counts->only([...Enrollment::cancelledOutcomes(), Enrollment::OutcomeNotEnrolled])->sum();
        $summary['unknown'] = $summary['total'] - $summary['official'] - $summary['in_progress'] - $summary['closed'];
        $summary['url'] = EnrollmentResource::getUrl('index', ['oversightTermId' => $term->id, 'filters' => ['term' => ['value' => $term->id]]]);

        return $summary;
    }

    /**
     * @return array{
     *     cycles: list<array{
     *         id: int,
     *         code: string,
     *         label: string,
     *         state: string,
     *         status_label: string,
     *         status_color: string,
     *         programs_count: int,
     *         blocker_count: int,
     *         first_blocker: ?string,
     *     }>,
     *     published_count: int,
     *     draft_count: int,
     *     open_count: int,
     *     blocked_count: int,
     *     upcoming_count: int,
     * }
     */
    private function admissionCycleReadiness(?Term $term): array
    {
        if (! $term instanceof Term) {
            return [
                'cycles' => [],
                'published_count' => 0,
                'draft_count' => 0,
                'open_count' => 0,
                'blocked_count' => 0,
                'upcoming_count' => 0,
            ];
        }

        $now = now('Asia/Manila');
        $readinessService = app(AdmissionCycleReadinessService::class);
        $termCycles = AdmissionCycle::query()
            ->where('term_id', $term->id)
            ->where('state', '!=', AdmissionCycle::StateCancelled)
            ->with(['term.academicYear', 'requirementSets.requirements', 'registrarOwner.roles.permissions'])
            ->withCount('programs')
            ->orderByDesc('opens_at')
            ->orderByDesc('id')
            ->get();

        $cycles = [];
        $publishedCount = 0;
        $draftCount = 0;
        $openCount = 0;
        $blockedCount = 0;

        foreach ($termCycles as $cycle) {
            $evaluation = $readinessService->for($cycle);
            $blockers = $evaluation['blockers'];
            $isPublished = $cycle->state === AdmissionCycle::StatePublished;
            $isOpen = $isPublished
                && $cycle->opens_at !== null
                && $cycle->closes_at !== null
                && $cycle->opens_at->lte($now)
                && $cycle->closes_at->gt($now);

            if ($isPublished) {
                $publishedCount++;
            } else {
                $draftCount++;
            }

            if ($isOpen) {
                $openCount++;
            }

            if ($blockers !== []) {
                $blockedCount++;
            }

            $statusLabel = match (true) {
                $isOpen && $blockers === [] => 'Open',
                $isOpen => 'Open (blocked)',
                $isPublished && $cycle->opens_at?->gt($now) => 'Published · Upcoming',
                $isPublished => 'Published · Closed',
                $blockers === [] => 'Draft · Ready',
                default => 'Draft · Needs setup',
            };

            $statusColor = match (true) {
                $blockers !== [] => 'warning',
                $isOpen => 'success',
                $isPublished => 'info',
                default => 'gray',
            };

            $cycles[] = [
                'id' => (int) $cycle->id,
                'code' => (string) $cycle->code,
                'label' => (string) ($cycle->label ?: $cycle->code),
                'state' => (string) $cycle->state,
                'status_label' => $statusLabel,
                'status_color' => $statusColor,
                'programs_count' => (int) ($cycle->programs_count ?? 0),
                'blocker_count' => count($blockers),
                'first_blocker' => $blockers[0]['reason'] ?? null,
            ];
        }

        $upcomingCount = $termCycles->isEmpty()
            ? AdmissionCycle::query()
                ->where('term_id', '!=', $term->id)
                ->where('state', '!=', AdmissionCycle::StateCancelled)
                ->whereHas('term', fn ($query) => $query->whereIn('state', [Term::StateDraft, Term::StateActive]))
                ->where(function ($query) use ($now): void {
                    $query->whereNull('closes_at')
                        ->orWhere('closes_at', '>', $now);
                })
                ->count()
            : 0;

        return [
            'cycles' => $cycles,
            'published_count' => $publishedCount,
            'draft_count' => $draftCount,
            'open_count' => $openCount,
            'blocked_count' => $blockedCount,
            'upcoming_count' => $upcomingCount,
        ];
    }

    /**
     * @return array{
     *     applicable: bool,
     *     missing_count: int,
     *     missing_programs: list<array{id: int, code: string, name: string, is_active: bool}>,
     * }
     */
    private function feePlanReadiness(?Term $term): array
    {
        if (! $term instanceof Term || $term->type === Term::TypeSpecialTerm) {
            return [
                'applicable' => false,
                'missing_count' => 0,
                'missing_programs' => [],
            ];
        }

        $missingPrograms = app(EnrollmentStartReadinessQuery::class)
            ->programsMissingPublishedFeePlan($term, includeTeachOut: true);

        return [
            'applicable' => true,
            'missing_count' => $missingPrograms->count(),
            'missing_programs' => $missingPrograms
                ->map(fn (Program $program): array => [
                    'id' => (int) $program->id,
                    'code' => (string) $program->code,
                    'name' => (string) $program->name,
                    'is_active' => (bool) $program->is_active,
                ])
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function gradeSummary(?Term $term): array
    {
        $summary = ['total' => null, 'released' => null, 'submitted' => null, 'returned' => null, 'overdue' => null, 'draft' => null, 'unknown' => null, 'url' => null];
        if ($term === null) {
            return $summary;
        }

        $counts = GradeRoster::query()->whereHas('termOffering', fn ($query) => $query->where('term_id', $term->id))
            ->select('state')->selectRaw('COUNT(*) AS aggregate')->groupBy('state')->pluck('aggregate', 'state');
        $summary['total'] = (int) $counts->sum();
        $summary['released'] = (int) $counts->get(GradeRoster::StateReleased, 0);
        $summary['submitted'] = (int) $counts->get(GradeRoster::StateSubmitted, 0);
        $summary['returned'] = (int) $counts->get(GradeRoster::StateReturned, 0);
        $summary['overdue'] = (int) $counts->get(GradeRoster::StateLateNotSubmitted, 0);
        $summary['draft'] = (int) $counts->get(GradeRoster::StateDraft, 0);
        $summary['unknown'] = $summary['total'] - $summary['released'] - $summary['submitted'] - $summary['returned'] - $summary['overdue'] - $summary['draft'];
        $summary['url'] = GradeRosterResource::getUrl('index', ['oversightTermId' => $term->id, 'filters' => ['term' => ['value' => $term->id]]]);

        return $summary;
    }

    /** @param array<string, mixed> $examination
     * @return array<string, mixed>
     */
    private function calendarTimeline(?TermCalendarPackage $calendar, array $examination, string $url): array
    {
        $enrollment = $calendar?->windows->firstWhere('window_type', TermCalendarWindow::TypeEnrollment);
        $gradeEntry = $calendar?->windows->firstWhere('window_type', TermCalendarWindow::TypeGradeEntry);
        $rows = [
            ['key' => 'enrollment', 'label' => 'Enrollment', 'opens_on' => $enrollment?->opens_on, 'closes_on' => $enrollment?->closes_on],
            ['key' => 'teaching', 'label' => 'Teaching', 'opens_on' => $calendar?->classes_start_on, 'closes_on' => $calendar?->classes_end_on],
            ['key' => 'exams', 'label' => 'Exams', 'opens_on' => $examination['opens_on'], 'closes_on' => $examination['closes_on']],
            ['key' => 'grade-entry', 'label' => 'Grade entry', 'opens_on' => $gradeEntry?->opens_on, 'closes_on' => $gradeEntry?->closes_on],
        ];
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        foreach ($rows as &$row) {
            $row['available'] = $row['opens_on'] !== null && $row['closes_on'] !== null && $row['opens_on']->lte($row['closes_on']);
            $row['opens_on'] = $row['available'] ? CarbonImmutable::parse($row['opens_on']->toDateString(), 'Asia/Manila') : null;
            $row['closes_on'] = $row['available'] ? CarbonImmutable::parse($row['closes_on']->toDateString(), 'Asia/Manila') : null;
            $row['left_percent'] = null;
            $row['width_percent'] = null;
        }
        unset($row);
        $valid = collect($rows)->where('available', true);
        $start = $valid->min('opens_on')?->startOfMonth();
        $end = $valid->max('closes_on')?->startOfMonth()->addMonth();
        $days = $start?->diffInDays($end);
        $months = [];
        if ($start !== null && $end !== null && $days > 0) {
            for ($month = $start; $month->lt($end); $month = $month->addMonth()) {
                $months[] = ['label' => $month->format('M Y'), 'short_label' => $month->format('M'), 'left_percent' => round($start->diffInDays($month) / $days * 100, 4)];
            }
            foreach ($rows as &$row) {
                if ($row['available']) {
                    $row['left_percent'] = round($start->diffInDays($row['opens_on']) / $days * 100, 4);
                    $row['width_percent'] = round($row['opens_on']->diffInDays($row['closes_on']->addDay()) / $days * 100, 4);
                }
            }
            unset($row);
        }
        $enrollmentRow = $rows[0];
        $enrollmentBounds = $enrollmentRow['available'] ? app(CalendarPhaseGateService::class)->windowBounds($enrollment) : null;
        $at = CarbonImmutable::now('Asia/Manila');
        $enrollmentStatus = ! $enrollmentRow['available'] ? 'Enrollment period dates unavailable'
            : ($at->lt($enrollmentBounds['opens_at']) ? 'Enrollment period upcoming'
                : ($at->gt($enrollmentBounds['closes_at']) ? 'Enrollment period closed' : 'Enrollment period open'));

        return [
            'starts_on' => $start, 'ends_on' => $end, 'months' => $months, 'rows' => $rows, 'url' => $url,
            'today_percent' => $start !== null && $end !== null && $today->gte($start) && $today->lt($end)
                ? round($start->diffInDays($today) / $days * 100, 4) : null,
            'enrollment_status' => $enrollmentStatus,
        ];
    }

    /**
     * @return list<array{title: string, description: string, action: string, url: string, icon: string}>
     */
    public function approvalAreas(): array
    {
        $oversightParameters = $this->termId !== null ? ['oversightTermId' => $this->termId] : [];

        return collect([
            [
                'title' => 'Grades & Progress',
                'description' => 'Recorded class rosters and released results.',
                'action' => 'Class rosters',
                'url' => GradeRosterResource::getUrl('index', [
                    ...$oversightParameters,
                    ...($this->termId !== null ? ['filters' => ['term' => ['value' => $this->termId]]] : []),
                ]),
                'icon' => 'heroicon-o-document-check',
                'available' => GradeRosterResource::canAccess(),
            ],
            [
                'title' => 'Lifecycle & Completion',
                'description' => 'Recorded lifecycle changes and their institutional authority.',
                'action' => 'Lifecycle Exceptions',
                'url' => StudentLifecycleChangeResource::getUrl('index', $oversightParameters),
                'icon' => 'heroicon-o-arrow-path-rounded-square',
                'available' => StudentLifecycleChangeResource::canAccess(),
            ],
            [
                'title' => 'Lifecycle & Completion',
                'description' => 'Read-only completion readiness and recorded graduation outcomes.',
                'action' => 'Completion & TOR',
                'url' => CompletionAndTor::getUrl($oversightParameters),
                'icon' => 'heroicon-o-academic-cap',
                'available' => CompletionAndTor::canAccess(),
            ],
        ])
            ->where('available', true)
            ->map(function (array $area): array {
                unset($area['available']);

                return $area;
            })
            ->values()
            ->all();
    }
}
