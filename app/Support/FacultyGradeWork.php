<?php

namespace App\Support;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Grades\GradeWindowService;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\Term;
use App\Models\TermCalendarWindow;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one definition of a faculty member's grade work that "needs action".
 *
 * The sidebar badge, the "Needs action" queue on Class list & grades and the
 * faculty Overview all read from here, so they always agree. Only classes where
 * the faculty member is the designated teacher count, across every term.
 *
 * Classes in a closed term, or with no enrolled students (unless returned), are never listed.
 *
 * Reasons, in priority order:
 *  - changes_requested: the Registrar returned the class (it stays here if it later becomes overdue);
 *  - overdue: grade entry closed before the class was submitted;
 *  - ready_to_enter: a draft class whose grade entry is open now.
 * Overdue or returned classes whose entry is closed stay listed, marked as
 * waiting on the Registrar to reopen grade entry.
 *
 * @phpstan-type GradeWorkItem array{
 *     roster_id: int,
 *     reason: 'changes_requested'|'overdue'|'ready_to_enter',
 *     label: string,
 *     detail: string,
 *     can_enter: bool,
 *     waiting_on_registrar: bool,
 *     course_code: ?string,
 *     course_title: ?string,
 *     section_code: ?string,
 *     term_id: ?int,
 *     term_label: string,
 *     is_current_term: bool,
 *     is_earlier_term: bool,
 *     closes_at: ?CarbonInterface,
 *     url: string,
 * }
 * @phpstan-type GradeWindowSummary array{
 *     state: 'not_configured'|'upcoming'|'open'|'closed',
 *     opens_at: ?CarbonInterface,
 *     closes_at: ?CarbonInterface,
 * }
 */
class FacultyGradeWork
{
    public const ReasonChangesRequested = 'changes_requested';

    public const ReasonOverdue = 'overdue';

    public const ReasonReadyToEnter = 'ready_to_enter';

    /** @var array<int, list<GradeWorkItem>> */
    private array $itemsMemo = [];

    public function __construct(
        private readonly GradeWindowService $windows,
        private readonly CalendarPhaseGateService $calendar,
        private readonly FacultyActiveTermResolver $terms,
    ) {}

    /**
     * Number of classes that need the faculty member's attention (all terms).
     */
    public function needsActionCount(User $faculty): int
    {
        return count($this->itemsFor($faculty));
    }

    /**
     * Grade roster ids in the "Needs action" queue, optionally limited to one term.
     *
     * @return list<int>
     */
    public function rosterIdsFor(User $faculty, int $termId = 0): array
    {
        return array_values(array_map(
            fn (array $item): int => $item['roster_id'],
            array_filter($this->itemsFor($faculty), fn (array $item): bool => $termId <= 0 || $item['term_id'] === $termId),
        ));
    }

