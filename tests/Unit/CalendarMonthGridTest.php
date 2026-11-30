<?php

namespace Tests\Unit;

use App\Support\CalendarMonthGrid;
use PHPUnit\Framework\TestCase;

class CalendarMonthGridTest extends TestCase
{
    public function test_no_entries_produce_no_months(): void
    {
        $this->assertSame([], (new CalendarMonthGrid)->months([]));
    }

    public function test_ranges_split_at_week_and_month_edges_across_the_year(): void
    {
        $months = (new CalendarMonthGrid)->months([$this->entry('Break', '2026-12-31', '2027-01-04')]);

        $this->assertSame(['2026-12', '2027-01'], array_column($months, 'key'));
        $this->assertSame([[5, 1, true, false]], $this->bars($months[0]));
        $this->assertSame([[6, 2, false, false], [1, 2, false, true]], $this->bars($months[1]));
    }

    public function test_overlapping_entries_use_separate_lanes_and_free_lanes_are_reused(): void
    {
        $months = (new CalendarMonthGrid)->months([
            $this->entry('A', '2026-09-07', '2026-09-09'),
            $this->entry('B', '2026-09-09', '2026-09-10'),
            $this->entry('C', '2026-09-10', '2026-09-11'),
        ]);

        $this->assertSame([1, 2, 1], array_column($months[0]['weeks'][1]['bars'], 'lane'));
        $this->assertSame(2, $months[0]['weeks'][1]['lanes']);
    }

    public function test_months_between_entries_are_kept(): void
    {
        $months = (new CalendarMonthGrid)->months([
            $this->entry('Start', '2026-08-03', '2026-08-03'),
            $this->entry('End', '2026-10-02', '2026-10-02'),
        ]);

        $this->assertSame(['August 2026', 'September 2026', 'October 2026'], array_column($months, 'label'));
        $this->assertSame([], $months[1]['entries']);
    }

    /** @return array{label: string, starts_on: string, ends_on: string} */
    private function entry(string $label, string $startsOn, string $endsOn): array
    {
        return ['label' => $label, 'starts_on' => $startsOn, 'ends_on' => $endsOn];
    }

    /**
     * @param  array<string, mixed>  $month
     * @return list<array{int, int, bool, bool}>
     */
    private function bars(array $month): array
    {
        return array_map(
            fn (array $bar): array => [$bar['column'], $bar['span'], $bar['starts'], $bar['ends']],
            array_merge(...array_column($month['weeks'], 'bars')),
        );
    }
}
