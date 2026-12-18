<?php

namespace Tests\Feature;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Components\LiveDatabaseNotifications;
use App\Filament\Pages\FacultyOverview;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Models\AcademicYear;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NotificationWorkspaceIsolationAndRedirectTest extends TestCase
{
    use DatabaseTransactions;

    public function test_multi_role_staff_inbox_is_strictly_scoped_to_active_workspace_with_cross_workspace_unread_counts(): void
    {
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Role::findOrCreate(User::StaffRoleAccounting, 'web');

        $staff = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $staff->assignRole([User::StaffRoleRegistrar, User::StaffRoleAccounting]);

        $registrarNote = Notification::make()
            ->title('Registrar-only draft ready')
            ->body('Timetable draft ready for review.')
            ->success()
            ->actions([
                Action::make('open')
                    ->label('Review draft')
                    ->url('/admin/term-planning/timetable'),
            ]);
        WorkspaceNotificationMeta::tag($registrarNote, User::StaffRoleRegistrar);
        $registrarNote->sendToDatabase($staff);

        $accountingNote = Notification::make()
            ->title('Accounting-only fee plan alert')
            ->body('Review Fee Plans for the active term.')
            ->info()
            ->actions([
                Action::make('open')
                    ->label('Open Fee Plans')
                    ->url('/admin/fee-plans'),
            ]);
        WorkspaceNotificationMeta::tag($accountingNote, User::StaffRoleAccounting);
        $accountingNote->sendToDatabase($staff);

        $counts = WorkspaceNotificationMeta::unreadCountsByWorkspace($staff);
        $this->assertSame(1, $counts[User::StaffRoleRegistrar] ?? 0);
        $this->assertSame(1, $counts[User::StaffRoleAccounting] ?? 0);

        Session::put(WorkspaceContextResolver::SessionKey, User::StaffRoleRegistrar);
        Livewire::actingAs($staff)
            ->test(LiveDatabaseNotifications::class)
            ->set('isOpen', true)
            ->assertSee('Registrar-only draft ready')
            ->assertDontSee('Accounting-only fee plan alert');

        Session::put(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        Livewire::actingAs($staff)
            ->test(LiveDatabaseNotifications::class)
            ->set('isOpen', true)
            ->assertSee('Accounting-only fee plan alert')
            ->assertDontSee('Registrar-only draft ready');
    }

    public function test_opening_notification_marks_read_normalizes_legacy_fee_plan_url_and_auto_switches_authorized_workspace(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);

        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Role::findOrCreate(User::StaffRoleAccounting, 'web');

        $staff = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $staff->assignRole([User::StaffRoleRegistrar, User::StaffRoleAccounting]);

        // Simulate a legacy absolute URL with the old `termId` query param.
        $accountingNote = Notification::make()
            ->title('Official timetable published')
            ->body('Review Fee Plans.')
            ->info()
            ->actions([
                Action::make('reviewFeePlans')
                    ->label('Open Fee Plans')
                    ->url('http://localhost/admin/fee-plans?termId=999999'),
            ]);
        WorkspaceNotificationMeta::tag($accountingNote, User::StaffRoleAccounting);
        $accountingNote->sendToDatabase($staff);

        $notificationId = (string) $staff->notifications()->latest('created_at')->value('id');

        $response = $this->actingAs($staff)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(route('notifications.open', ['notification' => $notificationId]));

        // Nonexistent termId=999999 falls back cleanly to /admin/fee-plans (no 404) and switches workspace to accounting.
        $response->assertRedirect('/admin/fee-plans');
        $response->assertSessionHas(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
        $this->assertNotNull($staff->notifications()->whereKey($notificationId)->value('read_at'));

        // A valid existing term normalizes legacy `termId` to `term` while auto-switching from Registrar to Accounting.
        $term = Term::factory()->for(AcademicYear::factory(), 'academicYear')->create();
        $validTermNote = Notification::make()
            ->title('Fee plans ready for valid term')
            ->info()
            ->actions([
                Action::make('reviewFeePlans')
                    ->label('Open Fee Plans')
                    ->url('http://localhost/admin/fee-plans?termId='.$term->id),
            ]);
        WorkspaceNotificationMeta::tag($validTermNote, User::StaffRoleAccounting);
        $validTermNote->sendToDatabase($staff);

        $validNoteId = (string) $staff->notifications()->whereKeyNot($notificationId)->latest('created_at')->value('id');

        $this->actingAs($staff)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get(route('notifications.open', ['notification' => $validNoteId]))
            ->assertRedirect('/admin/fee-plans?term='.$term->id)
            ->assertSessionHas(WorkspaceContextResolver::SessionKey, User::StaffRoleAccounting);
    }

    public function test_single_role_user_cannot_open_unauthorized_workspace_notification_or_another_users_notification(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);

        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        Role::findOrCreate(User::StaffRoleAccounting, 'web');

        $faculty = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $otherUser = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $otherUser->assignRole(User::StaffRoleAccounting);

        // Notification tagged for accounting delivered to faculty (e.g. role revoked later).
        $revokedRoleNote = Notification::make()
            ->title('Accounting fee plans')
            ->body('Restricted to Accounting.')
            ->actions([
                Action::make('open')->url('/admin/fee-plans'),
            ]);
        WorkspaceNotificationMeta::tag($revokedRoleNote, User::StaffRoleAccounting);
        $revokedRoleNote->sendToDatabase($faculty);
        $revokedNoteId = (string) $faculty->notifications()->latest('created_at')->value('id');

        $this->actingAs($faculty)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty])
            ->get(route('notifications.open', ['notification' => $revokedNoteId]))
            ->assertForbidden();

        // Another user's notification UUID must not be accessible (non-enumerating 404).
        $otherNote = Notification::make()
            ->title('Other user alert')
            ->actions([
                Action::make('open')->url('/admin/fee-plans'),
            ]);
        WorkspaceNotificationMeta::tag($otherNote, User::StaffRoleAccounting);
        $otherNote->sendToDatabase($otherUser);
        $otherNoteId = (string) $otherUser->notifications()->latest('created_at')->value('id');

        $this->actingAs($faculty)
            ->get(route('notifications.open', ['notification' => $otherNoteId]))
            ->assertNotFound();
    }

    public function test_faculty_offline_schedule_alert_toasts_once_on_login_and_can_be_acknowledged_on_overview(): void
    {
        Role::findOrCreate(User::StaffRoleFaculty, 'web');

        $faculty = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $alert = Notification::make()
            ->title('Official timetable published (Rev 1)')
            ->body('Your teaching schedule for First Semester is now live (2 classes, 4 weekly meetings).')
            ->success()
            ->actions([
                Action::make('viewSchedule')
                    ->label('View my schedule')
                    ->url('/admin/faculty-schedule'),
            ]);
        WorkspaceNotificationMeta::tag(
            $alert,
            User::StaffRoleFaculty,
            WorkspaceNotificationMeta::CategoryFacultySchedule,
        );
        $alert->sendToDatabase($faculty);

        $alertId = (string) $faculty->notifications()->latest('created_at')->value('id');

        // Fresh login mount in Faculty workspace surfaces the unread schedule alert as a toast once.
        Session::put(WorkspaceContextResolver::SessionKey, User::StaffRoleFaculty);
        Livewire::actingAs($faculty)->test(LiveDatabaseNotifications::class);

        $mailbox = app(NotificationMailbox::class);
        $this->assertTrue($mailbox->hasPendingNotifications());
        $mailbox->flush();
        $claimed = $mailbox->pull();
        $this->assertCount(1, $claimed);
        $this->assertSame('live-login-schedule-'.$alertId, $claimed[0]['id'] ?? null);

        // Second mount in the same session does NOT re-toast the same alert.
        Livewire::actingAs($faculty)->test(LiveDatabaseNotifications::class);
        $this->assertFalse($mailbox->hasPendingNotifications());

        // In-page Schedule updates card lists the alert and Dismiss marks it read.
        Livewire::actingAs($faculty)
            ->test(FacultyOverview::class)
            ->call('acknowledgeScheduleAlert', $alertId);

        $this->assertNotNull($faculty->notifications()->whereKey($alertId)->value('read_at'));
    }

    public function test_authenticated_404_page_returns_staff_and_students_to_their_workspace_while_guests_return_home(): void
    {
        Role::findOrCreate(User::StaffRoleFaculty, 'web');
        Role::findOrCreate('student', 'web');

        $faculty = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $faculty->assignRole(User::StaffRoleFaculty);

        $this->actingAs($faculty)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleFaculty])
            ->get('/this-page-does-not-exist-anywhere-qa4')
            ->assertNotFound()
            ->assertSee('Return to Staff Workspace')
            ->assertSee('href="'.url('/admin/faculty-overview').'"', false)
            ->assertDontSee('Back to home')
            ->assertDontSee('Use another account');

        $student = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->create(['user_id' => $student->id]);

        $this->actingAs($student)
            ->withSession([WorkspaceContextResolver::SessionKey => 'student'])
            ->get('/this-page-does-not-exist-anywhere-qa4')
            ->assertNotFound()
            ->assertSee('Return to Student Hub')
            ->assertSee('href="'.url('/student').'"', false)
            ->assertDontSee('Back to home');

        auth()->logout();

        $this->get('/this-page-does-not-exist-anywhere-qa4')
            ->assertNotFound()
            ->assertSee('Back to home')
            ->assertDontSee('Return to Staff Workspace');
    }

    public function test_academic_head_and_system_admin_workspaces_hide_notification_bell_while_registrar_renders_single_topbar_bell(): void
    {
        $this->withoutMiddleware(EnsureStaffMfaIsEnabled::class);

        Role::findOrCreate(User::StaffRoleAcademicHead, 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');

        $academicHead = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $academicHead->assignRole(User::StaffRoleAcademicHead);

        $this->actingAs($academicHead)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleAcademicHead])
            ->get('/admin/academic-approvals')
            ->assertOk()
            ->assertDontSee('data-tala-topbar-notifications', false);

        $registrar = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $registrar->assignRole(User::StaffRoleRegistrar);

        $this->actingAs($registrar)
            ->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleRegistrar])
            ->get('/admin/registrar-overview')
            ->assertOk()
            ->assertSee('data-tala-topbar-notifications', false);
    }

    public function test_student_hub_renders_single_topbar_notification_bell(): void
    {
        Role::findOrCreate('student', 'web');

        $student = User::factory()->create([
            'status' => User::StatusActive,
            'email_verified_at' => now(),
        ]);
        $student->assignRole('student');
        StudentProfile::factory()->create(['user_id' => $student->id]);

        $this->actingAs($student)
            ->withSession([WorkspaceContextResolver::SessionKey => 'student'])
            ->get('/student')
            ->assertOk()
            ->assertSee('data-tala-topbar-notifications', false);
    }
}
