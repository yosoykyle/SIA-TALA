<?php

namespace App\Filament\Components;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\FacultySchedule;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * Shared panel database notifications component that:
 * 1. Scopes the inbox, unread counts, clear/mark-read actions, and live toasts to the active workspace context.
 * 2. Rewrites action links through the authorized `/notifications/{notification}/open` redirector (mark-read, relative URL, multi-role auto-switch, stale target fallback).
 * 3. Surfaces newly arrived unread notifications as floating toasts and greets Faculty on fresh login when unread schedule updates arrived while offline.
 */
class LiveDatabaseNotifications extends DatabaseNotifications
{
    private const MaxToastsPerPoll = 5;

    private const MaxRememberedIds = 50;

    public function mount(): void
    {
        $user = $this->getUser();

        if (! $user instanceof Model) {
            return;
        }

        $cursorKey = $this->cursorSessionKey($user);

        if (session()->has($cursorKey)) {
            return;
        }

        $now = CarbonImmutable::now();

        $recentIds = $this->getUnreadNotificationsQuery()
            ->where('created_at', '>=', $now->subSeconds(5))
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $toastedIds = $recentIds;

        if ($user instanceof User && $this->resolveActiveWorkspaceContext($user) === User::StaffRoleFaculty) {
            $toastedIds = $this->toastOfflineFacultyScheduleAlerts($now, $toastedIds);
        }

        session()->put($cursorKey, $now->toIso8601String());
        session()->put($this->toastedIdsSessionKey($user), array_slice(array_values(array_unique($toastedIds)), -self::MaxRememberedIds));
    }

    public function getNotificationsQuery(): Builder|Relation
    {
        $query = parent::getNotificationsQuery();
        $user = $this->getUser();

        if (! $user instanceof User) {
            return $query;
        }

        $activeContext = $this->resolveActiveWorkspaceContext($user);

        if ($activeContext === null) {
            return $query;
        }

        return WorkspaceNotificationMeta::applyWorkspaceScope($query, $activeContext);
    }

    public function getNotification(DatabaseNotification $notification): Notification
    {
        return $this->rewriteNotificationActionUrls(
            parent::getNotification($notification),
            $notification,
        );
    }

    public function render(): View
    {
        $this->syncLiveToasts();

        return parent::render();
    }

    private function syncLiveToasts(): void
    {
        $user = $this->getUser();

        if (! $user instanceof Model) {
            return;
        }

        $cursorKey = $this->cursorSessionKey($user);
        $idsKey = $this->toastedIdsSessionKey($user);

        if (! session()->has($cursorKey)) {
            $this->mount();

            return;
        }

        try {
            $cursor = CarbonImmutable::parse((string) session()->get($cursorKey));
        } catch (\Throwable) {
            $cursor = CarbonImmutable::now();
        }

        $replayFloor = CarbonImmutable::now()->subMinutes(2);
        if ($cursor->lessThan($replayFloor)) {
            $cursor = $replayFloor;
            session()->put($cursorKey, $cursor->toIso8601String());
        }

        /** @var array<int, string> $toastedIds */
        $toastedIds = array_values(array_filter(
            (array) session()->get($idsKey, []),
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        ));

        $query = $this->getUnreadNotificationsQuery()
            ->where('created_at', '>=', $cursor)
            ->orderBy('created_at')
            ->limit(self::MaxToastsPerPoll);

        if ($toastedIds !== []) {
            $query->whereNotIn('id', $toastedIds);
        }

        /** @var Collection<int, DatabaseNotification> $fresh */
        $fresh = $query->get();

        if ($fresh->isEmpty()) {
            return;
        }

        $latestCursor = $cursor;

        foreach ($fresh as $record) {
            $recordId = (string) $record->getKey();
            $toastedIds[] = $recordId;

            if ($record->created_at !== null) {
                $createdAt = CarbonImmutable::instance($record->created_at);
                if ($createdAt->greaterThan($latestCursor)) {
                    $latestCursor = $createdAt;
                }
            }

            // Use a non-UUID toast ID so closing or auto-dismissing the floating toast
            // never triggers DatabaseNotifications::removeNotification() on the inbox record.
            $toast = $this->rewriteNotificationActionUrls(
                Notification::fromDatabase($record),
                $record,
            );

            $toast
                ->id('live-toast-'.$recordId)
                ->duration(6000)
                ->send();
        }

        session()->put($cursorKey, $latestCursor->toIso8601String());
        session()->put($idsKey, array_slice(array_values(array_unique($toastedIds)), -self::MaxRememberedIds));
    }

