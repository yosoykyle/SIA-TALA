<?php

namespace App\Actions\Fortify;

use App\Actions\Authentication\UserSessionService;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly UserSessionService $sessions) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();

        $this->completeRecovery($user);
    }

    public function completeRecovery(User $user): void
    {
        // Student onboarding/activation links use password recovery to activate Student Hub accounts.
        // Applicant and applicant+staff recovery deliberately keeps email_verified_at null until
        // explicit email verification completes (see Issue64PublicEntryAccessTest).
        if ($user->email_verified_at === null && $user->hasAssignedRole('student') && ! $user->isStaffCapable()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $this->sessions->revokeAll($user);

        activity()
            ->performedOn($user)
            ->causedBy($user)
            ->event('password_recovery_completed')
            ->log('Password recovery completed and prior sessions ended');
    }
}
