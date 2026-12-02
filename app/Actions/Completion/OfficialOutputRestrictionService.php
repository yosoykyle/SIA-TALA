<?php

namespace App\Actions\Completion;

use App\Actions\Finance\AccountingNotificationService;
use App\Models\OfficialOutputRestriction;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class OfficialOutputRestrictionService
{
    public function record(StudentProfile $student, User $actor, string $reason, ?string $sourceReference = null): OfficialOutputRestriction
    {
        $this->authorize($actor);
        SeparationOfDuties::authorizeNotSelfStudentProfile($actor, $student);
        validator(['reason' => $reason, 'source_reference' => $sourceReference], [
            'reason' => ['required', 'string', 'max:1000'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $restriction = DB::transaction(function () use ($student, $actor, $reason, $sourceReference): OfficialOutputRestriction {
            $lockedStudent = StudentProfile::query()->lockForUpdate()->findOrFail($student->id);
            SeparationOfDuties::authorizeNotSelfStudentProfile($actor, $lockedStudent);

            return OfficialOutputRestriction::query()->firstOrCreate([
                'student_profile_id' => $student->id,
                'output_type' => OfficialOutputRestriction::OutputTor,
                'reason' => trim($reason),
                'source_reference' => filled($sourceReference) ? trim($sourceReference) : null,
                'resolved_at' => null,
            ], ['recorded_by' => $actor->id, 'recorded_at' => now()]);
        }, attempts: 3);

        if ($restriction->wasRecentlyCreated) {
            app(AccountingNotificationService::class)->notifyTorHoldPlaced($restriction);
        }

        return $restriction;
    }

    public function resolve(OfficialOutputRestriction $restriction, User $actor, string $reason): OfficialOutputRestriction
    {
        $this->authorize($actor);
        $studentProfile = $restriction->relationLoaded('studentProfile')
            ? $restriction->studentProfile
            : StudentProfile::query()->find($restriction->student_profile_id);
        if ($studentProfile instanceof StudentProfile) {
            SeparationOfDuties::authorizeNotSelfStudentProfile($actor, $studentProfile);
        }
        validator(['resolution_reason' => $reason], ['resolution_reason' => ['required', 'string', 'max:1000']])->validate();

        $wasUnresolved = false;

        $resolved = DB::transaction(function () use ($restriction, $actor, $reason, &$wasUnresolved): OfficialOutputRestriction {
            $wasUnresolved = false;
            $lockedStudent = StudentProfile::query()->lockForUpdate()->findOrFail($restriction->student_profile_id);
            SeparationOfDuties::authorizeNotSelfStudentProfile($actor, $lockedStudent);
            $locked = OfficialOutputRestriction::query()->lockForUpdate()->findOrFail($restriction->id);
            if ($locked->resolved_at === null) {
                $wasUnresolved = true;
                $locked->update(['resolved_by' => $actor->id, 'resolved_at' => now(), 'resolution_reason' => trim($reason)]);
            }

            return $locked->refresh();
        }, attempts: 3);

        if ($wasUnresolved) {
            app(AccountingNotificationService::class)->notifyTorHoldLifted($resolved);
        }

        return $resolved;
    }

    /** @return Collection<int, OfficialOutputRestriction> */
    public function activeFor(StudentProfile $student): Collection
    {
        return OfficialOutputRestriction::query()->where('student_profile_id', $student->id)
            ->where('output_type', OfficialOutputRestriction::OutputTor)->whereNull('resolved_at')->orderBy('id')->get();
    }

    public function fingerprintFor(StudentProfile $student): string
    {
        $sources = OfficialOutputRestriction::query()->where('student_profile_id', $student->id)
            ->where('output_type', OfficialOutputRestriction::OutputTor)->orderBy('id')
            ->get(['id', 'reason', 'source_reference', 'recorded_at', 'resolved_at']);

        return hash('sha256', $sources->toJson());
    }

    private function authorize(User $actor): void
    {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only Accounting staff may record or resolve an official-output restriction.');
        }
    }
}
