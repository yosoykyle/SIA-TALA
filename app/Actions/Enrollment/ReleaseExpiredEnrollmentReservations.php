<?php

namespace App\Actions\Enrollment;

use App\Models\Enrollment;
use App\Models\EnrollmentSeatReservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReleaseExpiredEnrollmentReservations
{
    public function __construct(
        private readonly RegistrationNotificationLedger $notifications,
        private readonly ExpireRegistrationCasesAtFinalCutoff $caseExpiry,
    ) {}

    public function execute(): int
    {
        $released = $this->caseExpiry->execute();
        $releasedIds = [];

        EnrollmentSeatReservation::query()
            ->whereIn('status', EnrollmentSeatReservation::capacityHoldingStatuses())
            ->whereNotNull('deadline')
            ->where('deadline', '<', now())
            ->orderBy('id')
            ->chunkById(100, function (Collection $reservations) use (&$released, &$releasedIds): void {
                DB::transaction(function () use ($reservations, &$released, &$releasedIds): void {
                    $lockedReservations = EnrollmentSeatReservation::query()
                        ->whereIn('id', $reservations->modelKeys())
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($lockedReservations as $locked) {
                        if (in_array($locked->status, EnrollmentSeatReservation::capacityHoldingStatuses(), true)
                            && $locked->deadline?->isPast()) {
                            $locked->update([
                                'status' => EnrollmentSeatReservation::StatusReleased,
                                'released_at' => now(),
                                'lock_version' => $locked->lock_version + 1,
                            ]);
                            $releasedIds[] = $locked->id;
                            $released++;
                        }
                    }
                }, attempts: 3);
            });

        if ($releasedIds !== []) {
            EnrollmentSeatReservation::query()
                ->with(['enrollment.credentialUser', 'proposalItem'])
                ->whereIn('id', $releasedIds)
                ->orderBy('id')
                ->get()
                ->groupBy(fn (EnrollmentSeatReservation $reservation): string => implode(':', [
                    (string) $reservation->enrollment_id,
                    (string) ($reservation->proposalItem?->registration_proposal_version_id ?? 0),
                ]))
                ->each(function (Collection $group): void {
                    $enrollment = $group->first()?->enrollment;
                    if (! $enrollment instanceof Enrollment) {
                        return;
                    }

                    $this->notifications->recordConsolidatedReservationRelease(
                        $enrollment,
                        $group->first()?->proposalItem?->registration_proposal_version_id,
                        $group,
                    );
                });
        }

        return $released;
    }
}
