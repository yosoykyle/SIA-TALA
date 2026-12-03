<?php

namespace App\Models;

use Database\Factories\FeePlanChargeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class FeePlanCharge extends Model
{
    /** @use HasFactory<FeePlanChargeFactory> */
    use HasFactory;

    public const CalculationFixed = 'fixed';

    public const CalculationPerUnit = 'per_unit';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'calculation_type' => self::CalculationFixed,
        'new_entrants_only' => false,
    ];

    protected $fillable = [
        'fee_plan_id',
        'sequence',
        'code',
        'label',
        'category',
        'calculation_type',
        'applies_to_year_levels',
        'new_entrants_only',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'amount' => 'decimal:2',
            'applies_to_year_levels' => 'array',
            'new_entrants_only' => 'boolean',
        ];
    }

    public function isPerUnit(): bool
    {
        return $this->calculation_type === self::CalculationPerUnit;
    }

    /**
     * Normalize a raw year-level list into sorted unique positive integers, or null when unrestricted.
     *
     * @return list<int>|null
     */
    public static function normalizeYearLevels(mixed $rawLevels): ?array
    {
        if (! is_array($rawLevels) || $rawLevels === []) {
            return null;
        }

        $levels = [];
        foreach ($rawLevels as $raw) {
            if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
                $level = (int) $raw;
                if ($level >= 1 && $level <= 8) {
                    $levels[$level] = $level;
                }
            }
        }

        if ($levels === []) {
            return null;
        }

        ksort($levels);

        return array_values($levels);
    }

    public function hasScopeRestriction(): bool
    {
        return (bool) $this->new_entrants_only
            || self::normalizeYearLevels($this->applies_to_year_levels) !== null;
    }

    public function appliesToCohort(?int $yearLevel, bool $isNewEntrant): bool
    {
        if ((bool) $this->new_entrants_only && ! $isNewEntrant) {
            return false;
        }

        $allowedLevels = self::normalizeYearLevels($this->applies_to_year_levels);
        if ($allowedLevels === null) {
            return true;
        }

        return $yearLevel !== null && in_array($yearLevel, $allowedLevels, true);
    }

    public function scopeSummary(): ?string
    {
        $parts = [];
        $levels = self::normalizeYearLevels($this->applies_to_year_levels);
        if ($levels !== null) {
            $labels = array_map(
                static fn (int $level): string => match ($level) {
                    1 => '1st Year',
                    2 => '2nd Year',
                    3 => '3rd Year',
                    default => "{$level}th Year",
                },
                $levels,
            );
            $parts[] = implode(', ', $labels);
        }

        if ((bool) $this->new_entrants_only) {
            $parts[] = 'New entrants only';
        }

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    /** @return BelongsTo<FeePlan, $this> */
    public function feePlan(): BelongsTo
    {
        return $this->belongsTo(FeePlan::class);
    }

    protected static function booted(): void
    {
        static::saving(function (FeePlanCharge $charge): void {
            if ($charge->exists && $charge->feePlan()->where('state', '!=', FeePlan::StateDraft)->exists()) {
                throw new LogicException('Published Fee Plan charges are immutable.');
            }
        });
        static::deleting(function (FeePlanCharge $charge): void {
            if ($charge->feePlan()->where('state', '!=', FeePlan::StateDraft)->exists()) {
                throw new LogicException('Published Fee Plan charges cannot be deleted.');
            }
        });
    }
}
