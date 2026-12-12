<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermDatedException;
use App\Queries\PublicAcademicCalendarQuery;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

class PublicAcademicCalendarTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        TermCalendarPackage::query()->update(['state' => TermCalendarPackage::StateClosed]);
        $this->travelTo('2026-09-10 10:00:00');
    }

    public function test_active_calendar_is_public_in_date_order_between_notices_and_about(): void
    {
        $package = $this->activeCalendar('First Semester');
        $this->window($package, TermCalendarWindow::TypeExaminationPeriod, '2026-10-05', '2026-10-09');
        $this->event($package, 'Foundation Day', '2026-09-25', false);
        $this->event($package, 'Regional holiday', '2026-09-18', true);

        $this->get('/')->assertOk()
            ->assertSeeInOrder([
                'id="notices"', 'id="calendar"', 'First Semester · 2026-2027', 'August 2026', 'Classes begin',
                'September 2026', 'Regional holiday', 'Foundation Day', 'October 2026', 'Examination Period',
                'December 2026', 'Classes end', 'Calendar key', 'In 8 days', 'Regional holiday', 'id="about"',
            ], false)
            ->assertSee('href="#calendar"', false)
            ->assertDontSee('No academic calendar yet');
    }

    public function test_internal_facts_stay_private(): void
    {
        $package = $this->activeCalendar('First Semester', ['authority_reference' => 'PRIVATE-AUTHORITY-94']);
        $this->window($package, TermCalendarWindow::TypeGradeEntry, '2026-12-07', '2026-12-18');
        $this->event($package, 'Holiday', '2026-09-18', true, 'PRIVATE-EVENT-94');

        $this->get('/')->assertOk()
            ->assertDontSee('Grade Entry')
            ->assertDontSee('PRIVATE-AUTHORITY-94')
            ->assertDontSee('PRIVATE-EVENT-94');

        $term = app(PublicAcademicCalendarQuery::class)->get()[0];
        $this->assertSame(['id', 'title', 'upcoming', 'past'], array_keys($term));
        $this->assertSame(['label', 'kind', 'starts_on', 'ends_on', 'status', 'no_classes', 'cutoff_label'], array_keys($term['upcoming'][0]));
    }

    public function test_draft_packages_and_closed_terms_show_the_shared_empty_state(): void
    {
        $this->activeCalendar('Draft package term', ['state' => TermCalendarPackage::StateDraft]);
        $this->activeCalendar('Closed term')->term->update(['state' => Term::StateClosed]);

        $this->get('/')->assertOk()
            ->assertSeeInOrder(['id="calendar"', 'servitech-empty-state', 'No academic calendar yet', 'id="about"'], false)
            ->assertDontSee('Draft package term')
            ->assertDontSee('Closed term');
    }

    public function test_concurrent_active_terms_stay_separate(): void
    {
        $this->activeCalendar('First Semester');
        $this->activeCalendar('Second Semester', termStart: '2027-01-11');

        $this->assertSame(
            ['First Semester · 2026-2027', 'Second Semester · 2026-2027'],
            array_column(app(PublicAcademicCalendarQuery::class)->get(), 'title'),
        );
    }

    public function test_landing_shows_one_calendar_with_a_term_switch_opened_on_the_current_term(): void
    {
        $first = $this->activeCalendar('First Semester');
        $second = $this->activeCalendar('Second Semester', termStart: '2027-01-11');

        $html = $this->get(route('home'))->assertOk()
            ->assertSee('Choose a term for 2026-2027')
            ->assertSeeInOrder(['data-calendar-term-switch', 'First Semester</span>', 'Second Semester</span>', 'data-calendar-term-panel="'.$first->term_id.'"', 'data-calendar-term-panel="'.$second->term_id.'"'], false)
            ->getContent();

        $this->assertMatchesRegularExpression('/value="'.$first->term_id.'"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="'.$second->term_id.'"\s+checked/', $html);
        $this->assertSame(1, substr_count($html, '<section class="calendar-month"'));
        $this->assertSame(2, substr_count($html, 'data-calendar-data>'));
    }

    public function test_a_single_term_calendar_has_no_term_switch(): void
    {
        $this->activeCalendar('First Semester');

        $this->get(route('home'))->assertOk()
            ->assertSee('First Semester · 2026-2027')
            ->assertDontSee('data-calendar-term-switch', false);
    }

    public function test_status_follows_the_cutoff_and_inclusive_philippine_dates(): void
    {
        $package = $this->activeCalendar('First Semester');
        $this->window($package, TermCalendarWindow::TypeCourseDrop, '2026-09-01', '2026-09-10', '17:00:00');
        $this->event($package, 'Single day event', '2026-09-10', false);

        $this->travelTo('2026-09-10 08:59:00 UTC');
        $this->assertSame(['Course Drop' => 'Ongoing', 'Single day event' => 'Ongoing'], $this->statuses('Course Drop', 'Single day event'));
        $this->get('/')->assertSee('Closes 5:00 PM on the last day, Philippine time')->assertSee('Today');

        $this->travelTo('2026-09-10 09:01:00 UTC');
        $this->assertSame(['Course Drop' => 'Ended', 'Single day event' => 'Ongoing'], $this->statuses('Course Drop', 'Single day event'));

        $this->travelTo('2026-09-10 16:01:00 UTC');
        $this->assertSame(['Course Drop' => 'Ended', 'Single day event' => 'Ended'], $this->statuses('Course Drop', 'Single day event'));
    }

    public function test_finished_term_keeps_its_months_and_shows_the_shared_empty_state(): void
    {
        $this->activeCalendar('First Semester');

        $this->travelTo('2027-01-05 10:00:00');
        $this->get('/')->assertSeeInOrder(['First Semester', 'August 2026', 'Classes begin', 'servitech-empty-state', 'No upcoming dates'], false);
    }

    public function test_event_kind_follows_the_recorded_class_effect_instead_of_the_name(): void
    {
        $package = $this->activeCalendar('First Semester');
        $this->event($package, 'Christmas Day', '2026-12-01', false);
        $this->event($package, 'Faculty meeting', '2026-12-02', true);
        $this->event($package, 'Saturday session', '2026-12-03', false);
        $package->datedExceptions()->where('label', 'Saturday session')->update(['exception_type' => 'Make-up Class Day']);
        $this->window($package, TermCalendarWindow::TypeExaminationPeriod, '2026-10-05', '2026-10-09');

        $kinds = array_column(app(PublicAcademicCalendarQuery::class)->get()[0]['upcoming'], 'kind', 'label');

        $this->assertSame('event', $kinds['Christmas Day']);
        $this->assertSame('no-class', $kinds['Faculty meeting']);
        $this->assertSame('make-up', $kinds['Saturday session']);
        $this->assertSame('exam', $kinds['Examination Period']);
        $this->assertSame('classes', $kinds['Classes end']);
    }

    public function test_calendar_failure_keeps_the_rest_of_the_gateway_available(): void
    {
        $this->mock(PublicAcademicCalendarQuery::class)->shouldReceive('get')
            ->andThrow(new QueryException('mysql', 'select calendar', [], new RuntimeException('Synthetic source failure')));

        $this->get('/')->assertOk()
            ->assertSee('The academic calendar is temporarily unavailable')
            ->assertDontSee('No academic calendar yet')
            ->assertSee(route('public.sign-in'), false)
            ->assertSee('id="programs"', false);
    }

    /** @param array<string, mixed> $package */
    private function activeCalendar(string $label, array $package = [], string $termStart = '2026-08-03'): TermCalendarPackage
    {
        $year = AcademicYear::query()->firstWhere('label', '2026-2027') ?? AcademicYear::factory()->create(['label' => '2026-2027']);
        $term = Term::factory()->for($year)->create(['label' => $label, 'state' => Term::StateActive, 'starts_on' => $termStart]);

        return TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            ...$package,
        ]);
    }

    private function window(TermCalendarPackage $package, string $type, string $opens, string $closes, ?string $cutoff = null): void
    {
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => $type, 'opens_on' => $opens, 'closes_on' => $closes, 'cutoff_at' => $cutoff,
        ]);
    }

    private function event(TermCalendarPackage $package, string $label, string $date, bool $blocksTeaching, ?string $authority = null): void
    {
        TermDatedException::factory()->for($package, 'package')->create([
            'label' => $label, 'starts_on' => $date, 'ends_on' => $date,
            'blocks_teaching' => $blocksTeaching, 'authority_reference' => $authority,
        ]);
    }

    /** @return array<string, string> */
    private function statuses(string ...$labels): array
    {
        $term = app(PublicAcademicCalendarQuery::class)->get()[0];

        return array_intersect_key(
            array_column([...$term['past'], ...$term['upcoming']], 'status', 'label'),
            array_flip($labels),
        );
    }
}
