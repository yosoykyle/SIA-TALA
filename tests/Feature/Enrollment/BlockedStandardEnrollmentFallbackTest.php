<?php

namespace Tests\Feature\Enrollment;

use App\Actions\Calendar\ActivateTermCalendarPackage;
use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Actions\Enrollment\SwitchBlockedStandardEnrollmentToAdvised;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\PublishFeePlan;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseComponent;
use App\Models\CourseRequirement;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BlockedStandardEnrollmentFallbackTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'student',
            User::StaffRoleRegistrar,
            User::StaffRoleAccounting,
            User::StaffRoleFaculty,
        ] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function unmet_prerequisite_in_standard_block_reports_unresolved_blocker_and_allows_advised_fallback(): void
    {
        $fixture = $this->blockedPrerequisiteFixture(withPublishedFeePlan: true);
        $retry = app(RetryStandardRegistrationPreparation::class);

        $blocker = $retry->blocker($fixture['case']);

        $this->assertNotNull($blocker);
        $this->assertFalse($blocker['resolved']);
        $this->assertStringContainsString('SEF101', $blocker['reason']);
        $this->assertTrue($retry->canSwitchToAdvised($fixture['case']));

        Livewire::actingAs($fixture['registrar'])
            ->test(ViewEnrollment::class, ['record' => $fixture['case']->id])
            ->assertSee('Subjects were not prepared automatically')
            ->assertDontSee('The earlier blocker looks cleared')
            ->assertSee('SEF101')
            ->assertActionVisible('switchToAdvisedSubjects')
            ->assertActionVisible('retryAutomaticPreparation');
    }

    #[Test]
    public function missing_fee_plan_keeps_standard_case_waiting_without_advised_switch(): void
    {
        $fixture = $this->blockedPrerequisiteFixture(withPublishedFeePlan: false);
        $retry = app(RetryStandardRegistrationPreparation::class);

        $this->assertSame([
            'reason' => RetryStandardRegistrationPreparation::MissingFeePlanReason,
            'resolved' => false,
        ], $retry->blocker($fixture['case']));
        $this->assertFalse($retry->canSwitchToAdvised($fixture['case']));

        Livewire::actingAs($fixture['registrar'])
            ->test(ViewEnrollment::class, ['record' => $fixture['case']->id])
            ->assertSee(RetryStandardRegistrationPreparation::MissingFeePlanReason)
            ->assertActionHidden('switchToAdvisedSubjects');
    }

    #[Test]
    public function registrar_can_switch_blocked_standard_case_to_advised_and_see_eligible_suggestions(): void
    {
        $fixture = $this->blockedPrerequisiteFixture(withPublishedFeePlan: true);

        Livewire::actingAs($fixture['registrar'])
            ->test(ViewEnrollment::class, ['record' => $fixture['case']->id])
            ->callAction('switchToAdvisedSubjects')
            ->assertHasNoActionErrors()
            ->assertNotified('Switched to individually advised subjects');

        $switched = $fixture['case']->fresh();
        $this->assertSame(Enrollment::SelectionIndividuallyAdvised, $switched->selection_basis);
        $this->assertDatabaseHas('registration_case_events', [
            'enrollment_id' => $switched->id,
            'event_type' => SwitchBlockedStandardEnrollmentToAdvised::EventType,
            'actor_id' => $fixture['registrar']->id,
        ]);

        Livewire::actingAs($fixture['registrar'])
            ->test(ViewEnrollment::class, ['record' => $switched->id])
            ->assertSee('Suggested subjects')
            ->assertSee('ELEC101')
            ->assertSee('Not included')
            ->assertSee('CAP101')
            ->assertSee('Prerequisite not met')
            ->assertActionVisible('approveSuggestedSubjects');
    }

    #[Test]
    public function non_registrar_cannot_switch_blocked_standard_enrollment_to_advised(): void
    {
        $fixture = $this->blockedPrerequisiteFixture(withPublishedFeePlan: true);
        $action = app(SwitchBlockedStandardEnrollmentToAdvised::class);

        foreach ([User::StaffRoleAccounting, User::StaffRoleFaculty] as $role) {
            $actor = $this->staff($role);

            try {
                $action->execute($fixture['case'], $actor, (int) $fixture['case']->lock_version);
                $this->fail("{$role} must not be allowed to switch a blocked enrollment to advised subjects.");
            } catch (AuthorizationException) {
                $this->assertSame(Enrollment::SelectionStandardCurriculum, $fixture['case']->fresh()->selection_basis);
                $this->assertSame(0, RegistrationCaseEvent::query()
                    ->where('enrollment_id', $fixture['case']->id)
                    ->where('event_type', SwitchBlockedStandardEnrollmentToAdvised::EventType)
                    ->count());
            }
        }
    }

    /** @return array{registrar: User, accounting: User, term: Term, case: Enrollment} */
    private function blockedPrerequisiteFixture(bool $withPublishedFeePlan): array
    {
        $registrar = $this->staff(User::StaffRoleRegistrar);
        $accounting = $this->staff(User::StaffRoleAccounting);
        $faculty = $this->staff(User::StaffRoleFaculty);

        $academicYear = AcademicYear::factory()->create([
            'starts_on' => now()->subMonth()->toDateString(),
            'ends_on' => now()->addMonths(6)->toDateString(),
        ]);

        $term = Term::factory()->create([
            'academic_year_id' => $academicYear->id,
            'type' => Term::TypeFirstSemester,
            'state' => Term::StateActive,
            'starts_on' => now()->subWeek()->toDateString(),
            'ends_on' => now()->addMonths(4)->toDateString(),
        ]);

        $package = TermCalendarPackage::factory()->create([
            'term_id' => $term->id,
            'administrative_starts_on' => $term->starts_on->toDateString(),
            'administrative_ends_on' => $term->ends_on->toDateString(),
            'classes_start_on' => $term->starts_on->toDateString(),
            'classes_end_on' => $term->ends_on->toDateString(),
        ]);
        $package->windows()->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDays(2)->toDateString(),
            'closes_on' => now()->addWeeks(2)->toDateString(),
        ]);
        $package->teachingGridRows()->create([
            'day_of_week' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '17:00:00',
            'breaks' => [],
        ]);
        app(ActivateTermCalendarPackage::class)->execute($package, $registrar);

        $program = Program::factory()->create();
        $curriculum = CurriculumVersion::factory()->create([
            'program_id' => $program->id,
            'state' => CurriculumVersion::StateActive,
        ]);

        $missingPrereqCourse = Course::factory()->create(['code' => 'SEF101']);

        $eligibleCourse = Course::factory()->create(['code' => 'ELEC101']);
        $eligibleSpec = CourseSpecification::factory()->create([
            'course_id' => $eligibleCourse->id,
            'title' => 'Elective Foundations',
            'credit_units' => 3,
        ]);
        $eligibleComponent = CourseComponent::factory()->create([
            'course_specification_id' => $eligibleSpec->id,
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3,
        ]);
        $eligibleEntry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $eligibleSpec->id,
            'year_level' => 'Third Year',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
            'sequence' => 1,
        ]);

        $blockedCourse = Course::factory()->create(['code' => 'CAP101']);
        $blockedSpec = CourseSpecification::factory()->create([
            'course_id' => $blockedCourse->id,
            'title' => 'Capstone Project 1',
            'credit_units' => 3,
        ]);
        $blockedComponent = CourseComponent::factory()->create([
            'course_specification_id' => $blockedSpec->id,
            'component_type' => CourseComponent::TypeLecture,
            'weekly_contact_hours' => 3,
        ]);
        CourseRequirement::factory()->create([
            'course_specification_id' => $blockedSpec->id,
            'rule_type' => CourseRequirement::TypePrerequisite,
            'related_course_id' => $missingPrereqCourse->id,
            'state' => CourseRequirement::StateActive,
        ]);
        $blockedEntry = CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'course_specification_id' => $blockedSpec->id,
            'year_level' => 'Third Year',
            'term_label' => 'First Semester',
            'term_type' => Term::TypeFirstSemester,
            'sequence' => 2,
        ]);

        $cohort = TermCohort::factory()->create([
            'term_id' => $term->id,
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'year_level' => 3,
            'state' => 'Confirmed',
        ]);

        $run = ScheduleGenerationRun::query()->create([
            'term_id' => $term->id,
            'status' => ScheduleGenerationRun::StatusPublished,
            'requested_by' => $registrar->id,
            'input_snapshot' => [],
            'input_hash' => hash('sha256', 'fallback-'.uniqid()),
            'solver_version' => 'test',
            'published_by' => $registrar->id,
            'published_at' => now(),
            'publication_version' => 1,
        ]);
        $timetable = PublishedTimetableVersion::query()->create([
            'term_id' => $term->id,
            'schedule_run_id' => $run->id,
            'version' => 1,
            'state' => PublishedTimetableVersion::StatePublished,
            'authority_reference' => 'SYN-TT-FALLBACK',
            'publication_reason' => 'Blocked standard fallback test.',
            'source_versions' => [],
            'impact_summary' => [],
            'content_hash' => hash('sha256', 'fallback-tt-'.uniqid()),
            'published_by' => $registrar->id,
            'published_at' => now(),
        ]);
        $room = Room::factory()->create(['capacity' => 40]);

        foreach ([
            [$eligibleEntry, $eligibleSpec, $eligibleComponent, '08:00:00', '11:00:00'],
            [$blockedEntry, $blockedSpec, $blockedComponent, '13:00:00', '16:00:00'],
        ] as $index => [$entry, $spec, $component, $startsAt, $endsAt]) {
            $offering = TermOffering::factory()->create([
                'term_id' => $term->id,
                'curriculum_entry_id' => $entry->id,
                'state' => TermOffering::StateScheduled,
                'category' => TermOffering::CategoryRegular,
            ]);
            $section = Section::factory()->create([
                'term_offering_id' => $offering->id,
                'state' => Section::StateOpen,
                'capacity' => 40,
            ]);
            $section->cohorts()->attach($cohort->id, ['expected_count' => 30]);
            $deliveryGroup = SectionDeliveryGroup::factory()->create([
                'section_id' => $section->id,
            ]);
            $demand = SchedulingDemand::factory()->create([
                'term_offering_id' => $offering->id,
                'section_delivery_group_id' => $deliveryGroup->id,
                'course_component_id' => $component->id,
            ]);

            PublishedTimetableMeeting::factory()->create([
                'published_timetable_version_id' => $timetable->id,
                'section_id' => $section->id,
                'scheduling_demand_id' => $demand->id,
                'faculty_user_id' => $faculty->id,
                'room_id' => $room->id,
                'meeting_sequence' => $index + 1,
                'day_of_week' => 1,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);
        }

        if ($withPublishedFeePlan) {
            $charges = [['code' => 'TUITION', 'label' => 'Tuition Fee', 'amount' => '1000.00']];
            $obligations = [[
                'code' => 'TUITION',
                'label' => 'Tuition Fee',
                'purpose' => 'Enrollment',
                'amount' => '1000.00',
                'due_at' => now()->addDay()->toDateTimeString(),
                'required_for_enrollment' => true,
            ]];
            $plan = app(CreateFeePlanDraft::class)->execute($program, $term, $charges, $accounting, obligations: $obligations);
            app(PublishFeePlan::class)->execute(
                $plan,
                $accounting,
                'SYN-FP-FALLBACK',
                CarbonImmutable::parse('2026-08-01', config('app.timezone')),
                'SYN-ZERO-AUTH',
            );
        }

        $student = StudentProfile::factory()->create([
            'program_id' => $program->id,
            'curriculum_version_id' => $curriculum->id,
            'entry_academic_year_id' => $term->academic_year_id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
        ]);
        $student->user->assignRole('student');

        $case = Enrollment::query()->create([
            'credential_user_id' => $student->user_id,
            'student_profile_id' => $student->id,
            'term_id' => $term->id,
            'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_review',
            'started_by' => $registrar->id,
            'start_method' => Enrollment::StartRegistrarAssisted,
            'started_at' => now(),
            'status_reason' => 'Released academic results do not yet satisfy the required prerequisite or corequisite: SEF101.',
        ]);

        return compact('registrar', 'accounting', 'term', 'case');
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['fallback-test-code']);

        return $user;
    }
}
