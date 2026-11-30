<?php

namespace App\Http\Middleware;

use App\Actions\Authentication\UserSessionService;
use App\Http\Responses\InactivityLogoutResponse;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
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

        $request->session()->put('tala.last_activity_at', now()->timestamp);

        return $next($request);
    }
}
