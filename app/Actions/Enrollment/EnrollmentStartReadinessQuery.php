<?php

namespace App\Actions\Enrollment;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Models\AcademicYear;
use App\Models\AdmissionCycle;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\FeePlan;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Queries\Academics\ActiveTermResolver;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EnrollmentStartReadinessQuery
{
    public function __construct(
        private readonly CalendarPhaseGateService $calendar,
    ) {}

    /**
     * Evaluate whether enrollment may start for a given (Term, Program).
     *
     * Regular Semesters require an open Enrollment window, a PublishedTimetableVersion
     * for the Term, and a Published FeePlan for the (Program, Term) pair.
     * Special Terms exempt the PublishedTimetableVersion and FeePlan requirements.
     *
     * @return array{
     *     ready: bool,
     *     exempt_special_term: bool,
     *     window_open: bool,
     *     has_published_timetable: bool,
     *     has_published_fee_plan: bool,
     *     missing_timetable: bool,
     *     missing_fee_plan: bool,
     *     blocked_code: ?string,
     *     learner_message: ?string,
     *     registrar_message: ?string,
     * }
     */
    public function evaluate(
        Term $term,
        ?Program $program,
        bool $checkEnrollmentWindow = true,
        ?CarbonImmutable $at = null,
    ): array {
        $windowOpen = true;
        $windowErrorMessage = null;

        if ($checkEnrollmentWindow) {
            try {
                $this->calendar->assertEnrollmentWindowOpen((int) $term->id, $at);
            } catch (CalendarGateViolation $exception) {
                $windowOpen = false;
                $windowErrorMessage = $exception->getMessage();
            }
        }

        $isSpecialTerm = $term->type === Term::TypeSpecialTerm;

        $hasPublishedTimetable = PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->exists();

        $hasPublishedFeePlan = $program instanceof Program
            && FeePlan::query()
                ->where('term_id', $term->id)
                ->where('program_id', $program->id)
                ->where('state', FeePlan::StatePublished)
                ->exists();

        $missingTimetable = ! $isSpecialTerm && ! $hasPublishedTimetable;
        $missingFeePlan = ! $isSpecialTerm && ! $hasPublishedFeePlan;

        $blockedCode = match (true) {
            $checkEnrollmentWindow && ! $windowOpen => 'window_closed',
            $missingTimetable && $missingFeePlan => 'missing_timetable_and_fee_plan',
            $missingTimetable => 'missing_timetable',
            $missingFeePlan => 'missing_fee_plan',
            default => null,
        };

        $programName = $program?->name ?? 'your program';
        $programLabel = $program instanceof Program
            ? collect([$program->name, $program->code])->filter()->implode(' (').($program->code ? ')' : '')
            : 'this program';

        $learnerMessage = match ($blockedCode) {
            'window_closed' => $windowErrorMessage ?? 'Enrollment is not open for this term right now.',
            'missing_timetable_and_fee_plan' => "Enrollment dates are open, but fees and class schedules for {$programName} are not finalized yet for {$term->label}. Please check back once Accounting and the Registrar publish them — no action is needed from you yet.",
            'missing_fee_plan' => "Enrollment dates are open, but fees for {$programName} are not finalized yet for {$term->label}. Please check back once Accounting publishes the fee schedule — no action is needed from you yet.",
            'missing_timetable' => "Enrollment dates are open, but class schedules for {$programName} are not finalized yet for {$term->label}. Please check back once the Registrar publishes the official timetable — no action is needed from you yet.",
            default => null,
        };

        $registrarMessage = match ($blockedCode) {
            'window_closed' => $windowErrorMessage ?? 'The enrollment window for this term is not currently open.',
            'missing_timetable_and_fee_plan' => "Enrollment cannot start for {$programLabel} in {$term->label}: the official timetable is not published and Accounting has not published a Fee Plan yet.",
            'missing_fee_plan' => "Enrollment cannot start for {$programLabel} in {$term->label}: Accounting has not published a Fee Plan yet.",
            'missing_timetable' => "Enrollment cannot start for {$programLabel} in {$term->label}: the official timetable has not been published yet.",
            default => null,
        };

        return [
            'ready' => $blockedCode === null,
            'exempt_special_term' => $isSpecialTerm,
            'window_open' => $windowOpen,
            'has_published_timetable' => $hasPublishedTimetable,
            'has_published_fee_plan' => $hasPublishedFeePlan,
            'missing_timetable' => $missingTimetable,
            'missing_fee_plan' => $missingFeePlan,
            'blocked_code' => $blockedCode,
            'learner_message' => $learnerMessage,
            'registrar_message' => $registrarMessage,
        ];
    }

    /**
     * List offered programs for a Term that do not yet have a Published Fee Plan.
     *
     * @return Collection<int, Program>
     */
    public function programsMissingPublishedFeePlan(Term $term, bool $includeTeachOut = true): Collection
    {
        if ($term->type === Term::TypeSpecialTerm) {
            return collect();
        }

        $publishedProgramIds = FeePlan::query()
            ->where('term_id', $term->id)
            ->where('state', FeePlan::StatePublished)
            ->pluck('program_id');

        $offeringProgramIds = TermOffering::query()
            ->where('term_offerings.term_id', $term->id)
            ->where('term_offerings.state', '!=', TermOffering::StateCancelled)
            ->join('curriculum_entries', 'curriculum_entries.id', '=', 'term_offerings.curriculum_entry_id')
            ->join('curriculum_versions', 'curriculum_versions.id', '=', 'curriculum_entries.curriculum_version_id')
            ->pluck('curriculum_versions.program_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $batchProgramIds = $term->academic_year_id !== null
            ? CurriculumVersionBatch::query()
                ->where('academic_year_id', $term->academic_year_id)
                ->whereHas('curriculumVersion', fn (Builder $query): Builder => $query->whereIn('state', [
                    CurriculumVersion::StateActive,
                    CurriculumVersion::StateSuperseded,
                ]))
                ->pluck('program_id')
                ->filter()
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
            : collect();

        $cycleProgramIds = DB::table('admission_cycle_program')
            ->join('admission_cycles', 'admission_cycles.id', '=', 'admission_cycle_program.admission_cycle_id')
            ->where('admission_cycles.term_id', $term->id)
            ->where('admission_cycles.state', AdmissionCycle::StatePublished)
            ->where('admission_cycles.closes_at', '>', now())
            ->pluck('admission_cycle_program.program_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $scopedProgramIds = $offeringProgramIds
            ->merge($batchProgramIds)
            ->merge($cycleProgramIds)
            ->unique()
            ->values();

        $hasScopedPrograms = $scopedProgramIds->isNotEmpty();
        $hasTermOfferings = $offeringProgramIds->isNotEmpty();

        return Program::query()
            ->where(function (Builder $query) use ($includeTeachOut, $hasScopedPrograms, $scopedProgramIds, $hasTermOfferings, $offeringProgramIds): void {
                $query->where(function (Builder $activeQuery) use ($hasScopedPrograms, $scopedProgramIds): void {
                    $activeQuery->where('is_active', true);

                    if ($hasScopedPrograms) {
                        $activeQuery->whereIn('id', $scopedProgramIds->all());
                    }
                });

                if ($includeTeachOut) {
                    $query->orWhere(function (Builder $teachOutQuery) use ($hasTermOfferings, $offeringProgramIds): void {
                        $teachOutQuery->where('is_active', false)
                            ->whereHas('studentProfiles', fn (Builder $profiles): Builder => $profiles
                                ->active()
                                ->where('lifecycle_status', StudentProfile::LifecycleActive));

                        if ($hasTermOfferings) {
                            $teachOutQuery->whereIn('id', $offeringProgramIds->all());
                        }
                    });
                }
            })
            ->whereNotIn('id', $publishedProgramIds)
            ->orderBy('name')
            ->get();
    }

    /**
     * Build proactive Accounting readiness alerts for active or intake-ready Regular Semester terms
     * whose Enrollment window is open/opening soon, OR that already have a published Timetable or Admission Cycle.
     *
     * @return list<array{
     *     term_id: int,
     *     term_label: string,
     *     academic_year_label: ?string,
     *     status: string,
     *     opens_at: CarbonImmutable,
     *     closes_at: CarbonImmutable,
     *     missing_programs: list<array{id: int, code: string, name: string, is_active: bool, draft_fee_plan_id: ?int, draft_fee_plan_version: ?int}>,
     *     first_program_id: int,
     * }>
     */
    public function accountingReadinessAlerts(?CarbonImmutable $at = null, ?int $upcomingDays = null): array
    {
        $now = ($at ?? CarbonImmutable::now())->timezone('Asia/Manila');
        $windowHorizon = $now->addDays($upcomingDays ?? 7)->endOfDay();

        $terms = Term::query()
            ->with('academicYear')
            ->whereIn('state', [Term::StateDraft, Term::StateActive])
            ->where('type', '!=', Term::TypeSpecialTerm)
            ->whereHas('academicYear', fn (Builder $academicYear): Builder => $academicYear
                ->where('is_operational', true)
                ->whereNotIn('state', [AcademicYear::StateClosed, AcademicYear::StateArchived]))
            ->get();

        $terms = ActiveTermResolver::sortOperational($terms, $now);

        $publishedTimetableTermIds = PublishedTimetableVersion::query()
            ->whereIn('term_id', $terms->pluck('id'))
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->pluck('term_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $publishedCycleTermIds = AdmissionCycle::query()
            ->whereIn('term_id', $terms->pluck('id'))
            ->where('state', AdmissionCycle::StatePublished)
            ->where('closes_at', '>', $now)
            ->pluck('term_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $draftPlansByScope = FeePlan::query()
            ->whereIn('term_id', $terms->pluck('id'))
            ->where('state', FeePlan::StateDraft)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get(['id', 'term_id', 'program_id', 'version'])
            ->groupBy(fn (FeePlan $plan): string => "{$plan->term_id}:{$plan->program_id}")
            ->map(fn (Collection $plans): FeePlan => $plans->first());

        $alerts = [];

        foreach ($terms as $term) {
            $termId = (int) $term->id;
            $hasPublishedTimetable = in_array($termId, $publishedTimetableTermIds, true);
            $hasPublishedAdmissionCycle = in_array($termId, $publishedCycleTermIds, true);
            $window = $this->calendar->configuredWindow($termId, TermCalendarWindow::TypeEnrollment);

            if ($window instanceof TermCalendarWindow) {
                $bounds = $this->calendar->windowBounds($window);
                if ($now->gt($bounds['closes_at'])) {
                    continue;
                }

                $withinWindowHorizon = ! $bounds['opens_at']->gt($windowHorizon);
                $isActiveTerm = $term->state === Term::StateActive;

                if (! ($isActiveTerm && $withinWindowHorizon) && ! $hasPublishedTimetable && ! $hasPublishedAdmissionCycle) {
                    continue;
                }

                $opensAt = $bounds['opens_at'];
                $closesAt = $bounds['closes_at'];
                $isOpen = $now->betweenIncluded($opensAt, $closesAt);
            } else {
                if (! $hasPublishedTimetable && ! $hasPublishedAdmissionCycle) {
                    continue;
                }

                $opensAt = DisplayDate::parseDate($term->starts_on) ?? $now;
                $closesAt = DisplayDate::parseDate($term->ends_on) ?? $now->addMonths(4);
                $isOpen = false;
            }

            $missingPrograms = $this->programsMissingPublishedFeePlan($term, includeTeachOut: true);
            if ($missingPrograms->isEmpty()) {
                continue;
            }

            $alerts[] = [
                'term_id' => $termId,
                'term_label' => (string) $term->label,
                'academic_year_label' => $term->academicYear?->label,
                'status' => $isOpen ? 'open' : 'opening_soon',
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'missing_programs' => $missingPrograms->map(function (Program $program) use ($termId, $draftPlansByScope): array {
                    $draft = $draftPlansByScope->get("{$termId}:{$program->id}");

                    return [
                        'id' => (int) $program->id,
                        'code' => (string) $program->code,
                        'name' => (string) $program->name,
                        'is_active' => (bool) $program->is_active,
                        'draft_fee_plan_id' => $draft instanceof FeePlan ? (int) $draft->id : null,
                        'draft_fee_plan_version' => $draft instanceof FeePlan ? (int) $draft->version : null,
                    ];
                })->values()->all(),
                'first_program_id' => (int) $missingPrograms->first()->id,
            ];
        }

        return $alerts;
    }
}
