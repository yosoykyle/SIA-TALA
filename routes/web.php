<?php

use App\Filament\Pages\Auth\StaffActivation;
use App\Filament\Pages\Auth\WorkspaceChooser;
use App\Http\Controllers\AcademicCalendarPanelController;
use App\Http\Controllers\AdmissionApplicationAcknowledgmentController;
use App\Http\Controllers\AdmissionEvidenceDownloadController;
use App\Http\Controllers\ApplicantEmailVerificationController;
use App\Http\Controllers\CampusPhotoController;
use App\Http\Controllers\CertificateOfGradesController;
use App\Http\Controllers\CorPrintController;
use App\Http\Controllers\FacultySchedulePrintController;
use App\Http\Controllers\FinanceExportDownloadController;
use App\Http\Controllers\FinanceStatementController;
use App\Http\Controllers\GradeRosterOutputController;
use App\Http\Controllers\LegacyAccountSecurityRedirectController;
use App\Http\Controllers\NotificationActionController;
use App\Http\Controllers\PaymentAcknowledgementController;
use App\Http\Controllers\PaymentEvidenceDownloadController;
use App\Http\Controllers\PromissoryNoteEvidenceController;
use App\Http\Controllers\PublicGatewayController;
use App\Http\Controllers\SessionActivityController;
use App\Http\Controllers\StaffEmailChangeController;
use App\Http\Controllers\StaffInvitationActivationController;
use App\Http\Controllers\StudentProfilePhotoController;
use App\Http\Controllers\StudentSchedulePrintController;
use App\Http\Controllers\TimetableDraftPrintController;
use App\Http\Controllers\TimetableVersionPrintController;
use App\Http\Controllers\TranscriptPreviewController;
use App\Http\Controllers\TranscriptSnapshotController;
use App\Http\Controllers\UnofficialStudentRecordController;
use App\Http\Controllers\WorkspaceContextController;
use App\Http\Middleware\EnforceCanonicalSessionPolicy;
use App\Http\Middleware\EnsureAccountEmailIsVerified;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Http\Middleware\NoStoreSensitiveOutput;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::get('/', PublicGatewayController::class)->name('home');
Route::get('/campus-photos/{campusPhoto}', CampusPhotoController::class)->whereNumber('campusPhoto')->name('campus-photos.show');
$signInPanel = Filament::getPanel('admin');
Route::get('/sign-in', $signInPanel->getLoginRouteAction())
    ->middleware($signInPanel->getMiddleware())
    ->name('public.sign-in');
Route::get('/apply', [PublicGatewayController::class, 'apply'])->name('public.apply');
foreach (['applicant', 'student', 'admin'] as $verifyPanelId) {
    $verifyPanel = Filament::getPanel($verifyPanelId);
    Route::get("/{$verifyPanelId}/email-verification/verify/{id}/{hash}", ApplicantEmailVerificationController::class)
        ->defaults('panelId', $verifyPanelId)
        ->middleware([...$verifyPanel->getMiddleware(), 'signed', 'throttle:6,1'])
        ->name("filament.{$verifyPanelId}.auth.email-verification.verify");
}
Route::get('/application-status/{token?}', [PublicGatewayController::class, 'applicationStatus'])
    ->middleware('throttle:30,1')
    ->name('applications.status.show');

Route::get('/staff-activation/{invitation}', StaffActivation::class)
    ->middleware($signInPanel->getMiddleware())
    ->name('staff-invitations.activate');
