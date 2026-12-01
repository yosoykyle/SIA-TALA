<?php

namespace App\Filament\Applicant\Pages;

use App\Models\AdmissionApplication;
use App\Models\AdmissionApplicationEvent;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

/**
 * Applicant's own application details, receipts and history, reached from the account menu (#61 F97).
 *
 * Reuses Home's current-application, readiness and applications-table logic so history stays reachable
 * (PRD 02, Blueprint APP-004, #64 AC7) without crowding Applicant Home.
 */
class ApplicationHistory extends Dashboard
{
    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [
            Dashboard::getUrl(panel: 'applicant') => 'Application status',
            $this->getTitle(),
        ];
    }

    protected static string $routePath = '/history';

    protected static ?string $slug = 'history';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.applicant.pages.application-history';

    public static function getNavigationLabel(): string
    {
        return 'Receipts & activity';
    }

    public function getTitle(): string
    {
        return 'Receipts & activity';
    }

    public function getHeading(): string
    {
        return 'Receipts & activity';
    }

    public function getSubheading(): string
    {
        return 'Proof of what you submitted, and everything that has happened since.';
    }

    public function getHeader(): ?View
    {
        return null;
    }

    /** Plain-language label for a recorded application event; unknown types fall back to their headline. */
    public function eventLabel(string $eventType): string
    {
        return match ($eventType) {
            AdmissionApplicationEvent::TypeSubmitted => 'Application submitted',
            AdmissionApplicationEvent::TypeSubmittedEdited => 'Submitted application updated',
            AdmissionApplicationEvent::TypeReviewStarted => 'Registrar started the review',
            AdmissionApplicationEvent::TypeCorrectionRequested => 'Registrar requested a correction',
            AdmissionApplicationEvent::TypeResubmitted => 'Correction resubmitted',
            AdmissionApplicationEvent::TypeWithdrawn => 'Application withdrawn',
            AdmissionApplicationEvent::TypeReopened => 'Application reopened',
            AdmissionApplicationEvent::TypeDecisionRecorded => 'Admission decision recorded',
            AdmissionApplicationEvent::TypeCredentialResultRecorded => 'School paper checked',
            AdmissionApplicationEvent::TypeEnrollmentClearanceRecorded => 'Enrollment clearance recorded',
            AdmissionApplicationEvent::TypeReadinessBecameTrue => 'Ready for enrollment',
            AdmissionApplicationEvent::TypeReadinessBecameFalse => 'No longer ready for enrollment',
            AdmissionApplicationEvent::TypeProcessRemarkSent => 'Message from the Registrar',
            AdmissionApplicationEvent::TypeDeadlineExtended => 'Deadline extended',
            default => str($eventType)->headline()->toString(),
        };
    }

    public function applicationCount(): int
    {
        return $this->requestCache['applicationCount'] ??= AdmissionApplication::query()
            ->canonical()
            ->where('user_id', Auth::id())
            ->count();
    }

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [];
    }
}
