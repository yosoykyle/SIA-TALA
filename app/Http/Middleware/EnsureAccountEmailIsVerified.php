<?php

namespace App\Http\Middleware;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountEmailIsVerified
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->hasVerifiedEmail()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Your email address is not verified.');
        }

        $selected = app(WorkspaceContextResolver::class)->selected($user);
        $promptRoute = match (true) {
            in_array($selected, User::staffRoleNames(), true) => 'filament.admin.auth.email-verification.prompt',
            $selected === 'student' => 'filament.student.auth.email-verification.prompt',
            $selected === 'applicant' => 'filament.applicant.auth.email-verification.prompt',
            $user->hasAnyAssignedRole(User::staffRoleNames()) => 'filament.admin.auth.email-verification.prompt',
            $user->hasAssignedRole('student') => 'filament.student.auth.email-verification.prompt',
            default => 'filament.applicant.auth.email-verification.prompt',
        };

        return redirect()->route($promptRoute);
    }
}
