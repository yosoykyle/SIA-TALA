<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class DisplayDate
{
    /**
     * Resolve the configured Philippine/display timezone name.
     */
    public static function timezone(): string
    {
        return (string) config('app.display_timezone', 'Asia/Manila');
    }

    /**
     * Resolve the configured storage timezone name (UTC).
     */
    public static function utcTimezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /**
     * Return the current instant in the display timezone.
     */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    /**
     * Return midnight today in the display timezone.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(self::timezone());
    }

    /**
     * Return today's calendar date (`Y-m-d`) in the display timezone.
     */
    public static function todayString(): string
    {
        return self::today()->toDateString();
    }

    /**
     * Parse a calendar date into midnight in the display timezone.
     */
    public static function parseDate(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value->format('Y-m-d'), self::timezone());
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, self::timezone());
        }

        return CarbonImmutable::parse($trimmed, self::timezone())
            ->setTimezone(self::timezone())
            ->startOfDay();
    }

    /**
     * Parse a stored or Filament-dehydrated UTC datetime into a UTC CarbonImmutable.
     */
    public static function parseStoredDateTimeUtc(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return CarbonImmutable::parse($trimmed, self::utcTimezone())->utc();
    }

    /**
     * Parse a datetime string authored in the display timezone.
     */
    public static function parseDisplayDateTime(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone(self::timezone());
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return CarbonImmutable::parse($trimmed, self::timezone())->setTimezone(self::timezone());
    }

    /**
     * Convert a calendar date's start of day in the display timezone to UTC.
     */
    public static function startOfDisplayDayUtc(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        return self::parseDate($value)?->startOfDay()->utc();
    }

    /**
     * Convert a calendar date's end of day in the display timezone to UTC.
     */
    public static function endOfDisplayDayUtc(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        return self::parseDate($value)?->endOfDay()->utc();
    }
}
