<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lightweight Faculty-to-Registrar request for grade entry reopening (pre-release)
 * or posted grade correction (post-release).
 *
 * @property int $id
 * @property int $grade_roster_id
 * @property int|null $grade_roster_row_id
 * @property int $faculty_user_id
 * @property string $request_type
 * @property string|null $current_result
 * @property string|null $proposed_result
 * @property string $reason
 * @property Carbon $requested_at
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property string|null $outcome
 * @property string|null $reply
 */
class GradeChangeRequest extends Model
{
    public const TypeReopen = 'reopen';

    public const TypeCorrection = 'correction';

    public const OutcomeResolved = 'resolved';

    public const OutcomeDeclined = 'declined';

    /** @var list<string> */
    protected $fillable = [
        'grade_roster_id',
        'grade_roster_row_id',
        'faculty_user_id',
        'request_type',
        'current_result',
        'proposed_result',
        'reason',
        'requested_at',
        'closed_at',
        'closed_by',
        'outcome',
        'reply',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GradeRoster, $this> */
    public function roster(): BelongsTo
    {
        return $this->belongsTo(GradeRoster::class, 'grade_roster_id');
    }

    /** @return BelongsTo<GradeRosterRow, $this> */
    public function row(): BelongsTo
    {
        return $this->belongsTo(GradeRosterRow::class, 'grade_roster_row_id');
    }

    /** @return BelongsTo<User, $this> */
    public function faculty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'faculty_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
