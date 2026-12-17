<?php

namespace App\Models;

use App\Support\DisplayDate;
use Database\Factories\FeePlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class FeePlan extends Model
{
    /** @use HasFactory<FeePlanFactory> */
    use HasFactory;

    public const StateDraft = 'Draft';

    public const StatePublished = 'Published';

    public const StateSuperseded = 'Superseded';

    protected $fillable = [
        'program_id', 'term_id', 'supersedes_fee_plan_id', 'version', 'state', 'currency',
        'authority_reference', 'authority_date', 'no_payment_required_authority_reference', 'content_hash', 'created_by', 'published_by', 'published_at',
    ];

    protected function casts(): array
    {
        return ['version' => 'integer', 'authority_date' => 'date', 'published_at' => 'datetime'];
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /** @return BelongsTo<Term, $this> */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /** @return BelongsTo<FeePlan, $this> */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_fee_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<FeePlanCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(FeePlanCharge::class)->orderBy('sequence')->orderBy('id');
    }

    /** @return HasMany<FeePlanObligation, $this> */
    public function obligations(): HasMany
    {
        return $this->hasMany(FeePlanObligation::class)->orderBy('sequence')->orderBy('id');
    }

    public function hasPerUnitCharges(): bool
    {
        $charges = $this->relationLoaded('charges') ? $this->charges : $this->charges()->get();

        return $charges->contains(fn (FeePlanCharge $charge): bool => $charge->isPerUnit());
    }

    public function usesVariableSchedule(): bool
    {
        $obligations = $this->relationLoaded('obligations') ? $this->obligations : $this->obligations()->get();

        return $obligations->contains(
            fn (FeePlanObligation $obligation): bool => in_array(
                $obligation->allocation_mode,
                [FeePlanObligation::AllocationPercentage, FeePlanObligation::AllocationBalance],
                true,
            ),
        );
    }

    public function isChargeEditingLocked(): bool
    {
        return self::isChargeEditingLockedForScope((int) $this->program_id, (int) $this->term_id, $this->relationLoaded('term') ? $this->term : null);
    }

    public static function isChargeEditingLockedForScope(int $programId, int $termId, ?Term $term = null): bool
    {
        $resolvedTerm = $term ?? Term::query()->find($termId);
        if (! $resolvedTerm instanceof Term) {
            return false;
        }

        $termStart = DisplayDate::parseDate($resolvedTerm->starts_on);
        if ($termStart === null || DisplayDate::today()->lt($termStart)) {
            return false;
        }

        return self::publishedPlanForScope($programId, $termId) instanceof self;
    }

    public static function publishedPlanForScope(int $programId, int $termId): ?self
    {
        return self::query()
            ->with(['charges', 'obligations'])
            ->where('program_id', $programId)
            ->where('term_id', $termId)
            ->where('state', self::StatePublished)
            ->latest('version')
            ->first();
    }

    public function chargeLockNotice(): ?string
    {
        if (! $this->isChargeEditingLocked()) {
            return null;
        }

        $this->loadMissing('term');

        return self::chargeLockNoticeForTerm($this->term);
    }

    public static function chargeLockNoticeForTerm(?Term $term): string
    {
        $startLabel = $term?->starts_on !== null
            ? $term->starts_on->format('M j, Y')
            : 'the start of classes';

        return 'Mid-term tuition and fee changes are prohibited once classes start ('.$startLabel.'). Only payment due dates can be adjusted. Legal basis: Batas Pambansa Blg. 232 §42 · CHED MORPHE (CMO No. 40, s. 2008) Art. XXV §127 · CHED CMO No. 3, s. 2012.';
    }

    public function contentFingerprint(): string
    {
        $stored = self::query()->with(['charges', 'obligations'])->findOrFail($this->getKey());

        return hash('sha256', json_encode([
            'plan' => $stored->only(['id', 'program_id', 'term_id', 'version', 'state', 'currency', 'supersedes_fee_plan_id',
                'authority_reference', 'authority_date', 'no_payment_required_authority_reference', 'content_hash', 'published_by', 'published_at']),
            'charges' => $stored->charges->map->only(['sequence', 'code', 'label', 'category', 'calculation_type', 'applies_to_year_levels', 'new_entrants_only', 'amount'])->all(),
            'obligations' => $stored->obligations->map->only(['sequence', 'code', 'label', 'purpose', 'amount', 'allocation_mode', 'percentage', 'due_at', 'required_for_enrollment'])->all(),
        ], JSON_THROW_ON_ERROR));
    }

    protected static function booted(): void
    {
        static::updating(function (FeePlan $plan): void {
            $dirtyKeys = array_keys($plan->getDirty());
            $isSupersession = $plan->getOriginal('state') === self::StatePublished
                && $plan->state === self::StateSuperseded
                && array_diff($dirtyKeys, ['state', 'updated_at']) === [];

            if ($plan->getOriginal('state') !== self::StateDraft && ! $isSupersession) {
                throw new LogicException('Published and superseded Fee Plans are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Fee Plan history cannot be deleted.'));
    }
}
