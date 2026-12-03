<?php

namespace Tests\Feature;

use App\Filament\Resources\StudentProfiles\Pages\ViewStudentProfile;
use App\Filament\Resources\StudentProfiles\RelationManagers\HoldsRelationManager;
use App\Models\Hold;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HoldsEvidenceMaxLengthTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate(User::StaffRoleAccounting, 'web');
    }

    #[Test]
    public function resolve_hold_evidence_textarea_enforces_1000_character_limit_and_renders_maxlength_attribute(): void
    {
        $accounting = User::factory()->create(['status' => User::StatusActive]);
        $accounting->assignRole(User::StaffRoleAccounting);
        $studentProfile = StudentProfile::factory()->create();
        $hold = Hold::factory()->create([
            'student_profile_id' => $studentProfile->id,
            'hold_type' => Hold::TypeFinancial,
            'status' => Hold::StatusActive,
        ]);

        $this->actingAs($accounting);

        Livewire::test(HoldsRelationManager::class, [
            'ownerRecord' => $studentProfile,
            'pageClass' => ViewStudentProfile::class,
        ])
            ->mountTableAction('resolve', $hold)
            ->assertSee('maxlength="1000"', false)
            ->setTableActionData(['evidence' => str_repeat('a', 1001)])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['evidence' => 'max']);

        $this->assertSame(Hold::StatusActive, $hold->fresh()->status);

        Livewire::test(HoldsRelationManager::class, [
            'ownerRecord' => $studentProfile,
            'pageClass' => ViewStudentProfile::class,
        ])
            ->callTableAction('resolve', $hold, data: ['evidence' => str_repeat('b', 1000)])
            ->assertHasNoTableActionErrors();

        $this->assertSame(Hold::StatusResolved, $hold->fresh()->status);
    }
}
