<?php

namespace App\Filament\Pages;

use App\Actions\Scheduling\FacultyAvailabilityChangeRequestService;
use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\FacultyTermWorkloadProjection;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeclaration;
use App\Models\CourseComponent;
use App\Models\CourseSpecification;
use App\Models\FacultyAvailabilityDeadline;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultyTermLoadOverride;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use App\Support\FacultyActiveTermResolver;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use UnitEnum;

class MyAvailability extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Faculty';

    protected static ?string $navigationLabel = 'My availability';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'My availability';

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected string $view = 'filament.pages.my-availability';

    /** @var array<string, string> */
    protected array $extraBodyAttributes = ['class' => 'tala-faculty-availability-page'];

    #[Url]
    public ?int $termId = null;

    public ?int $editorTermId = null;

    public ?string $availabilityMode = null;

    /** @var array<int, bool> */
    public array $enabledDays = [];

    /** @var array<int, list<array{start_time:string,end_time:string}>> */
    public array $dayWindows = [];

    public string $correctionReason = '';

    /** @var array<int, bool> Days whose time dropdowns stay open even when they match a preset. */
    public array $customDays = [];

    public string $changeRequestMessage = '';

    private const ShortDayNames = [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];

    public function mount(): void
    {
        if ($this->termId !== null) {
            abort_unless(Term::query()->whereKey($this->termId)->exists(), 404);
        } else {
            $user = auth()->user();
            $this->termId = app(FacultyActiveTermResolver::class)->resolveId($user instanceof User ? $user : null);
        }

        $this->syncEditorState();
    }

    public static function canAccess(): bool
    {
        return FacultyOverview::canAccess();
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [];
    }

    public function hasExistingDeclaration(): bool
    {
        return $this->declarationsQuery()->exists();
    }

    public function hasPublishedTimetable(?Term $term = null): bool
    {
        $targetTerm = $term ?? ($this->termId !== null ? Term::query()->find($this->termId) : null);

        if (! $targetTerm instanceof Term) {
            return false;
        }

        if (PublishedTimetableVersion::query()
            ->where('term_id', $targetTerm->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->exists()) {
            return true;
        }

        return ScheduleGenerationRun::query()
            ->where('term_id', $targetTerm->id)
            ->where('status', ScheduleGenerationRun::StatusPublished)
            ->doesntHave('timetableVersions')
            ->exists();
    }

    public function isAvailabilityLocked(): bool
    {
        return $this->isSelectedTermClosed()
            || $this->isRegistrarMarkedNotTeaching()
            || $this->isLockedByPublication();
    }

    /**
     * After publication the official timetable depends on the sent availability, so changes go
     * through a change request to the Registrar.
     */
    public function isLockedByPublication(?Term $term = null): bool
    {
        return $this->hasExistingDeclaration() && $this->hasPublishedTimetable($term);
    }

    /**
     * One-click day choice: off, morning, afternoon, all day, or custom times.
     */
    public function setDayPreset(int $day, string $preset): void
    {
        if ($this->isAvailabilityLocked()) {
            return;
        }

        $row = $this->gridRowForDay($day);

        if ($preset === 'off') {
            unset($this->enabledDays[$day], $this->dayWindows[$day], $this->customDays[$day]);
            $this->resetErrorBag('teachingWindows');

            return;
        }

        if (! $row instanceof TermTeachingGridRow) {
            return;
        }

        if ($preset === 'custom') {
            $this->customDays[$day] = true;
            if (empty($this->enabledDays[$day])) {
                $this->applyDayRange($day, $this->presetBounds($row, 'all'));
            }

            return;
        }

        $bounds = $this->presetBounds($row, $preset);
        if ($bounds === null) {
            return;
        }

        unset($this->customDays[$day]);
        $this->applyDayRange($day, $bounds);
    }

    public function submitChangeRequest(): void
    {
        $faculty = auth()->user();
        abort_unless($faculty instanceof User, 403);

        try {
            app(FacultyAvailabilityChangeRequestService::class)->submit($this->selectedTerm(), $faculty, $this->changeRequestMessage);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('changeRequestMessage', $message);
                }
            }

            return;
        }

        $this->changeRequestMessage = '';
        $this->resetErrorBag('changeRequestMessage');

        Notification::make()
            ->title('Request sent to the Registrar')
            ->body('You will get a notification when they update your availability or reply.')
            ->success()
            ->send();
    }

    public function cancelEdits(): void
    {
        $this->syncEditorState();
    }

    public function toggleDay(int $day): void
    {
        if ($this->isAvailabilityLocked()) {
            return;
        }

        if (! empty($this->enabledDays[$day])) {
            unset($this->enabledDays[$day], $this->dayWindows[$day]);
            $this->resetErrorBag('teachingWindows');

            return;
        }

        $row = $this->gridRowForDay($day);
        if (! $row instanceof TermTeachingGridRow) {
            return;
        }

        $this->enabledDays[$day] = true;
        $this->dayWindows[$day] = [[
            'start_time' => substr((string) $row->starts_at, 0, 5),
            'end_time' => substr((string) $row->ends_at, 0, 5),
        ]];
        ksort($this->enabledDays);
        ksort($this->dayWindows);
        $this->resetErrorBag('teachingWindows');
    }

    public function addDayRange(int $day): void
    {
        if ($this->isAvailabilityLocked()) {
            return;
        }

        $row = $this->gridRowForDay($day);
        if (! $row instanceof TermTeachingGridRow) {
            return;
        }

        $gridStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at);
        $gridEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at);
        if ($gridStart === null || $gridEnd === null || $gridStart >= $gridEnd) {
            return;
        }

        $existing = $this->dayWindows[$day] ?? [];
        $defaultStart = $gridStart;
        $defaultEnd = $gridEnd;

        if ($existing !== []) {
            $last = end($existing);
            $lastEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($last['end_time'] ?? ''));

            if ($lastEnd !== null && $lastEnd < $gridEnd) {
                $candidateStart = $lastEnd;
                foreach (is_array($row->breaks) ? $row->breaks : [] as $break) {
                    if (! is_array($break)) {
                        continue;
                    }
                    $bStart = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['starts_at'] ?? ''));
                    $bEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['ends_at'] ?? ''));
                    if ($bStart !== null && $bEnd !== null && $candidateStart >= $bStart && $candidateStart < $bEnd) {
                        $candidateStart = $bEnd;
                    }
                }

                if ($candidateStart < $gridEnd) {
                    $defaultStart = $candidateStart;
                    $defaultEnd = $gridEnd;
                }
            }
        }

        $this->enabledDays[$day] = true;
        $this->dayWindows[$day][] = [
            'start_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($defaultStart),
            'end_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($defaultEnd),
        ];
        ksort($this->enabledDays);
        ksort($this->dayWindows);
        $this->resetErrorBag('teachingWindows');
    }

    public function removeDayRange(int $day, int $index): void
    {
        if ($this->isAvailabilityLocked()) {
            return;
        }

        if (! isset($this->dayWindows[$day][$index])) {
            return;
        }

        unset($this->dayWindows[$day][$index]);
        $this->dayWindows[$day] = array_values($this->dayWindows[$day]);

        if ($this->dayWindows[$day] === []) {
            unset($this->enabledDays[$day], $this->dayWindows[$day]);
        }

        $this->resetErrorBag('teachingWindows');
    }

    public function updatedDayWindows(mixed $value, string $path): void
    {
        if ($this->isAvailabilityLocked()) {
            $this->syncEditorState();

            return;
        }

        $parts = explode('.', $path);
        if (count($parts) === 3 && $parts[2] === 'start_time') {
            $this->normalizeRangeEnd((int) $parts[0], (int) $parts[1]);
        }
    }

    public function copyDayToWeekdays(int $sourceDay): void
    {
        if ($this->isAvailabilityLocked()) {
            return;
        }

        $sourceRanges = $this->dayWindows[$sourceDay] ?? [];
        if ($sourceRanges === []) {
            return;
        }

        $package = $this->activePackage();
        if (! $package instanceof TermCalendarPackage) {
            return;
        }

        foreach ($package->teachingGridRows->sortBy('day_of_week') as $row) {
            $day = (int) $row->day_of_week;
            if ($day < 1 || $day > 5 || $day === $sourceDay) {
                continue;
            }

            $gridStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at);
            $gridEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at);
            if ($gridStart === null || $gridEnd === null || $gridStart >= $gridEnd) {
                continue;
            }

            $copied = [];
            foreach ($sourceRanges as $range) {
                $rStart = FacultyAvailabilityDeclaration::clockToMinutes((string) ($range['start_time'] ?? ''));
                $rEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($range['end_time'] ?? ''));
                if ($rStart === null || $rEnd === null) {
                    continue;
                }

                $cStart = max($gridStart, $rStart);
                $cEnd = min($gridEnd, $rEnd);
                if ($cStart < $cEnd) {
                    $copied[] = [
                        'start_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($cStart),
                        'end_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($cEnd),
                    ];
                }
            }

            if ($copied !== []) {
                $this->enabledDays[$day] = true;
                $this->dayWindows[$day] = $copied;
            }
        }

        ksort($this->enabledDays);
        ksort($this->dayWindows);
        $this->resetErrorBag('teachingWindows');
    }

    public function saveAvailability(): void
    {
        $faculty = auth()->user();
        abort_unless($faculty instanceof User, 403);

        if ($this->termId === null || $this->editorTermId !== $this->termId) {
            Notification::make()
                ->title('Term selection changed')
                ->body('Review availability for the selected term before saving.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $selectedTerm = $this->selectedTerm();
        $blockedReason = match (true) {
            $selectedTerm->state === Term::StateClosed => 'This term is closed, so availability can no longer change.',
            $this->isRegistrarMarkedNotTeaching() => 'The Registrar marked you as not teaching this term.',
            ! $this->hasActiveCoreCalendar() => 'The teaching calendar for this term is not active right now.',
            $this->isLockedByPublication($selectedTerm) => 'The official timetable was just published. Send the Registrar a change request instead.',
            default => null,
        };

        if ($blockedReason !== null) {
            $this->syncEditorState();

            Notification::make()
                ->title('Your availability was not saved')
                ->body($blockedReason)
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        $hasExistingDeclaration = $this->hasExistingDeclaration();
        $this->resetValidation();

        if (! in_array($this->availabilityMode, [
            FacultyAvailabilityDeclaration::ModeWindows,
            FacultyAvailabilityDeclaration::ModeAnyApproved,
            FacultyAvailabilityDeclaration::ModeCannotTeach,
        ], true)) {
            $this->addError('availabilityMode', 'Choose how you can teach this term.');

            return;
        }

        if ($hasExistingDeclaration && blank(trim($this->correctionReason))) {
            $this->addError('correctionReason', 'Say briefly what changed, for example “I now teach elsewhere on Fridays.”');

            return;
        }

        $windows = $this->availabilityMode === FacultyAvailabilityDeclaration::ModeWindows
            ? $this->compiledDraftWindows()
            : [];

        try {
            app(RecordFacultyAvailabilityDeclaration::class)->execute(
                term: $this->selectedTerm(),
                faculty: $faculty,
                actor: $faculty,
                correctionReason: filled(trim($this->correctionReason)) ? trim($this->correctionReason) : null,
                availabilityMode: $this->availabilityMode,
                teachingWindows: $windows,
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $mappedKey = match ((string) $key) {
                    'availability_mode' => 'availabilityMode',
                    'correction_reason' => 'correctionReason',
                    'teaching_windows' => 'teachingWindows',
                    default => (string) $key,
                };
                foreach ($messages as $message) {
                    $this->addError($mappedKey, $message);
                }
            }

            return;
        }

        $this->syncEditorState();

        $postSaveStatus = app(FacultyAvailabilityStatusProjection::class)->forFaculty($selectedTerm, $faculty);
        $lateImpactMeetings = $postSaveStatus['late_impact_meetings'] ?? [];

        if ($lateImpactMeetings !== []) {
            $conflictCount = collect($lateImpactMeetings)
                ->map(fn (array $meeting): string => $meeting['section_id'] !== null
                    ? 's:'.$meeting['section_id']
                    : 'm:'.($meeting['section_meeting_id'] ?? ''))
                ->unique()
                ->count();

            Notification::make()
                ->title(sprintf(
                    'Availability saved: conflicts with %d published %s',
                    $conflictCount,
                    Str::plural('class', $conflictCount),
                ))
                ->body('Your current classes stay as scheduled until the Registrar publishes an updated timetable.')
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title('Availability response saved')
            ->body('The Registrar can use your response to plan teaching assignments for this term.')
            ->success()
            ->send();
    }

    public function stateHeading(?string $effectiveMode): string
    {
        return match ($effectiveMode) {
            FacultyAvailabilityDeclaration::ModeWindows => 'Only on certain days',
            FacultyAvailabilityDeclaration::ModeAnyApproved => 'Any time during school hours',
            FacultyAvailabilityDeclaration::ModeCannotTeach => 'Not teaching this term',
            FacultyAvailabilityDeclaration::ModeLegacyUnavailability => 'Available except recorded unavailable times',
            default => 'Not submitted yet',
        };
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $term = $this->termId !== null
            ? Term::query()->with('academicYear')->find($this->termId)
            : null;
        $faculty = auth()->user();

        $status = ($term instanceof Term && $faculty instanceof User)
            ? app(FacultyAvailabilityStatusProjection::class)->forFaculty($term, $faculty)
            : null;

        /** @var TermCalendarPackage|null $package */
        $package = $status['active_calendar_package'] ?? null;
        /** @var FacultyAvailabilityDeclaration|null $currentDeclaration */
        $currentDeclaration = $status['latest_declaration'] ?? null;
        $deadlineSource = $term instanceof Term
            ? FacultyAvailabilityDeadline::query()->where('term_id', $term->id)->latest('id')->first()
            : null;

        $outsideGridKeys = collect($status['outside_grid_windows'] ?? [])
            ->mapWithKeys(fn (array $window): array => [
                sprintf('%d|%s|%s', $window['day_of_week'], $window['start_time'], $window['end_time']) => (string) $window['reason'],
            ]);

        $teachingWindows = collect($status['teaching_windows'] ?? [])
            ->sortBy([['day_of_week', 'asc'], ['start_time', 'asc']])
            ->map(function (array $window) use ($outsideGridKeys): array {
                $key = sprintf('%d|%s|%s', $window['day_of_week'], $window['start_time'], $window['end_time']);

                return [
                    'day' => SectionMeeting::dayOptions()[(int) $window['day_of_week']] ?? 'Unknown day',
                    'time' => $this->displayIntervalTime((string) $window['start_time']).'–'.$this->displayIntervalTime((string) $window['end_time']),
                    'outside_reason' => $outsideGridKeys->get($key),
                ];
            })
            ->values();

        $legacyUnavailableTimes = collect($status['hard_unavailability'] ?? [])
            ->sortBy([['day_of_week', 'asc'], ['starts_at', 'asc']])
            ->map(fn (array $interval): array => [
                'day' => SectionMeeting::dayOptions()[(int) $interval['day_of_week']] ?? 'Unknown day',
                'time' => $this->displayIntervalTime((string) $interval['starts_at']).'–'.$this->displayIntervalTime((string) $interval['ends_at']),
            ])
            ->values();

        $hasActiveCoreCalendar = (bool) ($status['has_active_core_calendar'] ?? false);
        $isTermClosed = $term instanceof Term && $term->state === Term::StateClosed;
        $registrarNotTeaching = (bool) ($status['registrar_not_teaching'] ?? false);
        $registrarNotTeachingReason = $status['registrar_not_teaching_reason'] ?? null;
        $hasDeclaration = (bool) ($status['has_declaration'] ?? false);
        $hasPublishedTimetable = $term instanceof Term && $this->hasPublishedTimetable($term);
        $lockedByPublication = $hasDeclaration && $hasPublishedTimetable;
        $canEditAvailability = $hasActiveCoreCalendar
            && ! $isTermClosed
            && ! $registrarNotTeaching
            && ! $lockedByPublication;
        $changeRequestService = app(FacultyAvailabilityChangeRequestService::class);
        $openChangeRequest = $status['change_request'] ?? null;
        $latestChangeRequest = ($term instanceof Term && $faculty instanceof User)
            ? $changeRequestService->latestRequest($term, $faculty)
            : null;
        $answeredChangeRequest = $latestChangeRequest !== null && ! $latestChangeRequest->isOpen()
            ? $latestChangeRequest
            : null;

        $draftWindows = $canEditAvailability && $this->availabilityMode === FacultyAvailabilityDeclaration::ModeWindows
            ? $this->compiledDraftWindows()
            : [];

        $liveHoursSummary = $canEditAvailability && $this->availabilityMode === FacultyAvailabilityDeclaration::ModeWindows
            ? $this->weeklyHoursSummaryFromWindows($draftWindows, $package)
            : ($currentDeclaration instanceof FacultyAvailabilityDeclaration && $currentDeclaration->effectiveMode() === FacultyAvailabilityDeclaration::ModeWindows
                ? $this->weeklyHoursSummaryFromWindows($currentDeclaration->normalizedTeachingWindows(), $package)
                : null);

        $breakSplitWarning = $canEditAvailability && $this->availabilityMode === FacultyAvailabilityDeclaration::ModeWindows
            ? $this->breakSplitDurationWarning($term, $faculty, $package, $draftWindows)
            : null;

        $hoursTarget = $this->computeHoursTarget(
            term: $term,
            faculty: $faculty,
            package: $package,
            currentDeclaration: $currentDeclaration,
            draftWindows: $draftWindows,
            canEditAvailability: $canEditAvailability,
            registrarNotTeaching: $registrarNotTeaching,
        );

        $approvedWeekdayCount = $package instanceof TermCalendarPackage
            ? $package->teachingGridRows->filter(fn (TermTeachingGridRow $row): bool => $row->day_of_week >= 1 && $row->day_of_week <= 5)->count()
            : 0;

        $deadlineLabel = $deadlineSource?->due_at?->timezone((string) config('app.display_timezone', 'Asia/Manila'))->format('M j, Y · g:i A');
        $isPastDeadline = $deadlineSource?->due_at !== null && $deadlineSource->due_at->isPast();
        $scopePill = match (true) {
            $deadlineLabel === null || $isTermClosed || $registrarNotTeaching || $hasDeclaration => null,
            $isPastDeadline => 'Reply was due '.$deadlineLabel,
            default => 'Reply by '.$deadlineLabel,
        };

        $activeTermResolver = app(FacultyActiveTermResolver::class);
        $scopeTitle = $term instanceof Term ? $activeTermResolver->scopeTitle($term) : null;
        $scopeMeta = $term instanceof Term
            ? $activeTermResolver->scopeMeta($term, $hasActiveCoreCalendar, $scopePill)
            : null;

        return [
            'term' => $term,
            'scopeTitle' => $scopeTitle,
            'scopeMeta' => $scopeMeta,
            'status' => $status,
            'hasActiveCoreCalendar' => $hasActiveCoreCalendar,
            'isTermClosed' => $isTermClosed,
            'canEditAvailability' => $canEditAvailability,
            'registrarNotTeaching' => $registrarNotTeaching,
            'registrarNotTeachingReason' => $registrarNotTeachingReason,
            'hasDeclaration' => $hasDeclaration,
            'hasPublishedTimetable' => $hasPublishedTimetable,
            'currentDeclaration' => $currentDeclaration,
            'effectiveMode' => $status['effective_mode'] ?? null,
            'statusHeading' => $registrarNotTeaching
                ? 'Not teaching (Registrar)'
                : $this->stateHeading($status['effective_mode'] ?? null),
            'teachingWindows' => $teachingWindows,
            'weeklyHoursSummary' => $liveHoursSummary,
            'hoursTarget' => $hoursTarget,
            'breakSplitWarning' => $breakSplitWarning,
            'legacyUnavailableTimes' => $legacyUnavailableTimes,
            'needsGridReview' => (bool) ($status['needs_grid_review'] ?? false),
            'hasPublishedImpact' => (bool) ($status['has_official_impact'] ?? false),
            'lateImpactMeetings' => $status['late_impact_meetings'] ?? [],
            'groupedApprovedHours' => $this->groupedApprovedHours($package),
            'editorDayRows' => $this->editorDayRows($package, $outsideGridKeys),
            'canCopyToWeekdays' => $approvedWeekdayCount > 1,
            'scopePill' => $scopePill,
            'isPastDeadline' => $isPastDeadline && ! $hasDeclaration,
            'lockedByPublication' => $lockedByPublication,
            'openChangeRequest' => $openChangeRequest,
            'answeredChangeRequest' => $answeredChangeRequest,
        ];
    }

    private function syncEditorState(): void
    {
        $this->editorTermId = $this->termId;
        $this->correctionReason = '';
        $this->resetValidation();
        $this->enabledDays = [];
        $this->dayWindows = [];
        $this->customDays = [];

        if ($this->termId === null) {
            $this->availabilityMode = null;

            return;
        }

        $latest = $this->declarationsQuery()->latest('version')->first();
        $effectiveMode = $latest?->effectiveMode();

        $this->availabilityMode = in_array($effectiveMode, [
            FacultyAvailabilityDeclaration::ModeWindows,
            FacultyAvailabilityDeclaration::ModeAnyApproved,
            FacultyAvailabilityDeclaration::ModeCannotTeach,
        ], true) ? $effectiveMode : null;

        if ($latest instanceof FacultyAvailabilityDeclaration && $effectiveMode === FacultyAvailabilityDeclaration::ModeWindows) {
            foreach ($latest->normalizedTeachingWindows() as $window) {
                $day = (int) $window['day_of_week'];
                $this->enabledDays[$day] = true;
                $this->dayWindows[$day][] = [
                    'start_time' => $window['start_time'],
                    'end_time' => $window['end_time'],
                ];
            }
            ksort($this->enabledDays);
            ksort($this->dayWindows);
        }
    }

    /** @return list<array{day_of_week:int,start_time:string,end_time:string}> */
    private function compiledDraftWindows(): array
    {
        $windows = [];
        foreach ($this->enabledDays as $day => $enabled) {
            if (! $enabled) {
                continue;
            }
            foreach ($this->dayWindows[(int) $day] ?? [] as $range) {
                $windows[] = [
                    'day_of_week' => (int) $day,
                    'start_time' => (string) ($range['start_time'] ?? ''),
                    'end_time' => (string) ($range['end_time'] ?? ''),
                ];
            }
        }

        return $windows;
    }

    private function normalizeRangeEnd(int $day, int $index): void
    {
        if (! isset($this->dayWindows[$day][$index])) {
            return;
        }

        $startMinutes = FacultyAvailabilityDeclaration::clockToMinutes((string) ($this->dayWindows[$day][$index]['start_time'] ?? ''));
        $endMinutes = FacultyAvailabilityDeclaration::clockToMinutes((string) ($this->dayWindows[$day][$index]['end_time'] ?? ''));
        $row = $this->gridRowForDay($day);
        $gridEnd = $row instanceof TermTeachingGridRow
            ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at)
            : null;

        if ($startMinutes !== null && ($endMinutes === null || $endMinutes <= $startMinutes)) {
            $nextEnd = $gridEnd !== null ? min($gridEnd, $startMinutes + 60) : ($startMinutes + 60);
            if ($gridEnd !== null && $nextEnd <= $startMinutes) {
                $nextEnd = $gridEnd;
            }
            $this->dayWindows[$day][$index]['end_time'] = FacultyAvailabilityDeclaration::minutesToHourMinute($nextEnd);
        }
    }

    /** @return Builder<FacultyAvailabilityDeclaration> */
    private function declarationsQuery(): Builder
    {
        $query = FacultyAvailabilityDeclaration::query()
            ->where('faculty_user_id', auth()->id());

        return $this->termId === null
            ? $query->whereRaw('1 = 0')
            : $query->where('term_id', $this->termId);
    }

    private function selectedTerm(): Term
    {
        abort_if($this->termId === null, 404);

        return Term::query()->findOrFail($this->termId);
    }

    private function hasActiveCoreCalendar(): bool
    {
        return $this->activePackage() instanceof TermCalendarPackage;
    }

    private function activePackage(): ?TermCalendarPackage
    {
        if ($this->termId === null) {
            return null;
        }

        return TermCalendarPackage::query()
            ->where('term_id', $this->termId)
            ->where('state', TermCalendarPackage::StateActive)
            ->with('teachingGridRows')
            ->first();
    }

    private function gridRowForDay(int $day): ?TermTeachingGridRow
    {
        $package = $this->activePackage();
        if (! $package instanceof TermCalendarPackage) {
            return null;
        }

        $row = $package->teachingGridRows->firstWhere('day_of_week', $day);

        return $row instanceof TermTeachingGridRow ? $row : null;
    }

    /** @return list<string> */
    private function groupedApprovedHours(?TermCalendarPackage $package): array
    {
        if (! $package instanceof TermCalendarPackage) {
            return [];
        }

        $package->loadMissing('teachingGridRows');
        $rows = $package->teachingGridRows->sortBy('day_of_week')->values();

        if ($rows->isEmpty()) {
            return [];
        }

        $groups = [];
        foreach ($rows as $row) {
            $hoursLabel = $this->displayIntervalTime((string) $row->starts_at).'–'.$this->displayIntervalTime((string) $row->ends_at);
            $breaks = collect(is_array($row->breaks) ? $row->breaks : [])
                ->filter(fn (mixed $break): bool => is_array($break) && filled($break['starts_at'] ?? null) && filled($break['ends_at'] ?? null))
                ->map(fn (array $break): string => $this->displayIntervalTime((string) $break['starts_at']).'–'.$this->displayIntervalTime((string) $break['ends_at']))
                ->values()
                ->all();
            $breaksLabel = $breaks !== [] ? 'Break '.implode(', ', $breaks) : null;
            $signature = $hoursLabel.'|'.($breaksLabel ?? '');

            if (! isset($groups[$signature])) {
                $groups[$signature] = [
                    'days' => [],
                    'hours' => $hoursLabel,
                    'breaks' => $breaksLabel,
                ];
            }

            $groups[$signature]['days'][] = (int) $row->day_of_week;
        }

        return collect($groups)
            ->map(function (array $group): string {
                $dayRange = $this->formatDayRun($group['days']);
                $suffix = $group['breaks'] !== null ? ' ('.$group['breaks'].')' : '';

                return $dayRange.' '.$group['hours'].$suffix;
            })
            ->values()
            ->all();
    }

    /** @param list<int> $days */
    private function formatDayRun(array $days): string
    {
        sort($days);
        $runs = [];
        $start = $days[0];
        $prev = $days[0];

        for ($i = 1, $count = count($days); $i < $count; $i++) {
            if ($days[$i] === $prev + 1) {
                $prev = $days[$i];

                continue;
            }
            $runs[] = [$start, $prev];
            $start = $days[$i];
            $prev = $days[$i];
        }
        $runs[] = [$start, $prev];

        return collect($runs)
            ->map(function (array $run): string {
                [$from, $to] = $run;
                $fromLabel = self::ShortDayNames[$from] ?? (string) $from;
                $toLabel = self::ShortDayNames[$to] ?? (string) $to;

                if ($from === $to) {
                    return $fromLabel;
                }

                if ($to === $from + 1) {
                    return $fromLabel.', '.$toLabel;
                }

                return $fromLabel.'–'.$toLabel;
            })
            ->implode(', ');
    }

    /**
     * @param  Collection<string, string>  $outsideGridKeys
     * @return list<array<string, mixed>>
     */
    /**
     * @return array{start: int, end: int}|null
     */
    private function presetBounds(TermTeachingGridRow $row, string $preset): ?array
    {
        $gridStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at);
        $gridEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at);

        if ($gridStart === null || $gridEnd === null || $gridStart >= $gridEnd) {
            return null;
        }

        $noon = 12 * 60;
        $splitsAtNoon = $gridStart < $noon && $gridEnd > $noon;

        return match ($preset) {
            'all' => ['start' => $gridStart, 'end' => $gridEnd],
            'morning' => $splitsAtNoon ? ['start' => $gridStart, 'end' => $noon] : null,
            'afternoon' => $splitsAtNoon ? ['start' => $noon, 'end' => $gridEnd] : null,
            default => null,
        };
    }

    /**
     * @param  array{start: int, end: int}|null  $bounds
     */
    private function applyDayRange(int $day, ?array $bounds): void
    {
        if ($bounds === null) {
            return;
        }

        $this->enabledDays[$day] = true;
        $this->dayWindows[$day] = [[
            'start_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($bounds['start']),
            'end_time' => FacultyAvailabilityDeclaration::minutesToHourMinute($bounds['end']),
        ]];
        ksort($this->enabledDays);
        ksort($this->dayWindows);
        $this->resetErrorBag('teachingWindows');
    }

    private function detectDayPreset(int $day, ?TermTeachingGridRow $row): string
    {
        if (empty($this->enabledDays[$day])) {
            return 'off';
        }

        if (! empty($this->customDays[$day]) || ! $row instanceof TermTeachingGridRow) {
            return 'custom';
        }

        $ranges = array_values($this->dayWindows[$day] ?? []);
        if (count($ranges) !== 1) {
            return 'custom';
        }

        $start = FacultyAvailabilityDeclaration::clockToMinutes(substr((string) ($ranges[0]['start_time'] ?? ''), 0, 5));
        $end = FacultyAvailabilityDeclaration::clockToMinutes(substr((string) ($ranges[0]['end_time'] ?? ''), 0, 5));

        foreach (['all', 'morning', 'afternoon'] as $preset) {
            $bounds = $this->presetBounds($row, $preset);
            if ($bounds !== null && $bounds['start'] === $start && $bounds['end'] === $end) {
                return $preset;
            }
        }

        return 'custom';
    }

    private function editorDayRows(?TermCalendarPackage $package, Collection $outsideGridKeys): array
    {
        $daysMap = SectionMeeting::dayOptions();
        $gridByDay = $package instanceof TermCalendarPackage
            ? $package->teachingGridRows->sortBy('day_of_week')->keyBy('day_of_week')
            : collect();

        $allDays = $gridByDay->keys()
            ->merge(array_keys($this->dayWindows))
            ->map(fn (mixed $day): int => (int) $day)
            ->filter(fn (int $day): bool => isset($daysMap[$day]))
            ->unique()
            ->sort()
            ->values();

        return $allDays->map(function (int $day) use ($daysMap, $gridByDay, $outsideGridKeys): array {
            /** @var TermTeachingGridRow|null $row */
            $row = $gridByDay->get($day);
            $isApprovedDay = $row instanceof TermTeachingGridRow;
            $isEnabled = ! empty($this->enabledDays[$day]);
            $ranges = $isEnabled ? ($this->dayWindows[$day] ?? []) : [];

            $breaks = $isApprovedDay
                ? collect(is_array($row->breaks) ? $row->breaks : [])
                    ->filter(fn (mixed $break): bool => is_array($break) && filled($break['starts_at'] ?? null) && filled($break['ends_at'] ?? null))
                    ->map(fn (array $break): string => $this->displayIntervalTime((string) $break['starts_at']).'–'.$this->displayIntervalTime((string) $break['ends_at']))
                    ->values()
                    ->all()
                : [];

            $gridStart = $isApprovedDay ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at) : null;
            $gridEnd = $isApprovedDay ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at) : null;

            $warningReasons = [];
            $preparedRanges = [];

            foreach ($ranges as $index => $range) {
                $startTime = substr((string) ($range['start_time'] ?? ''), 0, 5);
                $endTime = substr((string) ($range['end_time'] ?? ''), 0, 5);
                $key = sprintf('%d|%s|%s', $day, $startTime, $endTime);
                $outsideReason = $outsideGridKeys->get($key);

                if ($outsideReason === null) {
                    $wStart = FacultyAvailabilityDeclaration::clockToMinutes($startTime);
                    $wEnd = FacultyAvailabilityDeclaration::clockToMinutes($endTime);
                    if (! $isApprovedDay) {
                        $outsideReason = 'Day is not part of the approved teaching grid.';
                    } elseif ($gridStart !== null && $gridEnd !== null && ($wStart === null || $wEnd === null || $wStart < $gridStart || $wEnd > $gridEnd)) {
                        $outsideReason = 'Time range falls outside approved daily teaching hours.';
                    }
                }

                if ($outsideReason !== null) {
                    $warningReasons[] = $outsideReason;
                }

                $preparedRanges[] = [
                    'index' => $index,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'start_options' => $this->startSlotOptions($row, $startTime),
                    'end_options' => $this->endSlotOptions($row, $startTime, $endTime),
                    'outside_reason' => $outsideReason,
                ];
            }

            $preset = $this->detectDayPreset($day, $row);
            $presetOptions = ['off' => ['label' => 'Off', 'hint' => null]];
            if ($isApprovedDay) {
                foreach (['morning' => 'Morning', 'afternoon' => 'Afternoon', 'all' => 'All day'] as $key => $label) {
                    $bounds = $this->presetBounds($row, $key);
                    if ($bounds !== null) {
                        $presetOptions[$key] = [
                            'label' => $label,
                            'hint' => $this->displayIntervalTime(FacultyAvailabilityDeclaration::minutesToHourMinute($bounds['start']))
                                .'–'.$this->displayIntervalTime(FacultyAvailabilityDeclaration::minutesToHourMinute($bounds['end'])),
                        ];
                    }
                }
            }
            $presetOptions['custom'] = ['label' => 'Custom', 'hint' => null];

            return [
                'day_of_week' => $day,
                'day_label' => $daysMap[$day],
                'preset' => $preset,
                'preset_options' => $presetOptions,
                'show_custom' => $preset === 'custom',
                'is_approved_day' => $isApprovedDay,
                'is_weekday' => $day >= 1 && $day <= 5,
                'hours_label' => $isApprovedDay
                    ? $this->displayIntervalTime((string) $row->starts_at).'–'.$this->displayIntervalTime((string) $row->ends_at)
                    : 'Not in approved schedule',
                'breaks_label' => $breaks !== [] ? 'Break '.implode(', ', $breaks) : null,
                'is_enabled' => $isEnabled,
                'ranges' => $preparedRanges,
                'has_warning' => $warningReasons !== [],
                'warning_reason' => $warningReasons[0] ?? null,
            ];
        })->all();
    }

    /** @return array<string, string> */
    private function startSlotOptions(?TermTeachingGridRow $row, ?string $currentValue = null): array
    {
        $options = [];
        $gridStart = $row instanceof TermTeachingGridRow
            ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at)
            : null;
        $gridEnd = $row instanceof TermTeachingGridRow
            ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at)
            : null;

        if ($gridStart !== null && $gridEnd !== null && $gridStart < $gridEnd) {
            for ($minutes = $gridStart; $minutes <= $gridEnd - 30; $minutes += 30) {
                $key = FacultyAvailabilityDeclaration::minutesToHourMinute($minutes);
                $options[$key] = $this->displayIntervalTime($key);
            }
        }

        $normalized = is_string($currentValue) && trim($currentValue) !== '' ? substr(trim($currentValue), 0, 5) : null;
        if ($normalized !== null
            && FacultyAvailabilityDeclaration::clockToMinutes($normalized) !== null
            && ! array_key_exists($normalized, $options)) {
            $options[$normalized] = $this->displayIntervalTime($normalized).' (outside hours)';
            ksort($options);
        }

        return $options;
    }

    /** @return array<string, string> */
    private function endSlotOptions(?TermTeachingGridRow $row, ?string $startTime, ?string $currentValue = null): array
    {
        $options = [];
        $gridStart = $row instanceof TermTeachingGridRow
            ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->starts_at)
            : null;
        $gridEnd = $row instanceof TermTeachingGridRow
            ? FacultyAvailabilityDeclaration::clockToMinutes((string) $row->ends_at)
            : null;
        $startMinutes = FacultyAvailabilityDeclaration::clockToMinutes($startTime);

        if ($gridStart !== null && $gridEnd !== null && $gridStart < $gridEnd) {
            $minEnd = max($gridStart + 30, ($startMinutes ?? $gridStart) + 30);
            for ($minutes = $minEnd; $minutes <= $gridEnd; $minutes += 30) {
                $key = FacultyAvailabilityDeclaration::minutesToHourMinute($minutes);
                $options[$key] = $this->displayIntervalTime($key);
            }
        }

        $normalized = is_string($currentValue) && trim($currentValue) !== '' ? substr(trim($currentValue), 0, 5) : null;
        if ($normalized !== null
            && FacultyAvailabilityDeclaration::clockToMinutes($normalized) !== null
            && ! array_key_exists($normalized, $options)) {
            $options[$normalized] = $this->displayIntervalTime($normalized).' (outside hours)';
            ksort($options);
        }

        return $options;
    }

    /** @param list<array{day_of_week:int,start_time:string,end_time:string}> $windows */
    private function weeklyHoursSummaryFromWindows(array $windows, ?TermCalendarPackage $package): ?string
    {
        if ($windows === [] || ! $package instanceof TermCalendarPackage) {
            return null;
        }

        $package->loadMissing('teachingGridRows');
        $gridByDay = $package->teachingGridRows->keyBy('day_of_week');
        $windowsByDay = collect($windows)->groupBy('day_of_week');
        $totalMinutes = 0;
        $daysWithHours = 0;

        foreach ($windowsByDay as $day => $dayWindows) {
            $gridRow = $gridByDay->get((int) $day);
            if (! $gridRow instanceof TermTeachingGridRow) {
                continue;
            }

            $gridStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $gridRow->starts_at);
            $gridEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $gridRow->ends_at);
            if ($gridStart === null || $gridEnd === null || $gridStart >= $gridEnd) {
                continue;
            }

            $clipped = [];
            foreach ($dayWindows as $window) {
                $wStart = FacultyAvailabilityDeclaration::clockToMinutes($window['start_time']);
                $wEnd = FacultyAvailabilityDeclaration::clockToMinutes($window['end_time']);
                if ($wStart === null || $wEnd === null) {
                    continue;
                }
                $cStart = max($gridStart, $wStart);
                $cEnd = min($gridEnd, $wEnd);
                if ($cStart < $cEnd) {
                    $clipped[] = ['start' => $cStart, 'end' => $cEnd];
                }
            }

            $breaks = [];
            foreach (is_array($gridRow->breaks) ? $gridRow->breaks : [] as $break) {
                if (! is_array($break)) {
                    continue;
                }
                $bStart = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['starts_at'] ?? ''));
                $bEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['ends_at'] ?? ''));
                if ($bStart !== null && $bEnd !== null && $bStart < $bEnd) {
                    $breaks[] = ['start' => $bStart, 'end' => $bEnd];
                }
            }

            $dayMinutes = 0;
            foreach (FacultyAvailabilityDeclaration::subtractIntervals($clipped, $breaks) as $segment) {
                $dayMinutes += ($segment['end'] - $segment['start']);
            }

            if ($dayMinutes > 0) {
                $totalMinutes += $dayMinutes;
                $daysWithHours++;
            }
        }

        if ($totalMinutes <= 0) {
            return null;
        }

        $hours = $totalMinutes / 60;
        $formattedHours = fmod($hours, 1.0) === 0.0
            ? (string) (int) $hours
            : rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
        $hourUnit = $formattedHours === '1' ? 'hour' : 'hours';
        $dayUnit = $daysWithHours === 1 ? 'day' : 'days';

        return sprintf('%s %s/week across %d %s (excluding breaks)', $formattedHours, $hourUnit, $daysWithHours, $dayUnit);
    }

    /**
     * @param  list<array{day_of_week:int,start_time:string,end_time:string}>  $draftWindows
     * @return array{
     *     status: 'met'|'short'|'neutral',
     *     label: string,
     *     required_minutes: int,
     *     required_longest_minutes: int,
     *     open_minutes: int|null,
     *     longest_open_block_minutes: int|null,
     *     exclusive_classes: int
     * }|null
     */
    private function computeHoursTarget(
        ?Term $term,
        ?User $faculty,
        ?TermCalendarPackage $package,
        ?FacultyAvailabilityDeclaration $currentDeclaration,
        array $draftWindows,
        bool $canEditAvailability,
        bool $registrarNotTeaching,
    ): ?array {
        if (! $term instanceof Term || ! $faculty instanceof User || $registrarNotTeaching) {
            return null;
        }

        $qualifiedCourseIds = FacultyQualification::query()
            ->active()
            ->where('faculty_user_id', $faculty->id)
            ->pluck('course_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $preview = app(FacultyTermWorkloadProjection::class)->previewForFaculty(
            term: $term,
            facultyUserId: (int) $faculty->id,
            selectedCourseIds: $qualifiedCourseIds,
            confirmedOnly: true,
        );

        $requiredClasses = (int) $preview['exclusive']['classes'];
        $requiredMinutes = (int) $preview['exclusive']['weekly_minutes'];
        $requiredLongestMinutes = (int) $preview['exclusive']['longest_meeting_minutes'];

        if ($requiredClasses === 0 || $requiredMinutes <= 0) {
            return null;
        }

        $activeMode = $canEditAvailability
            ? ($this->availabilityMode ?? (
                $currentDeclaration instanceof FacultyAvailabilityDeclaration
                    && $currentDeclaration->effectiveMode() === FacultyAvailabilityDeclaration::ModeLegacyUnavailability
                    ? FacultyAvailabilityDeclaration::ModeLegacyUnavailability
                    : null
            ))
            : ($currentDeclaration instanceof FacultyAvailabilityDeclaration
                ? $currentDeclaration->effectiveMode()
                : null);

        $openMinutes = null;
        $longestOpenBlock = null;

        if ($activeMode === FacultyAvailabilityDeclaration::ModeCannotTeach) {
            $openMinutes = 0;
            $longestOpenBlock = 0;
        } elseif ($package instanceof TermCalendarPackage) {
            if ($activeMode === FacultyAvailabilityDeclaration::ModeWindows) {
                $windows = $canEditAvailability
                    ? $draftWindows
                    : ($currentDeclaration instanceof FacultyAvailabilityDeclaration
                        ? $currentDeclaration->normalizedTeachingWindows()
                        : []);
                $metrics = FacultyTermWorkloadProjection::usableMinutesFromWindows($windows, $package);
                $openMinutes = $metrics['total_minutes'];
                $longestOpenBlock = $metrics['longest_block_minutes'];
            } elseif ($activeMode === FacultyAvailabilityDeclaration::ModeAnyApproved) {
                $metrics = FacultyTermWorkloadProjection::usableMinutesFromGrid($package);
                $openMinutes = $metrics['total_minutes'];
                $longestOpenBlock = $metrics['longest_block_minutes'];
            } elseif ($activeMode === FacultyAvailabilityDeclaration::ModeLegacyUnavailability) {
                $hardUnavailability = $currentDeclaration instanceof FacultyAvailabilityDeclaration && is_array($currentDeclaration->hard_unavailability)
                    ? $currentDeclaration->hard_unavailability
                    : [];
                $metrics = FacultyTermWorkloadProjection::usableMinutesFromGrid($package, $hardUnavailability);
                $openMinutes = $metrics['total_minutes'];
                $longestOpenBlock = $metrics['longest_block_minutes'];
            }
        }

        $requiredHoursLabel = FacultyTermWorkloadProjection::formatHours($requiredMinutes);
        $longestClassSuffix = $requiredLongestMinutes > 0
            ? sprintf(' (longest class %s)', FacultyTermWorkloadProjection::formatDuration($requiredLongestMinutes))
            : '';
        $baseTarget = sprintf('%s hrs/week min%s', $requiredHoursLabel, $longestClassSuffix);

        if ($activeMode === null || $openMinutes === null || $longestOpenBlock === null) {
            $status = 'neutral';
            $label = sprintf('Hours target: %s', $baseTarget);
        } elseif ($activeMode === FacultyAvailabilityDeclaration::ModeCannotTeach) {
            $status = 'short';
            $label = sprintf('Hours target: %s — unavailable; Registrar will review', $baseTarget);
        } elseif ($openMinutes >= $requiredMinutes && ($requiredLongestMinutes <= 0 || $longestOpenBlock >= $requiredLongestMinutes)) {
            $status = 'met';
            $label = sprintf('Hours target met: %s', $baseTarget);
        } elseif ($openMinutes < $requiredMinutes) {
            $status = 'short';
            $shortMinutes = $requiredMinutes - $openMinutes;
            $label = sprintf(
                'Hours target: %s — short %s hrs/week; Registrar will review',
                $baseTarget,
                FacultyTermWorkloadProjection::formatHours($shortMinutes),
            );
        } else {
            $status = 'short';
            $label = sprintf(
                'Hours target: %s — longest open block is %s; Registrar will review',
                $baseTarget,
                FacultyTermWorkloadProjection::formatDuration($longestOpenBlock),
            );
        }

        return [
            'status' => $status,
            'label' => $label,
            'required_minutes' => $requiredMinutes,
            'required_longest_minutes' => $requiredLongestMinutes,
            'open_minutes' => $openMinutes,
            'longest_open_block_minutes' => $longestOpenBlock,
            'exclusive_classes' => $requiredClasses,
        ];
    }

    /**
     * @param  list<array{day_of_week:int,start_time:string,end_time:string}>  $windows
     * @return array{longest_block_label: string, longest_block_minutes: int, max_required_label: string, max_required_minutes: int, subjects_summary: string}|null
     */
    private function breakSplitDurationWarning(?Term $term, ?User $faculty, ?TermCalendarPackage $package, array $windows): ?array
    {
        if (! $term instanceof Term || ! $faculty instanceof User || ! $package instanceof TermCalendarPackage || $windows === []) {
            return null;
        }

        $longestBlockMinutes = $this->longestUninterruptedMinutesFromWindows($windows, $package);
        if ($longestBlockMinutes <= 0) {
            return null;
        }

        $qualifiedCourseIds = FacultyQualification::query()
            ->active()
            ->where('faculty_user_id', $faculty->id)
            ->pluck('course_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($qualifiedCourseIds === []) {
            return null;
        }

        $offerings = TermOffering::query()
            ->where('term_id', $term->id)
            ->where('state', '!=', TermOffering::StateCancelled)
            ->whereHas('curriculumEntry.courseSpecification', fn (Builder $query): Builder => $query
                ->whereIn('course_id', $qualifiedCourseIds)
                ->where(function (Builder $treatment): void {
                    $treatment->whereNull('scheduling_treatment')
                        ->orWhere('scheduling_treatment', '!=', CourseSpecification::SchedulingExternallyArranged);
                }))
            ->with(['curriculumEntry.courseSpecification.course', 'curriculumEntry.courseSpecification.components'])
            ->get();

        if ($offerings->isEmpty()) {
            return null;
        }

        /** @var array<string, array{code: string, component_label: string, duration_minutes: int}> $exceeding */
        $exceeding = [];

        foreach ($offerings as $offering) {
            $spec = $offering->curriculumEntry?->courseSpecification;
            $course = $spec?->course;
            if (! $spec instanceof CourseSpecification || $course === null) {
                continue;
            }

            foreach ($spec->components as $component) {
                $parsed = CourseComponent::parseMeetingPattern($component->meeting_pattern);
                if ($parsed === null && (float) $component->weekly_contact_hours > 0) {
                    $fallbackPattern = CourseComponent::defaultMeetingPatternForHours(
                        (float) $component->weekly_contact_hours,
                        (string) ($component->room_type_default ?: CourseComponent::RoomTypeLectureRoom),
                    );
                    $parsed = CourseComponent::parseMeetingPattern($fallbackPattern);
                }

                $durationMinutes = (int) ($parsed['duration_minutes'] ?? 0);
                if ($durationMinutes <= $longestBlockMinutes) {
                    continue;
                }

                $componentLabel = $component->component_type === CourseComponent::TypeLaboratory ? ' Lab' : '';
                $key = $course->code.'|'.$componentLabel;
                if (! isset($exceeding[$key]) || $durationMinutes > $exceeding[$key]['duration_minutes']) {
                    $exceeding[$key] = [
                        'code' => (string) $course->code,
                        'component_label' => $componentLabel,
                        'duration_minutes' => $durationMinutes,
                    ];
                }
            }
        }

        if ($exceeding === []) {
            return null;
        }

        $sorted = collect($exceeding)
            ->sort(fn (array $a, array $b): int => ($b['duration_minutes'] <=> $a['duration_minutes']) ?: strcmp($a['code'], $b['code']))
            ->values();

        $maxRequiredMinutes = (int) $sorted->first()['duration_minutes'];
        $displayed = $sorted->take(3)
            ->map(fn (array $item): string => $item['code'].$item['component_label'].' ('.$this->formatDurationLabel($item['duration_minutes']).')')
            ->all();
        $remaining = $sorted->count() - count($displayed);
        $summary = implode(', ', $displayed);
        if ($remaining > 0) {
            $summary .= ' and '.$remaining.' more '.Str::plural('subject', $remaining);
        }

        return [
            'longest_block_label' => $this->formatDurationLabel($longestBlockMinutes),
            'longest_block_minutes' => $longestBlockMinutes,
            'max_required_label' => $this->formatDurationLabel($maxRequiredMinutes),
            'max_required_minutes' => $maxRequiredMinutes,
            'subjects_summary' => $summary,
        ];
    }

    /** @param list<array{day_of_week:int,start_time:string,end_time:string}> $windows */
    private function longestUninterruptedMinutesFromWindows(array $windows, TermCalendarPackage $package): int
    {
        $package->loadMissing('teachingGridRows');
        $gridByDay = $package->teachingGridRows->keyBy('day_of_week');
        $windowsByDay = collect($windows)->groupBy('day_of_week');
        $longest = 0;

        foreach ($windowsByDay as $day => $dayWindows) {
            $gridRow = $gridByDay->get((int) $day);
            if (! $gridRow instanceof TermTeachingGridRow) {
                continue;
            }

            $gridStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $gridRow->starts_at);
            $gridEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $gridRow->ends_at);
            if ($gridStart === null || $gridEnd === null || $gridStart >= $gridEnd) {
                continue;
            }

            $clipped = [];
            foreach ($dayWindows as $window) {
                $wStart = FacultyAvailabilityDeclaration::clockToMinutes($window['start_time']);
                $wEnd = FacultyAvailabilityDeclaration::clockToMinutes($window['end_time']);
                if ($wStart === null || $wEnd === null) {
                    continue;
                }
                $cStart = max($gridStart, $wStart);
                $cEnd = min($gridEnd, $wEnd);
                if ($cStart < $cEnd) {
                    $clipped[] = ['start' => $cStart, 'end' => $cEnd];
                }
            }

            $breaks = [];
            foreach (is_array($gridRow->breaks) ? $gridRow->breaks : [] as $break) {
                if (! is_array($break)) {
                    continue;
                }
                $bStart = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['starts_at'] ?? ''));
                $bEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) ($break['ends_at'] ?? ''));
                if ($bStart !== null && $bEnd !== null && $bStart < $bEnd) {
                    $breaks[] = ['start' => $bStart, 'end' => $bEnd];
                }
            }

            foreach (FacultyAvailabilityDeclaration::subtractIntervals($clipped, $breaks) as $segment) {
                $length = $segment['end'] - $segment['start'];
                if ($length > $longest) {
                    $longest = $length;
                }
            }
        }

        return $longest;
    }

    private function formatDurationLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' '.Str::plural('minute', $minutes);
        }

        $hours = $minutes / 60;
        $formatted = fmod($hours, 1.0) === 0.0
            ? (string) (int) $hours
            : rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');

        return $formatted.' '.($formatted === '1' ? 'hour' : 'hours');
    }

    private function declarationSummary(FacultyAvailabilityDeclaration $record): string
    {
        return match ($record->effectiveMode()) {
            FacultyAvailabilityDeclaration::ModeCannotTeach => 'Unavailable for the whole Term',
            FacultyAvailabilityDeclaration::ModeAnyApproved => 'All approved school teaching hours',
            FacultyAvailabilityDeclaration::ModeWindows => collect($record->normalizedTeachingWindows())
                ->map(fn (array $window): string => sprintf(
                    '%s, %s–%s',
                    SectionMeeting::dayOptions()[(int) $window['day_of_week']] ?? 'Unknown day',
                    $this->displayIntervalTime($window['start_time']),
                    $this->displayIntervalTime($window['end_time']),
                ))
                ->implode('; ') ?: 'No teaching windows recorded',
            FacultyAvailabilityDeclaration::ModeLegacyUnavailability => 'Unavailable: '.collect($record->hard_unavailability)
                ->map(fn (array $interval): string => sprintf(
                    '%s, %s–%s',
                    SectionMeeting::dayOptions()[(int) $interval['day_of_week']] ?? 'Unknown day',
                    $this->displayIntervalTime((string) $interval['starts_at']),
                    $this->displayIntervalTime((string) $interval['ends_at']),
                ))
                ->implode('; '),
            default => 'All approved school teaching hours',
        };
    }

    private function displayIntervalTime(string $time): string
    {
        return CarbonImmutable::createFromFormat('!H:i', substr($time, 0, 5), (string) config('app.display_timezone', 'Asia/Manila'))->format('g:i A');
    }

    private function isRegistrarMarkedNotTeaching(): bool
    {
        $faculty = auth()->user();

        if ($this->termId === null || ! $faculty instanceof User) {
            return false;
        }

        return FacultyTermLoadOverride::query()
            ->where('term_id', $this->termId)
            ->where('faculty_user_id', $faculty->id)
            ->where('is_active', true)
            ->get()
            ->contains(fn (FacultyTermLoadOverride $override): bool => $override->allowedLoadUnits() <= 0.0);
    }

    private function isSelectedTermClosed(): bool
    {
        if ($this->termId === null) {
            return false;
        }

        return Term::query()
            ->whereKey($this->termId)
            ->where('state', Term::StateClosed)
            ->exists();
    }
}
