<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\Term;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationActionController extends Controller
{
    public function __invoke(
        Request $request,
        string $notification,
        WorkspaceContextResolver $workspaces,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        /** @var DatabaseNotification $record */
        $record = $user->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        $targetContext = WorkspaceNotificationMeta::inferWorkspaceContext($record);
        $availableContexts = $workspaces->availableContexts($user);

        if ($targetContext !== null) {
            if (! array_key_exists($targetContext, $availableContexts)) {
                abort(403, 'That workspace is not available for your account.');
            }

            if ($workspaces->selected($user) !== $targetContext) {
                $workspaces->select($user, $targetContext);
            }
        }

        if ($record->unread()) {
            $record->markAsRead();
        }

        $actionIndex = max(0, (int) $request->query('action', 0));
        $data = is_array($record->data) ? $record->data : [];
        $rawUrl = data_get($data, "actions.{$actionIndex}.url") ?? data_get($data, 'actions.0.url');
        $normalizedUrl = WorkspaceNotificationMeta::normalizeRelativePath(is_string($rawUrl) ? $rawUrl : null);

        if ($normalizedUrl === null) {
            $fallback = $workspaces->destinationFor($user, $targetContext ?? $workspaces->selected($user))
                ?? $user->authorizedWorkspacePath()
                ?? '/';

            return redirect()->to($fallback);
        }

        return redirect()->to($this->resolveLiveDestination($normalizedUrl));
    }

    private function resolveLiveDestination(string $normalizedUrl): string
    {
        $parsed = parse_url($normalizedUrl);
        if (! is_array($parsed)) {
            return $normalizedUrl;
        }

        $path = (string) ($parsed['path'] ?? '');
        $queryString = (string) ($parsed['query'] ?? '');
        $query = [];

        if ($queryString !== '') {
            parse_str($queryString, $query);
        }

        if (
            (str_starts_with($path, '/admin/term-planning')
                || $path === '/admin/faculty-schedule'
                || $path === '/admin/my-availability')
            && isset($query['termId'])
            && is_numeric($query['termId'])
        ) {
            $termId = (int) $query['termId'];

            if ($termId <= 0 || ! Term::query()->whereKey($termId)->exists()) {
                $this->flashStaleTargetNotice('That term record is no longer available — opened your current workspace instead.');

                return str_starts_with($path, '/admin/term-planning')
                    ? '/admin/term-planning/overview'
                    : $path;
            }
        }

        if ($path === '/admin/fee-plans' && isset($query['term']) && is_numeric($query['term'])) {
            $termId = (int) $query['term'];

            if ($termId <= 0 || ! Term::query()->whereKey($termId)->exists()) {
                $this->flashStaleTargetNotice('That term record is no longer available — opened Fee Plans instead.');

                return '/admin/fee-plans';
            }
        }

        if (preg_match('#^/admin/enrollments/(\d+)$#', $path, $matches) === 1) {
            if (! Enrollment::query()->whereKey((int) $matches[1])->exists()) {
                $this->flashStaleTargetNotice('That enrollment record is no longer available — opened Enrollment instead.');

                return '/admin/enrollments';
            }
        }

        if (preg_match('#^/admin/admissions/admission-applications/(\d+)$#', $path, $matches) === 1) {
            if (! AdmissionApplication::query()->whereKey((int) $matches[1])->exists()) {
                $this->flashStaleTargetNotice('That admission application is no longer available — opened Admissions instead.');

                return '/admin/admissions/admission-applications';
            }
        }

        if ($path === '/admin/faculty-grade-roster' && isset($query['roster']) && is_numeric($query['roster'])) {
            if (! GradeRoster::query()->whereKey((int) $query['roster'])->exists()) {
                $this->flashStaleTargetNotice('That class roster is no longer available — opened Class list & grades instead.');

                return '/admin/faculty-grade-roster';
            }
        }

        return $normalizedUrl;
    }

    private function flashStaleTargetNotice(string $body): void
    {
        Notification::make()
            ->title('Record no longer available')
            ->body($body)
            ->warning()
            ->send();
    }
}
