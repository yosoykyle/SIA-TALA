<?php

namespace App\Support;

use App\Models\AdmissionApplication;
use Illuminate\Support\Facades\DB;

/**
 * Issues the short application number `APP-{year}-{NNNN}` from a locked per-year sequence, matching the
 * student number style (`SIA-{year}-{NNNN}`). Earlier long references (`APP-2026-ABCD-EFGH-JK23`) stay valid.
 */
class AdmissionApplicationReference
{
    public static function generate(int $year): string
    {
        return DB::transaction(function () use ($year): string {
            DB::table('application_reference_sequences')->insertOrIgnore([
                'year' => $year,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lastNumber = (int) DB::table('application_reference_sequences')
                ->where('year', $year)
                ->lockForUpdate()
                ->value('last_number');

            do {
                $lastNumber++;
                $reference = sprintf('APP-%d-%04d', $year, $lastNumber);
            } while (AdmissionApplication::query()->where('application_reference', $reference)->exists());

            DB::table('application_reference_sequences')
                ->where('year', $year)
                ->update(['last_number' => $lastNumber, 'updated_at' => now()]);

            return $reference;
        });
    }
}
