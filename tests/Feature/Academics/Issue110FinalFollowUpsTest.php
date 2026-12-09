<?php

namespace Tests\Feature\Academics;

use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Filament\Resources\GradeRosters\Pages\ListGradeRosters;
use App\Filament\Resources\GradeRosters\Pages\ViewGradeRoster;
use App\Filament\Resources\StudentProfiles\Pages\ViewStudentProfile;
use App\Models\AcademicYear;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\GradeRoster;
use App\Models\Program;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\InteractsWithGradeRosterDrafts;
use Tests\TestCase;

class Issue110FinalFollowUpsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithGradeRosterDrafts;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::StaffRoleRegistrar, User::StaffRoleAcademicHead, User::StaffRoleFaculty, 'student'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Role::findByName(User::StaffRoleRegistrar, 'web')->givePermissionTo(
            Permission::findOrCreate('manage-student-profiles', 'web'),
        );
        Role::findByName(User::StaffRoleAcademicHead, 'web')->givePermissionTo(
            Permission::findOrCreate('view-global-records', 'web'),
        );
    }

    #[Test]
    public function registrar_sees_print_unofficial_record_when_grades_are_released_and_can_open_out004(): void
    {
        $fixture = $this->createReleasedRosterFixture(release: false);
        $registrar = $fixture['registrar'];
        $academicHead = $fixture['academicHead'];
        $student = $fixture['student'];
        $expectedUrl = route('student-academics.unofficial-record', ['student' => $student]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // Hidden before any grades are released.
        Livewire::actingAs($registrar)
            ->test(ViewStudentProfile::class, ['record' => $student->getRouteKey(), 'recordTab' => 'academic'])
            ->assertDontSee('Print unofficial record');

        // Release a final grade.
        $this->saveGradeRosterDraft($fixture['roster'], $fixture['faculty'], [
            $fixture['roster']->rows->sole()->id => ['final_result' => '1.75', 'inc_completion_note' => null],
        ]);
        app(PostAndReleaseGradeRoster::class)->execute(
            app(SubmitGradeRoster::class)->execute($fixture['roster']->fresh(), $fixture['faculty']),
            $registrar,
            'ISSUE110-ITEM19-001',
        );

        // Registrar sees the button and can open OUT-004 with a Registrar back link and audit log.
        Livewire::actingAs($registrar)
            ->test(ViewStudentProfile::class, ['record' => $student->getRouteKey(), 'recordTab' => 'academic'])
            ->assertSee('Print unofficial record')
            ->assertSeeHtml(e($expectedUrl));

        $this->actingAs($registrar)
            ->get($expectedUrl)
            ->assertOk()
            ->assertSee('UNOFFICIAL STUDENT RECORD')
            ->assertSee('Back to student record');

        $this->assertDatabaseHas('output_access_logs', [
            'output_type' => 'Unofficial Student Record',
            'source_record_id' => $student->id,
            'actor_user_id' => $registrar->id,
            'actor_role' => User::StaffRoleRegistrar,
            'status' => 'generated',
        ]);

        // Academic Head does not see the print button and cannot open OUT-004.
        Livewire::actingAs($academicHead)
            ->test(ViewStudentProfile::class, ['record' => $student->getRouteKey(), 'recordTab' => 'academic'])
            ->assertDontSee('Print unofficial record');

        $this->actingAs($academicHead)
            ->get($expectedUrl)
            ->assertForbidden();
    }

    #[Test]
    public function academic_head_grade_roster_views_use_canonical_cross_role_state_labels(): void
    {
        $fixture = $this->createReleasedRosterFixture(release: false);
        $academicHead = $fixture['academicHead'];
        $roster = $fixture['roster'];

        $this->saveGradeRosterDraft($roster, $fixture['faculty'], [
            $roster->rows->sole()->id => ['final_result' => '2.00', 'inc_completion_note' => null],
        ]);
        $roster = app(SubmitGradeRoster::class)->execute($roster->fresh(), $fixture['faculty']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($academicHead)
            ->test(ListGradeRosters::class, ['oversightTermId' => $fixture['term']->id])
            ->assertSee('Awaiting review')
            ->assertDontSee('Posted and released');

        Livewire::actingAs($academicHead)
            ->test(ViewGradeRoster::class, ['record' => $roster->getRouteKey(), 'oversightTermId' => $fixture['term']->id])
            ->assertSee('Awaiting review');

        $roster = app(PostAndReleaseGradeRoster::class)->execute($roster, $fixture['registrar'], 'ISSUE110-HEAD-001');

        Livewire::actingAs($academicHead)
            ->test(ViewGradeRoster::class, ['record' => $roster->getRouteKey(), 'oversightTermId' => $fixture['term']->id])
            ->assertSee('Released')
            ->assertDontSee('Posted and released');
    }

    /**
     * @return array{
     *     registrar: User,
     *     academicHead: User,
     *     faculty: User,
     *     term: Term,
     *     student: StudentProfile,
     *     roster: GradeRoster
     * }
     */
    private function createReleasedRosterFixture(bool $release): array
    {
        $registrar = $this->staffUser(User::StaffRoleRegistrar);
        $academicHead = $this->staffUser(User::StaffRoleAcademicHead);
        $faculty = $this->staffUser(User::StaffRoleFaculty);

        $academicYear = AcademicYear::factory()->create(['state' => AcademicYear::StateActive]);
        $term = Term::factory()->for($academicYear)->create(['state' => Term::StateActive]);
        $program = Program::factory()->create(['is_active' => true]);
        $curriculum = CurriculumVersion::factory()->for($program)->create(['state' => CurriculumVersion::StateActive]);
        $course = Course::factory()->create(['state' => Course::StateActive]);
        $specification = CourseSpecification::factory()->for($course)->create(['state' => CourseSpecification::StateActive]);
        $entry = CurriculumEntry::factory()->for($curriculum)->for($specification)->create();

        $offering = TermOffering::factory()->for($term)->for($entry)->create();
        $section = Section::factory()->for($offering)->create();

        ClassOfferingTeachingAssignment::query()->create([
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'faculty_user_id' => $faculty->id,
            'role' => ClassOfferingTeachingAssignment::RoleDesignated,
            'state' => ClassOfferingTeachingAssignment::StateActive,
            'authority_reference' => 'ISSUE110-ASSIGN-001',
            'assigned_by' => $registrar->id,
            'effective_at' => now(),
        ]);

        $studentUser = User::factory()->create(['status' => User::StatusActive]);
        $studentUser->assignRole('student');
        $student = StudentProfile::factory()->for($studentUser, 'user')->for($program)->for($curriculum)->create();

        $enrollment = Enrollment::factory()->create([
            'student_profile_id' => $student->id,
            'credential_user_id' => $student->user_id,
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);

        CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'status' => CourseEnrollment::StatusActive,
            'is_current' => true,
            'units_snapshot' => 3,
            'added_at' => now(),
        ]);

        $package = TermCalendarPackage::factory()->for($term)->create([
            'version' => 1,
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        $package->windows()->create([
            'window_type' => TermCalendarWindow::TypeGradeEntry,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addDay()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);

        $roster = app(SynchronizeOfficialGradeRoster::class)->execute($section, $registrar);

        if ($release) {
            $this->saveGradeRosterDraft($roster, $faculty, [
                $roster->rows->sole()->id => ['final_result' => '1.75', 'inc_completion_note' => null],
            ]);
            $roster = app(PostAndReleaseGradeRoster::class)->execute(
                app(SubmitGradeRoster::class)->execute($roster->fresh(), $faculty),
                $registrar,
                'ISSUE110-REL-001',
            );
        }

        return [
            'registrar' => $registrar,
            'academicHead' => $academicHead,
            'faculty' => $faculty,
            'term' => $term,
            'student' => $student,
            'roster' => $roster,
        ];
    }

    private function staffUser(string $role): User
    {
        $user = User::factory()->create(['status' => User::StatusActive]);
        $user->assignRole($role);
        $user->saveAppAuthenticationSecret('base32secret3232');
        $user->acknowledgeRecoveryCodeStorage();

        return $user;
    }
}
