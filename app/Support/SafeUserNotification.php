<?php

declare(strict_types=1);

namespace App\Support;

use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Drawer\Utils;
use Livewire\Livewire;
use RuntimeException;
use Throwable;
use WeakMap;

final class SafeUserNotification
{
    public const DefaultFallback = 'Something went wrong while completing your request. Your data has not been changed. Try again or contact support.';

    public const ValidationErrorTitle = 'Check the highlighted fields';

    public const ValidationErrorBody = 'Fix the highlighted fields and try again.';

    /** @var WeakMap<ValidationException, true>|null */
    private static ?WeakMap $reportedExceptions = null;

    /** @var WeakMap<ValidationException, true>|null */
    private static ?WeakMap $notifiedExceptions = null;

    /**
     * Send a reusable general validation toast when inline input errors or summary alerts are displayed.
     */
    public static function sendValidationError(
        string $title = self::ValidationErrorTitle,
        string $body = self::ValidationErrorBody,
        bool $persistent = true,
        ?ValidationException $exception = null,
    ): void {
        if ($exception !== null) {
            self::$notifiedExceptions ??= new WeakMap;
            self::$notifiedExceptions[$exception] = true;

            if ($body === self::ValidationErrorBody) {
                $body = self::formatValidationErrors($exception);
            }
        }

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->danger();

        if ($persistent) {
            $notification->persistent();
        }

        $notification->send();
    }

    /**
     * Format one or more validation messages into a concise multi-error summary string.
     */
    public static function formatValidationErrors(ValidationException $exception, int $maxItems = 3): string
    {
        $messages = collect($exception->errors())
            ->flatten()
            ->map(static fn (mixed $message): string => trim((string) $message))
            ->filter(static fn (string $message): bool => $message !== '')
            ->unique()
            ->values();

        if ($messages->isEmpty()) {
            return self::ValidationErrorBody;
        }

        if ($messages->count() === 1) {
            return (string) $messages->first();
        }

        $preview = $messages->take($maxItems)->implode(' · ');
        $remaining = $messages->count() - $maxItems;
        $suffix = $remaining > 0 ? " (+{$remaining} more)" : '';

        return "{$messages->count()} issues to fix: {$preview}{$suffix}";
    }

    /**
     * Extract structured validation error items suitable for in-form and in-modal summary banners.
     *
     * @return list<array{key: string, label: string, message: string}>
     */
    public static function extractValidationErrorItems(ValidationException $exception): array
    {
        $items = [];
        $seen = [];

        foreach ($exception->errors() as $key => $messages) {
            $stringKey = (string) $key;
            $label = self::humanizeValidationKey($stringKey);

            foreach ((array) $messages as $rawMessage) {
                $message = trim((string) $rawMessage);
                if ($message === '') {
                    continue;
                }

                $dedupeKey = $stringKey."\0".$message;
                if (isset($seen[$dedupeKey])) {
                    continue;
                }

                $seen[$dedupeKey] = true;
                $items[] = [
                    'key' => $stringKey,
                    'label' => $label,
                    'message' => $message,
                ];
            }
        }

        return $items;
    }

    /**
     * Report a Livewire/Filament validation failure to the active view summary and surface orphan action keys.
     */
    public static function reportValidationException(ValidationException $exception, ?object $component = null): void
    {
        self::$reportedExceptions ??= new WeakMap;

        if (self::$reportedExceptions->offsetExists($exception)) {
            return;
        }

        self::$reportedExceptions[$exception] = true;

        $items = self::extractValidationErrorItems($exception);

        if ($items === []) {
            return;
        }

        $current = class_exists(Livewire::class) ? Livewire::current() : null;
        $target = $component ?? (is_object($current) ? $current : null);
        $hasOrphanKeys = collect($items)->contains(
            static fn (array $item): bool => self::isOrphanValidationKey($item['key'], $target),
        );
        $allOrphanKeys = collect($items)->every(
            static fn (array $item): bool => self::isOrphanValidationKey($item['key'], $target),
        );

        self::$notifiedExceptions ??= new WeakMap;
        $alreadyNotified = self::$notifiedExceptions->offsetExists($exception);

        if ($alreadyNotified && $allOrphanKeys) {
            return;
        }

        if ($target !== null && method_exists($target, 'dispatch')) {
            $target->dispatch(
                'tala-validation-errors',
                livewireId: method_exists($target, 'getId') ? $target->getId() : null,
                errors: $items,
                count: count($items),
                hasOrphanKeys: $hasOrphanKeys,
            );

            return;
        }

        if (! $alreadyNotified) {
            $count = count($items);
            $title = $count === 1 ? 'Check the highlighted issue' : "Please fix {$count} issues before continuing";

            self::sendValidationError(
                title: $title,
                exception: $exception,
            );
        }
    }

