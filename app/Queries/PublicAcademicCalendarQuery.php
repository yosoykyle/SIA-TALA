<?php

namespace App\Queries;

use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Queries\Academics\ActiveTermResolver;
use App\Support\TermCalendarPresentation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Public, date-only view of the Registrar's active Term Calendars.
 *
 * @phpstan-type CalendarEntry array{label: string, kind: string, starts_on: string, ends_on: string, status: string, no_classes: bool, cutoff_label: ?string}
 */
class PublicAcademicCalendarQuery
{
    /** Grade Entry is a Faculty deadline and stays out of the public calendar. */
    private const PublicWindowTypes = [
        TermCalendarWindow::TypeEnrollment,
        TermCalendarWindow::TypeLateEnrollment,
        TermCalendarWindow::TypeEnrollmentAdjustment,
        TermCalendarWindow::TypeCourseDrop,
        TermCalendarWindow::TypeExaminationPeriod,
    ];

    public function __construct(private readonly TermCalendarPresentation $calendar) {}

    /**
     * @return list<array{id: int, title: string, upcoming: list<CalendarEntry>, past: list<CalendarEntry>}>
     */
    public function get(): array
    {
        $terms = Term::query()
            ->where('state', Term::StateActive)
            ->whereHas('calendarPackages', fn ($query) => $query->where('state', TermCalendarPackage::StateActive))
            ->with([
                'academicYear',
                'calendarPackages' => fn ($query) => $query
                    ->where('state', TermCalendarPackage::StateActive)
                    ->with(['windows', 'datedExceptions'])
                    ->orderByDesc('version'),
            ])
            ->get();

        return ActiveTermResolver::sortOperational($terms)
            ->map(fn (Term $term): array => $this->term($term, $term->calendarPackages->first()))
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, title: string, upcoming: list<CalendarEntry>, past: list<CalendarEntry>}
     */
    private function term(Term $term, TermCalendarPackage $package): array
    {
        [$past, $upcoming] = collect([
            ...$this->milestones($package),
            ...$this->windows($package),
            ...$this->events($package),
        ])
            ->sortBy([['starts_on', 'asc'], ['ends_on', 'asc']])
            ->partition(fn (array $entry): bool => $entry['status'] === 'Ended');

        return [
            'id' => $term->id,
            'title' => collect([$term->label, $term->academicYear?->label])->filter()->implode(' · '),
            'upcoming' => $upcoming->values()->all(),
            'past' => $past->values()->all(),
        ];
    }

    /** @return list<CalendarEntry> */
    private function milestones(TermCalendarPackage $package): array
    {
        return collect(['Classes begin' => $package->classes_start_on, 'Classes end' => $package->classes_end_on])
            ->filter()
            ->map(fn (Carbon $date, string $label): array => $this->entry($label, 'classes', $date->toDateString(), $date->toDateString()))
            ->values()
            ->all();
    }

    /** @return list<CalendarEntry> */
    private function windows(TermCalendarPackage $package): array
    {
        return collect($this->calendar->academicWindows($package))
            ->filter(fn (array $window): bool => in_array($window['type'], self::PublicWindowTypes, true)
                && $window['opens_on_iso'] !== null
                && $window['closes_on_iso'] !== null)
            ->map(fn (array $window): array => [
                ...$this->entry($window['label'], $window['type'] === TermCalendarWindow::TypeExaminationPeriod ? 'exam' : 'enrollment', $window['opens_on_iso'], $window['closes_on_iso']),
                'status' => match ($window['status']) {
                    'Open' => 'Ongoing',
                    'Closed' => 'Ended',
                    default => 'Upcoming',
                },
                'cutoff_label' => filled($package->windows->firstWhere('window_type', $window['type'])?->cutoff_at)
                    ? $window['cutoff_label']
                    : null,
            ])
            ->values()
            ->all();
    }

    /** @return list<CalendarEntry> */
    private function events(TermCalendarPackage $package): array
    {
        $exceptions = $this->calendar->datedExceptions($package);

        return collect([...$exceptions['past'], ...$exceptions['upcoming']])
            ->filter(fn (array $event): bool => $event['starts_on_iso'] !== null && $event['ends_on_iso'] !== null)
            ->map(fn (array $event): array => [
                ...$this->entry($event['label'], $this->eventKind($event), $event['starts_on_iso'], $event['ends_on_iso']),
                'no_classes' => $event['blocks_teaching'],
            ])
            ->values()
            ->all();
    }

    /**
     * The Registrar's recorded class effect decides the kind; the event name is never interpreted.
     *
     * @param  array{type_label: ?string, blocks_teaching: bool}  $event
     */
    private function eventKind(array $event): string
    {
        return match (true) {
            $event['blocks_teaching'] => 'no-class',
            in_array($event['type_label'], ['Make-up Class Day', 'MakeUpAllowed'], true) => 'make-up',
            default => 'event',
        };
    }

    /** @return CalendarEntry */
    private function entry(string $label, string $kind, string $startsOn, string $endsOn): array
    {
        $today = CarbonImmutable::now($this->calendar->timezone())->toDateString();

        return [
            'label' => $label,
            'kind' => $kind,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'status' => match (true) {
                $endsOn < $today => 'Ended',
                $startsOn > $today => 'Upcoming',
                default => 'Ongoing',
            },
            'no_classes' => false,
            'cutoff_label' => null,
        ];
    }
}
