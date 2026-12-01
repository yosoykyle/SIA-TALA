<?php

namespace App\Models;

use Database\Factories\PsgcLocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One place in the PSA Philippine Standard Geographic Code list: a province, city, municipality or barangay (#94).
 *
 * Provinces include one grouping per region whose cities have no province (Metro Manila), so every city has a parent.
 *
 * @property string $code
 * @property string|null $psgc_10_digit_code
 * @property string $name
 * @property string $level
 * @property string $region_code
 * @property string|null $province_code
 * @property string|null $city_municipality_code
 */
class PsgcLocation extends Model
{
    /** @use HasFactory<PsgcLocationFactory> */
    use HasFactory;

    public const LevelProvince = 'Province';

    public const LevelCity = 'City';

    public const LevelMunicipality = 'Municipality';

    public const LevelBarangay = 'Barangay';

    /** Region whose cities have no province; shown to applicants as "Metro Manila". */
    public const NationalCapitalRegionCode = '130000000';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'code',
        'psgc_10_digit_code',
        'name',
        'level',
        'region_code',
        'province_code',
        'city_municipality_code',
    ];

    /** Whether the list has been imported; without it the form keeps plain text address fields. */
    public static function isAvailable(): bool
    {
        return once(fn (): bool => static::query()->where('level', self::LevelBarangay)->exists());
    }

    /** @return array<string, string> */
    public static function provinceOptions(): array
    {
        return once(fn (): array => static::query()
            ->where('level', self::LevelProvince)
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all());
    }

    /** @return array<string, string> */
    public static function cityMunicipalityOptions(?string $provinceCode): array
    {
        if (blank($provinceCode)) {
            return [];
        }

        return static::query()
            ->whereIn('level', [self::LevelCity, self::LevelMunicipality])
            ->where('province_code', $provinceCode)
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();
    }

    /** @return array<string, string> */
    public static function barangayOptions(?string $cityMunicipalityCode): array
    {
        if (blank($cityMunicipalityCode)) {
            return [];
        }

        return static::query()
            ->where('level', self::LevelBarangay)
            ->where('city_municipality_code', $cityMunicipalityCode)
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();
    }

    /**
     * Finds the codes for an address saved as names, so a saved draft reopens with its dropdowns filled.
     *
     * @return array{province: ?string, city: ?string, barangay: ?string}
     */
    public static function codesForNames(?string $province, ?string $cityMunicipality, ?string $barangay): array
    {
        $provinceCode = filled($province) ? array_search($province, static::provinceOptions(), true) ?: null : null;
        $cityCode = $provinceCode && filled($cityMunicipality) ? array_search($cityMunicipality, static::cityMunicipalityOptions($provinceCode), true) ?: null : null;
        $barangayCode = $cityCode && filled($barangay) ? array_search($barangay, static::barangayOptions($cityCode), true) ?: null : null;

        return ['province' => $provinceCode, 'city' => $cityCode, 'barangay' => $barangayCode];
    }
}
