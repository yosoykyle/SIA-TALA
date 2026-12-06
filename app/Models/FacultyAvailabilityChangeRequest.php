<?php

namespace App\Models;

use Database\Factories\FacultyAvailabilityChangeRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A teacher's request for the Registrar to change their availability after the official timetable is published.
 */
class FacultyAvailabilityChangeRequest extends Model
{
    /** @use HasFactory<FacultyAvailabilityChangeRequestFactory> */
    use HasFactory;

    public const OutcomeUpdated = 'updated';

    public const OutcomeDeclined = 'declined';

    protected $fillable = [
        'term_id',
        'faculty_user_id',
        'message',
        'requested_at',
        'closed_at',
        'closed_by',
        'outcome',
        'reply',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Term, $this> */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /** @return BelongsTo<User, $this> */
    public function faculty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'faculty_user_id');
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
