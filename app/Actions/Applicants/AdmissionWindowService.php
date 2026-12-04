<?php

namespace App\Actions\Applicants;

use App\Models\AcademicYear;
use App\Models\AdmissionCycle;
use App\Models\Term;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AdmissionWindowService
{
    public function currentCycle(?CarbonImmutable $at = null): ?AdmissionCycle
    {
        return $this->openWindowQuery($at)
            ->with(['term', 'programs'])
            ->orderBy('closes_at')
            ->first();
    }

    public function nextPublishedCycle(?CarbonImmutable $at = null): ?AdmissionCycle
    {
        $evaluatedAt = $at ?? CarbonImmutable::now();

        return $this->operationalCycleQuery()
            ->where('opens_at', '>', $evaluatedAt)
            ->with(['term', 'programs'])
            ->orderBy('opens_at')
            ->first();
    }

    public function hasOpenAdmissionsWindow(?CarbonImmutable $at = null): bool
    {
        return $this->openWindowQuery($at)->exists();
    }

    public function isAdmissionsWindowOpenForTerm(int $termId, ?CarbonImmutable $at = null): bool
    {
        return $this->openWindowQuery($at)
            ->where('term_id', $termId)
            ->exists();
    }

    public function admissionsCycle(int $termId, ?CarbonImmutable $at = null): AdmissionCycle
    {
        $window = $this->openWindowQuery($at)
            ->where('term_id', $termId)
            ->orderBy('opens_at')
            ->first();

        if ($window instanceof AdmissionCycle) {
            return $window;
        }

        throw ValidationException::withMessages([
            'admission_cycle' => 'Applications are currently closed for the selected admission term.',
        ]);
    }

    public function admissionsWindow(int $termId, ?CarbonImmutable $at = null): AdmissionCycle
    {
        return $this->admissionsCycle($termId, $at);
    }

    /**
     * @return Collection<int, int>
     */
    public function openTermIds(?CarbonImmutable $at = null): Collection
    {
        return $this->openWindowQuery($at)
            ->orderBy('term_id')
            ->pluck('term_id')
            ->map(fn (mixed $termId): int => (int) $termId)
            ->unique()
            ->values();
    }

    /**
     * @return Builder<AdmissionCycle>
     */
    private function operationalCycleQuery(): Builder
    {
        return AdmissionCycle::query()
            ->where('state', AdmissionCycle::StatePublished)
            ->whereHas('term', fn (Builder $query): Builder => $query
                ->whereIn('state', [Term::StateDraft, Term::StateActive])
                ->whereHas('academicYear', fn (Builder $academicYear): Builder => $academicYear
                    ->where('is_operational', true)
                    ->whereNotIn('state', [AcademicYear::StateClosed, AcademicYear::StateArchived])));
    }

    /**
     * @return Builder<AdmissionCycle>
     */
    private function openWindowQuery(?CarbonImmutable $at = null): Builder
    {
        $evaluatedAt = $at ?? CarbonImmutable::now();

        return $this->operationalCycleQuery()
            ->where('opens_at', '<=', $evaluatedAt)
            ->where('closes_at', '>', $evaluatedAt);
    }
}
