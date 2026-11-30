<?php

namespace App\Http\Responses;

use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InactivityLogoutResponse
{
    public function send(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Notification::make()
            ->title('Your session ended due to inactivity')
            ->body('Sign in again to continue.')
            ->warning()
            ->persistent()
            ->send();

        return redirect()->route('public.sign-in');
    }
}
