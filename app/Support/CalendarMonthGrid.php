<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Lays dated entries out as Sunday-first month grids with non-overlapping event bars.
 */
final class CalendarMonthGrid
{
    /**
     * @param  list<array<string, mixed>>  $entries  Entries with ISO `starts_on` and `ends_on` dates.
     * @param  string|null  $includeDate  A date whose month is always part of the range.
     * @return list<array{key: string, label: string, weeks: list<array{days: list<array{iso: string, day: int, in_month: bool}>, bars: list<array{entry: array<string, mixed>, column: int, span: int, lane: int, starts: bool, ends: bool}>, lanes: int}>, entries: list<array<string, mixed>>}>
     */
    public function months(array $entries, ?string $includeDate = null): array
    {
        if ($entries === []) {
            return [];
        }

        $include = $includeDate !== null ? [$includeDate] : [];
        $month = CarbonImmutable::parse(min([...array_column($entries, 'starts_on'), ...$include]))->startOfMonth();
        $last = CarbonImmutable::parse(max([...array_column($entries, 'ends_on'), ...$include]))->startOfMonth();
        $months = [];

        while ($month->lte($last)) {
            $from = $month->toDateString();
            $to = $month->endOfMonth()->toDateString();
            $monthEntries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $entry['starts_on'] <= $to && $entry['ends_on'] >= $from,
            ));

            $months[] = [
                'key' => $month->format('Y-m'),
                'label' => $month->format('F Y'),
                'weeks' => $this->weeks($month, $monthEntries),
                'entries' => $monthEntries,
            ];
            $month = $month->addMonth();
        }

        return $months;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array{days: list<array{iso: string, day: int, in_month: bool}>, bars: list<array{entry: array<string, mixed>, column: int, span: int, lane: int, starts: bool, ends: bool}>, lanes: int}>
     */
    private function weeks(CarbonImmutable $month, array $entries): array
    {
        $weeks = [];
        $sunday = $month->startOfWeek(CarbonImmutable::SUNDAY);

        while ($sunday->lte($month->endOfMonth())) {
            $days = array_map(fn (int $offset): array => [
                'iso' => $sunday->addDays($offset)->toDateString(),
                'day' => $sunday->addDays($offset)->day,
                'in_month' => $sunday->addDays($offset)->isSameMonth($month),
            ], range(0, 6));

            $visible = array_column(array_filter($days, fn (array $day): bool => $day['in_month']), 'iso');
            $bars = $this->bars($entries, array_column($days, 'iso'), min($visible), max($visible));
            $weeks[] = [
                'days' => $days,
                'bars' => $bars,
                'lanes' => $bars === [] ? 0 : max(array_column($bars, 'lane')),
            ];
            $sunday = $sunday->addWeek();
        }

        return $weeks;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<string>  $week
     * @return list<array{entry: array<string, mixed>, column: int, span: int, lane: int, starts: bool, ends: bool}>
     */
    private function bars(array $entries, array $week, string $from, string $to): array
    {
        $bars = [];
        $laneEnds = [];

        foreach ($entries as $entry) {
            if ($entry['starts_on'] > $to || $entry['ends_on'] < $from) {
                continue;
            }

            $first = (int) array_search(max($entry['starts_on'], $from), $week, true);
            $last = (int) array_search(min($entry['ends_on'], $to), $week, true);
            $lane = 1;

            while (($laneEnds[$lane] ?? -1) >= $first) {
                $lane++;
            }

            $laneEnds[$lane] = $last;
            $bars[] = [
                'entry' => $entry,
                'column' => $first + 1,
                'span' => $last - $first + 1,
                'lane' => $lane,
                'starts' => $entry['starts_on'] >= $from,
                'ends' => $entry['ends_on'] <= $to,
            ];
        }

        return $bars;
    }
}
