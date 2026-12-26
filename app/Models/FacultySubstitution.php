<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $term_id
 * @property int $published_timetable_version_id
 * @property int $section_id
 * @property int $original_faculty_user_id
 * @property int $substitute_faculty_user_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string $reason
 * @property string $status
 * @property bool $add_co_faculty
 * @property string $access_mode
 * @property bool $delegated_grade_encoding
 * @property int|null $teaching_assignment_id
 * @property bool $overload_confirmed
 * @property CarbonImmutable|null $ended_early_at
 * @property int|null $ended_by
 * @property int $created_by
 */
class FacultySubstitution extends Model
{
    public const StatusActive = 'active';

    public const StatusEnded = 'ended';

    public const StatusCancelled = 'cancelled';

    public const AccessModeCoverageOnly = 'coverage_only';

    public const AccessModeCoFaculty = 'co_faculty';

    public const AccessModeDelegateGrades = 'delegate_grades';

    /** @var array<string, mixed> */
    protected $attributes = [
        'access_mode' => self::AccessModeCoverageOnly,
        'add_co_faculty' => false,
        'delegated_grade_encoding' => false,
        'overload_confirmed' => false,
    ];

    protected $fillable = [
        'term_id',
        'published_timetable_version_id',
        'section_id',
        'original_faculty_user_id',
        'substitute_faculty_user_id',
        'starts_on',
        'ends_on',
        'reason',
        'status',
        'add_co_faculty',
        'access_mode',
        'delegated_grade_encoding',
        'teaching_assignment_id',
        'overload_confirmed',
        'ended_early_at',
        'ended_by',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'add_co_faculty' => 'boolean',
            'delegated_grade_encoding' => 'boolean',
            'overload_confirmed' => 'boolean',
            'ended_early_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function accessModeOptions(): array
    {
        return [
            self::AccessModeCoverageOnly => 'Schedule coverage only',
            self::AccessModeCoFaculty => 'Read-only class list access (co-faculty)',
            self::AccessModeDelegateGrades => 'Delegate grade encoding to substitute',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function accessModeDescriptions(): array
    {
        return [
            self::AccessModeCoverageOnly => 'Original professor keeps designated grading ownership; substitute sees the covered class on their schedule only.',
            self::AccessModeCoFaculty => 'Substitute gets read-only class list access (co-faculty) for this coverage window; original professor remains the sole designated grading faculty.',
            self::AccessModeDelegateGrades => 'Transfers sole designated grade-encoding ownership to the substitute via teaching assignment (preserving the single-submitter rule; no collaborative gradebook).',
        ];
    }

    public function resolvedAccessMode(): string
    {
        if ($this->access_mode === self::AccessModeDelegateGrades || $this->delegated_grade_encoding) {
            return self::AccessModeDelegateGrades;
        }

        if ($this->access_mode === self::AccessModeCoFaculty || $this->add_co_faculty) {
            return self::AccessModeCoFaculty;
        }

        return self::AccessModeCoverageOnly;
    }

    public function accessModeLabel(): string
    {
        return self::accessModeOptions()[$this->resolvedAccessMode()] ?? 'Schedule coverage only';
    }

    public function hasDelegatedGradeEncoding(): bool
    {
        return $this->resolvedAccessMode() === self::AccessModeDelegateGrades;
    }

    public function hasCoFacultyAccess(): bool
    {
        return $this->resolvedAccessMode() === self::AccessModeCoFaculty;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActiveOn(Builder $query, CarbonImmutable $date): Builder
    {
        $dateString = $date->toDateString();

        return $query
            ->where('status', self::StatusActive)
            ->whereDate('starts_on', '<=', $dateString)
            ->whereDate('ends_on', '>=', $dateString);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrentOrUpcoming(Builder $query, CarbonImmutable $today): Builder
    {
        return $query
            ->where('status', self::StatusActive)
            ->whereDate('ends_on', '>=', $today->toDateString());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverlappingRange(Builder $query, CarbonImmutable $startsOn, CarbonImmutable $endsOn): Builder
    {
        return $query
            ->where('status', self::StatusActive)
            ->whereDate('starts_on', '<=', $endsOn->toDateString())
            ->whereDate('ends_on', '>=', $startsOn->toDateString());
    }

    public function isCurrentlyActive(?CarbonImmutable $today = null): bool
    {
        if ($this->status !== self::StatusActive) {
            return false;
        }

        $date = ($today ?? CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila')))->toDateString();

        return $this->starts_on->toDateString() <= $date && $this->ends_on->toDateString() >= $date;
    }

    public function isScheduledUpcoming(?CarbonImmutable $today = null): bool
    {
        if ($this->status !== self::StatusActive) {
            return false;
        }

        $date = ($today ?? CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila')))->toDateString();

        return $this->starts_on->toDateString() > $date;
    }

    public function dateRangeLabel(): string
    {
        if ($this->starts_on->isSameDay($this->ends_on)) {
            return $this->starts_on->format('M j, Y');
        }

        if ($this->starts_on->year === $this->ends_on->year && $this->starts_on->month === $this->ends_on->month) {
            return $this->starts_on->format('M j').'–'.$this->ends_on->format('j, Y');
        }

        if ($this->starts_on->year === $this->ends_on->year) {
            return $this->starts_on->format('M j').' – '.$this->ends_on->format('M j, Y');
        }

        return $this->starts_on->format('M j, Y').' – '.$this->ends_on->format('M j, Y');
    }

    /** @return BelongsTo<Term, $this> */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /** @return BelongsTo<PublishedTimetableVersion, $this> */
    public function publishedTimetableVersion(): BelongsTo
    {
        return $this->belongsTo(PublishedTimetableVersion::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<User, $this> */
    public function originalFaculty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_faculty_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function substituteFaculty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'substitute_faculty_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** @return BelongsTo<ClassOfferingTeachingAssignment, $this> */
    public function teachingAssignment(): BelongsTo
    {
        return $this->belongsTo(ClassOfferingTeachingAssignment::class);
    }
}
