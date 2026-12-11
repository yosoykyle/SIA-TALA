<?php

namespace App\Actions\Authentication;

use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\RegistrarOverview;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class WorkspaceContextResolver
{
    public const SessionKey = 'tala.workspace_context';

    public const EntryNoticeSessionKey = 'tala.context_entry_notice';

    /** @param array<string, array{label: string, destination: string, panel: string}> $available */
    public function explainUnavailableEntry(?string $requested, array $available): void
    {
        session()->forget(self::EntryNoticeSessionKey);

        if ($requested !== null && ! array_key_exists($requested, $available)) {
            session()->flash(self::EntryNoticeSessionKey, 'You are signed in. The selected entry is unavailable for this account. Use one of your authorized workspaces.');
        }
    }

    /**
     * @return array<string, array{label: string, destination: string, panel: string}>
     */
    public function availableContexts(User $user): array
    {
        if (! $user->canAuthenticate()) {
            return [];
        }

        $contexts = [];

        if ($user->hasAssignedRole('applicant')
            && ! $user->isRoleSuspended('applicant')
            && $this->applicantContextIsCurrent($user)) {
            $contexts['applicant'] = $this->definition('Applicant', '/applicant', 'applicant');
        }

        if ($user->hasAssignedRole('student')
            && ! $user->isRoleSuspended('student')
            && $user->hasAccessibleStudentProfile()) {
            $contexts['student'] = $this->definition('Student', '/student', 'student');
        }

        foreach (User::staffRoleOptions() as $role => $label) {
            if ($user->hasAssignedRole($role) && ! $user->isRoleSuspended($role)) {
                $destination = match ($role) {
                    User::StaffRoleRegistrar => RegistrarOverview::getUrl(panel: 'admin', isAbsolute: false),
                    User::StaffRoleAccounting => EnrollmentResource::getUrl(panel: 'admin', isAbsolute: false),
                    User::StaffRoleFaculty => FacultyOverview::getUrl(panel: 'admin', isAbsolute: false),
                    User::StaffRoleAcademicHead => AcademicApprovals::getUrl(panel: 'admin', isAbsolute: false),
                    User::StaffRoleSystemSuperAdmin => UserResource::getUrl(panel: 'admin', isAbsolute: false),
                    default => throw new \LogicException('The Staff context has no canonical destination.'),
                };
                $contexts[$role] = $this->definition($label, $destination, 'admin');
            }
        }

        return $contexts;
    }

    public function selected(User $user): ?string
    {
        $selected = session(self::SessionKey);

        if (! is_string($selected) || ! array_key_exists($selected, $this->availableContexts($user))) {
            session()->forget(self::SessionKey);

            return null;
        }

        return $selected;
    }

    public function select(User $user, string $context): string
    {
        $destination = $this->destinationFor($user, $context);

        if ($destination === null) {
            throw ValidationException::withMessages([
                'context' => 'That workspace is no longer available for this account.',
            ]);
        }

        session()->put(self::SessionKey, $context);
        session()->regenerate();

        return $destination;
    }

    public function destinationFor(User $user, ?string $context): ?string
    {
        if ($context === null) {
            return null;
        }

        return $this->availableContexts($user)[$context]['destination'] ?? null;
    }

    public function isSelected(User $user, string $context): bool
    {
        return $this->selected($user) === $context;
    }

    /**
     * Whether the authenticated actor is currently operating in the read-only Academic Head workspace.
     *
     * Dual-role Registrar + Academic Head users remain writable in the Registrar workspace and
     * switch to read-only oversight only when the Academic Head workspace is selected.
     */
    public function isAcademicHeadWorkspace(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasRole(User::StaffRoleAcademicHead)) {
            return false;
        }

        $selected = $this->selected($user);

        if ($selected !== null) {
            return $selected === User::StaffRoleAcademicHead;
        }

        return ! $user->hasRole(User::StaffRoleRegistrar);
    }

    private function applicantContextIsCurrent(User $user): bool
    {
        if (! $user->hasAssignedRole('applicant')) {
            return false;
        }

        if (! $user->hasAccessibleStudentProfile()) {
            return true;
        }

        $now = now();

        return $user->admissionApplications()
            ->canonical()
            ->where(function (Builder $query) use ($now): void {
                $query->where(function (Builder $draft) use ($now): void {
                    $draft->where('application_state', AdmissionApplication::StateDraft)
                        ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                            ->where('state', AdmissionCycle::StatePublished)
                            ->where('opens_at', '<=', $now)
                            ->where('closes_at', '>', $now)
                            ->where(fn (Builder $period): Builder => $period
                                ->whereNull('period_ends_at')
                                ->orWhere('period_ends_at', '>', $now)));
                })->orWhere(function (Builder $inReview) use ($now): void {
                    $inReview->whereIn('application_state', [
                        AdmissionApplication::StateSubmitted,
                        AdmissionApplication::StateActionNeeded,
                    ])->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                        ->where('state', '!=', AdmissionCycle::StateCancelled)
                        ->where(fn (Builder $period): Builder => $period
                            ->whereNull('period_ends_at')
                            ->orWhere('period_ends_at', '>', $now)));
                });
            })
            ->exists();
    }

    /** @return array{label: string, destination: string, panel: string} */
    private function definition(string $label, string $destination, string $panel): array
    {
        return compact('label', 'destination', 'panel');
    }
}
