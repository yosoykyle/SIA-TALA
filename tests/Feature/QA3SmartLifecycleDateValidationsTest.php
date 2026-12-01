<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Admissions\AdmissionCycleReadinessService;
use App\Actions\Admissions\ChangeAdmissionCycle;
use App\Actions\Calendar\TermCalendarPackageReadinessService;
use App\Actions\Grades\AmendIncDeadline;
use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Scheduling\RecordFacultyAvailabilityDeadline;
use App\Actions\StudentProfiles\OnboardExistingStudent;
use App\Actions\StudentProfiles\OngoingStudentSpreadsheetImportService;
use App\Actions\StudentProfiles\RecordStudentProfileCorrection;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermOverview;
use App\Filament\Resources\AcademicYears\Pages\EditAcademicYear;
use App\Filament\Resources\AdmissionCycles\Pages\CreateAdmissionCycle;
use App\Filament\Resources\AdmissionCycles\Pages\EditAdmissionCycle;
use App\Filament\Resources\AdmissionCycles\Pages\ViewAdmissionCycle;
use App\Filament\Resources\Terms\Pages\CreateTerm;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\Program;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\TermTeachingGridRow;
use App\Models\User;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class QA3SmartLifecycleDateValidationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $manageSetup = Permission::findOrCreate('manage-admission-setup', 'web');
        $manageSchedules = Permission::findOrCreate('manage-schedules', 'web');

        Role::findOrCreate(User::StaffRoleRegistrar, 'web')->syncPermissions([$manageSetup, $manageSchedules]);
        Role::findOrCreate(User::StaffRoleAccounting, 'web');
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        Role::findOrCreate('student', 'web');
        Role::findOrCreate('applicant', 'web');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_display_date_respects_asia_manila_day_before_eight_am_pht(): void
    {
        Mail::fake();
        // 2026-12-03 01:00:00 Asia/Manila is still 2026-12-02 17:00:00 UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'Asia/Manila'));

        $this->assertSame('2026-12-03', DisplayDate::todayString());

        $registrar = $this->staff(User::StaffRoleRegistrar);
        $profile = StudentProfile::factory()->create(['lifecycle_status' => StudentProfile::LifecycleActive]);
        $profile->user->assignRole('student');

        // Profile correction accepts today in Manila (2026-12-03) and rejects tomorrow (2026-12-04).
        $event = app(RecordStudentProfileCorrection::class)->execute(
            $profile,
            ['birth_date' => '2026-12-03'],
            $registrar,
            'Timezone verification correction.',
        );
        $this->assertSame('2026-12-03', $event->after_snapshot['birth_date']);

        try {
            app(RecordStudentProfileCorrection::class)->execute(
                $profile->fresh(),
                ['birth_date' => '2026-12-04'],
                $registrar,
                'Future birth date check.',
            );
            $this->fail('Future birth date in Asia/Manila must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('birth_date', $exception->errors());
        }

        // Enrollment window notification command checks Asia/Manila today (2026-12-03), not UTC (2026-12-02).
        $term = $this->alignedTerm('2026-11-01', '2027-03-31', Term::StateActive);
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => '2026-12-03',
            'closes_on' => '2026-12-10',
        ]);

        $exitCode = Artisan::call('enrollment:dispatch-window-notifications');
        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('operational_events', [
            'user_id' => $profile->user_id,
            'related_record_type' => StudentProfile::class,
            'related_record_id' => $profile->id,
        ]);
    }

    public function test_academic_year_and_term_forms_enforce_lifecycle_and_parity_rules(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $year = AcademicYear::factory()->create([
            'label' => '2031-2032',
            'starts_on' => '2031-08-01',
            'ends_on' => '2032-05-31',
            'state' => AcademicYear::StateActive,
            'is_operational' => true,
        ]);

        // Editing an operational AY end date into the past is blocked.
        Livewire::actingAs($registrar)
            ->test(EditAcademicYear::class, ['record' => $year->id])
            ->fillForm(['ends_on' => '2026-01-01'])
            ->call('save')
            ->assertHasFormErrors(['ends_on']);

        // TermOverview edit AY also blocks moving operational AY ends_on into the past.
        Livewire::actingAs($registrar)
            ->test(TermOverview::class)
            ->callAction(TestAction::make('editAcademicYear')->table($year), data: [
                'label' => '2031-2032',
                'starts_on' => '2031-08-01',
                'ends_on' => '2026-01-01',
                'state' => AcademicYear::StateActive,
            ])
            ->assertHasActionErrors(['ends_on']);

        // Archived/historical AY permits historical past end date on EditAcademicYear.
        $historical = AcademicYear::factory()->create([
            'label' => '2020-2021',
            'starts_on' => '2020-08-01',
            'ends_on' => '2021-05-31',
            'state' => AcademicYear::StateArchived,
            'is_operational' => false,
        ]);
        Livewire::actingAs($registrar)
            ->test(EditAcademicYear::class, ['record' => $historical->id])
            ->fillForm(['ends_on' => '2021-06-01'])
            ->call('save')
            ->assertHasNoFormErrors();

        // TermForm enforces minimum duration & sibling overlap parity with TermPlanningWorkbench.
        $first = Term::factory()->for($year)->create([
            'type' => Term::TypeFirstSemester,
            'label' => 'First Semester',
            'starts_on' => '2031-08-01',
            'ends_on' => '2031-12-15',
        ]);

        Livewire::actingAs($registrar)
            ->test(CreateTerm::class)
            ->fillForm([
                'academic_year_id' => $year->id,
                'type' => Term::TypeSecondSemester,
                'starts_on' => '2032-01-10',
                'ends_on' => '2032-01-12', // < 7 days for regular semester
            ])
            ->call('create')
            ->assertHasFormErrors(['ends_on']);

        Livewire::actingAs($registrar)
            ->test(CreateTerm::class)
            ->fillForm([
                'academic_year_id' => $year->id,
                'type' => Term::TypeSecondSemester,
                'starts_on' => $first->starts_on->toDateString(),
                'ends_on' => '2032-04-30', // overlaps First Semester
            ])
            ->call('create')
            ->assertHasFormErrors(['ends_on']);
    }

    public function test_term_calendar_preserves_authority_and_enforces_bounds_and_windows_rules(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $year = AcademicYear::factory()->create([
            'label' => '2028-2029',
            'starts_on' => '2028-07-01',
            'ends_on' => '2029-06-30',
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($year)->create([
            'type' => Term::TypeFirstSemester,
            'starts_on' => '2028-08-01',
            'ends_on' => '2028-12-20',
            'state' => Term::StateActive,
        ]);

        $activePackage = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'version' => 1,
            'authority_reference' => 'PRESERVED-AUTH-REF-2028',
            'authority_date' => '2028-06-15',
            'administrative_starts_on' => '2028-08-01',
            'administrative_ends_on' => '2028-12-20',
            'classes_start_on' => '2028-08-10',
            'classes_end_on' => '2028-12-10',
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($activePackage, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => '2028-07-15', // pre-term inside AY
            'closes_on' => '2028-08-05',
        ]);
        TermTeachingGridRow::factory()->for($activePackage, 'package')->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);

        // Re-activating via saveAndActivateCalendar preserves existing authority_reference and authority_date.
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->mountAction('saveAndActivateCalendar')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $successor = $term->calendarPackages()->where('state', TermCalendarPackage::StateActive)->latest('version')->firstOrFail();
        $this->assertSame('PRESERVED-AUTH-REF-2028', $successor->authority_reference);
        $this->assertSame('2028-06-15', $successor->authority_date?->toDateString());

        // UI rejects classes outside administrative term dates.
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->callAction('saveAndActivateCalendar', data: [
                'draft_package_id' => $successor->id,
                'draft_token' => $successor->concurrencyToken(),
                'administrative_starts_on' => '2028-08-01',
                'administrative_ends_on' => '2028-12-20',
                'classes_start_on' => '2028-07-25', // before admin start
                'classes_end_on' => '2028-12-10',
                'teaching_grid_rows' => [
                    ['day_of_week' => 1, 'starts_at' => '08:00', 'ends_at' => '17:00'],
                ],
            ])
            ->assertHasActionErrors(['classes_start_on']);

        // addOperationalDates enforces >= today on new windows, LateEnrollment >= Enrollment, GradeEntry >= classes_start_on, and exempts unchanged active opens_on.
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->mountAction('addOperationalDates')
            ->setActionData([
                'windows' => [
                    ['window_type' => TermCalendarWindow::TypeEnrollment, 'opens_on' => '2026-01-01', 'closes_on' => '2028-08-05'],
                ],
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['windows.0.opens_on']);

        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->mountAction('addOperationalDates')
            ->setActionData([
                'windows' => [
                    ['window_type' => TermCalendarWindow::TypeEnrollment, 'opens_on' => '2028-07-20', 'closes_on' => '2028-08-05'],
                    ['window_type' => TermCalendarWindow::TypeLateEnrollment, 'opens_on' => '2028-07-10', 'closes_on' => '2028-08-04'],
                ],
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['windows.1.opens_on', 'windows.1.closes_on']);

        // Readiness service rejects Enrollment before AY, GradeEntry closing before classes_start_on, and LateEnrollment < Enrollment.
        $badDraft = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateDraft,
            'version' => 3,
            'administrative_starts_on' => '2028-08-01',
            'administrative_ends_on' => '2028-12-20',
            'classes_start_on' => '2028-08-10',
            'classes_end_on' => '2028-12-10',
        ]);
        TermTeachingGridRow::factory()->for($badDraft, 'package')->create([
            'day_of_week' => 1, 'starts_at' => '08:00:00', 'ends_at' => '17:00:00', 'breaks' => [],
        ]);
        TermCalendarWindow::factory()->for($badDraft, 'package')->create([
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => '2028-08-01',
            'closes_on' => '2028-08-05', // before classes_start_on
        ]);

        $readiness = app(TermCalendarPackageReadinessService::class)->for($badDraft);
        $this->assertFalse($readiness['ready']);
        $this->assertContains('grade_entry_before_classes_start', collect($readiness['blockers'])->pluck('code')->all());

        // Past faculty availability deadline is rejected server-side.
        try {
            app(RecordFacultyAvailabilityDeadline::class)->execute(
                $term,
                $registrar,
                DisplayDate::today()->subDays(2)->format('Y-m-d 17:00:00'),
                null,
                null,
                0,
            );
            $this->fail('Past faculty availability deadline must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('due_at', $exception->errors());
        }
    }

    public function test_term_calendar_allows_unchanged_started_window_when_editing_existing_active_window(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $year = AcademicYear::factory()->create([
            'label' => '2026-2027 · ACTIVE',
            'starts_on' => now()->subMonths(2)->toDateString(),
            'ends_on' => now()->addMonths(8)->toDateString(),
            'state' => AcademicYear::StateActive,
        ]);
        $term = Term::factory()->for($year)->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
            'state' => Term::StateActive,
        ]);
        $activePackage = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'version' => 1,
            'administrative_starts_on' => now()->subMonth()->toDateString(),
            'administrative_ends_on' => now()->addMonths(4)->toDateString(),
            'classes_start_on' => now()->subWeeks(2)->toDateString(),
            'classes_end_on' => now()->addMonths(3)->toDateString(),
            'activated_at' => now()->subWeeks(2),
        ]);
        TermTeachingGridRow::factory()->for($activePackage, 'package')->create([
            'day_of_week' => 1, 'starts_at' => '08:00:00', 'ends_at' => '17:00:00', 'breaks' => [],
        ]);
        TermCalendarWindow::factory()->for($activePackage, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subWeeks(3)->toDateString(), // already started in past
            'closes_on' => now()->addDays(5)->toDateString(),
        ]);

        // Unchanged already-started opens_on succeeds when updating closes_on into today/future.
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->mountAction('addOperationalDates')
            ->setActionData([
                'windows' => [
                    [
                        'window_type' => TermCalendarWindow::TypeEnrollment,
                        'opens_on' => now()->subWeeks(3)->toDateString(),
                        'closes_on' => now()->addDays(10)->toDateString(),
                    ],
                ],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // Modifying closes_on into the past is blocked.
        Livewire::actingAs($registrar)
            ->test(TermCalendar::class, ['termId' => $term->id, 'viewTab' => 'overview'])
            ->mountAction('addOperationalDates')
            ->setActionData([
                'windows' => [
                    [
                        'window_type' => TermCalendarWindow::TypeEnrollment,
                        'opens_on' => now()->subWeeks(3)->toDateString(),
                        'closes_on' => now()->subDay()->toDateString(),
                    ],
                ],
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['windows.0.closes_on']);
    }

    public function test_admission_cycle_lifecycle_cutoff_and_past_deadline_guards(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $term = $this->alignedTerm(now()->startOfMonth()->toDateString(), now()->addMonths(5)->toDateString(), Term::StateActive);

        // Creating a cycle with past dates fails.
        $this->actingAs($registrar);
        Livewire::actingAs($registrar)
            ->test(CreateAdmissionCycle::class)
            ->fillForm([
                'term_id' => $term->id,
                'label' => 'Past Draft Cycle',
                'code' => 'PAST-CYCLE-1',
                'opens_at' => now()->subDays(2)->format('Y-m-d H:i:s'),
                'closes_at' => now()->addDays(10)->format('Y-m-d H:i:s'),
                'correction_closes_at' => now()->addDays(12)->format('Y-m-d H:i:s'),
                'requirements_due_at' => now()->addDays(15)->format('Y-m-d H:i:s'),
                'payment_due_at' => now()->addDays(18)->format('Y-m-d H:i:s'),
                'period_ends_at' => now()->addDays(25)->format('Y-m-d H:i:s'),
            ])
            ->call('create')
            ->assertHasFormErrors(['opens_at']);

        // Draft edit blocks past closes_at.
        $draftCycle = AdmissionCycle::factory()->for($term)->create([
            'state' => AdmissionCycle::StateDraft,
            'opens_at' => now()->addDays(2),
            'closes_at' => now()->addDays(8),
            'correction_closes_at' => now()->addDays(10),
            'requirements_due_at' => now()->addDays(15),
            'payment_due_at' => now()->addDays(18),
            'period_ends_at' => now()->addDays(25),
        ]);

        Livewire::actingAs($registrar)
            ->test(EditAdmissionCycle::class, ['record' => $draftCycle->id])
            ->fillForm(['closes_at' => now()->subDays(2)->format('Y-m-d H:i:s')])
            ->call('save')
            ->assertHasFormErrors(['closes_at']);

        $publishedCycle = AdmissionCycle::factory()->published()->for($term)->create([
            'opens_at' => now()->subDays(5),
            'closes_at' => now()->addDays(5),
            'correction_closes_at' => now()->addDays(10),
            'requirements_due_at' => now()->addDays(15),
            'payment_due_at' => now()->addDays(18),
            'period_ends_at' => now()->addDays(25),
        ]);

        Livewire::actingAs($registrar)
            ->test(ViewAdmissionCycle::class, ['record' => $publishedCycle->id])
            ->callAction('extend', data: [
                'closes_at' => CarbonImmutable::instance($publishedCycle->period_ends_at)->addDay()->format('Y-m-d H:i:s'),
                'reason' => 'Cannot extend past cutoff.',
                'authority_reference' => 'MEMO-UI-EXT',
            ])
            ->assertHasActionErrors(['closes_at']);

        // Readiness catches out-of-order post-admission deadlines relative to closes_at / period_ends_at.
        $misorderedDraft = AdmissionCycle::factory()->for($term)->create([
            'state' => AdmissionCycle::StateDraft,
            'opens_at' => now()->addDay(),
            'closes_at' => now()->addDays(10),
            'correction_closes_at' => now()->addDays(12),
            'requirements_due_at' => now()->addDays(5), // before closes_at
            'payment_due_at' => now()->addDays(15),
            'period_ends_at' => now()->addDays(20),
        ]);
        $cycleReadiness = app(AdmissionCycleReadinessService::class)->for($misorderedDraft);
        $this->assertFalse($cycleReadiness['ready']);
        $this->assertContains('post_admission_deadlines_order', collect($cycleReadiness['blockers'])->pluck('code')->all());

        // ChangeAdmissionCycle blocks extending closes_at past period_ends_at.
        try {
            app(ChangeAdmissionCycle::class)->extend(
                $publishedCycle,
                $registrar,
                CarbonImmutable::instance($publishedCycle->period_ends_at)->addDay(),
                'Attempt extend past cutoff.',
                'MEMO-EXT-FAIL',
                CarbonImmutable::instance($publishedCycle->period_ends_at)->addDays(2),
            );
            $this->fail('Extending closes_at past period_ends_at must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('closes_at', $exception->errors());
        }

        // extendCorrectionBoundary rejects <= now() when old boundary already elapsed.
        $elapsedBoundaryCycle = AdmissionCycle::factory()->published()->for($term)->create([
            'opens_at' => now()->subDays(10),
            'closes_at' => now()->subDays(5),
            'correction_closes_at' => now()->subDays(3),
            'period_ends_at' => now()->addDays(20),
        ]);
        try {
            app(ChangeAdmissionCycle::class)->extendCorrectionBoundary(
                $elapsedBoundaryCycle,
                $registrar,
                CarbonImmutable::now()->subDay(),
                'Cannot set to past day.',
                'MEMO-CORR-PAST',
            );
            $this->fail('extendCorrectionBoundary must require future timestamp.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('correction_closes_at', $exception->errors());
        }

        // setDeadlines enforces deadlines >= closes_at AND blocks moving period_ends_at/requirements_due_at into past while unfinished/admitted applications exist.
        $activeApp = AdmissionApplication::factory()->for($publishedCycle, 'admissionCycle')->create([
            'term_id' => $term->id,
            'application_state' => AdmissionApplication::StateAdmitted,
        ]);

        try {
            app(ChangeAdmissionCycle::class)->setDeadlines(
                $publishedCycle,
                $registrar,
                CarbonImmutable::instance($publishedCycle->closes_at)->subHour(),
                CarbonImmutable::instance($publishedCycle->payment_due_at),
                CarbonImmutable::instance($publishedCycle->period_ends_at),
                'Before public closing check.',
                'MEMO-DL-ORDER',
            );
            $this->fail('setDeadlines must enforce requirements_due_at >= closes_at.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('requirements_due_at', $exception->errors());
        }

        try {
            app(ChangeAdmissionCycle::class)->setDeadlines(
                $publishedCycle,
                $registrar,
                CarbonImmutable::now()->subHour(),
                CarbonImmutable::instance($publishedCycle->payment_due_at),
                CarbonImmutable::instance($publishedCycle->period_ends_at),
                'Moving papers deadline to past.',
                'MEMO-DL-EXP-REQ',
            );
            $this->fail('setDeadlines must block past requirements_due_at while admitted applicant awaits clearance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('requirements_due_at', $exception->errors());
        }

        $requirements = AdmissionRequirementSet::factory()->published()->for($publishedCycle)->create(['application_path' => $activeApp->application_path]);
        $submission = ApplicationSubmissionVersion::factory()->for($activeApp, 'application')->for($requirements, 'requirementSet')->create(['submitted_by' => $activeApp->user_id]);
        $activeApp->update(['current_submission_version_id' => $submission->id]);
        AdmissionDecision::factory()->admitted()->for($activeApp, 'application')->create([
            'application_submission_version_id' => $submission->id,
            'decided_by' => $registrar->id,
        ]);

        RegistrarEnrollmentClearance::factory()->forAdmittedApplication($activeApp->fresh())->create([
            'result' => RegistrarEnrollmentClearance::ResultCleared,
            'external_checks_confirmed' => true,
            'recorded_by' => $registrar->id,
        ]);

        try {
            app(ChangeAdmissionCycle::class)->setDeadlines(
                $publishedCycle,
                $registrar,
                CarbonImmutable::instance($publishedCycle->requirements_due_at),
                CarbonImmutable::now()->subHour(),
                CarbonImmutable::instance($publishedCycle->period_ends_at),
                'Moving payment deadline to past.',
                'MEMO-DL-EXP-PAY',
            );
            $this->fail('setDeadlines must block past payment_due_at while cleared applicant awaits payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_due_at', $exception->errors());
        }
    }

    public function test_grading_and_onboarding_forbid_past_deadlines_and_future_birth_dates(): void
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $term = $this->alignedTerm(now()->startOfMonth()->toDateString(), now()->addMonths(4)->toDateString(), Term::StateActive);
        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = CourseSpecification::factory()->create();
        $entry = CurriculumEntry::factory()->for($curriculum)->for($course, 'courseSpecification')->create();
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);

        $roster = GradeRoster::factory()->create([
            'term_offering_id' => $offering->id,
            'faculty_user_id' => $faculty->id,
            'state' => GradeRoster::StateReturned,
        ]);

        // Past closes_at in AuthorizeLateGradeEncoding is blocked.
        try {
            app(AuthorizeLateGradeEncoding::class)->execute(
                $roster,
                'final',
                now()->subDays(2),
                now()->subHour(),
                'Late authorization window closed already.',
                $registrar,
            );
            $this->fail('AuthorizeLateGradeEncoding must reject past closesAt.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot be in the past', $exception->getMessage());
        }

        // Past INC deadline in AmendIncDeadline is blocked.
        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id]);
        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $studentProfile->id,
            'credential_user_id' => $studentUser->id,
            'term_id' => $term->id,
        ]);
        $courseEnrollment = CourseEnrollment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
        ]);
        $row = GradeRosterRow::factory()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
            'current_outcome_category' => GradeRosterRow::CategoryIncomplete,
            'current_outcome_code' => 'INC',
        ]);
        $incEvent = GradeOutcomeEvent::factory()->create([
            'grade_roster_row_id' => $row->id,
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => 'INC',
            'new_category' => GradeRosterRow::CategoryIncomplete,
            'source_term_ends_on' => $term->ends_on,
            'deadline' => now()->addMonths(6)->toDateString(),
            'recorded_by' => $registrar->id,
            'released_at' => now(),
        ]);

        try {
            app(AmendIncDeadline::class)->execute(
                $incEvent,
                now()->subDay(),
                'Trying to move INC deadline into the past.',
                $registrar,
            );
            $this->fail('AmendIncDeadline must reject past newDeadline.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot be set in the past', $exception->getMessage());
        }

        // OnboardExistingStudent rejects future birth_date.
        try {
            app(OnboardExistingStudent::class)->execute([
                'first_name' => 'Future',
                'last_name' => 'Learner',
                'email' => 'future.birth+'.uniqid().'@example.test',
                'program_id' => $program->id,
                'birth_date' => DisplayDate::today()->addDay()->toDateString(),
            ], $registrar);
            $this->fail('OnboardExistingStudent must reject future birth_date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('birth_date', $exception->errors());
        }

        // OngoingStudentSpreadsheetImportService rejects future birth_date.
        $preview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview([[
            'student_number' => 'SIA-2026-9991',
            'first_name' => 'Future',
            'middle_name' => null,
            'last_name' => 'Learner',
            'email' => 'import.future+'.uniqid().'@example.test',
            'program_code' => $program->code,
            'birth_date' => DisplayDate::today()->addDay()->toDateString(),
            'standing' => StudentProfile::StandingRegular,
        ]]);

        $this->assertGreaterThan(0, $preview['summary']['blocked_count']);
        $this->assertStringContainsString('Invalid birth date', json_encode($preview['rows'][0]['errors'] ?? []));
    }

    private function alignedTerm(string $startsOn, string $endsOn, string $state): Term
    {
        $academicYear = AcademicYear::factory()->create([
            'label' => 'AY '.substr($startsOn, 0, 4).'-'.substr($endsOn, 0, 4).' · '.uniqid(),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'state' => AcademicYear::StateActive,
        ]);

        return Term::factory()->for($academicYear)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'state' => $state,
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('base32secret3232');
        $user->acknowledgeRecoveryCodeStorage();

        return $user;
    }
}
