<?php

namespace App\Models;

use Database\Factories\GradeRosterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $released_at
 */
class GradeRoster extends Model
{
    /** @use HasFactory<GradeRosterFactory> */
    use HasFactory;

    public const StateDraft = 'DRAFT';

    public const StateSubmitted = 'SUBMITTED';

    public const StateReturned = 'RETURNED';

    public const StateReleased = 'POSTED_RELEASED';

    public const StateLateNotSubmitted = 'LATE_NOT_SUBMITTED';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'term_offering_id',
        'section_id',
        'faculty_user_id',
        'teaching_assignment_id',
        'state',
        'grading_profile_snapshot',
        'current_version_number',
        'membership_signature',
        'lock_version',
        'submitted_by',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'released_by',
        'released_at',
        'return_reason',
        'invalidated_at',
        'invalidated_by',
        'invalidation_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'grading_profile_snapshot' => 'array',
            'current_version_number' => 'integer',
            'lock_version' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'released_at' => 'datetime',
            'invalidated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TermOffering, $this> */
    public function termOffering(): BelongsTo
    {
        return $this->belongsTo(TermOffering::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<User, $this> */
    public function faculty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'faculty_user_id');
    }

    /** @return BelongsTo<ClassOfferingTeachingAssignment, $this> */
    public function teachingAssignment(): BelongsTo
    {
        return $this->belongsTo(ClassOfferingTeachingAssignment::class);
    }

    /** @return HasMany<GradeRosterRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(GradeRosterRow::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(GradeRosterVersion::class);
    }

    /** @return HasMany<LateGradeAuthorization, $this> */
    public function lateAuthorizations(): HasMany
    {
        return $this->hasMany(LateGradeAuthorization::class);
    }

    /** @return HasMany<GradeChangeRequest, $this> */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(GradeChangeRequest::class);
    }

    public function isReleased(): bool
    {
        return $this->state === self::StateReleased && $this->released_at !== null;
    }

    public function stateColor(): string
    {
        return match ($this->state) {
            self::StateSubmitted => 'info',
            self::StateReturned => 'warning',
            self::StateReleased => 'success',
            self::StateLateNotSubmitted => 'warning',
            default => 'gray',
        };
    }
}
