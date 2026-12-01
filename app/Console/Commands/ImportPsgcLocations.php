<?php

namespace App\Console\Commands;

use App\Models\PsgcLocation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Loads the PSA Philippine Standard Geographic Code list used by the applicant address dropdowns (#94).
 *
 * Reads the PSGC JSON files (regions, provinces, cities-municipalities, barangays) from the public PSGC API mirror,
 * or from a local folder holding the same files, and replaces the whole list in one transaction. Rerun it when PSA
 * publishes an update (about quarterly). Applications are unaffected: they keep the names that were chosen.
 */
class ImportPsgcLocations extends Command
{
    public const DefaultSource = 'https://psgc.gitlab.io/api';

    protected $signature = 'tala:psgc:import
        {--source='.self::DefaultSource.' : PSGC API base URL, or a local folder with regions.json, provinces.json, cities-municipalities.json and barangays.json}';

    protected $description = 'Load or refresh the Philippine address list (PSA PSGC) used by the application form.';

    public function handle(): int
    {
        $source = rtrim((string) $this->option('source'), '/\\');

        try {
            $regions = collect($this->read($source, 'regions'))->keyBy('code');
            $provinces = $this->read($source, 'provinces');
            $cities = $this->read($source, 'cities-municipalities');
            $barangays = $this->read($source, 'barangays');
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($provinces === [] || $cities === [] || $barangays === []) {
            $this->components->error('The PSGC source returned an empty list. Nothing was changed.');

            return self::FAILURE;
        }

        $now = now();
        $rows = [];

        foreach ($provinces as $province) {
            $rows[] = $this->row($province, PsgcLocation::LevelProvince, (string) $province['regionCode'], (string) $province['code'], null, $now);
        }

        // Cities without a province (Metro Manila) are grouped under their region so every city has a parent.
        foreach (collect($cities)->filter(fn (array $city): bool => $this->code($city['provinceCode'] ?? null) === null)->pluck('regionCode')->unique() as $regionCode) {
            $rows[] = [
                'code' => (string) $regionCode,
                'psgc_10_digit_code' => null,
                'name' => $regionCode === PsgcLocation::NationalCapitalRegionCode ? 'Metro Manila' : (string) ($regions[$regionCode]['name'] ?? $regionCode),
                'level' => PsgcLocation::LevelProvince,
                'region_code' => (string) $regionCode,
                'province_code' => (string) $regionCode,
                'city_municipality_code' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $cityProvince = [];
        foreach ($cities as $city) {
            $provinceCode = $this->code($city['provinceCode'] ?? null) ?? (string) $city['regionCode'];
            $cityProvince[(string) $city['code']] = $provinceCode;
            $rows[] = $this->row($city, ($city['isCity'] ?? false) ? PsgcLocation::LevelCity : PsgcLocation::LevelMunicipality, (string) $city['regionCode'], $provinceCode, null, $now);
        }

        $skipped = 0;
        foreach ($barangays as $barangay) {
            $parent = $this->code($barangay['cityCode'] ?? null) ?? $this->code($barangay['municipalityCode'] ?? null) ?? '';
            if (! isset($cityProvince[$parent])) {
                $skipped++;

                continue;
            }
            $rows[] = $this->row($barangay, PsgcLocation::LevelBarangay, (string) $barangay['regionCode'], $cityProvince[$parent], $parent, $now);
        }

        DB::transaction(function () use ($rows): void {
            PsgcLocation::query()->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                PsgcLocation::query()->insert($chunk);
            }
        });

        $counts = collect($rows)->countBy('level');
        $this->components->info(sprintf(
            'Loaded %s provinces, %s cities and municipalities, and %s barangays.',
            number_format($counts[PsgcLocation::LevelProvince] ?? 0),
            number_format(($counts[PsgcLocation::LevelCity] ?? 0) + ($counts[PsgcLocation::LevelMunicipality] ?? 0)),
            number_format($counts[PsgcLocation::LevelBarangay] ?? 0),
        ));
        if ($skipped > 0) {
            $this->components->warn("{$skipped} barangays had no matching city or municipality and were left out.");
        }

        return self::SUCCESS;
    }

    /** @return list<array<string, mixed>> */
    private function read(string $source, string $file): array
    {
        if (is_dir($source)) {
            $path = $source.DIRECTORY_SEPARATOR.$file.'.json';
            $contents = is_file($path) ? file_get_contents($path) : false;
            $data = is_string($contents) ? json_decode($contents, true) : null;
        } else {
            $response = Http::acceptJson()->timeout(120)->retry(2, 1000, throw: false)->get("{$source}/{$file}.json");
            $data = $response->successful() ? $response->json() : null;
        }

        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException("Could not read {$file}.json from the PSGC source. Nothing was changed.");
        }

        return $data;
    }

    /** PSGC files mark a missing parent with false or an empty string; both mean "none". */
    private function code(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function row(array $item, string $level, string $regionCode, ?string $provinceCode, ?string $cityCode, mixed $now): array
    {
        return [
            'code' => (string) $item['code'],
            'psgc_10_digit_code' => $this->code($item['psgc10DigitCode'] ?? null),
            'name' => trim((string) $item['name']),
            'level' => $level,
            'region_code' => $regionCode,
            'province_code' => $provinceCode,
            'city_municipality_code' => $cityCode,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
