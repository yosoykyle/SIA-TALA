<?php

namespace App\Notifications;

use Filament\Auth\Notifications\ResetPassword as FilamentResetPasswordNotification;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use InvalidArgumentException;

class ResetPasswordNotification extends FilamentResetPasswordNotification
{
    /**
     * Build the branded password reset mail message using the preserved reset URL.
     *
     * @param  string  $url
     */
    protected function buildMailMessage($url): MailMessage
    {
        $institution = trim((string) config('institution.name', 'Servitech Institute Asia Inc.'));

        if ($institution === '') {
            $institution = 'Servitech Institute Asia Inc.';
        }

        $broker = (string) config('auth.defaults.passwords', 'users');
        $expiresMinutes = (int) config("auth.passwords.{$broker}.expire", 60);

        return (new MailMessage)
            ->subject("{$institution} — Reset your password")
            ->greeting('Reset your password')
            ->line('We received a request to reset the password for your Servitech account. Select the button below to choose a new password.')
            ->action('Reset password', $url)
            ->line("This password reset link expires in {$expiresMinutes} minutes.")
            ->line('If you did not request a password reset, no further action is required. If you need help, contact support.')
            ->salutation("Regards,\n{$institution}");
    }

    /**
     * Prefer the request-time serialized reset URL so queued workers preserve panel and origin.
     */
    protected function resetUrl($notifiable): string
    {
        if (isset($this->url) && $this->url !== '') {
            return $this->url;
        }

        if (! $notifiable instanceof CanResetPassword && ! $notifiable instanceof Model && ! $notifiable instanceof Authenticatable) {
            throw new InvalidArgumentException('The password reset recipient must be an authenticatable or resettable model.');
        }

        return Filament::getResetPasswordUrl($this->token, $notifiable);
    }
}
