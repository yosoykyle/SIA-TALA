<?php

namespace App\Actions\Finance;

use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Student\Pages\Enrollment as StudentEnrollmentPage;
use App\Filament\Student\Pages\Finance as StudentFinancePage;
use App\Models\FinancialAccommodation;
use App\Models\Hold;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\DecimalMoney;
use App\Support\SeparationOfDuties;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manages Student-requested and Accounting-approved Promissory Notes (stored in `financial_accommodations`)
 * so students with unpaid prior-term balances can be authorized to enroll in the next term while
 * preserving clean per-term ledgers (#94).
 */
class PromissoryNoteService
{
    public function __construct(
        private readonly TermAccountProjection $projection,
        private readonly DecimalMoney $money,
        private readonly FinancialAccommodationLifecycleService $lifecycle,
    ) {}

    public function requestByStudent(
        StudentProfile $student,
        TermAccount $priorAccount,
        CarbonImmutable $promisedDueDate,
        string $promissoryMaker,
        string $reason,
        User $actor,
        ?string $privateEvidenceReference = null,
    ): FinancialAccommodation {
        if (! $actor->canAuthenticate()
            || (int) $student->user_id !== (int) $actor->id
            || (int) $priorAccount->credential_user_id !== (int) $actor->id) {
            throw new AuthorizationException('Only the owning active student may request a Promissory Note for their own account.');
        }

        $maker = trim($promissoryMaker);
        $normalizedReason = trim($reason);
        if ($maker === '' || mb_strlen($maker) > 255) {
            throw ValidationException::withMessages(['promissory_maker' => 'Enter the full name of the promissory note maker (student or parent/guardian).']);
        }
        if ($normalizedReason === '' || mb_strlen($normalizedReason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Provide a brief reason for your Promissory Note request.']);
        }

        $today = CarbonImmutable::today((string) config('app.display_timezone', 'Asia/Manila'));
        if ($promisedDueDate->lt($today) || $promisedDueDate->gt($today->addDays(180))) {
            throw ValidationException::withMessages(['promised_due_date' => 'Choose a promised settlement date between today and 180 days from today.']);
        }

        $position = $this->projection->forAccount($priorAccount);
        $remaining = (string) ($position['remaining_balance'] ?? '0.00');
        if ($position['state'] === 'Unavailable' || ! $this->money->greaterThanZero($remaining)) {
            throw ValidationException::withMessages(['account_id' => 'This term account has no unpaid remaining balance requiring a Promissory Note.']);
        }

        $evidenceRef = filled($privateEvidenceReference) ? trim((string) $privateEvidenceReference) : null;
        if ($evidenceRef !== null && (! str_starts_with($evidenceRef, 'promissory-note-evidence/') || str_contains($evidenceRef, '../'))) {
            throw ValidationException::withMessages(['supporting_document' => 'The supporting document path is invalid.']);
        }

        $pn = DB::transaction(function () use ($student, $priorAccount, $promisedDueDate, $maker, $normalizedReason, $actor, $today, $remaining, $evidenceRef): FinancialAccommodation {
            $existing = FinancialAccommodation::query()
                ->where('student_profile_id', $student->id)
                ->where('term_id', $priorAccount->term_id)
                ->whereIn('status', [FinancialAccommodation::StatusPending, FinancialAccommodation::StatusActive])
                ->lockForUpdate()
                ->first();

            if ($existing instanceof FinancialAccommodation) {
                throw ValidationException::withMessages(['promissory_note' => 'A pending or active Promissory Note already exists for this term.']);
            }

            $created = FinancialAccommodation::query()->create([
                'student_profile_id' => $student->id,
                'term_id' => $priorAccount->term_id,
                'balance_snapshot' => $remaining,
                'covered_amount' => $remaining,
                'basis' => FinancialAccommodation::BasisInstitutionalAccommodation,
                'private_evidence_reference' => $evidenceRef,
                'promissory_required' => true,
                'promissory_maker' => $maker,
                'allows_finance_gate' => false,
                'allows_next_term_enrollment' => true,
                'allows_reactivation' => false,
                'allows_record_release' => false,
                'waives_downpayment' => false,
                'authority' => 'Student PN request: '.Str::limit($normalizedReason, 220),
                'recorded_by' => $actor->id,
                'status' => FinancialAccommodation::StatusPending,
                'effective_from' => $today->toDateString(),
                'expires_on' => $promisedDueDate->toDateString(),
            ]);

            activity()
                ->performedOn($created)
                ->causedBy($actor)
                ->event('promissory_note_requested')
                ->withProperties([
                    'student_profile_id' => $student->id,
                    'term_id' => $priorAccount->term_id,
                    'remaining_balance' => $remaining,
                    'promised_due_date' => $promisedDueDate->toDateString(),
                    'has_supporting_document' => $evidenceRef !== null,
                ])
                ->log('Student requested a Promissory Note');

            return $created;
        }, attempts: 3);

        $this->notifyAccountingOfRequest($pn, $priorAccount, $actor);

        return $pn;
    }

    /**
     * Store an optional supporting document (Valid ID, parent authorization letter, or DSWD/LGU certification)
     * on the private `local` disk and return its relative path.
     */
    public function storeSupportingDocument(UploadedFile $file, StudentProfile $student, TermAccount $priorAccount): string
    {
        $directory = 'promissory-note-evidence/'.(int) $student->id.'/'.(int) $priorAccount->term_id;
        $storedPath = Storage::disk('local')->putFile($directory, $file);
        if (! is_string($storedPath) || $storedPath === '') {
            throw ValidationException::withMessages(['supporting_document' => 'The supporting document could not be stored. Please try again.']);
        }

        return str_replace('\\', '/', $storedPath);
    }

    public function approveByAccounting(
        FinancialAccommodation $pn,
        User $actor,
        string $authorityNote,
        ?CarbonImmutable $approvedDueDate = null,
    ): FinancialAccommodation {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only active Accounting staff may approve a Promissory Note.');
        }

        SeparationOfDuties::authorizeNotSelfFinancialAccommodation($actor, $pn);

        $note = trim($authorityNote);
        if ($note === '') {
            throw ValidationException::withMessages(['authority_note' => 'Enter an Accounting approval note or reference.']);
        }

        $approved = DB::transaction(function () use ($pn, $actor, $note, $approvedDueDate): FinancialAccommodation {
            $locked = FinancialAccommodation::query()->lockForUpdate()->findOrFail($pn->id);
            if ($locked->status !== FinancialAccommodation::StatusPending) {
                throw ValidationException::withMessages(['promissory_note' => 'Only a pending Promissory Note request can be approved.']);
            }

            $updates = [
                'authority' => Str::limit('Accounting approved: '.$note, 255),
                'recorded_by' => $actor->id,
                'allows_next_term_enrollment' => true,
                'promissory_required' => true,
            ];

            if ($approvedDueDate instanceof CarbonImmutable) {
                $updates['expires_on'] = $approvedDueDate->toDateString();
            }

            $locked->update($updates);

            return $this->lifecycle->transition($locked, FinancialAccommodation::StatusActive, $note, $actor);
        }, attempts: 3);

        $this->notifyStudentOfStatus($approved, 'Promissory note approved', sprintf(
            'Accounting approved your Promissory Note (due %s). You may now proceed with next-term enrollment while settling your prior-term balance.',
            $approved->expires_on?->format('M j, Y') ?? 'as agreed',
        ), StudentEnrollmentPage::getUrl(panel: 'student'), 'Go to Enrollment', 'success');

        return $approved;
    }

    public function recordDirectByAccounting(
        StudentProfile $student,
        TermAccount $priorAccount,
        CarbonImmutable $dueDate,
        string $promissoryMaker,
        string $authorityNote,
        User $actor,
    ): FinancialAccommodation {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only active Accounting staff may record a Promissory Note.');
        }

        SeparationOfDuties::authorizeNotSelfStudentProfile($actor, $student);

        $maker = trim($promissoryMaker);
        $note = trim($authorityNote);
        if ($maker === '' || $note === '') {
            throw ValidationException::withMessages(['authority_note' => 'Enter the promissory maker and Accounting approval reference.']);
        }

        $position = $this->projection->forAccount($priorAccount);
        $remaining = (string) ($position['remaining_balance'] ?? '0.00');
        if ($position['state'] === 'Unavailable' || ! $this->money->greaterThanZero($remaining)) {
            throw ValidationException::withMessages(['account' => 'This term account has no unpaid remaining balance.']);
        }

        $today = CarbonImmutable::today((string) config('app.display_timezone', 'Asia/Manila'));

        $recorded = DB::transaction(function () use ($student, $priorAccount, $dueDate, $maker, $note, $actor, $today, $remaining): FinancialAccommodation {
            $existing = FinancialAccommodation::query()
                ->where('student_profile_id', $student->id)
                ->where('term_id', $priorAccount->term_id)
                ->where('status', FinancialAccommodation::StatusActive)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof FinancialAccommodation) {
                throw ValidationException::withMessages(['promissory_note' => 'An active Promissory Note already exists for this term.']);
            }

            // Supersede any pending student request for the same term
            FinancialAccommodation::query()
                ->where('student_profile_id', $student->id)
                ->where('term_id', $priorAccount->term_id)
                ->where('status', FinancialAccommodation::StatusPending)
                ->update(['status' => FinancialAccommodation::StatusCancelled]);

            $created = FinancialAccommodation::query()->create([
                'student_profile_id' => $student->id,
                'term_id' => $priorAccount->term_id,
                'balance_snapshot' => $remaining,
                'covered_amount' => $remaining,
                'basis' => FinancialAccommodation::BasisInstitutionalAccommodation,
                'promissory_required' => true,
                'promissory_maker' => $maker,
                'allows_finance_gate' => false,
                'allows_next_term_enrollment' => true,
                'allows_reactivation' => false,
                'allows_record_release' => false,
                'waives_downpayment' => false,
                'authority' => Str::limit('Accounting approved: '.$note, 255),
                'recorded_by' => $actor->id,
                'status' => FinancialAccommodation::StatusActive,
                'effective_from' => $today->toDateString(),
                'expires_on' => $dueDate->toDateString(),
            ]);

            activity()
                ->performedOn($created)
                ->causedBy($actor)
                ->event('promissory_note_recorded')
                ->withProperties([
                    'student_profile_id' => $student->id,
                    'term_id' => $priorAccount->term_id,
                    'remaining_balance' => $remaining,
                    'expires_on' => $dueDate->toDateString(),
                ])
                ->log('Accounting recorded an approved Promissory Note');

            return $created;
        }, attempts: 3);

        $this->notifyStudentOfStatus($recorded, 'Promissory note approved', sprintf(
            'Accounting recorded your approved Promissory Note (due %s). You may now proceed with next-term enrollment while settling your prior-term balance.',
            $recorded->expires_on?->format('M j, Y') ?? 'as agreed',
        ), StudentEnrollmentPage::getUrl(panel: 'student'), 'Go to Enrollment', 'success');

        return $recorded;
    }

    public function declineOrCancelByAccounting(
        FinancialAccommodation $pn,
        User $actor,
        string $reason,
        string $targetStatus = FinancialAccommodation::StatusCancelled,
    ): FinancialAccommodation {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only active Accounting staff may update a Promissory Note.');
        }

        $updated = $this->lifecycle->transition($pn, $targetStatus, $reason, $actor);

        $title = $targetStatus === FinancialAccommodation::StatusDefaulted
            ? 'Promissory note marked defaulted'
            : 'Promissory note request declined';
        $this->notifyStudentOfStatus(
            $updated,
            $title,
            trim($reason),
            StudentFinancePage::getUrl(panel: 'student'),
            'View fees and payments',
            'warning',
        );

        return $updated;
    }

    /**
     * Automatically fulfills active/pending Promissory Notes and resolves matching financial holds
     * once a TermAccount's remaining balance reaches 0.00.
     */
    public function reconcileOnPaymentPosted(TermAccount $account, User $actor): void
    {
        $account->loadMissing('enrollment.studentProfile');
        $student = $account->enrollment?->studentProfile;
        if (! $student instanceof StudentProfile) {
            return;
        }

        $position = $this->projection->forAccount($account);
        if ($position['state'] === 'Unavailable' || $this->money->greaterThanZero((string) ($position['remaining_balance'] ?? '0.00'))) {
            return;
        }

        $openPns = FinancialAccommodation::query()
            ->where('student_profile_id', $student->id)
            ->where('term_id', $account->term_id)
            ->whereIn('status', [FinancialAccommodation::StatusActive, FinancialAccommodation::StatusPending])
            ->get();

        foreach ($openPns as $pn) {
            $statusBefore = $pn->status;
            $pn->update(['status' => FinancialAccommodation::StatusFulfilled]);
            activity()
                ->performedOn($pn)
                ->causedBy($actor)
                ->event('financial_accommodation_fulfilled')
                ->withProperties([
                    'student_profile_id' => $student->id,
                    'term_id' => $account->term_id,
                    'status_before' => $statusBefore,
                    'status_after' => FinancialAccommodation::StatusFulfilled,
                ])
                ->log('Promissory Note automatically fulfilled upon full balance settlement');
        }

        Hold::query()
            ->where('student_profile_id', $student->id)
            ->where('term_id', $account->term_id)
            ->where('hold_type', Hold::TypeFinancial)
            ->where('status', Hold::StatusActive)
            ->update([
                'status' => Hold::StatusResolved,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
            ]);
    }

    private function notifyAccountingOfRequest(FinancialAccommodation $pn, TermAccount $priorAccount, User $studentUser): void
    {
        $accountingUsers = User::query()
            ->where('status', User::StatusActive)
            ->role(User::StaffRoleAccounting)
            ->get();

        if ($accountingUsers->isEmpty()) {
            return;
        }

        $url = WorkspaceNotificationMeta::normalizeRelativePath(
            $priorAccount->enrollment_id !== null
                ? EnrollmentResource::getUrl('view', ['record' => $priorAccount->enrollment_id], panel: 'admin')
                : EnrollmentResource::getUrl('index', panel: 'admin'),
        ) ?? '/admin/enrollments';

        $notification = Notification::make()
            ->title('Promissory note request submitted')
            ->body(sprintf(
                '%s requested a Promissory Note for PHP %s (promised due %s).',
                $studentUser->name,
                number_format((float) $pn->covered_amount, 2),
                $pn->expires_on?->format('M j, Y') ?? 'unspecified',
            ))
            ->warning()
            ->actions([
                NotificationAction::make('review')
                    ->label('Review account')
                    ->url($url),
            ]);

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleAccounting);

        foreach ($accountingUsers as $staff) {
            $notification->sendToDatabase($staff);
        }
    }

    private function notifyStudentOfStatus(
        FinancialAccommodation $pn,
        string $title,
        string $body,
        string $url,
        string $actionLabel,
        string $status,
    ): void {
        $studentUser = $pn->studentProfile?->user;
        if (! $studentUser instanceof User) {
            return;
        }

        $relativeUrl = WorkspaceNotificationMeta::normalizeRelativePath($url) ?? $url;

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->actions([
                NotificationAction::make('open')
                    ->label($actionLabel)
                    ->url($relativeUrl),
            ]);

        if ($status === 'success') {
            $notification->success();
        } else {
            $notification->warning();
        }

        WorkspaceNotificationMeta::tag($notification, 'student');
        $notification->sendToDatabase($studentUser);
    }
}
