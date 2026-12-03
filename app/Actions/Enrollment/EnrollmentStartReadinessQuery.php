<?php

namespace App\Actions\Enrollment;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Models\FeePlan;
use App\Models\Program;
use App\Models\PublishedTimetableVersion;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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

        return Program::query()
            ->where(function (Builder $query) use ($includeTeachOut): void {
                $query->where('is_active', true);

                if ($includeTeachOut) {
                    $query->orWhereHas('studentProfiles', fn (Builder $profiles): Builder => $profiles
                        ->active()
                        ->where('lifecycle_status', StudentProfile::LifecycleActive));
                }
            })
            ->whereNotIn('id', $publishedProgramIds)
            ->orderBy('name')
            ->get();
    }

    /**
     * Build proactive Accounting readiness alerts for active Regular Semester terms
     * whose Enrollment window is open now or opening within the next 7 days.
     *
     * @return list<array{
     *     term_id: int,
     *     term_label: string,
     *     academic_year_label: ?string,
     *     status: string,
     *     opens_at: CarbonImmutable,
     *     closes_at: CarbonImmutable,
     *     missing_programs: list<array{id: int, code: string, name: string, is_active: bool}>,
     *     first_program_id: int,
     * }>
     */
    public function accountingReadinessAlerts(?CarbonImmutable $at = null, int $upcomingDays = 7): array
    {
        $now = ($at ?? CarbonImmutable::now())->timezone('Asia/Manila');
        $horizon = $now->addDays($upcomingDays)->endOfDay();

        $terms = Term::query()
            ->with('academicYear')
            ->where('state', Term::StateActive)
            ->where('type', '!=', Term::TypeSpecialTerm)
            ->orderBy('starts_on')
            ->get();

        $alerts = [];

        foreach ($terms as $term) {
            $window = $this->calendar->configuredWindow((int) $term->id, TermCalendarWindow::TypeEnrollment);
            if (! $window instanceof TermCalendarWindow) {
                continue;
            }

            $bounds = $this->calendar->windowBounds($window);
            if ($now->gt($bounds['closes_at']) || $bounds['opens_at']->gt($horizon)) {
                continue;
            }

            $missingPrograms = $this->programsMissingPublishedFeePlan($term, includeTeachOut: true);
            if ($missingPrograms->isEmpty()) {
                continue;
            }

            $isOpen = $now->betweenIncluded($bounds['opens_at'], $bounds['closes_at']);

            $alerts[] = [
                'term_id' => (int) $term->id,
                'term_label' => (string) $term->label,
                'academic_year_label' => $term->academicYear?->label,
                'status' => $isOpen ? 'open' : 'opening_soon',
                'opens_at' => $bounds['opens_at'],
                'closes_at' => $bounds['closes_at'],
                'missing_programs' => $missingPrograms->map(fn (Program $program): array => [
                    'id' => (int) $program->id,
                    'code' => (string) $program->code,
                    'name' => (string) $program->name,
                    'is_active' => (bool) $program->is_active,
                ])->values()->all(),
                'first_program_id' => (int) $missingPrograms->first()->id,
            ];
        }

        return $alerts;
    }
}
