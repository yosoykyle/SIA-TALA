<?php

namespace App\Filament\Navigation;

use App\Filament\Pages\FacultyAcademicCalendar;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\ImportClassGrades;
use App\Filament\Pages\MyAvailability;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;
use Generator;
use Illuminate\Support\LazyCollection;

class FacultyNavigationBuilder
{
    public function __construct(private readonly AdminNavigationHelpers $helpers) {}

    /** @return list<NavigationItem> */
    public function build(User $user, NavigationBadgeCounts $badgeCounts): array
    {
        $items = [];

        if (FacultyOverview::canAccess()) {
            $items[] = NavigationItem::make('Overview')
                ->icon(Heroicon::OutlinedHome)
                ->url(FacultyOverview::getUrl())
                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(FacultyOverview::getRouteName()));
        }

        if (FacultySchedule::canAccess()) {
            $items[] = NavigationItem::make('My schedule')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->url(FacultySchedule::getUrl())
                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(FacultySchedule::getRouteName()));
        }

        if (FacultyAcademicCalendar::canAccess()) {
            $items[] = NavigationItem::make('Academic calendar')
                ->icon(Heroicon::OutlinedCalendar)
                ->url(FacultyAcademicCalendar::getUrl())
                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(FacultyAcademicCalendar::getRouteName()));
        }

        if (MyAvailability::canAccess()) {
            $items[] = NavigationItem::make('My availability')
                ->icon(Heroicon::OutlinedClock)
                ->url(MyAvailability::getUrl())
                ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(MyAvailability::getRouteName()));
        }

        if (FacultyGradeRoster::canAccess()) {
            $onClassGrades = fn (): bool => \Filament\Support\original_request()->routeIs(
                FacultyGradeRoster::getRouteName(),
                ImportClassGrades::getRouteName(),
            );
            $actionCount = fn (): int => $badgeCounts->facultyGradeRosterActionCount($user);
            $incCount = fn (): int => $badgeCounts->facultyOpenIncCount($user);

            /** @var LazyCollection<int, NavigationItem> $children */
            $children = LazyCollection::make(function () use ($onClassGrades, $actionCount, $incCount): Generator {
                yield NavigationItem::make('Needs action')
                    ->icon(Heroicon::OutlinedExclamationCircle)
                    ->url(FacultyGradeRoster::getUrl(['queue' => 'needs-action']))
                    ->isActiveWhen(fn (): bool => $onClassGrades() && \Filament\Support\original_request()->query('queue') === 'needs-action')
                    ->badge(
                        fn (): ?string => ($count = $actionCount()) > 0 ? (string) $count : null,
                        'warning',
                    );

                yield NavigationItem::make('All classes')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->url(FacultyGradeRoster::getUrl(['queue' => 'all']))
                    ->isActiveWhen(fn (): bool => $onClassGrades() && in_array((string) \Filament\Support\original_request()->query('queue', 'all'), ['all', ''], true));

                $openIncCount = $incCount();

                if ($openIncCount > 0) {
                    yield NavigationItem::make('INC follow-up')
                        ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                        ->url(FacultyGradeRoster::getUrl(['queue' => 'inc']))
                        ->isActiveWhen(fn (): bool => $onClassGrades() && \Filament\Support\original_request()->query('queue') === 'inc')
                        ->badge((string) $openIncCount, 'warning');
                }
            });

            $items[] = $this->helpers->expandableItem(
                NavigationItem::make('Class list & grades')
                    ->icon(Heroicon::OutlinedAcademicCap)
                    ->url(FacultyGradeRoster::getUrl())
                    ->badge(
                        fn (): ?string => ($count = $actionCount()) > 0 ? (string) $count : null,
                        'warning',
                    ),
                $children,
                $onClassGrades,
            );
        }

        return $items;
    }
}
