<?php

namespace App\Actions\SystemAdministration;

use App\Models\StaffAccessProfile;
use Illuminate\Support\Facades\DB;

class AllocateStaffIdentifier
{
    /**
     * Allocate the next unique canonical Staff ID (`STF-YYYY-NNNN`) for the given year.
     */
    public function execute(?int $year = null): string
    {
        $targetYear = $year ?? (int) now()->format('Y');
        $prefix = sprintf('STF-%d-', $targetYear);

        $allocate = function () use ($targetYear, $prefix): string {
            $existingIdentifiers = StaffAccessProfile::query()
                ->where('staff_identifier', 'like', $prefix.'%')
                ->lockForUpdate()
                ->pluck('staff_identifier');

            $maxSequence = 0;

            foreach ($existingIdentifiers as $identifier) {
                if (preg_match('/^STF-'.preg_quote((string) $targetYear, '/').'-(\d{4,})$/', (string) $identifier, $matches) === 1) {
                    $maxSequence = max($maxSequence, (int) $matches[1]);
                }
            }

            $nextNumber = $maxSequence;

            do {
                $nextNumber++;
                $candidate = sprintf('STF-%d-%04d', $targetYear, $nextNumber);
            } while (StaffAccessProfile::query()->where('staff_identifier', $candidate)->exists());

            return $candidate;
        };

        return DB::transactionLevel() > 0
            ? $allocate()
            : DB::transaction($allocate);
    }
}
