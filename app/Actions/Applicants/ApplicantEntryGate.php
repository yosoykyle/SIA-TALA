<?php

namespace App\Actions\Applicants;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Applicant\Pages\Application;
use App\Filament\Applicant\Pages\Dashboard;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One rule for every "Apply" entry point (landing buttons, program "Apply for…", /apply and the form itself) (#94).
 *
 * PRD 02 allows one application per account and Admission Cycle, so a signed-in Applicant who already has one in an
 * open cycle continues or views it instead of opening a blank form; Students and Staff never see Apply.
 */
class ApplicantEntryGate
{
    public const ModeGuest = 'guest';

    public const ModeStart = 'start';

    public const ModeContinue = 'continue';

    public const ModeView = 'view';

    public const ModeHidden = 'hidden';

    public function __construct(private WorkspaceContextResolver $workspaces) {}

    /** The account's application in a currently open published cycle (optionally scoped to cycles accepting a program), if any: one still in progress first, then the latest. */
    public function openCycleApplication(User $user, ?int $programId = null): ?AdmissionApplication
    {
        return AdmissionApplication::query()
            ->canonical()
            ->where('user_id', $user->id)
            ->whereHas('admissionCycle', fn (Builder $cycle): Builder => $cycle
                ->where('state', AdmissionCycle::StatePublished)
                ->where('opens_at', '<=', now())
                ->where('closes_at', '>', now())
                ->when(
                    $programId !== null && $programId > 0,
                    fn (Builder $query): Builder => $query->whereHas('programs', fn (Builder $programs): Builder => $programs
                        ->whereKey($programId)
                        ->where('is_active', true)
                        ->where(fn (Builder $eligible): Builder => $eligible
                            ->where('admission_cycle_program.accepts_first_year', true)
                            ->orWhere('admission_cycle_program.accepts_transferee', true))),
                ))
            ->orderByRaw('case when application_state in (?, ?) then 0 else 1 end', [AdmissionApplication::StateDraft, AdmissionApplication::StateActionNeeded])
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }

    /**
     * What an Apply control should do for this visitor.
     *
     * @return array{mode: string, label: string, url: ?string, notice: ?string}
     */
    public function entryFor(?User $user, ?int $programId = null): array
    {
        $applyUrl = route('public.apply', $programId ? ['program' => $programId] : []);

        if (! $user instanceof User) {
            return ['mode' => self::ModeGuest, 'label' => 'Apply', 'url' => $applyUrl, 'notice' => null];
        }

        if (! $user->hasAssignedRole('applicant') || $user->hasAnyAssignedRole(['student', ...User::staffRoleNames()])) {
            return ['mode' => self::ModeHidden, 'label' => '', 'url' => null, 'notice' => null];
        }

        $application = $this->openCycleApplication($user, $programId);

        if (! $application instanceof AdmissionApplication) {
            return ['mode' => self::ModeStart, 'label' => 'Apply', 'url' => $applyUrl, 'notice' => null];
        }

        if (in_array($application->application_state, [AdmissionApplication::StateDraft, AdmissionApplication::StateActionNeeded], true)) {
            return [
                'mode' => self::ModeContinue,
                'label' => 'Continue my application',
                'url' => Application::getUrl(['application' => $application->id], panel: 'applicant'),
                'notice' => 'You already have an application this admission period. You can change its Program in the first step.',
            ];
        }

        return [
            'mode' => self::ModeView,
            'label' => 'View my application',
            'url' => Dashboard::getUrl(['application' => $application->id], panel: 'applicant'),
            'notice' => 'You already applied this admission period. One application per account is allowed in each admission period.',
        ];
    }

    /** Where a signed-in Student or Staff member who reaches /apply belongs instead. */
    public function workspaceFor(User $user): ?string
    {
        $contexts = $this->workspaces->availableContexts($user);
        unset($contexts['applicant']);

        return collect($contexts)->first()['destination'] ?? null;
    }
}
