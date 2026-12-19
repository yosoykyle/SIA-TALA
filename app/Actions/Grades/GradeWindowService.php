<?php

namespace App\Actions\Grades;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Models\CourseEnrollment;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\Term;
use App\Models\TermCalendarWindow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class GradeWindowService
{
    /** @var array<string, bool> */
    private array $termClosedMemo = [];

    public function __construct(private readonly CalendarPhaseGateService $calendar) {}

    public function clearCache(): void
    {
        $this->termClosedMemo = [];
    }

    /**
     * Determines whether grade entry has finished for a Term (request-memoized when $at is null).
     *
     * Respects an active `GradeEntry` calendar window (including exact cutoff time); when no
     * window is configured, falls back to the end of `ends_on` in the school display timezone
     * so students are never flagged prematurely during the final day or active encoding period.
     */
    public function hasGradeEntryClosedForTerm(Term $term, ?Carbon $at = null): bool
    {
        if ($term->state === Term::StateClosed) {
            return true;
        }

        $timezone = (string) config('app.display_timezone', 'Asia/Manila');
        $evaluatedAt = ($at ?? now())->copy()->utc();
        $cacheKey = null;

        if ($at === null) {
            $cacheKey = $term->id.'|'.$evaluatedAt->format('Y-m-d H:i');
            if (array_key_exists($cacheKey, $this->termClosedMemo)) {
                return $this->termClosedMemo[$cacheKey];
            }
        }

        $termEndOfDay = CarbonImmutable::parse($term->ends_on->toDateString(), $timezone)->endOfDay()->utc();
        $window = $this->calendar->configuredWindow((int) $term->id, TermCalendarWindow::TypeGradeEntry);
        if ($window !== null) {
            $windowClosesAt = $this->calendar->windowBounds($window)['closes_at']->utc();
            $effectiveCutoff = $windowClosesAt->greaterThan($termEndOfDay) ? $windowClosesAt : $termEndOfDay;
        } else {
            $effectiveCutoff = $termEndOfDay;
        }
        $closed = $evaluatedAt->gt($effectiveCutoff);

        if ($cacheKey !== null) {
            $this->termClosedMemo[$cacheKey] = $closed;
        }

        return $closed;
    }

    /**
     * True when a Registrar-approved late grade encoding authorization is currently open
     * for the given course enrollment's offering/roster.
     */
    public function hasActiveLateAuthorizationForCourseEnrollment(?CourseEnrollment $courseEnrollment, ?Carbon $at = null): bool
    {
        if (! $courseEnrollment instanceof CourseEnrollment) {
            return false;
        }

        $evaluatedAt = ($at ?? now())->copy()->utc();
        $offeringId = $courseEnrollment->term_offering_id;
        $rosterId = $courseEnrollment->relationLoaded('gradeRosterRow')
            ? $courseEnrollment->gradeRosterRow?->grade_roster_id
            : $courseEnrollment->gradeRosterRow()->value('grade_roster_id');

        if ($offeringId <= 0 && $rosterId === null) {
            return false;
        }

        return LateGradeAuthorization::query()
            ->where('grading_period', LateGradeAuthorization::PeriodFinal)
            ->where('state', LateGradeAuthorization::StateActive)
            ->whereHas('approver.roles', fn (Builder $query): Builder => $query
                ->where('name', User::StaffRoleRegistrar)
                ->where('guard_name', 'web'))
            ->where('opens_at', '<=', $evaluatedAt)
            ->where('closes_at', '>=', $evaluatedAt)
            ->where(function (Builder $scope) use ($offeringId, $rosterId): void {
                if ($rosterId !== null) {
                    $scope->where('grade_roster_id', (int) $rosterId);
                } else {
                    $scope->where('term_offering_id', $offeringId);
                }
            })
            ->exists();
    }

    public function isOpen(GradeRoster $roster, string $period, ?Carbon $at = null): bool
    {
        if (strtolower($period) !== LateGradeAuthorization::PeriodFinal) {
            return false;
        }

        if ($this->isTermClosed($roster)) {
            return false;
        }

        $at = ($at ?? now())->copy()->utc();

        return $this->calendarWindowIsOpen($roster, $at)
            || $this->lateAuthorizationIsOpen($roster, $at);
    }

    /** @return array{is_open: bool, basis: string, opens_at: ?CarbonInterface, closes_at: ?CarbonInterface, reference: ?string} */
    public function entryContext(GradeRoster $roster, ?Carbon $at = null): array
    {
        if ($this->isTermClosed($roster)) {
            return [
                'is_open' => false,
                'basis' => 'Term is closed',
                'opens_at' => null,
                'closes_at' => null,
                'reference' => null,
            ];
        }

        $at = ($at ?? now())->copy()->utc();
        $window = $roster->termOffering?->term_id
            ? $this->calendar->configuredWindow($roster->termOffering->term_id, TermCalendarWindow::TypeGradeEntry)
            : null;
        $bounds = $window ? $this->calendar->windowBounds($window) : null;

        if ($bounds && $at->betweenIncluded($bounds['opens_at'], $bounds['closes_at'])) {
            return ['is_open' => true, 'basis' => 'Grade Entry window', ...$bounds, 'reference' => $window->package?->authority_reference];
        }

        $late = $this->activeLateAuthorization($roster, $at);
        if ($late) {
            return ['is_open' => true, 'basis' => 'Authorized late grade entry', 'opens_at' => $late->opens_at, 'closes_at' => $late->closes_at, 'reference' => null];
        }

        return ['is_open' => false, 'basis' => $window ? 'Grade Entry window closed' : 'Grade Entry dates not configured', 'opens_at' => $bounds['opens_at'] ?? null, 'closes_at' => $bounds['closes_at'] ?? null, 'reference' => $window?->package?->authority_reference];
    }

    public function finalizationClosed(GradeRoster $roster, ?Carbon $at = null): bool
    {
        if ($this->isTermClosed($roster)) {
            return true;
        }

        $at ??= now();
        $termId = $roster->termOffering?->term_id;

        if ($termId === null) {
            return false;
        }

        $window = $this->calendar->configuredWindow($termId, TermCalendarWindow::TypeGradeEntry);

        if ($window !== null) {
            return $at->gt($this->calendar->windowBounds($window)['closes_at']);
        }

        return false;
    }

    private function calendarWindowIsOpen(GradeRoster $roster, Carbon $at): bool
    {
        $termId = $roster->termOffering?->term_id;

        if ($termId === null) {
            return false;
        }

        $window = $this->calendar->configuredWindow($termId, TermCalendarWindow::TypeGradeEntry);

        if ($window !== null) {
            $bounds = $this->calendar->windowBounds($window);

            return $at->betweenIncluded($bounds['opens_at'], $bounds['closes_at']);
        }

        return false;
    }

    private function lateAuthorizationIsOpen(GradeRoster $roster, Carbon $at): bool
    {
        return $this->activeLateAuthorization($roster, $at) !== null;
    }

    private function activeLateAuthorization(GradeRoster $roster, Carbon $at): ?LateGradeAuthorization
    {
        return LateGradeAuthorization::query()
            ->where('grade_roster_id', $roster->id)
            ->where('term_offering_id', $roster->term_offering_id)
            ->where('faculty_user_id', $roster->faculty_user_id)
            ->where('grading_period', LateGradeAuthorization::PeriodFinal)
            ->where('state', LateGradeAuthorization::StateActive)
            ->whereHas('approver.roles', fn (Builder $query): Builder => $query
                ->where('name', User::StaffRoleRegistrar)
                ->where('guard_name', 'web'))
            ->where('opens_at', '<=', $at)
            ->where('closes_at', '>=', $at)
            ->latest('id')->first();
    }

    private function isTermClosed(GradeRoster $roster): bool
    {
        $term = $roster->termOffering?->term;

        if ($term instanceof Term) {
            return $term->state === Term::StateClosed;
        }

        $termId = $roster->termOffering?->term_id;

        if ($termId === null) {
            return false;
        }

        return Term::query()
            ->whereKey($termId)
            ->where('state', Term::StateClosed)
            ->exists();
    }
}
