<?php

namespace App\Filament\Pages;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\User;
use App\Support\FacultyActiveTermResolver;
use App\Support\TeachingWeekSummary;
use App\Support\TermCalendarPresentation;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

class FacultyAcademicCalendar extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendar;

    protected static string|UnitEnum|null $navigationGroup = 'Faculty';

    protected static ?string $navigationLabel = 'Academic calendar';

    protected static ?string $title = 'Academic calendar';

    protected static ?string $slug = 'faculty-academic-calendar';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.faculty-academic-calendar';

    #[Url]
    public ?int $termId = null;

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->hasRole(User::StaffRoleFaculty)) {
            return false;
        }

        $contexts = app(WorkspaceContextResolver::class);
        $selected = $contexts->selected($user);

        if ($selected === null) {
            $available = $contexts->availableContexts($user);
            $selected = count($available) === 1 ? array_key_first($available) : null;
        }

        return $selected === User::StaffRoleFaculty;
    }

    public function mount(): void
    {
        if ($this->termId !== null) {
            abort_unless(Term::query()->whereKey($this->termId)->exists(), 404);

            return;
        }

        $user = auth()->user();
        $this->termId = app(FacultyActiveTermResolver::class)->resolveId($user instanceof User ? $user : null);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $resolver = app(FacultyActiveTermResolver::class);
        $term = $this->termId !== null
            ? Term::query()->with('academicYear')->find($this->termId)
            : null;

        if (! $term instanceof Term) {
            return [
                'term' => null,
            ];
        }

        $package = TermCalendarPackage::query()
            ->where('term_id', $term->id)
            ->where('state', TermCalendarPackage::StateActive)
            ->with(['windows', 'teachingGridRows', 'datedExceptions'])
            ->latest('version')
            ->first();

        if (! $package instanceof TermCalendarPackage && $term->state === Term::StateClosed) {
            $package = TermCalendarPackage::query()
                ->where('term_id', $term->id)
                ->where('state', TermCalendarPackage::StateClosed)
                ->where(function ($query): void {
                    $query->whereNotNull('activated_at')->orWhereNotNull('closed_at');
                })
                ->with(['windows', 'teachingGridRows', 'datedExceptions'])
                ->latest('version')
                ->first();
        }

        $hasActiveCoreCalendar = $package instanceof TermCalendarPackage
            && $package->state === TermCalendarPackage::StateActive;

        $extraScope = $term->state === Term::StateClosed ? 'Closed term (read-only)' : null;

        return [
            'term' => $term,
            'package' => $package,
            'hasActiveCoreCalendar' => $hasActiveCoreCalendar,
            'scopeTitle' => $resolver->scopeTitle($term),
            'scopeMeta' => $resolver->scopeMeta($term, $hasActiveCoreCalendar, $extraScope),
            'teachingPeriod' => app(TermCalendarPresentation::class)->teachingPeriod($term, $package),
            'teachingWeekRows' => $package instanceof TermCalendarPackage
                ? app(TeachingWeekSummary::class)->rows($package)
                : [],
            'academicWindows' => $this->academicWindows($package),
            'datedExceptions' => $this->datedExceptionsSummary($package),
        ];
    }

    /**
     * @return list<array{
     *     type: string,
     *     label: string,
     *     icon: string,
     *     status: string,
     *     status_color: string,
     *     opens_on_iso: ?string,
     *     opens_on_label: ?string,
     *     closes_on_iso: ?string,
     *     closes_on_label: ?string,
     *     closes_at_iso: ?string,
     *     cutoff_label: ?string,
     *     note: ?string
     * }>
     */
    private function academicWindows(?TermCalendarPackage $package): array
    {
        return array_map(fn (array $window): array => [
            ...$window,
            'status_color' => match ($window['status']) {
                'Open' => 'success',
                'Upcoming' => 'info',
                default => 'gray',
            },
            'cutoff_label' => $window['cutoff_label'] !== null ? $window['cutoff_label'].' (Asia/Manila)' : null,
            // #110: the examination and grade-entry rows show their dates only.
            'note' => null,
        ], app(TermCalendarPresentation::class)->academicWindows($package));
    }

    /**
     * @return array{
     *     upcoming: list<array{label: string, type_label: ?string, starts_on_iso: ?string, starts_on_label: ?string, ends_on_iso: ?string, ends_on_label: ?string, is_same_day: bool, blocks_teaching: bool, timing_label: ?string, timing_color: string}>,
     *     past: list<array{label: string, type_label: ?string, starts_on_iso: ?string, starts_on_label: ?string, ends_on_iso: ?string, ends_on_label: ?string, is_same_day: bool, blocks_teaching: bool, timing_label: ?string, timing_color: string}>
     * }
     */
    private function datedExceptionsSummary(?TermCalendarPackage $package): array
    {
        return array_map(
            fn (array $entries): array => array_map(fn (array $entry): array => [
                ...$entry,
                'timing_color' => $entry['timing_label'] === 'In progress' ? 'success' : 'info',
            ], $entries),
            app(TermCalendarPresentation::class)->datedExceptions($package),
        );
    }
}
