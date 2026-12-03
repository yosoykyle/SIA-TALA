<?php

namespace App\Models;

use App\Support\ActiveRoleSuspensionRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserRoleSuspension extends Model
{
    protected static function booted(): void
    {
        $flush = static function (): void {
            if (app()->bound(ActiveRoleSuspensionRegistry::class)) {
                app(ActiveRoleSuspensionRegistry::class)->flush();
            }
        };

        static::saved($flush);
        static::deleted($flush);
    }

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'role_name',
        'reason',
        'suspended_by',
        'suspended_at',
        'restored_by',
        'restored_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    /** @return BelongsTo<User, $this> */
    public function restoredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restored_by');
    }

    /**
     * Scope to active (unrestored) role suspensions.
     *
     * @param  Builder<UserRoleSuspension>  $query
     * @return Builder<UserRoleSuspension>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('restored_at');
    }
}
