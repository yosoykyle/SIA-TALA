<?php

namespace App\Http\Middleware;

use App\Actions\Authentication\UserSessionService;
use App\Filament\Components\LiveDatabaseNotifications;
use App\Http\Responses\InactivityLogoutResponse;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Livewire\Finder\Finder;
use Symfony\Component\HttpFoundation\Response;

class EnforceCanonicalSessionPolicy
{
    public function __construct(
        private readonly UserSessionService $sessions,
        private readonly InactivityLogoutResponse $inactivityLogout,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $lastActivity = $request->session()->get('tala.last_activity_at');
        $idleSeconds = $this->sessions->idleTimeoutMinutes($user) * 60;

        if (is_int($lastActivity) && now()->timestamp - $lastActivity > $idleSeconds) {
            return $this->inactivityLogout->send($request);
        }

        if (! $this->isPassiveNotificationPoll($request)) {
            $request->session()->put('tala.last_activity_at', now()->timestamp);
        }

        return $next($request);
    }

    private function isPassiveNotificationPoll(Request $request): bool
    {
        if (! $request->isMethod('POST') || ! $request->hasHeader('X-Livewire')) {
            return false;
        }

        $components = $request->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        $allowedNames = array_values(array_filter([
            app(Finder::class)->normalizeName(LiveDatabaseNotifications::class),
            'filament.livewire.database-notifications',
            'database-notifications',
        ]));

        foreach ($components as $component) {
            if (! is_array($component)) {
                return false;
            }

            $snapshotRaw = $component['snapshot'] ?? null;
            $snapshot = is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : null;
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;

            if (! is_string($name) || ! in_array($name, $allowedNames, true)) {
                return false;
            }

            $updates = $component['updates'] ?? [];

            if (is_array($updates) && $updates !== []) {
                return false;
            }

            $calls = $component['calls'] ?? [];

            if (! is_array($calls)) {
                return false;
            }

            foreach ($calls as $call) {
                if (! is_array($call) || ($call['method'] ?? null) !== '$refresh') {
                    return false;
                }
            }
        }

        return true;
    }
}