    /**
     * Every class that needs action, current-term classes first.
     *
     * @return list<GradeWorkItem>
     */
    public function itemsFor(User $faculty): array
    {
        if (array_key_exists($faculty->id, $this->itemsMemo)) {
            return $this->itemsMemo[$faculty->id];
        }

        $currentTerm = $this->terms->resolve($faculty);
        $items = [];

        $rosters = $this->designatedRosters($faculty)
            ->whereIn('state', [GradeRoster::StateDraft, GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted])
            ->whereHas('termOffering.term', fn (Builder $term): Builder => $term->where('state', '!=', Term::StateClosed))
            ->with([
                'rows' => fn ($rows) => $rows->where('is_current_membership', true)->select(['id', 'grade_roster_id', 'is_current_membership', 'returned_at']),
                'termOffering.term.academicYear',
                'termOffering.curriculumEntry.courseSpecification.course',
                'section',
            ])
            ->get();

        foreach ($rosters as $roster) {
            $item = $this->itemFor($roster, $currentTerm);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        $reasonOrder = [self::ReasonChangesRequested => 0, self::ReasonOverdue => 1, self::ReasonReadyToEnter => 2];
        $termStarts = $rosters->mapWithKeys(fn (GradeRoster $roster): array => [
            $roster->id => $roster->termOffering?->term?->starts_on?->getTimestamp() ?? 0,
        ]);

        usort($items, fn (array $left, array $right): int => [
            $left['is_current_term'] ? 0 : 1,
            -($termStarts[$left['roster_id']] ?? 0),
            $reasonOrder[$left['reason']],
            $left['roster_id'],
        ] <=> [
            $right['is_current_term'] ? 0 : 1,
            -($termStarts[$right['roster_id']] ?? 0),
            $reasonOrder[$right['reason']],
            $right['roster_id'],
        ]);

        return $this->itemsMemo[$faculty->id] = $items;
    }

    /**
     * Grade work summary for the faculty Overview.
     *
     * `needs_action` and `items` span every term (the same list the sidebar badge
     * counts); earlier-term items are flagged with `is_earlier_term`. The other
     * figures describe the faculty member's current term.
     *
     * @return array{
     *     term: array{id: int, label: string}|null,
     *     needs_action: int,
     *     items: list<GradeWorkItem>,
     *     grade_window: GradeWindowSummary,
     *     assigned_classes: int,
     *     submitted: int,
     *     released: int,
     * }
     */
    public function summaryFor(User $faculty): array
    {
        $term = $this->terms->resolve($faculty);
        $items = $this->itemsFor($faculty);

        $assignedClasses = 0;
        $submitted = 0;
        $released = 0;

        if ($term instanceof Term) {
            $assignedClasses = ClassOfferingTeachingAssignment::query()
                ->where('faculty_user_id', $faculty->id)
                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                ->whereHas('termOffering', fn (Builder $offering): Builder => $offering->where('term_id', $term->id))
                ->distinct()
                ->count('section_id');

            $stateCounts = $this->designatedRosters($faculty)
                ->whereHas('termOffering', fn (Builder $offering): Builder => $offering->where('term_id', $term->id))
                ->whereIn('state', [GradeRoster::StateSubmitted, GradeRoster::StateReleased])
                ->toBase()
                ->selectRaw('state, count(*) as aggregate')
                ->groupBy('state')
                ->pluck('aggregate', 'state');

            $submitted = (int) ($stateCounts[GradeRoster::StateSubmitted] ?? 0);
            $released = (int) ($stateCounts[GradeRoster::StateReleased] ?? 0);
        }

        return [
            'term' => $term instanceof Term ? ['id' => (int) $term->id, 'label' => $this->terms->scopeTitle($term)] : null,
            'needs_action' => count($items),
            'items' => $items,
            'grade_window' => $this->gradeWindowFor($term),
            'assigned_classes' => $assignedClasses,
            'submitted' => $submitted,
            'released' => $released,
        ];
    }

    /**
     * State of a term's Grade Entry calendar window (class-specific late approvals not included).
     *
     * @return GradeWindowSummary
     */
    public function gradeWindowFor(?Term $term, ?CarbonInterface $at = null): array
    {
        $none = ['state' => 'not_configured', 'opens_at' => null, 'closes_at' => null];

        if (! $term instanceof Term) {
            return $none;
        }

        $window = $this->calendar->configuredWindow((int) $term->id, TermCalendarWindow::TypeGradeEntry);

        if (! $window instanceof TermCalendarWindow) {
            return $term->state === Term::StateClosed ? ['state' => 'closed', 'opens_at' => null, 'closes_at' => null] : $none;
        }

        $bounds = $this->calendar->windowBounds($window);
        $at ??= now();

        return [
            'state' => match (true) {
                $at->lt($bounds['opens_at']) => 'upcoming',
                $at->gt($bounds['closes_at']) => 'closed',
                default => 'open',
            },
            'opens_at' => $bounds['opens_at'],
            'closes_at' => $bounds['closes_at'],
        ];
    }

    /**
     * Whether the Registrar returned this class for changes that are still pending,
     * including a returned class that later became overdue.
     */
    public static function hasChangesRequested(GradeRoster $roster): bool
    {
        return in_array($roster->state, [GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted], true)
            && SaveGradeRosterDraft::limitsEditsToReturnedRows($roster);
    }

    /** @return GradeWorkItem|null */
    private function itemFor(GradeRoster $roster, ?Term $currentTerm): ?array
    {
        $hasStudents = $roster->rows->isNotEmpty();

        if (! $hasStudents && $roster->state !== GradeRoster::StateReturned) {
            return null;
        }

        $canEnter = $this->windows->isOpen($roster, LateGradeAuthorization::PeriodFinal);
        $context = $canEnter ? $this->windows->entryContext($roster) : null;

        $reason = match (true) {
            self::hasChangesRequested($roster) => self::ReasonChangesRequested,
            $roster->state === GradeRoster::StateLateNotSubmitted => self::ReasonOverdue,
            $roster->state === GradeRoster::StateDraft && $canEnter => self::ReasonReadyToEnter,
            $roster->state === GradeRoster::StateDraft && $this->windows->finalizationClosed($roster) => self::ReasonOverdue,
            default => null,
        };

        if ($reason === null) {
            return null;
        }

        $term = $roster->termOffering?->term;
        $isCurrentTerm = $term instanceof Term && $currentTerm instanceof Term && (int) $term->id === (int) $currentTerm->id;
        $isEarlierTerm = $term instanceof Term && ! $isCurrentTerm && (! $currentTerm instanceof Term
            || ($term->starts_on !== null && $currentTerm->starts_on !== null && $term->starts_on->lt($currentTerm->starts_on)));
        $waitingOnRegistrar = ! $canEnter;

        return [
            'roster_id' => (int) $roster->id,
            'reason' => $reason,
            'label' => match ($reason) {
                self::ReasonChangesRequested => 'Changes requested',
                self::ReasonOverdue => 'Overdue',
                default => 'Ready to enter grades',
            },
            'detail' => match (true) {
                $waitingOnRegistrar => 'Grade entry is closed. Waiting on the Registrar to reopen it for this class.',
                $reason === self::ReasonChangesRequested => 'The Registrar returned some results. Update them and submit the class again.',
                $reason === self::ReasonOverdue => 'Grade entry is open for this class. Enter the results and submit.',
                default => 'Grade entry is open. Enter the results and submit the class.',
            },
            'can_enter' => $canEnter,
            'waiting_on_registrar' => $waitingOnRegistrar,
            'course_code' => $roster->termOffering?->curriculumEntry?->courseSpecification?->course?->code,
            'course_title' => $roster->termOffering?->curriculumEntry?->courseSpecification?->title,
            'section_code' => $roster->section?->code,
            'term_id' => $term instanceof Term ? (int) $term->id : null,
            'term_label' => $term instanceof Term ? $this->terms->scopeTitle($term) : '',
            'is_current_term' => $isCurrentTerm,
            'is_earlier_term' => $isEarlierTerm,
            'closes_at' => $context['closes_at'] ?? null,
            'url' => route('filament.admin.pages.faculty-grade-roster', ['roster' => $roster->id]),
        ];
    }

    /** @return Builder<GradeRoster> */
    private function designatedRosters(User $faculty): Builder
    {
        return GradeRoster::query()->whereIn('section_id', ClassOfferingTeachingAssignment::query()
            ->select('section_id')
            ->where('faculty_user_id', $faculty->id)
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive));
    }
}
