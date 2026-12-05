<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreateSystemAdministratorCommandTest extends TestCase
{
    use DatabaseTransactions;

    private const StrongPassword = 'correct-horse-battery-staple-42';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate(User::StaffRoleSystemSuperAdmin);
    }

    public function test_it_creates_an_active_administrator_who_must_still_set_up_two_factor(): void
    {
        $this->artisan('tala:create-system-admin', ['email' => 'registrar.lead@servitech.test', '--first-name' => 'Ana', '--last-name' => 'Reyes'])
            ->expectsQuestion('Password (at least 15 characters)', self::StrongPassword)
            ->expectsQuestion('Repeat the password', self::StrongPassword)
            ->assertSuccessful();

        $administrator = User::query()->where('email', 'registrar.lead@servitech.test')->sole();

        $this->assertSame(User::StatusActive, $administrator->status);
        $this->assertTrue($administrator->hasRole(User::StaffRoleSystemSuperAdmin));
        $this->assertTrue(Hash::check(self::StrongPassword, $administrator->password));
        $this->assertNotNull($administrator->email_verified_at);
        $this->assertNull($administrator->two_factor_confirmed_at);
    }

    public function test_it_refuses_when_an_active_administrator_already_exists(): void
    {
        User::factory()->create(['status' => User::StatusActive])->assignRole(User::StaffRoleSystemSuperAdmin);

        $this->artisan('tala:create-system-admin', ['email' => 'second.admin@servitech.test', '--first-name' => 'Second', '--last-name' => 'Admin'])
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'second.admin@servitech.test']);
    }

    public function test_it_rejects_a_short_or_mismatched_password(): void
    {
        $this->artisan('tala:create-system-admin', ['email' => 'weak.admin@servitech.test', '--first-name' => 'Weak', '--last-name' => 'Admin'])
            ->expectsQuestion('Password (at least 15 characters)', 'short')
            ->expectsQuestion('Repeat the password', 'different')
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'weak.admin@servitech.test']);
    }
}
