<?php

namespace App\Filament\Pages;

use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\ManageFacultySubstitution;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\FacultySubstitution;
use App\Models\PublishedTimetableVersion;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\FacultyActiveTermResolver;
use App\Support\FacultyScheduleFilters;
use App\Support\TimetablePresentation;
use App\Support\WorkspaceNotificationMeta;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use UnitEnum;

class FacultySchedule extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Faculty';

    protected static ?string $navigationLabel = 'My schedule';

    protected static ?string $title = 'My schedule';

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected string $view = 'filament.pages.faculty-schedule';

    #[Url]
    public ?int $termId = null;

    #[Url]
    public string $scheduleView = 'week';

    /** @var Collection<int, SectionMeeting>|null */
    private ?Collection $cachedAssignedMeetings = null;

    private ?PublishedTimetableVersion $cachedCurrentVersion = null;

    private bool $resolvedCurrentVersion = false;

    /** @var Collection<int, FacultySubstitution>|null */
    private ?Collection $cachedActiveTermSubstitutions = null;

    private bool $resolvedActiveTermSubstitutions = false;

    /** @var list<array{course_code:string,course_title:string,section_code:string,role:string,units:string,enrolled_count:int,note:string}>|null */
    private ?array $cachedExternallyArrangedClasses = null;

    /** @return array<string, array<string, mixed>> */
    protected function queryString(): array
    {
        return ['tableFilters' => ['except' => null], 'tableSearch' => ['except' => '']];
    }

    public function mount(): void
    {
        if (! in_array($this->scheduleView, ['week', 'list'], true)) {
            $this->scheduleView = 'week';
        }

        if ($this->termId !== null) {
            abort_unless(Term::query()->whereKey($this->termId)->exists(), 404);

            return;
        }

        $user = auth()->user();
        $this->termId = app(FacultyActiveTermResolver::class)->resolveId($user instanceof User ? $user : null);
    }

    public function acknowledgeScheduleAlert(string $notificationId): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        WorkspaceNotificationMeta::acknowledgeFacultyScheduleAlert($user, $notificationId);
        $this->dispatch('databaseNotificationsSent');
    }

    public function acknowledgeAllScheduleAlerts(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        WorkspaceNotificationMeta::acknowledgeAllFacultyScheduleAlerts($user);
        $this->dispatch('databaseNotificationsSent');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole(User::StaffRoleFaculty) ?? false;
    }

    /** @return list<Action|ActionGroup> */
    protected function getHeaderActions(): array
    {
        return [
            $this->reportUnavailableAction(),
            ActionGroup::make([
                $this->printFilteredScheduleAction(),
                $this->printAllScheduleAction(),
            ])
                ->label('Print')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->button()
                ->visible(fn (): bool => $this->hasFilteredPrint()),
            $this->printScheduleAction(),
        ];
    }

    public function reportUnavailableAction(): Action
    {
        return Action::make('reportUnavailable')
            ->label('Report unable to teach')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('gray')
            ->modalHeading('Report inability to teach')
            ->modalDescription('Send an in-app notice to the Registrar with your unavailable date(s) and reason. Your official schedule remains unchanged until the Registrar records a substitute.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Send notice to Registrar')
            ->modalCancelActionLabel('Cancel')
            ->visible(fn (): bool => $this->canReportUnavailable())
            ->fillForm(function (): array {
                $term = $this->resolvedScheduleTerm();
                $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
                $start = $term instanceof Term && $today->lt($term->starts_on)
                    ? $term->starts_on
                    : $today;
                if ($term instanceof Term && $start->gt($term->ends_on)) {
                    $start = $term->ends_on;
                }

                return [
                    'starts_on' => $start->toDateString(),
                    'ends_on' => $start->toDateString(),
                    'section_ids' => array_keys($this->ownPublishedSectionOptions()),
                    'reason' => '',
                ];
            })
            ->schema(function (): array {
                $term = $this->resolvedScheduleTerm();
                $minDate = $term instanceof Term ? $term->starts_on->toDateString() : null;
                $maxDate = $term instanceof Term ? $term->ends_on->toDateString() : null;

                return [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        DatePicker::make('starts_on')
                            ->label('Start date')
                            ->native(true)
                            ->minDate($minDate)
                            ->maxDate($maxDate)
                            ->required()
                            ->live(),
                        DatePicker::make('ends_on')
                            ->label('End date')
                            ->native(true)
                            ->minDate(fn (Get $get): ?string => filled($get('starts_on')) ? (string) $get('starts_on') : $minDate)
                            ->maxDate($maxDate)
                            ->required(),
                    ]),
                    CheckboxList::make('section_ids')
                        ->label('Affected classes')
                        ->helperText('Select the classes you are unable to teach during these dates.')
                        ->options(fn (): array => $this->ownPublishedSectionOptions())
                        ->required(),
                    Textarea::make('reason')
                        ->label('Reason')
                        ->placeholder('e.g., Medical leave, official seminar, emergency absence')
                        ->rows(3)
                        ->maxLength(500)
                        ->required(),
                ];
            })
            ->action(function (array $data): void {
                $faculty = auth()->user();
                $term = $this->resolvedScheduleTerm();
                $version = $this->currentVersion();

                abort_unless(
                    $faculty instanceof User
                    && $term instanceof Term
                    && $version instanceof PublishedTimetableVersion
                    && $this->canReportUnavailable(),
                    403,
                );

                $sectionIds = array_values(array_filter(array_map('intval', is_array($data['section_ids'] ?? null) ? $data['section_ids'] : [])));

                app(ManageFacultySubstitution::class)->notifyUnavailabilityNotice(
                    term: $term,
                    version: $version,
                    faculty: $faculty,
                    startsOn: CarbonImmutable::parse((string) ($data['starts_on'] ?? now()->toDateString())),
                    endsOn: CarbonImmutable::parse((string) ($data['ends_on'] ?? now()->toDateString())),
                    reason: (string) ($data['reason'] ?? ''),
                    sectionIds: $sectionIds,
                );

                Notification::make()
                    ->title('Unavailability notice sent')
                    ->body('The Registrar has been notified. Your official schedule remains unchanged until a substitute is assigned.')
                    ->success()
                    ->send();
            });
    }

    private function canReportUnavailable(): bool
    {
        $term = $this->resolvedScheduleTerm();
        $version = $this->currentVersion();

        return $term instanceof Term
            && $term->state !== Term::StateClosed
            && $version instanceof PublishedTimetableVersion
            && $version->state === PublishedTimetableVersion::StatePublished
            && $this->ownPublishedSectionOptions() !== [];
    }

    private function resolvedScheduleTerm(): ?Term
    {
        $version = $this->currentVersion();
        if ($version instanceof PublishedTimetableVersion && $version->term instanceof Term) {
            return $version->term;
        }

        return $this->termId !== null ? Term::query()->find($this->termId) : null;
    }

    /** @return array<int, string> */
    private function ownPublishedSectionOptions(): array
    {
        $version = $this->currentVersion();
        $facultyId = auth()->id();

        if (! $version instanceof PublishedTimetableVersion || ! is_numeric($facultyId)) {
            return [];
        }

        $options = [];
        $meetings = $version->meetings()
            ->where('faculty_user_id', (int) $facultyId)
            ->with([
                'classOffering.courseRevision.course',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
            ])
            ->get();

        foreach ($meetings as $meeting) {
            $section = $meeting->classOffering;
            if (! $section instanceof Section || isset($options[(int) $section->id])) {
                continue;
            }

            $spec = $section->courseRevision;
            if (! $spec instanceof CourseSpecification) {
                $demand = $meeting->schedulingDemand;
                if ($demand instanceof SchedulingDemand) {
                    $spec = $demand->courseComponent->courseSpecification
                        ?? $demand->termOffering->courseSpecification();
                }
            }
            $code = $spec instanceof CourseSpecification && $spec->course instanceof Course
                ? (string) $spec->course->code
                : 'Subject';
            $options[(int) $section->id] = "{$code} ({$section->code})";
        }

        asort($options);

        return $options;
    }

    public function printScheduleAction(): Action
    {
        return Action::make('printSchedule')
            ->label('Print schedule')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (): bool => ! $this->hasFilteredPrint()
                && ($this->currentVersion() instanceof PublishedTimetableVersion || $this->externallyArrangedClasses() !== []))
            ->url(fn (): ?string => $this->facultySchedulePrintUrl())
            ->openUrlInNewTab();
    }

    public function printAllScheduleAction(): Action
    {
        return Action::make('printAllSchedule')
            ->label('Print all')
            ->icon(Heroicon::OutlinedPrinter)
            ->url(fn (): ?string => $this->facultySchedulePrintUrl())
            ->openUrlInNewTab();
    }

    public function printFilteredScheduleAction(): Action
    {
        return Action::make('printFilteredSchedule')
            ->label('Print filtered')
            ->icon(Heroicon::OutlinedPrinter)
            ->url(fn (): ?string => ($version = $this->currentVersion())
                ? route('faculty.schedule.print', [
                    'timetable_version' => $version->id,
                    'scope' => 'filtered',
                    'view' => $this->scheduleView,
                    ...$this->scheduleCriteria(),
                ])
                : null)
            ->openUrlInNewTab();
    }

    private function hasFilteredPrint(): bool
    {
        return $this->currentVersion() instanceof PublishedTimetableVersion
            && $this->scheduleCriteria() !== [];
    }

    private function facultySchedulePrintUrl(): ?string
    {
        $version = $this->currentVersion();

        if ($version instanceof PublishedTimetableVersion) {
            return route('faculty.schedule.print', [
                'timetable_version' => $version->id,
                'view' => $this->scheduleView,
                'return_filters' => $this->scheduleCriteria(),
            ]);
        }

        if ($this->termId !== null && $this->externallyArrangedClasses() !== []) {
            return route('faculty.schedule.print', [
                'term_id' => $this->termId,
                'view' => $this->scheduleView,
            ]);
        }

        return null;
    }

    public function setScheduleView(string $view): void
    {
        if (! in_array($view, ['week', 'list'], true)) {
            return;
        }

        $this->scheduleView = $view;
        $this->resetPage($this->getTablePaginationPageName());
    }

    /** @return array<string, int|string> */
    public function scheduleCriteria(): array
    {
        $criteria = ['search' => $this->tableSearch];
        foreach (['course_id', 'class_id', 'room_id', 'day_of_week', 'modality'] as $field) {
            $criteria[$field] = $this->tableFilters[$field]['value'] ?? null;
        }

        return FacultyScheduleFilters::normalize($criteria);
    }

    public function clearScheduleFilters(): void
    {
        $this->removeTableFilters();
        $this->resetTableSearch();
    }

    public function scheduleCriteriaDescription(): string
    {
        return FacultyScheduleFilters::describe($this->scheduleCriteria(), $this->assignedMeetings());
    }

    public function table(Table $table): Table
    {
        return $table
            ->extraAttributes(['class' => 'tala-data-table'])
            ->query($this->meetingsQuery())
            ->recordClasses(fn (SectionMeeting $record): ?string => $this->substitutionForMeeting($record) !== null ? 'tala-faculty-list-substitution' : null)
            ->paginated(fn (): bool => $this->scheduleView === 'list')
            ->content(function (): ?View {
                if ($this->scheduleView !== 'week') {
                    return null;
                }

                $version = $this->currentVersion();
                if (! $version instanceof PublishedTimetableVersion) {
                    return null;
                }

                $meetings = $this->scheduleCriteria() === []
                    ? $this->assignedMeetings()
                    : $this->getFilteredTableQuery()->get();
                if ($meetings->isEmpty()) {
                    return null;
                }

                return view('filament.components.faculty-schedule-week', [
                    'presentation' => $this->enrichPresentationWithSubstitutions(
                        TimetablePresentation::forPublished($version, $meetings, onlyPopulatedDays: true),
                    ),
                ]);
            })
            ->toolbarActions([])
            ->searchUsing(fn (Builder $query, string $search): Builder => FacultyScheduleFilters::search($query, $search))
            ->searchPlaceholder('Search classes or rooms')
            ->recordActions([$this->viewMeetingAction()])
            ->columns([
                TextColumn::make('schedulingDemand.termOffering.curriculumEntry.courseSpecification.title')
                    ->label('Subject')
                    ->description(function (SectionMeeting $record): ?string {
                        $code = $record->schedulingDemand?->termOffering?->curriculumEntry?->courseSpecification?->course?->code;
                        $componentType = $record->schedulingDemand?->courseComponent?->component_type;
                        $component = $componentType !== null
                            ? (CourseComponent::typeOptions()[$componentType] ?? str((string) $componentType)->headline()->toString())
                            : null;

                        $substitutionSummary = $this->substitutionSummaryLineForMeeting($record);

                        return collect([$code, $component, $substitutionSummary])->filter()->implode(' · ') ?: null;
                    })
                    ->wrap()
                    ->searchable(),
                TextColumn::make('schedulingDemand.sectionDeliveryGroup.section.code')
                    ->label('Class')
                    ->searchable(),
                TextColumn::make('meeting_time')
                    ->label('Time')
                    ->state(fn (SectionMeeting $record): string => self::timeRange($record))
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('room.code')
                    ->label('Room')
                    ->searchable()
                    ->placeholder('TBA'),
                TextColumn::make('modality')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => SectionMeeting::modalityOptions()[$state] ?? str((string) $state)->headline()->toString()),
                TextColumn::make('substitution_coverage')
                    ->label('Coverage')
                    ->visible(fn (): bool => $this->activeTermSubstitutions()->isNotEmpty())
                    ->state(function (SectionMeeting $record): ?string {
                        $sub = $this->substitutionForMeeting($record);
                        if (! $sub instanceof FacultySubstitution) {
                            return null;
                        }

                        return (int) $sub->substitute_faculty_user_id === (int) auth()->id()
                            ? 'Substituting'
                            : 'Covered by sub';
                    })
                    ->badge()
                    ->extraAttributes(fn (SectionMeeting $record): array => $this->substitutionForMeeting($record) !== null
                        ? ['class' => 'tala-faculty-list-sub-badge-cell']
                        : [])
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('day_of_week')
                    ->label('Day')
                    ->options(SectionMeeting::dayOptions())
                    ->query(fn (Builder $query, array $data): Builder => FacultyScheduleFilters::apply($query, ['day_of_week' => $data['value'] ?? null])),
                SelectFilter::make('modality')
                    ->options(SectionMeeting::modalityOptions())
                    ->query(fn (Builder $query, array $data): Builder => FacultyScheduleFilters::apply($query, ['modality' => $data['value'] ?? null])),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filters')->color('gray'))
            ->filtersResetAction(fn (Action $action): Action => $action->color('gray'))
            ->deferFilters(false)
            ->filtersFormWidth(Width::Medium)
            ->filtersFormColumns(['default' => 1, 'sm' => 2])
            ->groups([
                Group::make('day_of_week')
                    ->label('Day')
                    ->getTitleFromRecordUsing(fn (SectionMeeting $record): string => SectionMeeting::dayOptions()[(int) $record->day_of_week] ?? 'Unscheduled'),
            ])
            ->defaultGroup('day_of_week')
            ->groupingSettingsHidden()
            ->emptyStateHeading('No classes match your filters')
            ->emptyStateDescription('Clear your search or filters to see your full schedule.')
            ->emptyStateActions([])
            ->emptyStateIcon(Heroicon::OutlinedMagnifyingGlass)
            ->emptyState(view('filament.partials.collection-empty-state'));
    }

    public function viewMeetingAction(): Action
    {
        return Action::make('viewMeeting')
            ->label('Details')->color('gray')->icon(Heroicon::OutlinedEye)
            ->authorize(fn (SectionMeeting $record): bool => ($version = $this->currentVersion()) && $this->meetingsQuery()->where('published_timetable_version_id', $version->id)->whereKey($record)->exists())
            ->modalHeading('Class meeting')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalContent(function (SectionMeeting $record): View {
                $version = $this->currentVersion();
                abort_unless($version, 404);
                $owned = $this->meetingsQuery()->where('published_timetable_version_id', $version->id)->whereKey($record)->firstOrFail();
                $enrichedPresentation = $this->enrichPresentationWithSubstitutions(
                    TimetablePresentation::forPublished($version, collect([$owned])),
                );

                return view('filament.components.faculty-meeting-details', [
                    'meeting' => $enrichedPresentation['meetings'][0],
                ]);
            })
            ->modalSubmitAction(false)->modalCancelActionLabel('Close');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $faculty = auth()->user();
        $termResolver = app(FacultyActiveTermResolver::class);
        $term = $this->termId !== null
            ? Term::query()->with('academicYear')->find($this->termId)
            : $termResolver->resolve($faculty instanceof User ? $faculty : null);

        $assignedMeetings = $this->assignedMeetings();
        $meetings = $this->scheduleCriteria() === []
            ? $assignedMeetings
            : $this->getFilteredTableQuery()->get();
        $version = $this->currentVersion();
        $package = $this->termId === null ? null : TermCalendarPackage::query()
            ->where('term_id', $this->termId)
            ->where('state', TermCalendarPackage::StateActive)
            ->with('windows')
            ->first();
        $examinationPeriod = $package?->windows->first(
            fn (TermCalendarWindow $window): bool => $window->window_type === TermCalendarWindow::TypeExaminationPeriod,
        );

        $availabilityStatus = ($term instanceof Term && $faculty instanceof User)
            ? app(FacultyAvailabilityStatusProjection::class)->forFaculty($term, $faculty)
            : null;
        $affectedMeetings = collect($availabilityStatus['affected_meetings'] ?? [])
            ->map(fn (array $item): array => $this->describeAffectedMeeting($item))
            ->values()
            ->all();
        $hasLateAvailabilityImpact = collect($affectedMeetings)
            ->contains(fn (array $item): bool => $item['source'] === 'late_availability_impact');
        $externallyArrangedClasses = $this->externallyArrangedClasses();
        $scheduledClassCount = $assignedMeetings->pluck('schedulingDemand.sectionDeliveryGroup.section.id')->filter()->unique()->count();
        $totalClassCount = $scheduledClassCount + count($externallyArrangedClasses);

        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $activeSubstitutions = ($term instanceof Term && $faculty instanceof User)
            ? $this->activeTermSubstitutions()
                ->map(function (FacultySubstitution $sub) use ($faculty, $today): array {
                    $section = $sub->section;
                    $spec = null;
                    if ($section instanceof Section) {
                        $spec = $section->courseRevision;
                        if (! $spec instanceof CourseSpecification && $section->termOffering instanceof TermOffering) {
                            $spec = $section->termOffering->courseSpecification();
                        }
                    }
                    $courseCode = $spec?->course instanceof Course ? (string) $spec->course->code : 'Subject';
                    $sectionCode = $section instanceof Section ? (string) $section->code : '#'.$sub->section_id;
                    $isSubstitute = (int) $sub->substitute_faculty_user_id === (int) $faculty->id;
                    $origFaculty = $sub->originalFaculty;
                    $subFaculty = $sub->substituteFaculty;
                    $origName = $origFaculty instanceof User ? (string) $origFaculty->name : 'assigned teacher';
                    $subName = $subFaculty instanceof User ? (string) $subFaculty->name : 'substitute';

                    return [
                        'badge_label' => $isSubstitute ? 'Substituting' : 'Covered by sub',
                        'badge_color' => $isSubstitute ? 'success' : 'warning',
                        'course_section' => "{$courseCode} · {$sectionCode}",
                        'date_range' => $sub->dateRangeLabel().($sub->isCurrentlyActive($today) ? ' · Active now' : ' · Scheduled'),
                        'detail_line' => $isSubstitute
                            ? "Substituting for {$origName} — {$sub->reason}"
                            : "Covered by {$subName} — {$sub->reason}",
                    ];
                })
                ->values()
                ->all()
            : [];

        return [
            'term' => $term,
            'scopeTitle' => $term instanceof Term ? $termResolver->scopeTitle($term) : null,
            'scopeMeta' => $term instanceof Term ? $termResolver->scopeMeta($term, $package instanceof TermCalendarPackage) : null,
            'scheduleAlerts' => $faculty instanceof User ? WorkspaceNotificationMeta::unreadFacultyScheduleAlerts($faculty) : [],
            'academicCalendarUrl' => FacultyAcademicCalendar::getUrl(),
            'version' => $version,
            'presentation' => $version
                ? $this->enrichPresentationWithSubstitutions(TimetablePresentation::forPublished($version, $meetings))
                : null,
            'assignmentCount' => $assignedMeetings->count(),
            'isTermPublished' => $term instanceof Term && PublishedTimetableVersion::query()
                ->where('term_id', $term->id)
                ->where('state', PublishedTimetableVersion::StatePublished)
                ->exists(),
            'classCount' => $scheduledClassCount,
            'totalClassCount' => $totalClassCount,
            'teachingDayCount' => $assignedMeetings->pluck('day_of_week')->filter()->unique()->count(),
            'meetingsByDay' => $meetings->groupBy('day_of_week'),
            'externallyArrangedClasses' => $externallyArrangedClasses,
            'availabilityStatus' => $availabilityStatus,
            'affectedMeetings' => $affectedMeetings,
            'hasLateAvailabilityImpact' => $hasLateAvailabilityImpact,
            'activeSubstitutions' => $activeSubstitutions,
            'examinationPeriod' => $examinationPeriod,
        ];
    }

    /**
     * @return Collection<int, SectionMeeting>
     */
    private function assignedMeetings(): Collection
    {
        return $this->cachedAssignedMeetings ??= $this->meetingsQuery()->get();
    }

    /**
     * @return list<array{course_code:string,course_title:string,section_code:string,role:string,units:string,enrolled_count:int,note:string}>
     */
    private function externallyArrangedClasses(): array
    {
        if ($this->cachedExternallyArrangedClasses !== null) {
            return $this->cachedExternallyArrangedClasses;
        }

        $facultyId = auth()->id();

        if ($this->termId === null || $facultyId === null) {
            return $this->cachedExternallyArrangedClasses = [];
        }

        $assignments = ClassOfferingTeachingAssignment::query()
            ->with([
                'termOffering.curriculumEntry.courseSpecification.course',
                'section',
            ])
            ->where('faculty_user_id', $facultyId)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->whereHas('termOffering', fn (Builder $query): Builder => $query
                ->where('term_id', $this->termId)
                ->where('state', '!=', TermOffering::StateCancelled)
                ->whereHas('curriculumEntry.courseSpecification', fn (Builder $specQuery): Builder => $specQuery
                    ->where('scheduling_treatment', CourseSpecification::SchedulingExternallyArranged)))
            ->where(function (Builder $query): void {
                $query->whereNull('section_id')
                    ->orWhereHas('section', fn (Builder $sectionQuery): Builder => $sectionQuery->where('state', '!=', Section::StateCancelled));
            })
            ->orderBy('id')
            ->get();

        if ($assignments->isEmpty()) {
            return $this->cachedExternallyArrangedClasses = [];
        }

        $sectionIds = $assignments->pluck('section_id')->filter()->unique()->values()->all();
        $offeringIds = $assignments->pluck('term_offering_id')->filter()->unique()->values()->all();

        $enrolledBySection = $sectionIds === []
            ? collect()
            : CourseEnrollment::query()
                ->whereIn('section_id', $sectionIds)
                ->where('status', CourseEnrollment::StatusActive)
                ->where('is_current', true)
                ->selectRaw('section_id, COUNT(*) as total')
                ->groupBy('section_id')
                ->pluck('total', 'section_id');

        $enrolledByOffering = $offeringIds === []
            ? collect()
            : CourseEnrollment::query()
                ->whereIn('term_offering_id', $offeringIds)
                ->where('status', CourseEnrollment::StatusActive)
                ->where('is_current', true)
                ->selectRaw('term_offering_id, COUNT(*) as total')
                ->groupBy('term_offering_id')
                ->pluck('total', 'term_offering_id');

        return $this->cachedExternallyArrangedClasses = $assignments
            ->map(function (ClassOfferingTeachingAssignment $assignment) use ($enrolledBySection, $enrolledByOffering): array {
                $spec = $assignment->termOffering?->curriculumEntry?->courseSpecification;
                $course = $spec?->course;
                $enrolledCount = $assignment->section_id !== null
                    ? (int) ($enrolledBySection->get($assignment->section_id) ?? 0)
                    : (int) ($enrolledByOffering->get($assignment->term_offering_id) ?? 0);

                return [
                    'course_code' => (string) ($course?->code ?? 'Subject'),
                    'course_title' => (string) ($spec?->title ?? $course?->code ?? 'Externally arranged subject'),
                    'section_code' => (string) ($assignment->section?->code ?: 'Term offering'),
                    'role' => $assignment->role === ClassOfferingTeachingAssignment::RoleDesignated ? 'Designated instructor' : 'Co-faculty',
                    'units' => $spec?->credit_units !== null
                        ? rtrim(rtrim(number_format((float) $spec->credit_units, 2, '.', ''), '0'), '.').' units'
                        : '—',
                    'enrolled_count' => $enrolledCount,
                    'note' => 'Externally arranged · No fixed weekly room or time slot',
                ];
            })
            ->unique(fn (array $row): string => $row['course_code'].'|'.$row['section_code'].'|'.$row['role'])
            ->sortBy(['course_code', 'section_code'])
            ->values()
            ->all();
    }

    /**
     * @return Builder<SectionMeeting>
     */
    private function meetingsQuery(): Builder
    {
        $facultyId = auth()->id();
        $coveringPairs = $this->coveringSubstitutionPairs();

        return SectionMeeting::query()
            ->activeOfficial()
            ->with([
                'schedulingDemand.termOffering.term',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
                'schedulingDemand.sectionDeliveryGroup.section',
                'schedulingDemand.courseComponent',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'faculty',
                'room',
            ])
            ->where(function (Builder $query) use ($facultyId, $coveringPairs): void {
                $query->where('faculty_user_id', $facultyId);

                if ($coveringPairs !== []) {
                    $query->orWhere(function (Builder $subQuery) use ($coveringPairs): void {
                        foreach ($coveringPairs as $pair) {
                            $subQuery->orWhere(function (Builder $pairQuery) use ($pair): void {
                                $pairQuery
                                    ->where('faculty_user_id', $pair['original_faculty_user_id'])
                                    ->whereHas(
                                        'schedulingDemand.sectionDeliveryGroup',
                                        fn (Builder $groupQuery): Builder => $groupQuery->where('section_id', $pair['section_id']),
                                    );
                            });
                        }
                    });
                }
            })
            ->when(
                $this->termId !== null,
                fn (Builder $query): Builder => $query->whereHas(
                    'schedulingDemand.termOffering',
                    fn (Builder $query): Builder => $query->where('term_id', $this->termId),
                ),
                fn (Builder $query): Builder => $query->whereRaw('1 = 0'),
            )
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id');
    }

    private function currentVersion(): ?PublishedTimetableVersion
    {
        if ($this->resolvedCurrentVersion) {
            return $this->cachedCurrentVersion;
        }

        $this->resolvedCurrentVersion = true;

        if ($this->termId === null) {
            return $this->cachedCurrentVersion = null;
        }

        $facultyId = auth()->id();
        $coveringPairs = $this->coveringSubstitutionPairs();

        return $this->cachedCurrentVersion = PublishedTimetableVersion::query()
            ->with(['scheduleRun', 'term.academicYear'])
            ->where('term_id', $this->termId)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->whereHas('meetings', function (Builder $query) use ($facultyId, $coveringPairs): void {
                $query->where('faculty_user_id', $facultyId);

                if ($coveringPairs !== []) {
                    $query->orWhere(function (Builder $subQuery) use ($coveringPairs): void {
                        foreach ($coveringPairs as $pair) {
                            $subQuery->orWhere(function (Builder $pairQuery) use ($pair): void {
                                $pairQuery
                                    ->where('faculty_user_id', $pair['original_faculty_user_id'])
                                    ->where('section_id', $pair['section_id']);
                            });
                        }
                    });
                }
            })
            ->latest('version')
            ->first();
    }

    /**
     * Active or upcoming temporary substitutions involving the logged-in faculty for the selected term.
     *
     * @return Collection<int, FacultySubstitution>
     */
    private function activeTermSubstitutions(): Collection
    {
        if ($this->resolvedActiveTermSubstitutions) {
            return $this->cachedActiveTermSubstitutions ?? collect();
        }

        $this->resolvedActiveTermSubstitutions = true;
        $facultyId = auth()->id();

        if ($this->termId === null || ! is_numeric($facultyId)) {
            return $this->cachedActiveTermSubstitutions = collect();
        }

        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));

        return $this->cachedActiveTermSubstitutions = FacultySubstitution::query()
            ->where('term_id', $this->termId)
            ->currentOrUpcoming($today)
            ->where(function (Builder $query) use ($facultyId): void {
                $query->where('original_faculty_user_id', (int) $facultyId)
                    ->orWhere('substitute_faculty_user_id', (int) $facultyId);
            })
            ->with([
                'section.courseRevision.course',
                'section.termOffering.curriculumEntry.courseSpecification.course',
                'originalFaculty:id,name',
                'substituteFaculty:id,name',
            ])
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * Pairs of (section_id, original_faculty_user_id) the logged-in faculty is temporarily covering.
     *
     * @return list<array{section_id:int,original_faculty_user_id:int}>
     */
    private function coveringSubstitutionPairs(): array
    {
        $facultyId = auth()->id();
        if (! is_numeric($facultyId)) {
            return [];
        }

        return $this->activeTermSubstitutions()
            ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === (int) $facultyId)
            ->map(fn (FacultySubstitution $sub): array => [
                'section_id' => (int) $sub->section_id,
                'original_faculty_user_id' => (int) $sub->original_faculty_user_id,
            ])
            ->unique(fn (array $pair): string => $pair['section_id'].':'.$pair['original_faculty_user_id'])
            ->values()
            ->all();
    }

    private function substitutionForMeeting(SectionMeeting $record): ?FacultySubstitution
    {
        $sectionId = (int) ($record->schedulingDemand?->sectionDeliveryGroup?->section_id ?? 0);
        $meetingFacultyId = (int) ($record->faculty_user_id ?? 0);

        if ($sectionId <= 0 || $meetingFacultyId <= 0) {
            return null;
        }

        return $this->matchSubstitution($sectionId, $meetingFacultyId);
    }

    private function matchSubstitution(int $sectionId, int $meetingFacultyId): ?FacultySubstitution
    {
        $facultyId = auth()->id();
        if (! is_numeric($facultyId)) {
            return null;
        }

        $viewerId = (int) $facultyId;

        return $this->activeTermSubstitutions()->first(function (FacultySubstitution $sub) use ($sectionId, $meetingFacultyId, $viewerId): bool {
            if ((int) $sub->section_id !== $sectionId || (int) $sub->original_faculty_user_id !== $meetingFacultyId) {
                return false;
            }

            if ($meetingFacultyId === $viewerId) {
                return (int) $sub->original_faculty_user_id === $viewerId;
            }

            return (int) $sub->substitute_faculty_user_id === $viewerId;
        });
    }

    private function substitutionSummaryLineForMeeting(SectionMeeting $record): ?string
    {
        $sub = $this->substitutionForMeeting($record);
        if (! $sub instanceof FacultySubstitution) {
            return null;
        }

        $dateLabel = self::shortSubstitutionDateRange($sub);
        $isSubstitute = (int) $sub->substitute_faculty_user_id === (int) auth()->id();

        if ($isSubstitute) {
            $origName = $sub->originalFaculty instanceof User ? (string) $sub->originalFaculty->name : 'assigned teacher';

            return "Substituting for {$origName} · {$dateLabel}";
        }

        $subName = $sub->substituteFaculty instanceof User ? (string) $sub->substituteFaculty->name : 'Substitute';

        return "Sub: {$subName} · {$dateLabel}";
    }

    /**
     * @param  array<string, mixed>  $presentation
     * @return array<string, mixed>
     */
    private function enrichPresentationWithSubstitutions(array $presentation): array
    {
        $substitutions = $this->activeTermSubstitutions();
        if ($substitutions->isEmpty() || ! is_array($presentation['meetings'] ?? null)) {
            return $presentation;
        }

        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $viewerId = (int) (auth()->id() ?? 0);

        $presentation['meetings'] = array_map(function (array $meeting) use ($today, $viewerId): array {
            $sectionId = isset($meeting['sectionId']) ? (int) $meeting['sectionId'] : 0;
            $meetingFacultyId = isset($meeting['facultyId']) ? (int) $meeting['facultyId'] : 0;

            if ($sectionId <= 0 || $meetingFacultyId <= 0) {
                return $meeting;
            }

            $sub = $this->matchSubstitution($sectionId, $meetingFacultyId);
            if (! $sub instanceof FacultySubstitution) {
                return $meeting;
            }

            $subFac = $sub->substituteFaculty;
            $origFac = $sub->originalFaculty;
            $isSubstitute = (int) $sub->substitute_faculty_user_id === $viewerId;

            $meeting['activeSubstitution'] = [
                'id' => (int) $sub->id,
                'role' => $isSubstitute ? 'substitute' : 'leaving',
                'substitute_name' => $subFac instanceof User ? (string) $subFac->name : 'Substitute',
                'original_name' => $origFac instanceof User ? (string) $origFac->name : '',
                'date_range' => $sub->dateRangeLabel(),
                'short_date_range' => self::shortSubstitutionDateRange($sub),
                'is_active_today' => $sub->isCurrentlyActive($today),
                'reason' => (string) $sub->reason,
            ];

            return $meeting;
        }, $presentation['meetings']);

        return $presentation;
    }

    public static function shortSubstitutionDateRange(FacultySubstitution $sub): string
    {
        if ($sub->starts_on->isSameDay($sub->ends_on)) {
            return $sub->starts_on->format('M j');
        }

        if ($sub->starts_on->year === $sub->ends_on->year && $sub->starts_on->month === $sub->ends_on->month) {
            return $sub->starts_on->format('M j').'–'.$sub->ends_on->format('j');
        }

        if ($sub->starts_on->year === $sub->ends_on->year) {
            return $sub->starts_on->format('M j').'–'.$sub->ends_on->format('M j');
        }

        return $sub->dateRangeLabel();
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{source:string,badge_label:string,badge_color:string,course_section:string,schedule_line:string,detail_line:string}
     */
    private function describeAffectedMeeting(array $item): array
    {
        $source = (string) ($item['source'] ?? 'schedule_revision');
        $courseSection = collect([
            $item['course_code'] ?? $item['course_title'] ?? null,
            $item['section_code'] ?? null,
        ])->filter()->implode(' · ') ?: 'Assigned class';

        $dayLabel = (string) ($item['day_label'] ?? 'Unknown day');
        $timeLabel = (string) ($item['time_label'] ?? '–');

        if ($source === 'late_availability_impact') {
            $detail = collect([
                'Outside your recorded availability',
                filled($item['reason'] ?? null) ? (string) $item['reason'] : null,
            ])->filter()->implode(' · ');

            return [
                'source' => $source,
                'badge_label' => 'Under review',
                'badge_color' => 'warning',
                'course_section' => $courseSection,
                'schedule_line' => $dayLabel.' · '.$timeLabel,
                'detail_line' => $detail,
            ];
        }

        $scheduleLine = $dayLabel.' · '.$timeLabel;
        $oldSnapshot = is_array($item['old_snapshot'] ?? null) ? $item['old_snapshot'] : [];
        $oldDay = isset($oldSnapshot['day_of_week']) ? (int) $oldSnapshot['day_of_week'] : null;
        $oldStart = is_string($oldSnapshot['starts_at'] ?? null) ? $oldSnapshot['starts_at'] : null;
        $oldEnd = is_string($oldSnapshot['ends_at'] ?? null) ? $oldSnapshot['ends_at'] : null;

        if ($oldDay !== null && $oldStart !== null && $oldEnd !== null
            && ($oldDay !== (int) ($item['day_of_week'] ?? 0)
                || substr($oldStart, 0, 5) !== substr((string) ($item['starts_at'] ?? ''), 0, 5)
                || substr($oldEnd, 0, 5) !== substr((string) ($item['ends_at'] ?? ''), 0, 5))) {
            $oldDayLabel = SectionMeeting::dayOptions()[$oldDay] ?? 'Unknown day';
            $oldTimeLabel = self::formatDisplayClock($oldStart).'–'.self::formatDisplayClock($oldEnd);
            $scheduleLine = 'Was '.$oldDayLabel.' · '.$oldTimeLabel.' → Now '.$dayLabel.' · '.$timeLabel;
        }

        $effective = $item['effective_date'] ?? null;
        $effectiveText = method_exists($effective, 'format')
            ? 'Effective '.$effective->format('M j, Y')
            : null;
        $detailLine = collect([
            $effectiveText,
            filled($item['reason'] ?? null) ? (string) $item['reason'] : null,
        ])->filter()->implode(' · ');

        return [
            'source' => $source,
            'badge_label' => (string) ($item['change_type_label'] ?? 'Schedule update'),
            'badge_color' => 'info',
            'course_section' => $courseSection,
            'schedule_line' => $scheduleLine,
            'detail_line' => $detailLine !== '' ? $detailLine : 'Updated class schedule.',
        ];
    }

    private static function formatDisplayClock(string $time): string
    {
        return CarbonImmutable::createFromFormat(
            '!H:i',
            substr($time, 0, 5),
            (string) config('app.display_timezone', 'Asia/Manila'),
        )->format('g:i A');
    }

    private static function timeRange(SectionMeeting $meeting): string
    {
        return collect([$meeting->starts_at, $meeting->ends_at])
            ->map(fn (mixed $time): string => CarbonImmutable::createFromFormat('H:i:s', (string) $time)->format('g:i A'))
            ->implode('–');
    }
}
