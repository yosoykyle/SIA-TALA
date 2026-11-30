<?php

namespace App\Support;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermDatedException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Date facts of one Term Calendar Package, shared by the Student, Faculty and public calendars.
 */
final class TermCalendarPresentation
{
    public function __construct(private readonly CalendarPhaseGateService $gates) {}

    public function timezone(): string
    {
        return (string) config('app.display_timezone', 'Asia/Manila');
    }

    /**
     * @return array{
     *     classes_start_iso: ?string,
     *     classes_start_label: ?string,
     *     classes_end_iso: ?string,
     *     classes_end_label: ?string,
     *     admin_start_iso: ?string,
     *     admin_start_label: ?string,
     *     admin_end_iso: ?string,
     *     admin_end_label: ?string,
     *     teaching_hours: string,
     *     teaching_hours_note: string,
     *     special_term_basis: ?string,
     *     updated_at_iso: ?string,
     *     updated_at_label: ?string
     * }|null
     */
    public function teachingPeriod(Term $term, ?TermCalendarPackage $package): ?array
    {
        if (! $package instanceof TermCalendarPackage) {
            return null;
        }

        $start = $package->classes_start_on;
        $end = $package->classes_end_on;
        $adminStart = $package->administrative_starts_on;
        $adminEnd = $package->administrative_ends_on;

        $adminDiffers = $adminStart !== null
            && $adminEnd !== null
            && ($adminStart->toDateString() !== $start?->toDateString()
                || $adminEnd->toDateString() !== $end?->toDateString());

        $rows = $package->teachingGridRows->sortBy('day_of_week')->values();
        $dayCount = $rows->count();
        $dayOptions = SectionMeeting::dayOptions();

        if ($dayCount === 0) {
            $teachingHours = 'Not configured';
            $teachingHoursNote = 'No approved teaching days recorded.';
        } else {
            $shortDays = $rows->map(fn ($row): string => substr($dayOptions[(int) $row->day_of_week] ?? 'Day', 0, 3))->values()->all();
            $dayNumbers = $rows->pluck('day_of_week')->map(fn (mixed $day): int => (int) $day)->values()->all();
            $daySpan = $dayCount > 2 && $dayNumbers === range((int) $rows->first()->day_of_week, (int) $rows->last()->day_of_week)
                ? $shortDays[0].'–'.$shortDays[$dayCount - 1]
                : implode(', ', $shortDays);

            $uniqueRanges = $rows->map(
                fn ($row): string => CarbonImmutable::parse($row->starts_at)->format('g:i A').'–'.CarbonImmutable::parse($row->ends_at)->format('g:i A'),
            )->unique()->values();

            $teachingHours = $uniqueRanges->count() === 1
                ? $daySpan.' · '.$uniqueRanges->first()
                : $daySpan.' (varies by day)';

            $breakCount = $rows->sum(fn ($row): int => count($row->breaks ?? []));
            $teachingHoursNote = $dayCount.' '.str('teaching day')->plural($dayCount).'/week'
                .($breakCount > 0 ? ' · '.$breakCount.' '.str('break')->plural($breakCount) : '');
        }

        $displayTz = $this->timezone();

        return [
            'classes_start_iso' => $start?->toDateString(),
            'classes_start_label' => $start ? ($start->year === $end?->year ? $start->format('M j') : $start->format('M j, Y')) : null,
            'classes_end_iso' => $end?->toDateString(),
            'classes_end_label' => $end?->format('M j, Y'),
            'admin_start_iso' => $adminDiffers ? $adminStart->toDateString() : null,
            'admin_start_label' => $adminDiffers ? ($adminStart->year === $adminEnd->year ? $adminStart->format('M j') : $adminStart->format('M j, Y')) : null,
            'admin_end_iso' => $adminDiffers ? $adminEnd->toDateString() : null,
            'admin_end_label' => $adminDiffers ? $adminEnd->format('M j, Y') : null,
            'teaching_hours' => $teachingHours,
            'teaching_hours_note' => $teachingHoursNote,
            'special_term_basis' => $term->type === Term::TypeSpecialTerm && filled($package->special_term_schedule_basis)
                ? (string) $package->special_term_schedule_basis
                : null,
            'updated_at_iso' => $package->updated_at?->toIso8601String(),
            'updated_at_label' => $package->updated_at?->copy()->timezone($displayTz)->format('M j, Y'),
        ];
    }

