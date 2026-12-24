<?php

namespace App\Models;

use Database\Factories\GradeRosterRowFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $released_at
 */
class GradeRosterRow extends Model
{
    /** @use HasFactory<GradeRosterRowFactory> */
    use HasFactory;

    public const CategoryPassing = 'Passing';

    public const CategoryFailed = 'Failed';

    public const CategoryIncomplete = 'Incomplete';

    public const CategoryPending = 'Pending Grade';

    public const CategoryWithdrawn = 'Withdrawn';

    public const CategoryTransferCredit = 'Transfer Credit';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'grade_roster_id',
        'course_enrollment_id',
        'final_result',
        'inc_completion_note',
        'is_current_membership',
        'row_revision',
        'current_outcome_code',
        'current_outcome_category',
        'released_at',
        'returned_at',
        'returned_by',
        'return_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_current_membership' => 'boolean',
            'row_revision' => 'integer',
            'released_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GradeRoster, $this> */
    public function roster(): BelongsTo
    {
        return $this->belongsTo(GradeRoster::class, 'grade_roster_id');
    }

    /** @return BelongsTo<CourseEnrollment, $this> */
    public function courseEnrollment(): BelongsTo
    {
        return $this->belongsTo(CourseEnrollment::class);
    }

    /** @return HasMany<GradeOutcomeEvent, $this> */
    public function outcomeEvents(): HasMany
    {
        return $this->hasMany(GradeOutcomeEvent::class);
    }

    /** @return HasOne<GradeOutcomeEvent, $this> */
    public function latestReleasedOutcome(): HasOne
    {
        return $this->hasOne(GradeOutcomeEvent::class)->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->whereNotNull('released_at');
        });
    }

    public function versionRows(): HasMany
    {
        return $this->hasMany(GradeRosterVersionRow::class);
    }

    /** @return HasMany<GradeChangeRequest, $this> */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(GradeChangeRequest::class);
    }
}