    public static function isOrphanValidationKey(string $key, ?object $component = null): bool
    {
        if ($component === null) {
            return true;
        }

        if (property_exists($component, 'mountedActions') && is_array($component->mountedActions) && $component->mountedActions !== []) {
            return ! str_starts_with($key, 'mountedActions.')
                && ! str_starts_with($key, 'mountedTableActions.');
        }

        return ! Utils::hasProperty($component, $key);
    }

    private static function humanizeValidationKey(string $key): string
    {
        $stripped = preg_replace('/^(?:mountedActions|mountedTableActions)\.\d+\.data\.|^data\.|^form\./', '', $key) ?? $key;
        $withoutIndices = preg_replace('/\.(?:[0-9]+|[0-9a-f]{8}-[0-9a-f-]{27,})(?=\.|$)/i', '', $stripped) ?? $stripped;
        $segment = Str::afterLast($withoutIndices, '.');
        $segment = preg_replace('/_id$/', '', $segment) ?? $segment;
        $headline = trim(Str::headline($segment));

        return $headline !== '' ? $headline : 'Form issue';
    }

    /**
     * Resolve a safe, user-facing failure message for UI notifications.
     * Unexpected system exceptions are reported and replaced with fallback copy.
     */
    public static function message(Throwable $exception, string $fallback = self::DefaultFallback): string
    {
        if ($exception instanceof ValidationException) {
            return (string) (collect($exception->errors())->flatten()->first() ?: $exception->getMessage() ?: $fallback);
        }

        if ($exception instanceof AuthorizationException || $exception instanceof DomainException) {
            $message = trim($exception->getMessage());

            return $message !== '' ? $message : $fallback;
        }

        if ($exception::class === RuntimeException::class || self::isExplicitDomainRuntimeException($exception)) {
            $message = trim($exception->getMessage());

            if ($message !== '' && ! self::looksLikeInternalDiagnostic($message)) {
                return $message;
            }
        }

        report($exception);

        return $fallback;
    }

    /**
     * Send a standardized danger notification without exposing raw system internals.
     */
    public static function sendError(
        string $title,
        Throwable $exception,
        string $fallback = self::DefaultFallback,
        bool $persistent = false,
    ): void {
        $notification = Notification::make()
            ->title($title)
            ->body(self::message($exception, $fallback))
            ->danger();

        if ($persistent) {
            $notification->persistent();
        }

        $notification->send();
    }

    private static function isExplicitDomainRuntimeException(Throwable $exception): bool
    {
        return str_starts_with($exception::class, 'App\\Actions\\')
            && $exception instanceof RuntimeException;
    }

    private static function looksLikeInternalDiagnostic(string $message): bool
    {
        $patterns = [
            '/(?:SQLSTATE\[|Integrity constraint violation|Undefined\s+|Call to\s+|Stack trace:|connection string|PDOException|QueryException|Connection refused|Access denied for user|Base table or view not found|Column not found|Unknown column|Class\s+["\']?[^"\'\s]+["\']?\s+not found|Attempt to read property|Attempt to assign property|Cannot access)/i',
            '/(?:mysql|pgsql|postgresql|sqlsrv|sqlite|redis|rediss|mongodb(?:\+srv)?|amqps?|smtp|ldaps?|tcp|ssl|tls):\/\/|[a-z][a-z0-9+.-]*:\/\/[^\/\s]+@/i',
            '/(?:App|Illuminate|Symfony|Filament|Livewire|League|Spatie)\\\\[A-Za-z0-9_\\\\]+/',
            '/(?:[A-Za-z]:\\\\|\/(?:var|home|Users|app|vendor|etc|srv|opt)\/|(?i:\.(?:php|sql|env)\b))/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return true;
            }
        }

        return false;
    }
}