    /**
     * @return list<array{
     *     type: string,
     *     label: string,
     *     icon: string,
     *     status: string,
     *     opens_on_iso: ?string,
     *     opens_on_label: ?string,
     *     closes_on_iso: ?string,
     *     closes_on_label: ?string,
     *     closes_at_iso: ?string,
     *     cutoff_label: ?string
     * }>
     */
    public function academicWindows(?TermCalendarPackage $package): array
    {
        $now = CarbonImmutable::now($this->timezone());

        return collect(TermCalendarWindow::typeOptions())
            ->map(function (string $label, string $type) use ($package, $now): array {
                $window = $package?->windows->firstWhere('window_type', $type);
                $bounds = $window instanceof TermCalendarWindow ? $this->gates->windowBounds($window) : null;

                $status = match (true) {
                    $bounds === null => 'Not set',
                    $now->lt($bounds['opens_at']) => 'Upcoming',
                    $now->gt($bounds['closes_at']) => 'Closed',
                    default => 'Open',
                };

                $icon = match ($type) {
                    TermCalendarWindow::TypeEnrollment => 'heroicon-o-clipboard-document-check',
                    TermCalendarWindow::TypeLateEnrollment => 'heroicon-o-clock',
                    TermCalendarWindow::TypeEnrollmentAdjustment => 'heroicon-o-arrows-right-left',
                    TermCalendarWindow::TypeCourseDrop => 'heroicon-o-minus-circle',
                    TermCalendarWindow::TypeExaminationPeriod => 'heroicon-o-academic-cap',
                    default => 'heroicon-o-pencil-square',
                };

                $cutoffVerb = $type === TermCalendarWindow::TypeExaminationPeriod ? 'Ends' : 'Closes';
                $cutoffLabel = $bounds !== null
                    ? $cutoffVerb.' '.$bounds['closes_at']->format('g:i A')
                    : null;

                return [
                    'type' => $type,
                    'label' => $label,
                    'icon' => $icon,
                    'status' => $status,
                    'opens_on_iso' => $window?->opens_on?->toDateString(),
                    'opens_on_label' => ($window?->opens_on && $window?->closes_on)
                        ? ($window->opens_on->year === $window->closes_on->year
                            ? $window->opens_on->format('M j')
                            : $window->opens_on->format('M j, Y'))
                        : null,
                    'closes_on_iso' => $window?->closes_on?->toDateString(),
                    'closes_on_label' => $window?->closes_on?->format('M j, Y'),
                    'closes_at_iso' => $bounds !== null ? $bounds['closes_at']->toIso8601String() : null,
                    'cutoff_label' => $cutoffLabel,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     upcoming: list<array{label: string, type_label: ?string, starts_on_iso: ?string, starts_on_label: ?string, ends_on_iso: ?string, ends_on_label: ?string, is_same_day: bool, blocks_teaching: bool, timing_label: ?string}>,
     *     past: list<array{label: string, type_label: ?string, starts_on_iso: ?string, starts_on_label: ?string, ends_on_iso: ?string, ends_on_label: ?string, is_same_day: bool, blocks_teaching: bool, timing_label: ?string}>
     * }
     */
    public function datedExceptions(?TermCalendarPackage $package): array
    {
        if (! $package instanceof TermCalendarPackage) {
            return ['upcoming' => [], 'past' => []];
        }

        $displayTz = $this->timezone();
        $today = CarbonImmutable::now($displayTz)->startOfDay();
        $upcoming = [];
        $past = [];

        /** @var Collection<int, TermDatedException> $sorted */
        $sorted = $package->datedExceptions
            ->sortBy([
                ['starts_on', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        foreach ($sorted as $exception) {
            $start = $exception->starts_on;
            $end = $exception->ends_on ?? $start;
            $isSameDay = $start !== null && $end !== null && $start->isSameDay($end);
            $endDay = $end !== null ? CarbonImmutable::parse($end->toDateString(), $displayTz)->startOfDay() : null;
            $startDay = $start !== null ? CarbonImmutable::parse($start->toDateString(), $displayTz)->startOfDay() : null;

            $isUpcomingOrCurrent = $endDay !== null && $endDay->gte($today);
            $isOngoing = $isUpcomingOrCurrent && $startDay !== null && $startDay->lte($today);

            $entry = [
                'label' => $exception->label ?: 'Calendar exception',
                'type_label' => filled($exception->exception_type) ? (string) $exception->exception_type : null,
                'starts_on_iso' => $start?->toDateString(),
                'starts_on_label' => $start
                    ? ($isSameDay || $start->year !== $end?->year ? $start->format('M j, Y') : $start->format('M j'))
                    : null,
                'ends_on_iso' => $end?->toDateString(),
                'ends_on_label' => $end?->format('M j, Y'),
                'is_same_day' => $isSameDay,
                'blocks_teaching' => (bool) $exception->blocks_teaching,
                'timing_label' => $isOngoing ? 'In progress' : ($isUpcomingOrCurrent ? 'Upcoming' : null),
            ];

            if ($isUpcomingOrCurrent) {
                $upcoming[] = $entry;
            } else {
                $past[] = $entry;
            }
        }

        return [
            'upcoming' => $upcoming,
            'past' => $past,
        ];
    }
}