Route::post('/staff-activation/{invitation}', [StaffInvitationActivationController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('staff-invitations.accept');
Route::get('/staff-email-change/{change}', StaffEmailChangeController::class)
    ->middleware('throttle:5,1')
    ->name('staff-email-changes.verify');

$protectedRouteMiddleware = [
    'auth',
    EnforceCanonicalSessionPolicy::class,
    EnsureAccountEmailIsVerified::class,
    EnsureStaffMfaIsEnabled::class,
];

Route::middleware('auth')->group(function (): void {
    Route::post('/sign-in/sign-out', [AuthenticatedSessionController::class, 'destroy'])
        ->name('auth.sign-out');
});

Route::middleware($protectedRouteMiddleware)->group(function () use ($signInPanel): void {
    Route::get('/account/profile-photo', [StudentProfilePhotoController::class, 'forAccount'])
        ->name('account.profile-photo');
    Route::get('/student/profile-photo', StudentProfilePhotoController::class)
        ->name('student.profile-photo');
    Route::get('/staff/student-profiles/{studentProfile}/profile-photo', [StudentProfilePhotoController::class, 'forStudentProfile'])
        ->whereNumber('studentProfile')
        ->name('admin.student-profiles.photo');
    Route::get('/staff/grade-rosters/{roster}/students/{row}/profile-photo', [StudentProfilePhotoController::class, 'forRoster'])
        ->whereNumber('row')->name('grade-rosters.student-photo');
    Route::get('/workspace-chooser', WorkspaceChooser::class)
        ->middleware($signInPanel->getMiddleware())
        ->name('workspace-chooser');
    Route::post('/workspace-chooser', [WorkspaceContextController::class, 'store'])
        ->name('workspace-chooser.select');
    Route::get('/notifications/{notification}/open', NotificationActionController::class)
        ->whereUuid('notification')
        ->name('notifications.open');
});

foreach (['admin', 'student', 'applicant'] as $panelId) {
    Route::get("/{$panelId}/account-security", LegacyAccountSecurityRedirectController::class)
        ->defaults('panelId', $panelId)
        ->name("legacy.{$panelId}.account-security");
}

Route::get('/academic-calendar-panel', AcademicCalendarPanelController::class)
    ->middleware($protectedRouteMiddleware)
    ->name('academic-calendar.panel');

Route::post('/session/continue', [SessionActivityController::class, 'continue'])
    ->middleware(['auth', EnforceCanonicalSessionPolicy::class])
    ->name('session.continue');
Route::post('/session/expire', [SessionActivityController::class, 'expire'])
    ->middleware('throttle:30,1')
    ->name('session.expire');

Route::get('/outputs/cor/{enrollment}', CorPrintController::class)
    ->middleware([...$protectedRouteMiddleware, NoStoreSensitiveOutput::class, 'throttle:60,1'])
    ->name('cor.print');

Route::middleware([...$protectedRouteMiddleware, NoStoreSensitiveOutput::class, 'throttle:60,1'])->group(function (): void {
    Route::get(
        '/outputs/applications/{application}/acknowledgment/{version}',
        AdmissionApplicationAcknowledgmentController::class,
    )->name('admissions.application.acknowledgment');
    Route::get('/admissions/evidence/{evidence}', AdmissionEvidenceDownloadController::class)
        ->name('admissions.evidence.download');
    Route::get('/admissions/evidence/{evidence}/view', AdmissionEvidenceDownloadController::class)
        ->name('admissions.evidence.view');
    Route::get('/outputs/finance/statement/{assessment}', FinanceStatementController::class)
        ->name('finance.statement');
    Route::get('/outputs/finance/payment-acknowledgement/{payment}', PaymentAcknowledgementController::class)
        ->name('finance.payments.acknowledgement');
    Route::get('/finance/payment-evidence/{evidence}', PaymentEvidenceDownloadController::class)
        ->name('finance.payment-evidence.download');
    Route::get('/finance/payment-evidence/{evidence}/view', PaymentEvidenceDownloadController::class)
        ->name('finance.payment-evidence.view');
    Route::get('/finance/promissory-notes/{financialAccommodation}/evidence', PromissoryNoteEvidenceController::class)
        ->name('finance.promissory-note-evidence.download');
    Route::get('/finance/promissory-notes/{financialAccommodation}/evidence/view', PromissoryNoteEvidenceController::class)
        ->name('finance.promissory-note-evidence.view');
    Route::get('/finance/exports/{export}', FinanceExportDownloadController::class)
        ->name('finance.exports.download');
    Route::get('/outputs/schedules/faculty', FacultySchedulePrintController::class)
        ->name('faculty.schedule.print');
    Route::get('/outputs/schedules/student', StudentSchedulePrintController::class)
        ->name('student.schedule.print');
    Route::get('/outputs/schedules/timetable/{version}', TimetableVersionPrintController::class)
        ->name('timetable.version.print');
    Route::get('/outputs/schedules/timetable-draft/{run}', TimetableDraftPrintController::class)
        ->name('timetable.draft.print');
    Route::get('/outputs/grade-rosters/{roster}/print', [GradeRosterOutputController::class, 'print'])
        ->name('grade-rosters.print');
    Route::get('/outputs/grade-rosters/{roster}/csv', [GradeRosterOutputController::class, 'csv'])
        ->name('grade-rosters.csv');
    Route::get('/outputs/grade-rosters/{roster}/grade-sheet', [GradeRosterOutputController::class, 'gradeSheet'])
        ->name('grade-rosters.grade-sheet');
    Route::get('/outputs/academics/unofficial-record/{student}', UnofficialStudentRecordController::class)
        ->name('student-academics.unofficial-record');
    Route::get('/outputs/academics/certificate-of-grades/{student}/{term}', CertificateOfGradesController::class)
        ->name('student-academics.certificate-of-grades');
    Route::get('/outputs/academics/transcript/{transcriptRequest}', TranscriptPreviewController::class)
        ->name('transcripts.preview');
    Route::get('/outputs/academics/transcript-snapshots/{snapshot}', TranscriptSnapshotController::class)
        ->name('transcript-snapshots.show');
});
