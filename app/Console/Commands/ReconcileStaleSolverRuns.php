<?php

namespace App\Console\Commands;

use App\Actions\Integrations\SchedulingSolver\SchedulingSolverTransportException;
use App\Actions\Scheduling\ScheduleSolverDispatchLifecycleService;
use App\Models\ScheduleGenerationRun;
use Illuminate\Console\Command;

class ReconcileStaleSolverRuns extends Command
{
    protected $signature = 'scheduling:reconcile-stale-runs
        {--timeout-minutes=20 : Mark Queued or Dispatching solver runs stale after this many minutes without an update}';

    protected $description = 'Fail orphaned Queued or Dispatching schedule generation runs that exceeded the solver dispatch timeout.';

    public function handle(ScheduleSolverDispatchLifecycleService $lifecycleService): int
    {
        $timeoutMinutes = max(1, (int) $this->option('timeout-minutes'));
        $cutoff = now()->subMinutes($timeoutMinutes);

        $staleRuns = ScheduleGenerationRun::query()
            ->whereIn('status', [
                ScheduleGenerationRun::StatusQueued,
                ScheduleGenerationRun::StatusDispatching,
            ])
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->get();

        $reconciled = 0;

        foreach ($staleRuns as $run) {
            if (filled($run->candidate_key) || $run->candidateRows()->exists()) {
                continue;
            }

            $attempt = max(1, (int) data_get($run->diagnostics, 'solver_dispatch.last_attempt', 0));
            $exception = SchedulingSolverTransportException::permanent(
                SchedulingSolverTransportException::ClassificationTimeout,
                "Scheduling solver run exceeded {$timeoutMinutes} minutes without reporting a result.",
            );

            if ($lifecycleService->finalizeUnhandledFailure((int) $run->id, $attempt, $exception, staleBefore: $cutoff)) {
                $reconciled++;
            }
        }

        $this->components->info("Reconciled {$reconciled} stale scheduling solver run(s).");

        return self::SUCCESS;
    }
}
