<?php

namespace App\Actions\SystemAdministration;

use App\Actions\Authentication\UserSessionService;
use App\Models\OperationalEvent;
use App\Models\PendingEmailChange;
use App\Models\User;
use App\Models\UserRoleSuspension;
use App\Notifications\AccountAccessChangedNotification;
use App\Notifications\EmailChangeAlertNotification;
use App\Notifications\PendingEmailChangeNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserAccessService
{
    public function __construct(private readonly UserSessionService $sessions) {}

    public function disable(User $actor, User $target, string $reason, ?string $authority = null, ?string $evidenceReference = null): User
    {
        $this->authorizeAdministrator($actor);

        if ($actor->is($target)) {
            throw new AuthorizationException('You cannot disable your own account.');
        }

        return DB::transaction(function () use ($actor, $target, $reason, $authority, $evidenceReference): User {
            $this->lockAdministrators();
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);
            $this->validateReason($reason);

            if ($locked->hasAssignedRole(User::StaffRoleSystemSuperAdmin)
                && ! $locked->isRoleSuspended(User::StaffRoleSystemSuperAdmin)
                && $this->activeAdministratorCount() <= 1) {
                throw ValidationException::withMessages([
                    'status' => 'The final active System Administrator cannot be disabled.',
                ]);
            }

            $normalizedAuthority = filled($authority) ? trim((string) $authority) : '';
            $normalizedEvidence = filled($evidenceReference) ? trim((string) $evidenceReference) : null;

            $locked->forceFill([
                'status' => User::StatusDisabled,
                'disabled_at' => now(),
                'disabled_by' => $actor->id,
                'disabled_reason' => trim($reason),
                'disabled_authority' => $normalizedAuthority !== '' ? $normalizedAuthority : null,
                'disabled_evidence_reference' => $normalizedEvidence,
            ])->save();
            $this->sessions->revokeAll($locked);

            $this->audit($actor, $locked, 'staff_account_disabled', $reason, $normalizedAuthority, [
                'contexts_preserved' => $locked->roles()->pluck('name')->all(),
                'evidence_reference' => $normalizedEvidence,
            ]);
            $this->notifyAccessChangeAfterCommit($locked, 'All TALA workspaces for this account were disabled. Existing roles and records were preserved.');

            return $locked->refresh();
        });
    }

    public function reactivate(User $actor, User $target, string $reason, ?string $authority = null, ?string $evidenceReference = null): User
    {
        $this->authorizeAdministrator($actor);

        return DB::transaction(function () use ($actor, $target, $reason, $authority, $evidenceReference): User {
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);
            $this->validateReason($reason);

            if ($locked->status !== User::StatusDisabled) {
                throw ValidationException::withMessages([
                    'status' => 'Only a disabled account can be reactivated.',
                ]);
            }

            $normalizedAuthority = filled($authority) ? trim((string) $authority) : '';
            $normalizedEvidence = filled($evidenceReference) ? trim((string) $evidenceReference) : null;

            $hasPendingInvitation = $locked->staffInvitations()
                ->whereNull('accepted_at')
                ->whereNull('superseded_by_id')
                ->exists();

            $restoredStatus = match (true) {
                $locked->password === null && $hasPendingInvitation => User::StatusInvitationPending,
                $locked->email_verified_at === null => User::StatusVerificationRequired,
                default => User::StatusActive,
            };

            $locked->forceFill([
                'status' => $restoredStatus,
                'disabled_at' => null,
                'disabled_by' => null,
                'disabled_reason' => null,
                'disabled_authority' => null,
                'disabled_evidence_reference' => null,
            ])->save();

            $this->audit($actor, $locked, 'staff_account_reactivated', $reason, $normalizedAuthority, [
                'contexts_restored' => $locked->roles()->pluck('name')->all(),
                'restored_status' => $restoredStatus,
                'evidence_reference' => $normalizedEvidence,
            ]);
            $this->notifyAccessChangeAfterCommit($locked, 'Your TALA account was reactivated with its previously authorized contexts.');

            return $locked->refresh();
        });
    }

    /** @param list<string> $roles */
    public function changeStaffRoles(User $actor, User $target, array $roles, string $reason, ?string $authority = null, ?string $evidenceReference = null): User
    {
        $this->authorizeAdministrator($actor);
        $roles = array_values(array_unique($roles));

        if (array_diff($roles, User::staffRoleNames()) !== []) {
            throw ValidationException::withMessages([
                'roles' => 'Select one or more approved Staff roles.',
            ]);
        }

        return DB::transaction(function () use ($actor, $target, $roles, $reason, $authority, $evidenceReference): User {
            $this->lockAdministrators();
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);
            $this->validateReason($reason);

            if (! $locked->isStaffCapable()) {
                throw ValidationException::withMessages([
                    'roles' => 'Use Invite Staff before granting a learner account its first Staff role.',
                ]);
            }

            $before = $locked->roles()->whereIn('name', User::staffRoleNames())->pluck('name')->all();
            $learnerRoles = $locked->roles()->whereIn('name', ['applicant', 'student'])->pluck('name')->all();

            if ($roles === [] && $learnerRoles === []) {
                throw ValidationException::withMessages([
                    'roles' => 'Select one or more approved Staff roles. Accounts without a Student or Applicant role cannot have all Staff roles removed.',
                ]);
            }

            if ($locked->hasAssignedRole(User::StaffRoleSystemSuperAdmin)
                && ! $locked->isRoleSuspended(User::StaffRoleSystemSuperAdmin)
                && ! in_array(User::StaffRoleSystemSuperAdmin, $roles, true)
                && $this->activeAdministratorCount() <= 1) {
                throw ValidationException::withMessages([
                    'roles' => 'The final active System Administrator role cannot be removed.',
                ]);
            }

            if ($actor->is($locked) && $roles !== $before) {
                throw new AuthorizationException('Administrators cannot change their own Staff access.');
            }

            $locked->syncRoles([...$learnerRoles, ...$roles]);
            $locked->activeRoleSuspensions()
                ->whereNotIn('role_name', [...$learnerRoles, ...$roles])
                ->update([
                    'restored_by' => $actor->id,
                    'restored_at' => now(),
                ]);
            $locked->clearSuspendedRolesMemo();

            if ($roles === [] && $locked->status === User::StatusVerificationRequired && $locked->email_verified_at !== null) {
                $locked->forceFill(['status' => User::StatusActive])->save();
            }

            $normalizedAuthority = filled($authority) ? trim((string) $authority) : '';
            $normalizedEvidence = filled($evidenceReference) ? trim((string) $evidenceReference) : null;

            $this->audit($actor, $locked, 'staff_access_changed', $reason, $normalizedAuthority, [
                'before_contexts' => $before,
                'after_contexts' => $roles,
                'evidence_reference' => $normalizedEvidence,
            ]);
            $this->notifyAccessChangeAfterCommit(
                $locked,
                $roles === []
                    ? 'Your TALA Staff workspace access was removed. Your authorized learner workspaces remain active.'
                    : 'Your authorized TALA Staff contexts changed. Review your Profile after signing in.',
            );

            return $locked->refresh();
        });
    }

    /**
     * Grant one or more Staff roles directly to an active, email-verified existing user
     * (Student or existing Staff), keeping existing roles intact and ensuring a canonical Staff ID.
     *
     * @param  list<string>  $roles
     */
    public function grantStaffRolesToExistingUser(
        User $target,
        array $roles,
        User $actor,
        ?string $reason = null,
        ?string $authority = null,
        ?string $evidenceReference = null,
    ): User {
        $this->authorizeAdministrator($actor);
        $roles = array_values(array_unique(array_filter(
            $roles,
            static fn (mixed $role): bool => is_string($role) && trim($role) !== '',
        )));

        if ($roles === [] || array_diff($roles, User::staffRoleNames()) !== []) {
            throw ValidationException::withMessages([
                'roles' => 'Select one or more approved Staff roles.',
            ]);
        }

        if (filled($reason)) {
            $this->validateReason((string) $reason);
        }

        return DB::transaction(function () use ($target, $roles, $actor, $reason, $authority, $evidenceReference): User {
            $this->lockAdministrators();
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            if ($actor->is($locked)) {
                throw new AuthorizationException('Administrators cannot change their own Staff access.');
            }

            if ($locked->status === User::StatusDisabled) {
                throw ValidationException::withMessages([
                    'target' => 'This account is currently disabled. Reactivate the account before assigning Staff roles.',
                ]);
            }

            if ($locked->status !== User::StatusActive || $locked->email_verified_at === null) {
                throw ValidationException::withMessages([
                    'target' => 'Only active, email-verified accounts can be assigned Staff roles directly.',
                ]);
            }

            if (app(StaffInvitationService::class)->hasActiveInProgressApplication($locked)) {
                throw ValidationException::withMessages([
                    'target' => 'This account has an active admission application. Complete enrollment or withdraw the application before granting Staff access.',
                ]);
            }

            $before = $locked->roles()->whereIn('name', User::staffRoleNames())->pluck('name')->all();
            $locked->assignRole($roles);
            $after = $locked->roles()->whereIn('name', User::staffRoleNames())->pluck('name')->all();

            $staffIdentifier = $this->ensureCanonicalStaffAccessProfile($locked);

            $effectiveReason = filled($reason)
                ? trim((string) $reason)
                : 'Direct Staff role assignment to existing verified account.';
            $normalizedAuthority = filled($authority) ? trim((string) $authority) : '';
            $normalizedEvidence = filled($evidenceReference) ? trim((string) $evidenceReference) : null;

            $this->audit($actor, $locked, 'staff_access_changed', $effectiveReason, $normalizedAuthority, [
                'before_contexts' => $before,
                'after_contexts' => $after,
                'granted_roles' => $roles,
                'staff_identifier' => $staffIdentifier,
                'evidence_reference' => $normalizedEvidence,
            ]);

            $this->notifyAccessChangeAfterCommit(
                $locked,
                'Staff workspace access was granted to your TALA account. Sign in to complete authenticator setup if prompted.',
            );

            return $locked->refresh();
        });
    }

    /**
     * Suspend a single assigned role without altering other roles or the underlying account status.
     */
    public function suspendRole(User $target, string $role, string $reason, User $actor): User
    {
        $this->authorizeAdministrator($actor);
        $this->validateReason($reason);
        $role = trim($role);

        return DB::transaction(function () use ($target, $role, $reason, $actor): User {
            $this->lockAdministrators();
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            if (! $locked->hasAssignedRole($role)) {
                throw ValidationException::withMessages([
                    'role' => 'This account does not currently hold the selected role.',
                ]);
            }

            if ($locked->isRoleSuspended($role)) {
                throw ValidationException::withMessages([
                    'role' => 'That role is already suspended for this account.',
                ]);
            }

            if ($actor->is($locked) && $role === User::StaffRoleSystemSuperAdmin) {
                throw new AuthorizationException('You cannot suspend your own System Administrator role.');
            }

            if ($role === User::StaffRoleSystemSuperAdmin && $this->activeAdministratorCount() <= 1) {
                throw ValidationException::withMessages([
                    'role' => 'The final active System Administrator role cannot be suspended.',
                ]);
            }

            $locked->roleSuspensions()->create([
                'role_name' => $role,
                'reason' => trim($reason),
                'suspended_by' => $actor->id,
                'suspended_at' => now(),
            ]);
            $locked->clearSuspendedRolesMemo();

            if (! $locked->canAuthenticate()) {
                $this->sessions->revokeAll($locked);
            }

            $roleLabel = $this->roleDisplayLabel($role);

            $this->audit($actor, $locked, 'role_suspended', $reason, '', [
                'role_name' => $role,
            ]);
            $this->notifyAccessChangeAfterCommit(
                $locked,
                sprintf('Access to the %s workspace on your TALA account was suspended.', $roleLabel),
            );

            return $locked->refresh();
        });
    }

    /**
     * Restore a previously suspended role on an account.
     */
    public function restoreRole(User $target, string $role, User $actor, ?string $reason = null): User
    {
        $this->authorizeAdministrator($actor);
        $role = trim($role);

        if (filled($reason)) {
            $this->validateReason((string) $reason);
        }

        return DB::transaction(function () use ($target, $role, $actor, $reason): User {
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            $suspension = $locked->activeRoleSuspensions()
                ->where('role_name', $role)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $suspension instanceof UserRoleSuspension) {
                throw ValidationException::withMessages([
                    'role' => 'This role is not currently suspended for this account.',
                ]);
            }

            $suspension->forceFill([
                'restored_by' => $actor->id,
                'restored_at' => now(),
            ])->save();
            $locked->clearSuspendedRolesMemo();

            $effectiveReason = filled($reason)
                ? trim((string) $reason)
                : 'Role suspension lifted by administrator.';
            $roleLabel = $this->roleDisplayLabel($role);

            $this->audit($actor, $locked, 'role_restored', $effectiveReason, '', [
                'role_name' => $role,
            ]);
            $this->notifyAccessChangeAfterCommit(
                $locked,
                sprintf('Access to the %s workspace on your TALA account was restored.', $roleLabel),
            );

            return $locked->refresh();
        });
    }

    public function updateStaffIdentifier(
        User $actor,
        User $target,
        ?string $staffIdentifier,
        string $reason,
        ?string $authority = null,
        ?string $evidenceReference = null,
    ): User {
        $this->authorizeAdministrator($actor);
        $this->validateReason($reason);

        $normalized = filled($staffIdentifier) ? Str::squish((string) $staffIdentifier) : null;

        validator(['staff_identifier' => $normalized], [
            'staff_identifier' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('staff_access_profiles', 'staff_identifier')->ignore($target->id, 'user_id'),
            ],
        ])->validate();

        return DB::transaction(function () use ($actor, $target, $normalized, $reason, $authority, $evidenceReference): User {
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            if (! $locked->isStaffCapable()) {
                throw ValidationException::withMessages([
                    'staff_identifier' => 'This action is limited to Staff-capable accounts.',
                ]);
            }

            $existing = $locked->staffAccessProfile()->first();
            $before = $existing?->staff_identifier;

            if ($before === $normalized) {
                return $locked->refresh();
            }

            $nameParts = preg_split('/\s+/', trim((string) $locked->name)) ?: [];
            $fallbackFirst = $nameParts[0] ?? 'Staff';
            $fallbackLast = count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : $fallbackFirst;

            $locked->staffAccessProfile()->updateOrCreate(
                ['user_id' => $locked->id],
                [
                    'staff_identifier' => $normalized,
                    'first_name' => $existing?->first_name ?: ($locked->first_name ?: $fallbackFirst),
                    'middle_name' => $existing?->middle_name ?? $locked->middle_name,
                    'last_name' => $existing?->last_name ?: ($locked->last_name ?: $fallbackLast),
                    'suffix' => $existing?->suffix,
                ],
            );

            $normalizedAuthority = filled($authority) ? trim((string) $authority) : '';
            $normalizedEvidence = filled($evidenceReference) ? trim((string) $evidenceReference) : null;

            $this->audit($actor, $locked, 'staff_identifier_updated', $reason, $normalizedAuthority, [
                'before_staff_identifier' => $before,
                'after_staff_identifier' => $normalized,
                'evidence_reference' => $normalizedEvidence,
            ]);

            return $locked->refresh();
        });
    }

    public function requestStaffEmailChange(
        User $actor,
        User $target,
        string $newEmail,
        #[\SensitiveParameter] string $actorPassword,
        string $reason,
        ?string $authority = null,
    ): PendingEmailChange {
        return $this->requestEmailChange($actor, $target, $newEmail, $actorPassword, $reason, $authority);
    }

    public function requestEmailChange(
        User $actor,
        User $target,
        string $newEmail,
        #[\SensitiveParameter] string $actorPassword,
        string $reason,
        ?string $authority = null,
    ): PendingEmailChange {
        $this->authorizeAdministrator($actor);

        if (! Hash::check($actorPassword, (string) $actor->password)) {
            throw ValidationException::withMessages(['current_password' => 'The administrator password is incorrect.']);
        }

        $newEmail = Str::lower(trim($newEmail));
        validator(['email' => $newEmail], [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ])->validate();
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Enter a specific reason of at least 10 characters.',
            ]);
        }

        return DB::transaction(function () use ($actor, $target, $newEmail, $reason, $authority): PendingEmailChange {
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            if ($locked->status === User::StatusInvitationPending) {
                throw ValidationException::withMessages([
                    'target' => 'Use Correct email & resend for a pending staff invitation.',
                ]);
            }

            if (User::query()->where('email', $newEmail)->whereKeyNot($locked->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'That email address cannot be used.']);
            }

            $locked->pendingEmailChanges()->whereNull('verified_at')->whereNull('superseded_at')->update(['superseded_at' => now()]);
            $token = Str::random(64);
            $change = $locked->pendingEmailChanges()->create([
                'new_email' => $newEmail,
                'token_digest' => hash('sha256', $token),
                'expires_at' => now()->addMinutes(60),
            ]);

            $this->audit($actor, $locked, 'staff_email_change_requested', $reason, $authority, [
                'new_email_domain' => Str::after($newEmail, '@'),
            ]);

            DB::afterCommit(function () use ($locked, $change, $token, $newEmail): void {
                try {
                    $locked->notify(new EmailChangeAlertNotification($newEmail));
                    Notification::route('mail', $newEmail)->notify(new PendingEmailChangeNotification($change, $token));
                } catch (Throwable $exception) {
                    $this->recordMailFailure($locked, 'staff_email_change', $change, $exception);
                }
            });

            return $change;
        });
    }

    private function authorizeAdministrator(User $actor): void
    {
        if (! $actor->hasRole(User::StaffRoleSystemSuperAdmin) || ! $actor->canAuthenticate()) {
            throw new AuthorizationException('Only an active System Administrator may manage Staff access.');
        }
    }

    private function validateReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Enter a specific reason of at least 10 characters.',
            ]);
        }
    }

    private function lockAdministrators(): void
    {
        User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', User::StaffRoleSystemSuperAdmin))
            ->orderBy('users.id')
            ->lockForUpdate()
            ->get(['users.id']);
    }

    private function activeAdministratorCount(): int
    {
        return User::query()
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn ($query) => $query->where('name', User::StaffRoleSystemSuperAdmin))
            ->whereDoesntHave('activeRoleSuspensions', fn ($query) => $query->where('role_name', User::StaffRoleSystemSuperAdmin))
            ->count();
    }

    private function ensureCanonicalStaffAccessProfile(User $user): string
    {
        $existing = $user->staffAccessProfile()->first();
        $staffIdentifier = filled($existing?->staff_identifier)
            ? trim((string) $existing->staff_identifier)
            : app(AllocateStaffIdentifier::class)->execute();

        $nameParts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
        $fallbackFirst = $nameParts[0] ?? 'Staff';
        $fallbackLast = count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : $fallbackFirst;

        $user->staffAccessProfile()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'staff_identifier' => $staffIdentifier,
                'first_name' => $existing?->first_name ?: ($user->first_name ?: $fallbackFirst),
                'middle_name' => $existing?->middle_name ?? $user->middle_name,
                'last_name' => $existing?->last_name ?: ($user->last_name ?: $fallbackLast),
                'suffix' => $existing?->suffix,
            ],
        );

        return $staffIdentifier;
    }

    private function roleDisplayLabel(string $role): string
    {
        return User::staffRoleOptions()[$role] ?? match ($role) {
            'student' => 'Student',
            'applicant' => 'Applicant',
            default => str($role)->replace(['-', '_'], ' ')->headline()->toString(),
        };
    }

    /** @param array<string, mixed> $extra */
    private function audit(User $actor, User $target, string $event, string $reason, ?string $authority, array $extra): void
    {
        activity()
            ->performedOn($target)
            ->causedBy($actor)
            ->event($event)
            ->withProperties([
                'reason' => trim($reason),
                'authority' => filled($authority) ? trim((string) $authority) : '',
                ...$extra,
            ])
            ->log(str($event)->replace('_', ' ')->headline()->toString());
    }

    private function notifyAccessChangeAfterCommit(User $target, string $summary): void
    {
        DB::afterCommit(function () use ($target, $summary): void {
            try {
                $target->notify(new AccountAccessChangedNotification($summary));
            } catch (Throwable $exception) {
                $this->recordMailFailure($target, 'staff_access_change', $target, $exception);
            }
        });
    }

    private function recordMailFailure(User $user, string $type, Model $record, Throwable $exception): void
    {
        OperationalEvent::query()->create([
            'event_domain' => OperationalEvent::DomainNotifications,
            'integration' => OperationalEvent::IntegrationMail,
            'channel' => OperationalEvent::ChannelEmail,
            'direction' => OperationalEvent::DirectionOutbound,
            'event_type' => $type,
            'user_id' => $user->id,
            'status' => OperationalEvent::StatusFailed,
            'occurred_at' => now(),
            'failed_at' => now(),
            'related_record_type' => $record::class,
            'related_record_id' => $record->getKey(),
            'diagnostics' => ['exception' => $exception::class],
        ]);
    }
}
