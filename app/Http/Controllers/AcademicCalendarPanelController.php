<?php

namespace App\Http\Controllers;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\FacultyAcademicCalendar;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermOverview;
use App\Filament\Student\Pages\ScheduleView;
use App\Models\User;
use App\Queries\PublicAcademicCalendarQuery;
use App\Support\CalendarMonthGrid;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The topbar calendar panel. It shows the public academic dates to every workspace, so no role sees more here than visitors do.
 */
class AcademicCalendarPanelController extends Controller
{
    public function __invoke(Request $request, PublicAcademicCalendarQuery $calendar, CalendarMonthGrid $grid, WorkspaceContextResolver $workspaces): Response
    {
        try {
            $terms = $calendar->get();
        } catch (QueryException $exception) {
            report($exception);
            $terms = null;
        }

        $entries = collect($terms ?? [])
            ->flatMap(fn (array $term): array => array_map(
                fn (array $entry): array => [...$entry, 'term' => count($terms) > 1 ? $term['title'] : null],
                [...$term['past'], ...$term['upcoming']],
            ))
            ->sortBy([['starts_on', 'asc'], ['ends_on', 'asc']])
            ->values()
            ->all();
        $today = now((string) config('app.display_timezone', 'Asia/Manila'))->toDateString();

        return response()
            ->view('filament.components.academic-calendar-panel', [
                'unavailable' => $terms === null,
                'months' => $grid->months($entries, $today),
                'upcoming' => array_slice(array_values(array_filter($entries, fn (array $entry): bool => $entry['status'] !== 'Ended')), 0, 4),
                'hasEntries' => $entries !== [],
                'today' => $today,
                'link' => $this->link($request->user(), $workspaces, $terms[0]['id'] ?? null),
            ])
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array{label: string, url: string, public: bool} */
    private function link(User $user, WorkspaceContextResolver $workspaces, ?int $termId): array
    {
        $available = $workspaces->availableContexts($user);
        $context = $workspaces->selected($user) ?? (count($available) === 1 ? array_key_first($available) : null);

        $url = match ($context) {
            'student' => ScheduleView::getUrl(['activeTab' => 'calendar'], panel: 'student'),
            User::StaffRoleFaculty => FacultyAcademicCalendar::getUrl(panel: 'admin'),
            User::StaffRoleRegistrar => $termId !== null
                ? TermCalendar::getUrl(['termId' => $termId], panel: 'admin')
                : TermOverview::getUrl(panel: 'admin'),
            default => null,
        };

        return [
            'label' => $url !== null ? 'Open academic calendar' : 'View on the school site',
            'url' => $url ?? route('home').'#calendar',
            'public' => $url === null,
        ];
    }
}
