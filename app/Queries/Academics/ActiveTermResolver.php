<?php

namespace App\Queries\Academics;

use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class ActiveTermResolver
{
    public static function resolveOperational(?CarbonImmutable $today = null): ?Term
    {
        return self::orderedActive($today)->first();
    }

    /**
     * Return all active terms ordered operationally for the Manila calendar date:
     * (1) currently in-session (starts_on <= today && ends_on >= today, preferring active calendar and earliest starts_on),
     * (2) next upcoming active term (starts_on > today, earliest starts_on),
     * (3) most recently ended active term (ends_on < today, latest ends_on).
     *
     * @return Collection<int, Term>
     */
    public static function orderedActive(?CarbonImmutable $today = null): Collection
    {
        $terms = Term::query()
            ->with('academicYear')
            ->withExists([
                'calendarPackages as has_active_calendar' => fn ($query) => $query->where('state', TermCalendarPackage::StateActive),
            ])
            ->where('state', Term::StateActive)
            ->get();

        return self::sortOperational($terms, $today);
    }

    /**
     * Sort a collection of Term models by operational precedence for the Manila date.
     *
     * @param  Collection<int, Term>  $terms
     * @return Collection<int, Term>
     */
    public static function sortOperational(Collection $terms, ?CarbonImmutable $today = null): Collection
    {
        $referenceDate = ($today ?? DisplayDate::today())
            ->setTimezone(DisplayDate::timezone())
            ->toDateString();

        $sorted = $terms->sort(function (Term $left, Term $right) use ($referenceDate): int {
            $leftBucket = self::bucket($left, $referenceDate);
            $rightBucket = self::bucket($right, $referenceDate);

            if ($leftBucket !== $rightBucket) {
                return $leftBucket <=> $rightBucket;
            }

            return match ($leftBucket) {
                0 => self::inSessionKey($left) <=> self::inSessionKey($right),
                1 => self::upcomingKey($left) <=> self::upcomingKey($right),
                2 => self::endedKey($left) <=> self::endedKey($right),
                default => self::fallbackKey($left) <=> self::fallbackKey($right),
            };
        })->values();

        return new Collection($sorted->all());
    }

    private static function bucket(Term $term, string $referenceDate): int
    {
        $startsOn = $term->starts_on?->toDateString();
        $endsOn = $term->ends_on?->toDateString();

        if ($startsOn !== null && $endsOn !== null && $startsOn <= $referenceDate && $endsOn >= $referenceDate) {
            return 0;
        }

        if ($startsOn !== null && $startsOn > $referenceDate) {
            return 1;
        }

        if ($endsOn !== null && $endsOn < $referenceDate) {
            return 2;
        }

        return 3;
    }

    /**
     * @return array{0: int, 1: string, 2: int}
     */
    private static function inSessionKey(Term $term): array
    {
        return [
            self::hasActiveCalendar($term) ? 0 : 1,
            $term->starts_on?->toDateString() ?? '',
            (int) $term->id,
        ];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private static function upcomingKey(Term $term): array
    {
        return [
            $term->starts_on?->toDateString() ?? '',
            self::hasActiveCalendar($term) ? 0 : 1,
            (int) $term->id,
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function endedKey(Term $term): array
    {
        $endsKey = $term->ends_on !== null ? -(int) $term->ends_on->format('Ymd') : 0;
        $startsKey = $term->starts_on !== null ? -(int) $term->starts_on->format('Ymd') : 0;

        return [
            $endsKey,
            self::hasActiveCalendar($term) ? 0 : 1,
            $startsKey,
            -(int) $term->id,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function fallbackKey(Term $term): array
    {
        return [
            self::hasActiveCalendar($term) ? 0 : 1,
            -(int) $term->id,
        ];
    }

    private static function hasActiveCalendar(Term $term): bool
    {
        $attribute = $term->getAttribute('has_active_calendar');
        if ($attribute !== null) {
            return (bool) $attribute;
        }

        if ($term->relationLoaded('calendarPackages')) {
            return $term->calendarPackages->contains('state', TermCalendarPackage::StateActive);
        }

        return $term->calendarPackages()
            ->where('state', TermCalendarPackage::StateActive)
            ->exists();
    }
}
