<?php

namespace App\Http\Middleware;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a signed-in user whose Applicant workspace ended (official enrollment made them a Student) to the Student Hub,
 * instead of letting the Applicant panel answer with 403 "Access not allowed" (#94 bug hunt).
 */
class RedirectGraduatedApplicantToStudentHub
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $panel = Filament::getCurrentPanel();

        if (! $user instanceof User
            || $panel === null
            || $panel->getId() !== 'applicant'
            || (! $request->isMethod('GET') && ! $request->hasHeader('X-Livewire'))
            || $request->routeIs('filament.applicant.auth.*')) {
            return $next($request);
        }

        if ($user->canAccessPanel($panel)) {
            return $next($request);
        }

        $resolver = app(WorkspaceContextResolver::class);
        $available = $resolver->availableContexts($user);

        if (array_key_exists('applicant', $available) || ! array_key_exists('student', $available)) {
            return $next($request);
        }

        $selected = $resolver->selected($user);

        if ($selected === 'student') {
            return redirect()->to($resolver->destinationFor($user, 'student') ?? '/student');
        }

        if ($selected !== null) {
            return $next($request);
        }

        if (count($available) > 1) {
            return redirect()->route('workspace-chooser');
        }

        return redirect()->to($resolver->select($user, 'student'));
    }
}