    /**
     * Greet Faculty once on fresh login when unread timetable/schedule alerts arrived while offline.
     *
     * @param  array<int, string>  $toastedIds
     * @return array<int, string>
     */
    private function toastOfflineFacultyScheduleAlerts(CarbonImmutable $now, array $toastedIds): array
    {
        /** @var Collection<int, DatabaseNotification> $recentScheduleAlerts */
        $recentScheduleAlerts = $this->getUnreadNotificationsQuery()
            ->where('created_at', '>=', $now->subHours(24))
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->filter(static fn (Model $record): bool => $record instanceof DatabaseNotification
                && WorkspaceNotificationMeta::isFacultyScheduleAlert($record))
            ->values();

        if ($recentScheduleAlerts->isEmpty()) {
            return $toastedIds;
        }

        foreach ($recentScheduleAlerts as $alert) {
            $toastedIds[] = (string) $alert->getKey();
        }

        if ($recentScheduleAlerts->count() === 1) {
            /** @var DatabaseNotification $only */
            $only = $recentScheduleAlerts->first();
            $toast = $this->rewriteNotificationActionUrls(
                Notification::fromDatabase($only),
                $only,
            );

            $toast
                ->id('live-login-schedule-'.$only->getKey())
                ->duration(8000)
                ->send();

            return $toastedIds;
        }

        $count = $recentScheduleAlerts->count();
        $summaryToast = Notification::make()
            ->id('live-login-schedule-summary')
            ->title("You have {$count} unread schedule updates")
            ->body('Your teaching schedule was published or updated while you were away. Review your schedule for the latest details.')
            ->info()
            ->duration(8000);

        if (Route::has('filament.admin.pages.faculty-schedule')) {
            $summaryToast->actions([
                Action::make('openFacultySchedule')
                    ->label('Open My Schedule')
                    ->url(FacultySchedule::getUrl(isAbsolute: false)),
            ]);
        }

        $summaryToast->send();

        return $toastedIds;
    }

    private function rewriteNotificationActionUrls(Notification $built, DatabaseNotification $record): Notification
    {
        if (! Route::has('notifications.open')) {
            return $built;
        }

        $actions = $built->getActions();

        if ($actions === []) {
            return $built;
        }

        $rewritten = [];
        $changed = false;

        foreach (array_values($actions) as $index => $action) {
            if ($action instanceof Action) {
                $url = $action->getUrl();

                if (is_string($url) && trim($url) !== '') {
                    $action->url(route('notifications.open', [
                        'notification' => (string) $record->getKey(),
                        'action' => $index,
                    ], absolute: false));
                    $changed = true;
                }
            } elseif ($action instanceof ActionGroup) {
                $rewritten[] = $action;

                continue;
            }

            $rewritten[] = $action;
        }

        if ($changed) {
            $built->actions($rewritten);
        }

        return $built;
    }

    private function resolveActiveWorkspaceContext(User $user): ?string
    {
        $panelId = Filament::getCurrentPanel()?->getId();

        if ($panelId === 'student') {
            return 'student';
        }

        if ($panelId === 'applicant') {
            return 'applicant';
        }

        $resolver = app(WorkspaceContextResolver::class);
        $selected = $resolver->selected($user);

        if ($selected !== null) {
            return $selected;
        }

        $available = $resolver->availableContexts($user);

        return count($available) === 1 ? array_key_first($available) : null;
    }

    private function cursorSessionKey(Model|Authenticatable $user): string
    {
        return 'tala.live_notifications_cursor.'.$user->getAuthIdentifier();
    }

    private function toastedIdsSessionKey(Model|Authenticatable $user): string
    {
        return 'tala.live_notifications_toasted_ids.'.$user->getAuthIdentifier();
    }
}
