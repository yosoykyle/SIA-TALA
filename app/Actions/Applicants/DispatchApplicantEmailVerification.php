<?php

namespace App\Actions\Applicants;

use App\Models\User;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class DispatchApplicantEmailVerification
{
    public const SentAtSessionKey = 'tala.verification_sent_at';

    public static function cacheKey(User $user): string
    {
        return 'tala:applicant-verification-sent-at:'.$user->getKey();
    }

    public static function forgetFor(User $user): void
    {
        session()->forget(self::SentAtSessionKey);
        Cache::forget(self::cacheKey($user));
    }

    public function execute(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            return true;
        }

        $user->forceFill([
            'email_verification_nonce' => Str::random(64),
        ])->save();

        try {
            $notification = app(VerifyEmail::class);
            $notification->url = Filament::getVerifyEmailUrl($user);
            $user->notify($notification);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        $sentAt = now()->getTimestamp();
        $expireMinutes = (int) config('auth.verification.expire', 60);

        session()->put(self::SentAtSessionKey, $sentAt);
        Cache::put(self::cacheKey($user), $sentAt, now()->addMinutes($expireMinutes));

        return true;
    }

    /**
     * The newest link expires after the verification window, resolved from session, cache, or the nonce timestamp.
     */
    public static function expiresAt(?User $user = null): ?Carbon
    {
        $expireMinutes = (int) config('auth.verification.expire', 60);
        $sentAt = session(self::SentAtSessionKey);

        if (is_int($sentAt)) {
            return Carbon::createFromTimestamp($sentAt)->addMinutes($expireMinutes);
        }

        if ($user instanceof User) {
            $cachedSentAt = Cache::get(self::cacheKey($user));
            if (is_int($cachedSentAt)) {
                return Carbon::createFromTimestamp($cachedSentAt)->addMinutes($expireMinutes);
            }

            if (filled($user->email_verification_nonce) && $user->updated_at !== null) {
                $candidate = Carbon::instance($user->updated_at)->addMinutes($expireMinutes);
                if ($candidate->greaterThan(now()->subMinutes(5))) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
