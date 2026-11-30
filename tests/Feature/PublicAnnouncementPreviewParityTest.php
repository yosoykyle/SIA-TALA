<?php

namespace Tests\Feature;

use App\Filament\Support\PublicContentActions;
use App\Models\PublicNotice;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PublicAnnouncementPreviewParityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        PublicNotice::query()->update(['state' => 'Draft']);
    }

    public function test_staff_preview_renders_the_same_announcement_as_the_landing_page(): void
    {
        $this->travelTo('2026-09-10 17:30:00 UTC');
        $notice = PublicNotice::factory()->create([
            'title' => 'Campus <advisory>',
            'message' => 'Bring your <ID>.',
            'link_url' => 'https://example.com/advisory',
            'link_label' => 'Read advisory',
            'state' => 'Published',
            'ever_published' => true,
            'published_at' => now(),
        ]);

        $landing = $this->announcement((string) $this->get('/')->assertOk()->getContent());
        $preview = $this->announcement(view('filament.public-content.preview', ['record' => $notice])->render());

        $this->assertSame($landing, $preview);
        $this->assertStringContainsString('Sep 11, 2026', $landing);
        $this->assertStringContainsString('Campus &lt;advisory&gt;', $landing);
        $this->assertStringContainsString('Bring your &lt;ID&gt;.', $landing);
        $this->assertStringContainsString('href="https://example.com/advisory"', $landing);
    }

    public function test_incomplete_draft_preview_shows_placeholders(): void
    {
        $html = view('filament.public-content.preview', ['record' => new PublicNotice])->render();

        $this->assertStringContainsString('Untitled announcement', $html);
        $this->assertStringContainsString('Announcement message preview appears here.', $html);
        $this->assertStringNotContainsString('tala-public-announcement__link', $html);
    }

    public function test_posted_date_is_the_later_of_publication_and_scheduled_start(): void
    {
        $this->travelTo('2026-11-30 02:00:00 UTC');
        $notice = PublicNotice::factory()->make(['published_at' => now()]);
        $notice->published_at = now();

        $notice->visible_from = null;
        $this->assertSame('2026-11-30', $notice->postedAt()->toDateString());

        $notice->visible_from = now()->addDays(5);
        $this->assertSame('2026-12-05', $notice->postedAt()->toDateString());

        $notice->visible_from = now()->subDays(5);
        $this->assertSame('2026-11-30', $notice->postedAt()->toDateString());

        $notice->published_at = null;
        $this->travelTo('2026-12-02 02:00:00 UTC');
        $this->assertSame('2026-12-02', $notice->postedAt()->toDateString());
    }

    public function test_scheduled_notice_shows_its_go_live_date_when_it_becomes_visible(): void
    {
        $this->travelTo('2026-11-30 02:00:00 UTC');
        PublicNotice::factory()->create([
            'title' => 'Scheduled advisory', 'state' => 'Published', 'ever_published' => true,
            'published_at' => now(), 'visible_from' => '2026-12-05 00:00:00',
        ]);
        $this->get('/')->assertDontSee('Scheduled advisory');

        $this->travelTo('2026-12-06 02:00:00 UTC');
        $this->get('/')->assertSeeInOrder(['Scheduled advisory', 'Dec 5, 2026'])->assertDontSee('Nov 30, 2026');
    }

    public function test_form_preview_reads_picker_times_as_philippine_time(): void
    {
        $date = PublicContentActions::previewDate('2026-12-05 06:00:00');

        $this->assertSame('2026-12-04T22:00:00+00:00', $date?->toIso8601String());
        $this->assertNull(PublicContentActions::previewDate(null));

        $html = view('filament.public-content.preview', ['record' => new PublicNotice(['visible_from' => $date])])->render();
        $this->assertStringContainsString('Dec 5, 2026, 6:00 AM', $html);
    }

    /** The heading level follows its page; everything else must match. */
    private function announcement(string $html): string
    {
        $this->assertSame(1, preg_match('/<div class="tala-public-announcement">.*?tala-public-announcement__link.*?<\/a>/s', $html, $matches));

        return (string) preg_replace(['/<(\/?)h[1-6]\b/', '/\s+/'], ['<$1hx', ' '], $matches[0]);
    }
}
