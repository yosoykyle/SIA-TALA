<?php

namespace Tests\Feature\AcademicSetup;

use App\Actions\AcademicSetup\CurriculumVersionLifecycleService;
use App\Actions\AcademicSetup\CurriculumWorkbenchService;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Resources\Programs\Pages\ListPrograms;
use App\Filament\Resources\Programs\Pages\ViewProgram;
use App\Models\AcademicYear;
use App\Models\Program;
use App\Models\Term;
use App\Models\User;
use App\Support\ProgramNameFormatter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ProgramCatalogHygieneAndNamingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_program_name_formatter_handles_ph_tesda_academic_titles_and_whitespace_hygiene(): void
    {
        $this->assertSame(
            'Certificate in Hotel & Restaurant Operations',
            ProgramNameFormatter::normalizeWhitespace("  Certificate\u{00A0}in   Hotel\t&\nRestaurant\x07 Operations  "),
        );
        $this->assertSame('BSIT-2026', ProgramNameFormatter::normalizeCode("  bsit-2026\t "));
        $this->assertSame(
            'diploma in information technology',
            ProgramNameFormatter::canonicalKey("  DIPLOMA   IN\u{00A0}Information Technology "),
        );

        $this->assertTrue(ProgramNameFormatter::looksUnformatted('diploma in information technology'));
        $this->assertTrue(ProgramNameFormatter::looksUnformatted('CERTIFICATE IN HOTEL & RESTAURANT OPERATIONS'));
        $this->assertTrue(ProgramNameFormatter::looksUnformatted('3-year diploma in it'));
        $this->assertFalse(ProgramNameFormatter::looksUnformatted('Diploma in iOS Development'));
        $this->assertFalse(ProgramNameFormatter::looksUnformatted('Certificate in Hotel & Restaurant Operations'));
        $this->assertFalse(ProgramNameFormatter::looksUnformatted('12345'));

        $cases = [
            'certificate in hotel & restaurant operations' => 'Certificate in Hotel & Restaurant Operations',
            'CERTIFICATE IN HOTEL & RESTAURANT OPERATIONS' => 'Certificate in Hotel & Restaurant Operations',
            '3-year diploma in information technology' => '3-Year Diploma in Information Technology',
            'bachelor of science in information technology (bsit)' => 'Bachelor of Science in Information Technology (BSIT)',
            '2-year tvet diploma in hospitality management: food & beverage services nc ii/iii' => '2-Year TVET Diploma in Hospitality Management: Food & Beverage Services NC II/III',
            'diploma in it with ojt – batch i' => 'Diploma in IT with OJT – Batch I',
            'tesda   food-service   operations   nc iv' => 'TESDA Food-Service Operations NC IV',
            'diploma in tourism and hospitality management services' => 'Diploma in Tourism and Hospitality Management Services',
            'certificate in computer systems servicing (nc ii): a guide to it' => 'Certificate in Computer Systems Servicing (NC II): A Guide to IT',
            '  bsit  ' => 'BSIT',
        ];

        foreach ($cases as $input => $expected) {
            $this->assertSame($expected, ProgramNameFormatter::formatAcademicTitle($input), "Failed formatting [{$input}]");
        }
    }

    public function test_program_model_saving_hook_applies_invisible_hygiene_without_overwriting_mixed_casing(): void
    {
        $program = Program::query()->create([
            'code' => "  dit_ios\t ",
            'name' => "  Diploma\u{00A0}in   iOS\x07  Development  ",
            'description' => "   \t\n  ",
            'duration_years' => 3,
            'is_active' => true,
        ]);

        $program->refresh();

        $this->assertSame('DIT_IOS', $program->code);
        $this->assertSame('Diploma in iOS Development', $program->name);
        $this->assertNull($program->description);
        $this->assertSame('Diploma in iOS Development', Program::applicantName($program->name));
    }

    public function test_program_creation_via_workbench_and_list_programs_enforces_validation_duplicate_guards_and_audit_logs(): void
    {
        $registrar = $this->registrar();

        Livewire::actingAs($registrar)
            ->test(CatalogCurriculaWorkbench::class)
            ->callAction(TestAction::make('createProgram')->table(), data: [
                'code' => ' dit_wb6 ',
                'name' => '  Diploma in Cloud Systems Engineering  ',
                'duration_years' => 6,
                'description' => '  Prepares learners for cloud infrastructure and DevOps operations.  ',
            ])
            ->assertHasNoFormErrors();

        $createdViaWorkbench = Program::query()->where('code', 'DIT_WB6')->first();
        $this->assertInstanceOf(Program::class, $createdViaWorkbench);
        $this->assertSame('Diploma in Cloud Systems Engineering', $createdViaWorkbench->name);
        $this->assertSame(6, $createdViaWorkbench->duration_years);
        $this->assertSame('Prepares learners for cloud infrastructure and DevOps operations.', $createdViaWorkbench->description);
        $this->assertTrue(
            Activity::query()
                ->where('subject_type', Program::class)
                ->where('subject_id', $createdViaWorkbench->id)
                ->where('event', 'program_created')
                ->exists(),
        );

        // Case/whitespace duplicate code, invalid code characters, duplicate canonical name, and >500-char description are rejected.
        Livewire::actingAs($registrar)
            ->test(CatalogCurriculaWorkbench::class)
            ->callAction(TestAction::make('createProgram')->table(), data: [
                'code' => '  dit_wb6 ',
                'name' => '  DIPLOMA   IN  cloud systems engineering ',
                'duration_years' => 3,
                'description' => str_repeat('a', 501),
            ])
            ->assertHasFormErrors(['code', 'name', 'description']);

        Livewire::actingAs($registrar)
            ->test(CatalogCurriculaWorkbench::class)
            ->callAction(TestAction::make('createProgram')->table(), data: [
                'code' => 'BAD CODE!',
                'name' => 'Certificate in Culinary Operations',
                'duration_years' => 2,
                'description' => 'Hands-on kitchen production.',
            ])
            ->assertHasFormErrors(['code']);

        // Creating via ListPrograms also logs program_created using the shared ProgramForm schema.
        Livewire::actingAs($registrar)
            ->test(ListPrograms::class)
            ->callAction(TestAction::make('create')->table(), data: [
                'code' => 'cert_hro',
                'name' => 'Certificate in Hotel & Restaurant Operations',
                'duration_years' => 2,
                'is_active' => true,
                'description' => 'Covers front office, housekeeping, and food service operations.',
            ])
            ->assertHasNoFormErrors();

        $createdViaList = Program::query()->where('code', 'CERT_HRO')->first();
        $this->assertInstanceOf(Program::class, $createdViaList);
        $this->assertTrue(
            Activity::query()
                ->where('subject_type', Program::class)
                ->where('subject_id', $createdViaList->id)
                ->where('event', 'program_created')
                ->exists(),
        );
    }

    public function test_view_program_edit_logs_updates_and_status_transitions_and_supports_format_assist(): void
    {
        $registrar = $this->registrar();

        $program = Program::factory()->create([
            'code' => 'EDITLOG1',
            'name' => 'Diploma in Network Operations',
            'duration_years' => 3,
            'is_active' => true,
        ]);

        // Editing via ViewProgram records program_updated AND program_deactivated when active status flips off.
        Livewire::actingAs($registrar)
            ->test(ViewProgram::class, ['record' => $program->getRouteKey()])
            ->callAction('edit', data: [
                'code' => 'editlog1',
                'name' => 'Diploma in Network & Systems Operations',
                'duration_years' => 7,
                'is_active' => false,
                'description' => 'Builds network administration and security skills.',
            ])
            ->assertHasNoFormErrors();

        $program->refresh();
        $this->assertSame('EDITLOG1', $program->code);
        $this->assertSame('Diploma in Network & Systems Operations', $program->name);
        $this->assertSame(7, $program->duration_years);
        $this->assertFalse($program->is_active);
        $this->assertTrue(
            Activity::query()
                ->where('subject_type', Program::class)
                ->where('subject_id', $program->id)
                ->where('event', 'program_updated')
                ->exists(),
        );
        $this->assertTrue(
            Activity::query()
                ->where('subject_type', Program::class)
                ->where('subject_id', $program->id)
                ->where('event', 'program_deactivated')
                ->exists(),
        );

        // Reactivating inside Edit logs program_reactivated as well.
        Livewire::actingAs($registrar)
            ->test(ViewProgram::class, ['record' => $program->getRouteKey()])
            ->callAction('edit', data: [
                'code' => 'EDITLOG1',
                'name' => 'Diploma in Network & Systems Operations',
                'duration_years' => 7,
                'is_active' => true,
                'description' => 'Builds network administration and security skills.',
            ])
            ->assertHasNoFormErrors();

        $this->assertTrue($program->fresh()->is_active);
        $this->assertTrue(
            Activity::query()
                ->where('subject_type', Program::class)
                ->where('subject_id', $program->id)
                ->where('event', 'program_reactivated')
                ->exists(),
        );

        // Live preview and on-blur formatting work inside the modal without clobbering intentional mixed case.
        Livewire::actingAs($registrar)
            ->test(ViewProgram::class, ['record' => $program->getRouteKey()])
            ->mountAction('edit')
            ->set('mountedActions.0.data.name', 'certificate in hotel & restaurant operations')
            ->assertSet('mountedActions.0.data.name', 'Certificate in Hotel & Restaurant Operations')
            ->assertMountedActionModalSee('Public catalog card preview')
            ->assertMountedActionModalSee('Certificate in Hotel & Restaurant Operations')
            ->set('mountedActions.0.data.name', 'Diploma in iOS Development')
            ->assertSet('mountedActions.0.data.name', 'Diploma in iOS Development');
    }

    public function test_curriculum_workbench_duration_shortening_checks_all_curricula_for_the_program(): void
    {
        $registrar = $this->registrar();
        $lifecycle = app(CurriculumVersionLifecycleService::class);
        $workbench = app(CurriculumWorkbenchService::class);

        $program = Program::factory()->create([
            'code' => 'DURGUARD',
            'name' => 'Diploma in Duration Guard Testing',
            'duration_years' => 4,
            'is_active' => true,
        ]);

        $ay2028 = AcademicYear::factory()->create(['label' => '2028-2029', 'starts_on' => '2028-08-01', 'ends_on' => '2029-05-31']);
        $ay2029 = AcademicYear::factory()->create(['label' => '2029-2030', 'starts_on' => '2029-08-01', 'ends_on' => '2030-05-31']);

        $activeDraft = $lifecycle->createDraft($registrar, $program, 'DURGUARD-2028', startingBatch: $ay2028);
        $workbench->quickPlaceSubject($registrar, $activeDraft, [
            'code' => 'DG401',
            'title' => 'Capstone Project',
            'credit_units' => 3,
            'year_level' => 4,
            'term_type' => Term::TypeFirstSemester,
            'room_schedule_preset' => 'lecture',
        ]);
        $lifecycle->activate($registrar, $activeDraft);

        $newDraft = $lifecycle->createDraft($registrar, $program, 'DURGUARD-2029', startingBatch: $ay2029);
        $workbench->quickPlaceSubject($registrar, $newDraft, [
            'code' => 'DG101',
            'title' => 'Introductory Seminar',
            'credit_units' => 3,
            'year_level' => 1,
            'term_type' => Term::TypeFirstSemester,
            'room_schedule_preset' => 'lecture',
        ]);

        try {
            $workbench->setProgramDurationYears($registrar, $newDraft, 2);
            $this->fail('Expected shortening duration_years below another curriculum\'s placed Year 4 subject to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('duration_years', $exception->errors());
            $this->assertStringContainsString('Year 4', $exception->errors()['duration_years'][0]);
        }

        $updated = $workbench->setProgramDurationYears($registrar, $newDraft, 6);
        $this->assertSame(6, $updated->duration_years);
    }

    public function test_public_gateway_sorts_programs_alphabetically_by_name_and_guards_null_duration_years(): void
    {
        Program::factory()->create([
            'code' => 'AAA_LAST',
            'name' => 'Zeta Diploma in Systems Administration',
            'duration_years' => 3,
            'is_active' => true,
        ]);
        Program::factory()->create([
            'code' => 'ZZZ_FIRST',
            'name' => 'Alpha Certificate in Culinary Arts',
            'duration_years' => 2,
            'is_active' => true,
        ]);
        Program::factory()->create([
            'code' => 'NULL_DUR',
            'name' => 'Midway Certificate in Bakery Production',
            'duration_years' => null,
            'is_active' => true,
        ]);

        $response = $this->get('/')->assertOk();

        $response->assertSeeInOrder([
            'Alpha Certificate in Culinary Arts',
            'Midway Certificate in Bakery Production',
            'Zeta Diploma in Systems Administration',
        ]);

        /** @var Collection<int, int> $durations */
        $durations = $response->viewData('programDurations');
        $this->assertFalse($durations->contains(null));
        $this->assertTrue($durations->every(fn (mixed $value): bool => is_int($value) && $value > 0));
    }

    private function registrar(): User
    {
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');

        $user = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $user->assignRole(User::StaffRoleRegistrar);

        return $user;
    }
}
