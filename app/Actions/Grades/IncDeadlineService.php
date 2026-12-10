<?php

namespace App\Actions\Grades;

use App\Models\GradeOutcomeEvent;
use App\Models\IncDeadlineAmendment;
use App\Models\SystemSetting;
use Illuminate\Support\Carbon;
use RuntimeException;

class IncDeadlineService
{
    public const DefaultGraceDays = 21;

    public const SettingKeyGraceDays = 'inc_completion_grace_days';

    public const StateCompletionOpen = 'CompletionOpen';

    public const StateCompletionOverdue = 'CompletionOverdue';

    public const StateResolved = 'Resolved';

    public function graceDays(): int
    {
        $raw = SystemSetting::query()
            ->where('key', self::SettingKeyGraceDays)
            ->where('status', 'Active')
            ->where('effective_from', '<=', now())
            ->orderByDesc('version')
            ->value('value');

        if (is_numeric($raw)) {
            $days = (int) $raw;
            if ($days >= 1 && $days <= 365) {
                return $days;
            }
        }

        return self::DefaultGraceDays;
    }

    public function originalDeadline(Carbon $termEndsOn): Carbon
    {
        return $termEndsOn->copy()->addDays($this->graceDays());
    }

    public function currentDeadline(GradeOutcomeEvent $incomplete): Carbon
    {
        if ($incomplete->result_code !== 'INC' || $incomplete->deadline === null) {
            throw new RuntimeException('The source event is not an unresolved INC result.');
        }

        $amended = IncDeadlineAmendment::query()
            ->where('grade_outcome_event_id', $incomplete->id)
            ->latest('recorded_at')
            ->latest('id')
            ->first();

        $deadline = $amended instanceof IncDeadlineAmendment
            ? $amended->new_deadline
            : $incomplete->deadline;

        return $deadline->copy()->startOfDay();
    }

    public function state(GradeOutcomeEvent $incomplete, ?Carbon $at = null): string
    {
        $resolved = GradeOutcomeEvent::query()
            ->where('predecessor_event_id', $incomplete->id)
            ->whereNotNull('released_at')
            ->exists();

        if ($resolved) {
            return self::StateResolved;
        }

        $at = ($at ?? now('Asia/Manila'))->copy()->timezone('Asia/Manila');

        return $at->toDateString() <= $this->currentDeadline($incomplete)->toDateString()
            ? self::StateCompletionOpen
            : self::StateCompletionOverdue;
    }
}
