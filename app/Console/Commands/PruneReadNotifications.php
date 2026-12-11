<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneReadNotifications extends Command
{
    private const ChunkSize = 1000;

    protected $signature = 'notifications:prune-read
        {--days=90 : Delete read database notifications older than this many days}';

    protected $description = 'Prune read database notifications older than the retention window in bounded batches.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $ids = DB::table('notifications')
                ->whereNotNull('read_at')
                ->where('read_at', '<', $cutoff)
                ->limit(self::ChunkSize)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += DB::table('notifications')->whereIn('id', $ids)->delete();
        } while (count($ids) === self::ChunkSize);

        $this->components->info("Pruned {$deleted} read notification(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
