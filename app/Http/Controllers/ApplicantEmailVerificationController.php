<?php

namespace App\Http\Controllers;

use App\Actions\Applicants\DispatchApplicantEmailVerification;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Applicant\Pages\Application;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ApplicantEmailVerificationController extends Controller
{
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse|Response
    {
        if ($request->isMethod('HEAD')) {
            return response('', 200);
        }

        $panelId = $this->resolvePanelId($request);

        if (! ctype_digit($id)) {
            abort(403, 'This verification link is expired, malformed, or no longer the newest link.');
        }

        $user = User::query()->find((int) $id);

        if (! $user instanceof User || ($panelId === 'applicant' && ! $user->hasRole('applicant'))) {
            abort(403, 'This verification link is expired, malformed, or no longer the newest link.');
        }

        $authenticatedUser = $request->user();

        if ($authenticatedUser instanceof User && (int) $authenticatedUser->getKey() !== (int) $user->getKey()) {
            abort(403, 'You are signed in to a different account.');
        }

        $isSignedInOwner = $authenticatedUser instanceof User && (int) $authenticatedUser->getKey() === (int) $user->getKey();

        if ($isSignedInOwner && $user->hasVerifiedEmail()) {
            DispatchApplicantEmailVerification::forgetFor($user);

            Notification::make()
                ->title('Email verified')
                ->body('Your email address has been verified.')
                ->success()
                ->send();

            return redirect()->to($this->resolveWorkspaceDestination($user, $panelId));
        }

        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403, 'This verification link is expired, malformed, or no longer the newest link.');
        }

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        DispatchApplicantEmailVerification::forgetFor($user);

        if ($isSignedInOwner) {
            $request->session()->regenerate();

            Notification::make()
                ->title('Email verified')
                ->body('Your email address has been verified.')
                ->success()
                ->send();

            return redirect()->to($this->resolveWorkspaceDestination($user, $panelId));
        }

        $statusMessage = $panelId === 'applicant'
            ? 'Your email address has been verified. Sign in to continue your application.'
            : 'Your email address has been verified. Sign in to continue.';

        return redirect()->route("filament.{$panelId}.auth.login")
            ->with('status', $statusMessage)
            ->with('status_variant', 'success')
            ->with('tala.verified_email', $user->email);
    }

    private function resolvePanelId(Request $request): string
    {
        $candidate = $request->route()?->defaults['panelId']
            ?? Filament::getCurrentOrDefaultPanel()?->getId()
            ?? 'applicant';

        return in_array($candidate, ['applicant', 'student', 'admin'], true) ? $candidate : 'applicant';
    }

    private function resolveWorkspaceDestination(User $user, string $panelId): string
    {
        if ($panelId === 'applicant') {
            if (session()->has('public_entry.program_id')) {
                return Application::getUrl(['program' => session('public_entry.program_id')], panel: 'applicant');
            }

            return (string) Filament::getPanel('applicant')->getUrl();
        }

        /** @var WorkspaceContextResolver $resolver */
        $resolver = app(WorkspaceContextResolver::class);
        $available = $resolver->availableContexts($user);
        $selected = $resolver->selected($user);

        if ($selected !== null && array_key_exists($selected, $available)) {
            $destination = $resolver->destinationFor($user, $selected);
            if (is_string($destination) && $destination !== '') {
                return $destination;
            }
        }

        if (count($available) === 1) {
            $context = (string) array_key_first($available);

            return $resolver->select($user, $context);
        }

        if (count($available) > 1) {
            return route('workspace-chooser');
        }

        return (string) Filament::getPanel($panelId)->getUrl();
    }
}
