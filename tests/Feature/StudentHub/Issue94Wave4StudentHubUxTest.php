<?php

namespace Tests\Feature\StudentHub;

use App\Filament\Student\Pages\Academics as StudentAcademics;
use App\Filament\Student\Pages\Dashboard as StudentDashboard;
use App\Filament\Student\Pages\Finance as StudentFinance;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\AssessmentObligation;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class Issue94Wave4StudentHubUxTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['applicant', 'student', ...User::staffRoleNames()] as $role) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    #[Test]
    public function student_overview_does_not_hijack_generic_unread_notifications_into_account_security_notice(): void
    {
        [$student] = $this->createStudentWithSettledTermAccount('SIA-2026-9441');

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\GenericInfoNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $student->id,
            'data' => json_encode([
                'title' => 'Schedule published',
                'body' => 'Your class schedule is ready.',
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($student);
        Filament::setCurrentPanel('student');

        Livewire::test(StudentDashboard::class)
            ->assertOk()
            ->assertDontSee('Account security notice')
            ->assertDontSee('Review account & security')
            ->assertDontSee('Security / Account Notice');
    }

    #[Test]
    public function student_finance_omits_duplicate_cashier_summary_keeps_refresh_when_settled_and_toggles_long_activity(): void
    {
        [$student, $profile, $term, $account, , $obligation] = $this->createStudentWithSettledTermAccount('SIA-2026-9442');

        foreach ([1, 2, 3, 4] as $index) {
            $payment = Payment::factory()->for($profile)->for($term)->create([
                'term_account_id' => $account->id,
                'amount' => '2500.00',
                'state' => Payment::StatePosted,
                'evidence_status' => 'verified',
                'channel' => 'cash',
                'paid_at' => CarbonImmutable::parse("2026-08-2{$index} 10:00:00", 'Asia/Manila')->utc(),
                'verified_at' => CarbonImmutable::parse("2026-08-2{$index} 10:05:00", 'Asia/Manila')->utc(),
            ]);

            PaymentAllocation::query()->create([
                'payment_id' => $payment->id,
                'assessment_obligation_id' => $obligation->id,
                'sequence' => $index,
                'amount' => '2500.00',
            ]);
        }

        $this->actingAs($student);
        Filament::setCurrentPanel('student');

        Livewire::test(StudentFinance::class)
            ->assertOk()
            ->assertDontSeeHtml('student-finance-cashier-summary')
            ->assertSee('Refresh account')
            ->assertSee('Show all 4 entries');
    }

    #[Test]
    public function student_study_plan_uses_single_non_nested_summary_card_and_canonical_year_order(): void
    {
        [$student, $profile] = $this->createStudentWithSettledTermAccount('SIA-2026-9443');

        $curriculum = CurriculumVersion::factory()->for($profile->program)->create([
            'version_code' => 'CUR-9443',
            'state' => CurriculumVersion::StateActive,
        ]);

        $profile->update(['curriculum_version_id' => $curriculum->id]);

        // Insert Year 2 before Year 1 deliberately to verify canonical sorting.
        CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'year_level' => 2,
            'term_type' => Term::TypeFirstSemester,
        ]);

        CurriculumEntry::factory()->create([
            'curriculum_version_id' => $curriculum->id,
            'year_level' => 1,
            'term_type' => Term::TypeFirstSemester,
        ]);

        $this->actingAs($student);
        Filament::setCurrentPanel('student');

        Livewire::withQueryParams(['view' => 'plan'])
            ->test(StudentAcademics::class)
            ->assertOk()
            ->assertSeeHtml('student-plan-overview')
            ->assertSeeHtml('student-plan-summary-band')
            ->assertSeeInOrder(['First Year', 'Second Year']);
    }

    /**
     * @return array{0: User, 1: StudentProfile, 2: Term, 3: TermAccount, 4: Assessment, 5: AssessmentObligation}
     */
    private function createStudentWithSettledTermAccount(string $studentNumber): array
    {
        $student = User::factory()->create(['status' => User::StatusActive]);
        $student->assignRole('student');

        $program = Program::factory()->create([
            'code' => 'BSIT-'.Str::upper(Str::random(3)),
        ]);

        $profile = StudentProfile::factory()->for($student)->for($program)->create([
            'student_number' => $studentNumber,
        ]);

        $term = Term::factory()->create([
            'label' => 'First Semester 2026-2027',
            'state' => Term::StateActive,
        ]);

        $enrollment = Enrollment::factory()->for($profile)->for($term)->create([
            'credential_user_id' => $student->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'status' => 'enrolled',
            'registered_at' => now()->subDays(5),
        ]);

        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $student->id,
            'term_id' => $term->id,
        ]);

        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateActive,
            'subtotal' => '10000.00',
            'total' => '10000.00',
        ]);

        AssessmentLine::query()->create([
            'assessment_id' => $assessment->id,
            'source_line_key' => 'TUITION-1',
            'description_snapshot' => 'Tuition fee',
            'quantity' => '1.0000',
            'rate' => '10000.00',
            'amount' => '10000.00',
            'line_type' => 'charge',
        ]);

        $obligation = AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'sequence' => 1,
            'code' => 'FULL',
            'label' => 'Full tuition',
            'purpose' => 'Enrollment',
            'amount' => '10000.00',
            'required_for_enrollment' => true,
            'due_at' => CarbonImmutable::parse('2026-08-20 17:00:00', 'Asia/Manila')->utc(),
        ]);

        return [$student, $profile, $term, $account, $assessment, $obligation];
    }
}
