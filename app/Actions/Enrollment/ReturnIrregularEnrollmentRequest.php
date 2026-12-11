<?php

namespace App\Actions\Enrollment;

use App\Models\Enrollment;
use App\Models\IrregularEnrollmentRequest;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registrar returns a student's irregular enrollment request so the student can correct it (#99 Scope 11).
 */
class ReturnIrregularEnrollmentRequest
{
    public function execute(IrregularEnrollmentRequest $request, User $actor, string $reason): IrregularEnrollmentRequest
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw ValidationException::withMessages(['request' => 'Only the Registrar can return an irregular enrollment request.']);
        }

        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages(['return_reason' => 'Tell the student what to correct.']);
        }

        return DB::transaction(function () use ($request, $actor, $trimmedReason): IrregularEnrollmentRequest {
            $enrollmentId = $request->enrollment_id
                ?? IrregularEnrollmentRequest::query()->whereKey($request->id)->value('enrollment_id');

            /** @var Enrollment $lockedCase */
            $lockedCase = Enrollment::query()
                ->lockForUpdate()
                ->findOrFail($enrollmentId);

            /** @var IrregularEnrollmentRequest $lockedRequest */
            $lockedRequest = IrregularEnrollmentRequest::query()
                ->whereKey($request->id)
                ->where('enrollment_id', $lockedCase->id)
                ->lockForUpdate()
                ->firstOrFail();

            SeparationOfDuties::authorizeNotSelfEnrollment($actor, $lockedCase);

            if ($lockedRequest->state !== IrregularEnrollmentRequest::StateSubmitted) {
                throw ValidationException::withMessages(['request' => 'Only a submitted request can be returned for correction.']);
            }

            $lockedRequest->update([
                'state' => IrregularEnrollmentRequest::StateReturned,
                'returned_at' => now(),
                'returned_by' => $actor->id,
                'return_reason' => $trimmedReason,
            ]);

            activity()
                ->performedOn($lockedRequest)
                ->causedBy($actor)
                ->event('irregular_enrollment_request_returned')
                ->withProperties([
                    'enrollment_id' => $lockedCase->id,
                    'student_profile_id' => $lockedRequest->student_profile_id,
                    'return_reason' => $trimmedReason,
                ])
                ->log('Irregular enrollment request returned for correction');

            return $lockedRequest->refresh();
        }, attempts: 3);
    }
}
