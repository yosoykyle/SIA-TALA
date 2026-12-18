<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;

final class WorkspaceNotificationMeta
{
    public const WorkspaceKey = 'tala_workspace';

    public const CategoryKey = 'tala_category';

    public const CategoryFacultySchedule = 'faculty_schedule';

    /** @var list<string> */
    public const LegacyFacultyScheduleTitles = [
        'Official timetable published',
        'Class schedule update',
        'Your class schedule was updated',
        'Class cancelled',
        'Classes cancelled',
        'Substitute teaching assignment',
        'Temporary substitution recorded',
        'Temporary substitution ended',
        'Substitute assignment ended',
        'Externally arranged classes open',
        'Teaching status updated',
        'Teaching status restored',
        'Action needed: update your teaching times',
    ];

    /** @var list<string> */
    private const AccountingEnrollmentTabs = [
        'payment_proof',
        'assessment_required',
        'student_changes',
    ];

    public static function tag(
        Notification $notification,
        string $workspaceContext,
        ?string $category = null,
    ): Notification {
        $existing = $notification->getViewData();
        $merged = [
            ...$existing,
            self::WorkspaceKey => $workspaceContext,
        ];

        if ($category !== null && $category !== '') {
            $merged[self::CategoryKey] = $category;
        }

        return $notification->viewData($merged);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function relativeUrl(string $routeName, array $parameters = []): ?string
    {
        if (! Route::has($routeName)) {
            return null;
        }

        return route($routeName, $parameters, absolute: false);
    }

    /**
     * Normalize an internal URL (relative or same-origin/legacy-host absolute) to a safe relative path.
     * Also normalizes legacy Fee Plans `termId` query parameters to `term`.
     */
    public static function normalizeRelativePath(?string $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $trimmed = trim($url);

        if ($trimmed === '' || str_starts_with($trimmed, '//')) {
            return null;
        }

        $lower = strtolower($trimmed);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'data:')) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return self::normalizeLegacyQueryParams($trimmed);
        }

        $parsed = parse_url($trimmed);

        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $allowedHosts = array_values(array_filter(array_unique([
            'localhost',
            '127.0.0.1',
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            app()->runningInConsole() ? '' : strtolower((string) request()->getHost()),
        ])));

        if (! in_array($host, $allowedHosts, true)) {
            return null;
        }

        $path = (string) ($parsed['path'] ?? '/');
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        $relative = $path;

        if (isset($parsed['query']) && $parsed['query'] !== '') {
            $relative .= '?'.$parsed['query'];
        }

        if (isset($parsed['fragment']) && $parsed['fragment'] !== '') {
            $relative .= '#'.$parsed['fragment'];
        }

        return self::normalizeLegacyQueryParams($relative);
    }

    public static function inferWorkspaceContext(DatabaseNotification $record): ?string
    {
        $data = is_array($record->data) ? $record->data : [];
        $tagged = data_get($data, 'viewData.'.self::WorkspaceKey);

        if (is_string($tagged) && $tagged !== '') {
            return $tagged;
        }

        $firstUrl = data_get($data, 'actions.0.url');

        return self::inferWorkspaceContextFromUrl(is_string($firstUrl) ? $firstUrl : null);
    }

    public static function inferWorkspaceContextFromUrl(?string $url): ?string
    {
        $normalized = self::normalizeRelativePath($url);

        if ($normalized === null) {
            return null;
        }

        $parsed = parse_url($normalized);
        $path = is_array($parsed) ? (string) ($parsed['path'] ?? '') : '';
        $queryString = is_array($parsed) ? (string) ($parsed['query'] ?? '') : '';
        $query = [];

        if ($queryString !== '') {
            parse_str($queryString, $query);
        }

        if ($path === '/student' || str_starts_with($path, '/student/')) {
            return 'student';
        }

        if ($path === '/applicant' || str_starts_with($path, '/applicant/')) {
            return 'applicant';
        }

        if (
            $path === '/admin/fee-plans'
            || str_starts_with($path, '/admin/fee-plans/')
            || $path === '/admin/payment-channels'
            || str_starts_with($path, '/admin/payment-channels/')
            || $path === '/admin/transcript-requests'
            || str_starts_with($path, '/admin/transcript-requests/')
        ) {
            return User::StaffRoleAccounting;
        }

        if ($path === '/admin/enrollments' || str_starts_with($path, '/admin/enrollments/')) {
            $tab = (string) ($query['from_tab'] ?? $query['tab'] ?? '');
            if (in_array($tab, self::AccountingEnrollmentTabs, true)) {
                return User::StaffRoleAccounting;
            }

            return User::StaffRoleRegistrar;
        }

        if (
            str_starts_with($path, '/admin/faculty-')
            || $path === '/admin/my-availability'
            || str_starts_with($path, '/admin/my-availability/')
        ) {
            return User::StaffRoleFaculty;
        }

        if ($path === '/admin/academic-approvals' || str_starts_with($path, '/admin/academic-approvals/')) {
            return User::StaffRoleAcademicHead;
        }

        if (
            $path === '/admin/users'
            || str_starts_with($path, '/admin/users/')
            || $path === '/admin/governance-audit'
            || str_starts_with($path, '/admin/governance-audit/')
            || $path === '/admin/system-health'
            || str_starts_with($path, '/admin/system-health/')
        ) {
            return User::StaffRoleSystemSuperAdmin;
        }

        if (
            str_starts_with($path, '/admin/term-planning')
            || str_starts_with($path, '/admin/admissions')
            || str_starts_with($path, '/admin/completion-and-tor')
            || str_starts_with($path, '/admin/registrar')
            || str_starts_with($path, '/admin/student-profiles')
            || str_starts_with($path, '/admin/school-resources')
            || str_starts_with($path, '/admin/catalog-curricula')
            || str_starts_with($path, '/admin/grades-and-completion')
        ) {
            return User::StaffRoleRegistrar;
        }

        return null;
    }

    public static function matchesActiveWorkspace(
        DatabaseNotification $record,
        ?string $activeContext,
    ): bool {
        if ($activeContext === null || $activeContext === '') {
            return true;
        }

        $target = self::inferWorkspaceContext($record);

        if ($target === null) {
            return true;
        }

        return $target === $activeContext;
    }

    /**
     * Scope a DatabaseNotification query to the active workspace context while remaining
     * compatible with legacy untagged rows stored prior to workspace tagging.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function applyWorkspaceScope(Builder|Relation $query, string $activeContext): Builder|Relation
    {
        return $query->where(function (Builder $outer) use ($activeContext): void {
            $outer->where('data->viewData->'.self::WorkspaceKey, $activeContext)
                ->orWhere(function (Builder $legacy) use ($activeContext): void {
                    $legacy->whereNull('data->viewData->'.self::WorkspaceKey)
                        ->where(function (Builder $match) use ($activeContext): void {
                            self::applyLegacyUrlScope($match, $activeContext);
                        });
                });
        });
    }

    /**
     * @return array<string, int>
     */
    public static function unreadCountsByWorkspace(User $user): array
    {
        $available = app(WorkspaceContextResolver::class)->availableContexts($user);

        if ($available === []) {
            return [];
        }

        $counts = array_fill_keys(array_keys($available), 0);

        $unread = $user->unreadNotifications()
            ->where('data->format', 'filament')
            ->get(['id', 'data']);

        foreach ($unread as $record) {
            $target = self::inferWorkspaceContext($record);

            if ($target !== null && array_key_exists($target, $counts)) {
                $counts[$target]++;
            }
        }

        return $counts;
    }

    public static function isFacultyScheduleAlert(DatabaseNotification $record): bool
    {
        $data = is_array($record->data) ? $record->data : [];
        $category = data_get($data, 'viewData.'.self::CategoryKey);

        if ($category === self::CategoryFacultySchedule) {
            return true;
        }

        if (self::inferWorkspaceContext($record) !== User::StaffRoleFaculty) {
            return false;
        }

        $title = trim((string) data_get($data, 'title', ''));

        if ($title === '') {
            return false;
        }

        foreach (self::LegacyFacultyScheduleTitles as $prefix) {
            if (str_starts_with($title, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{id: string, title: string, body: string, badge: string, color: string, time_label: string, action_label: ?string, action_url: ?string}>
     */
    public static function unreadFacultyScheduleAlerts(User $user, int $limit = 5): array
    {
        $unread = $user->unreadNotifications()
            ->where('data->format', 'filament')
            ->latest('created_at')
            ->limit(25)
            ->get();

        $alerts = [];

        foreach ($unread as $record) {
            if (! $record instanceof DatabaseNotification || ! self::isFacultyScheduleAlert($record)) {
                continue;
            }

            $data = is_array($record->data) ? $record->data : [];
            $title = trim((string) data_get($data, 'title', ''));

            if ($title === '') {
                continue;
            }

            $body = trim((string) data_get($data, 'body', ''));
            $status = strtolower(trim((string) data_get($data, 'status', 'info')));
            $rawActionUrl = data_get($data, 'actions.0.url');
            $rawActionLabel = trim((string) data_get($data, 'actions.0.label', ''));
            $hasAction = is_string($rawActionUrl) && trim($rawActionUrl) !== '';
            $actionUrl = $hasAction && Route::has('notifications.open')
                ? route('notifications.open', ['notification' => $record->id], absolute: false)
                : null;
            $actionLabel = $actionUrl !== null
                ? ($rawActionLabel !== '' ? $rawActionLabel : 'Open')
                : null;

            $alerts[] = [
                'id' => (string) $record->id,
                'title' => $title,
                'body' => $body,
                'badge' => match ($status) {
                    'success' => 'Published',
                    'danger' => 'Cancelled',
                    'warning' => 'Changed',
                    default => 'Update',
                },
                'color' => match ($status) {
                    'success' => 'success',
                    'danger' => 'danger',
                    'warning' => 'warning',
                    default => 'info',
                },
                'time_label' => $record->created_at?->diffForHumans() ?? '',
                'action_label' => $actionLabel,
                'action_url' => $actionUrl,
            ];

            if (count($alerts) >= $limit) {
                break;
            }
        }

        return $alerts;
    }

    public static function acknowledgeFacultyScheduleAlert(User $user, string $notificationId): void
    {
        $record = $user->unreadNotifications()
            ->whereKey($notificationId)
            ->first();

        if ($record instanceof DatabaseNotification && self::isFacultyScheduleAlert($record)) {
            $record->markAsRead();
        }
    }

    public static function acknowledgeAllFacultyScheduleAlerts(User $user): void
    {
        $unread = $user->unreadNotifications()
            ->where('data->format', 'filament')
            ->get();

        foreach ($unread as $record) {
            if ($record instanceof DatabaseNotification && self::isFacultyScheduleAlert($record)) {
                $record->markAsRead();
            }
        }
    }

    private static function normalizeLegacyQueryParams(string $relative): string
    {
        $parsed = parse_url($relative);
        if (! is_array($parsed)) {
            return $relative;
        }

        $path = (string) ($parsed['path'] ?? '');
        $queryString = (string) ($parsed['query'] ?? '');

        if ($path === '/admin/fee-plans' && $queryString !== '') {
            $query = [];
            parse_str($queryString, $query);

            if (array_key_exists('termId', $query) && ! array_key_exists('term', $query)) {
                $query['term'] = $query['termId'];
                unset($query['termId']);

                $rebuilt = $path.'?'.http_build_query($query);

                if (isset($parsed['fragment']) && $parsed['fragment'] !== '') {
                    $rebuilt .= '#'.$parsed['fragment'];
                }

                return $rebuilt;
            }
        }

        return $relative;
    }

    private static function applyLegacyUrlScope(Builder $query, string $activeContext): void
    {
        // Generic notifications without any action URL stay visible in all workspaces.
        $query->whereNull('data->actions[0]->url')
            ->orWhere('data->actions[0]->url', '');

        $patterns = match ($activeContext) {
            'student' => ['%/student%'],
            'applicant' => ['%/applicant%'],
            User::StaffRoleAccounting => [
                '%/admin/fee-plans%',
                '%/admin/payment-channels%',
                '%/admin/transcript-requests%',
                '%/admin/enrollments%from_tab=payment_proof%',
                '%/admin/enrollments%from_tab=assessment_required%',
                '%/admin/enrollments%from_tab=student_changes%',
                '%/admin/enrollments%tab=payment_proof%',
                '%/admin/enrollments%tab=assessment_required%',
                '%/admin/enrollments%tab=student_changes%',
            ],
            User::StaffRoleFaculty => [
                '%/admin/faculty-%',
                '%/admin/my-availability%',
            ],
            User::StaffRoleAcademicHead => [
                '%/admin/academic-approvals%',
            ],
            User::StaffRoleSystemSuperAdmin => [
                '%/admin/users%',
                '%/admin/governance-audit%',
                '%/admin/system-health%',
            ],
            User::StaffRoleRegistrar => [
                '%/admin/term-planning%',
                '%/admin/admissions%',
                '%/admin/completion-and-tor%',
                '%/admin/registrar%',
                '%/admin/student-profiles%',
                '%/admin/school-resources%',
                '%/admin/catalog-curricula%',
                '%/admin/grades-and-completion%',
            ],
            default => [],
        };

        foreach ($patterns as $pattern) {
            $query->orWhere('data->actions[0]->url', 'like', $pattern);
        }

        if ($activeContext === User::StaffRoleRegistrar) {
            $query->orWhere(function (Builder $enrollmentQuery): void {
                $enrollmentQuery->where('data->actions[0]->url', 'like', '%/admin/enrollments%')
                    ->where('data->actions[0]->url', 'not like', '%from_tab=payment_proof%')
                    ->where('data->actions[0]->url', 'not like', '%from_tab=assessment_required%')
                    ->where('data->actions[0]->url', 'not like', '%from_tab=student_changes%')
                    ->where('data->actions[0]->url', 'not like', '%tab=payment_proof%')
                    ->where('data->actions[0]->url', 'not like', '%tab=assessment_required%')
                    ->where('data->actions[0]->url', 'not like', '%tab=student_changes%');
            });
        }
    }
}
