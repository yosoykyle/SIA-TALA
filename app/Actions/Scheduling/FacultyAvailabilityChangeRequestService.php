<?php

namespace App\Actions\Scheduling;

use App\Models\FacultyAvailabilityChangeRequest;
use App\Models\Term;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * After publication a teacher cannot edit availability directly. This service gives them an
 * in-app request the Registrar can act on, instead of a "contact the Registrar" dead end.
 */
final class FacultyAvailabilityChangeRequestService
{
    public function openRequest(Term $term, User $faculty): ?FacultyAvailabilityChangeRequest
    {
        return FacultyAvailabilityChangeRequest::query()
            ->where('term_id', $term->id)
            ->where('faculty_user_id', $faculty->id)
            ->open()
            ->latest('id')
            ->first();
    }

    public function latestRequest(Term $term, User $faculty): ?FacultyAvailabilityChangeRequest
    {
        return FacultyAvailabilityChangeRequest::query()
            ->where('term_id', $term->id)
            ->where('faculty_user_id', $faculty->id)
            ->latest('id')
            ->first();
    }

    /**
     * Records the teacher's request (one open request per teacher and term; a new submission replaces its message).
     *
     * @throws ValidationException
     */
    public function submit(Term $term, User $faculty, string $message): FacultyAvailabilityChangeRequest
    {
        abort_unless($faculty->hasRole(User::StaffRoleFaculty), 403);

        $message = trim($message);
        Validator::make(['message' => $message], [
            'message' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'message.required' => 'Describe the change you need.',
            'message.min' => 'Add a little more detail so the Registrar knows what to change.',
        ])->validate();

        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages(['message' => 'This term is closed, so availability can no longer change.']);
        }

        $request = DB::transaction(function () use ($term, $faculty, $message): FacultyAvailabilityChangeRequest {
            $open = FacultyAvailabilityChangeRequest::query()
                ->where('term_id', $term->id)
                ->where('faculty_user_id', $faculty->id)
                ->open()
                ->lockForUpdate()
                ->first();

            if ($open instanceof FacultyAvailabilityChangeRequest) {
                $open->forceFill(['message' => $message, 'requested_at' => now()])->save();

                return $open;
            }

            return FacultyAvailabilityChangeRequest::query()->create([
                'term_id' => $term->id,
                'faculty_user_id' => $faculty->id,
                'message' => $message,
                'requested_at' => now(),
            ]);
        });

        DB::afterCommit(fn () => $this->notifyRegistrars($term, $faculty, $request));

        return $request;
    }

    /**
     * Closes the open request. Called with OutcomeUpdated when the Registrar records new availability,
     * or with OutcomeDeclined and a reply when no change will be made.
     */
    public function close(Term $term, User $faculty, User $registrar, string $outcome, ?string $reply = null): ?FacultyAvailabilityChangeRequest
    {
        $open = $this->openRequest($term, $faculty);

        if (! $open instanceof FacultyAvailabilityChangeRequest) {
            return null;
        }

        $reply = filled($reply) ? trim((string) $reply) : null;

        if ($outcome === FacultyAvailabilityChangeRequest::OutcomeDeclined && $reply === null) {
            throw ValidationException::withMessages(['reply' => 'Tell the teacher why their availability stays the same.']);
        }

        $open->forceFill([
            'closed_at' => now(),
            'closed_by' => $registrar->id,
            'outcome' => $outcome,
            'reply' => $reply,
        ])->save();

        if ($outcome === FacultyAvailabilityChangeRequest::OutcomeDeclined) {
            DB::afterCommit(fn () => $this->notifyFacultyOfDecline($term, $faculty, $registrar, $open));
        }

        return $open;
    }

    private function notifyRegistrars(Term $term, User $faculty, FacultyAvailabilityChangeRequest $request): void
    {
        $registrars = User::query()
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn ($query) => $query->where('name', User::StaffRoleRegistrar))
            ->orderBy('id')
            ->get();

        if ($registrars->isEmpty()) {
            return;
        }

        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'this term';
        $notification = Notification::make()
            ->title("{$faculty->name} asked to change their availability")
            ->body("{$termLabel}: “".str($request->message)->limit(160).'”')
            ->warning();

        $resourcesUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.term-planning.pages.resources', ['termId' => (int) $term->id]);

        if ($resourcesUrl !== null) {
            $notification->actions([
                Action::make('reviewAvailabilityRequest')
                    ->label('Review in Faculty & rooms')
                    ->url($resourcesUrl),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleRegistrar)
            ->sendToDatabase($registrars);
    }

    private function notifyFacultyOfDecline(Term $term, User $faculty, User $registrar, FacultyAvailabilityChangeRequest $request): void
    {
        $termLabel = trim((string) $term->label) !== '' ? (string) $term->label : 'this term';
        $notification = Notification::make()
            ->title("Your {$termLabel} availability stays the same")
            ->body("{$registrar->name}: ".(string) $request->reply)
            ->info();

        $availabilityUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.my-availability', ['termId' => (int) $term->id]);

        if ($availabilityUrl !== null) {
            $notification->actions([
                Action::make('viewMyAvailability')
                    ->label('View my availability')
                    ->url($availabilityUrl),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleFaculty)
            ->sendToDatabase($faculty);
    }
}
