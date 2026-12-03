<?php

namespace App\Http\Responses;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Applicant\Pages\Application;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class ContextualFilamentLoginResponse implements LoginResponse
{
    public function __construct(private readonly WorkspaceContextResolver $contexts) {}

    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect('/');
        }

        session()->forget('url.intended');

        if (! $user->hasVerifiedEmail()) {
            session()->forget([WorkspaceContextResolver::SessionKey, 'tala.requested_context']);

            return redirect()->route($this->verificationPromptRoute($user));
        }

        $requested = session()->pull('tala.requested_context');
        $requested = is_string($requested) && $requested !== '' ? $requested : null;
        $available = $this->contexts->availableContexts($user);
        $this->contexts->explainUnavailableEntry($requested, $available);

        if (is_string($requested) && array_key_exists($requested, $available)) {
            if ($requested === 'applicant' && session()->has('public_entry.program_id')) {
                $this->contexts->select($user, $requested);

                return redirect()->to(Application::getUrl(['program' => session('public_entry.program_id')], panel: 'applicant'));
            }

            return redirect()->to($this->contexts->select($user, $requested));
        }

        if (count($available) === 1) {
            $context = array_key_first($available);

            if ($context === 'applicant' && session()->has('public_entry.program_id')) {
                $this->contexts->select($user, $context);

                return redirect()->to(Application::getUrl(['program' => session('public_entry.program_id')], panel: 'applicant'));
            }

            return redirect()->to($this->contexts->select($user, $context));
        }

        return redirect()->route('workspace-chooser');
    }

    private function verificationPromptRoute(User $user): string
    {
        return match (true) {
            $user->hasAnyAssignedRole(User::staffRoleNames()) => 'filament.admin.auth.email-verification.prompt',
            $user->hasAssignedRole('student') => 'filament.student.auth.email-verification.prompt',
            $user->hasAssignedRole('applicant') => 'filament.applicant.auth.email-verification.prompt',
            default => 'filament.applicant.auth.email-verification.prompt',
        };
    }
}
