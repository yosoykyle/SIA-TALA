<?php

namespace App\Providers\Filament;

use App\Actions\Authentication\TalaAppAuthentication;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Components\LiveDatabaseNotifications;
use App\Filament\Navigation\AdminStaffNavigationBuilder;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Pages\Auth\AccountSecurity;
use App\Filament\Pages\Auth\ContextualLogin;
use App\Filament\Pages\Auth\EmailVerificationPrompt;
use App\Filament\Pages\Auth\RequestPasswordReset;
use App\Filament\Pages\Auth\RequiredMultiFactorSetup;
use App\Filament\Pages\Auth\ResetPassword;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\CompletionAndTor;
use App\Filament\Pages\FacultyAcademicCalendar;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\GovernanceAudit;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Pages\ImportClassGrades;
use App\Filament\Pages\MyAvailability;
use App\Filament\Pages\PaymentChannels;
use App\Filament\Pages\RegistrarOverview;
use App\Filament\Pages\SchoolResources;
use App\Filament\Pages\StaffEntry;
use App\Filament\Pages\SystemHealth;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermPlanningWorkbench;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\AcademicYears\AcademicYearResource;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Filament\Resources\AdmissionCycles\AdmissionCycleResource;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\CampusPhotos\CampusPhotoResource;
use App\Filament\Resources\Courses\CourseResource;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\FacultyQualifications\FacultyQualificationResource;
use App\Filament\Resources\FacultyTermLoadOverrides\FacultyTermLoadOverrideResource;
use App\Filament\Resources\FaqEntries\FaqEntryResource;
use App\Filament\Resources\FeePlans\FeePlanResource;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Filament\Resources\Programs\ProgramResource;
use App\Filament\Resources\PublicNotices\PublicNoticeResource;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource;
use App\Filament\Resources\SchedulingDemands\SchedulingDemandResource;
use App\Filament\Resources\Sections\SectionResource;
use App\Filament\Resources\StudentLifecycleChanges\StudentLifecycleChangeResource;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Filament\Resources\TermOfferings\TermOfferingResource;
use App\Filament\Resources\Terms\TermResource;
use App\Filament\Resources\TranscriptRequests\TranscriptRequestResource;
use App\Filament\Resources\Users\UserResource;
use App\Http\Controllers\LegacyAdminRedirectController;
use App\Http\Middleware\EnforceCanonicalSessionPolicy;
use App\Http\Middleware\EnsureStaffMfaIsEnabled;
use App\Models\User;
use App\Support\TalaPanelTheme;
use Caresome\FilamentAuthDesigner\AuthDesignerPlugin;
use Caresome\FilamentAuthDesigner\Data\AuthPageConfig;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

use function Filament\Support\original_request;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return TalaPanelTheme::configure($panel)
            ->default()
            ->id('admin')
            ->path('admin')
            ->homeUrl(function (): string {
                $user = auth()->user();
                $contexts = app(WorkspaceContextResolver::class);

                return $user instanceof User
                    ? ($contexts->destinationFor($user, $contexts->selected($user)) ?? route('workspace-chooser'))
                    : route('filament.admin.auth.login');
            })
            ->login(ContextualLogin::class)
            ->passwordReset()
            ->emailVerification(EmailVerificationPrompt::class)
            ->emailChangeVerification()
            ->profile(AccountSecurity::class, isSimple: false)
            ->userMenuItems([
                'quick_tour' => Action::make('quick_tour')
                    ->label('Quick tour')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->sort(-1)
                    ->url(null)
                    ->postToUrl(false)
                    ->visible(fn (): bool => ! TalaPanelTheme::isMandatoryMfaSetupRoute() && $this->resolveActiveStaffRole() !== null)
                    ->alpineClickHandler(<<<'JS'
                        close();
                        const mobile = window.innerWidth < 1024;
                        if (mobile && $store?.sidebar?.isOpen) {
                            $store.sidebar.close();
                        }
                        $nextTick(() => {
                            const trigger = mobile
                                ? document.querySelector('.fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn')
                                : ($el.closest('.fi-user-menu')?.querySelector('.fi-user-menu-trigger') ?? document.querySelector('.fi-user-menu-trigger'));
                            window.dispatchEvent(new CustomEvent('tala:start-quick-tour', { detail: { returnFocusEl: trigger } }));
                        });
                        JS),
            ])
            ->multiFactorAuthentication(
                TalaAppAuthentication::make()->recoverable(),
                setUpRequiredAction: RequiredMultiFactorSetup::class,
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureStaffMfaIsEnabled::class)
            ->databaseNotifications(
                condition: function (): bool {
                    if (TalaPanelTheme::isMandatoryMfaSetupRoute()) {
                        return false;
                    }

                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return true;
                    }

                    $nonNotifiableRoles = [
                        User::StaffRoleSystemSuperAdmin,
                        User::StaffRoleAcademicHead,
                    ];

                    $selectedRole = app(WorkspaceContextResolver::class)->selected($user);

                    if ($selectedRole !== null) {
                        return ! in_array($selectedRole, $nonNotifiableRoles, true);
                    }

                    $roles = $user->roles->pluck('name')->values()->all();

                    if ($roles === []) {
                        return true;
                    }

                    return array_diff($roles, $nonNotifiableRoles) !== [];
                },
                livewireComponent: LiveDatabaseNotifications::class,
            )
            ->databaseNotificationsPolling('15s')
            ->brandName(fn (): string => ! auth()->check() && original_request()->routeIs(
                'public.sign-in',
                'staff-invitations.activate',
                'filament.*.auth.*',
            )
                ? 'Servitech Institute Asia'
                : 'Servitech Institute Asia — Staff Workspace')
            ->plugin(
                AuthDesignerPlugin::make()
                    ->defaults(TalaPanelTheme::authLayout(...))
                    ->login(fn (AuthPageConfig $config) => $config
                        ->usingPage(ContextualLogin::class)
                    )
                    ->passwordReset(fn (AuthPageConfig $config) => $config
                        ->usingPage(RequestPasswordReset::class)
                        ->usingResetPage(ResetPassword::class)
                    )
                    ->emailVerification(fn (AuthPageConfig $config) => $config
                        ->usingPage(EmailVerificationPrompt::class)
                    )
                    ->themeToggle()
            )
            ->renderHook(
                PanelsRenderHook::SIMPLE_PAGE_START,
                fn (array $scopes): View => view('filament.components.auth-back-link', [
                    'showBackToSignIn' => in_array(RequestPasswordReset::class, $scopes, true)
                        || in_array(ResetPassword::class, $scopes, true)
                        || request()->routeIs('filament.*.auth.password-reset.*', 'filament.applicant.auth.register'),
                ]),
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                function (): HtmlString {
                    $role = $this->resolveActiveStaffRole();

                    if ($role === null || TalaPanelTheme::isMandatoryMfaSetupRoute()) {
                        return new HtmlString('');
                    }

                    if ($role === 'registrar' && ! \Filament\Support\original_request()->routeIs(RegistrarOverview::getRouteName())) {
                        return new HtmlString('');
                    }

                    return new HtmlString(view('filament.components.tala-quick-tour', ['role' => $role])->render());
                },
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): HtmlString => $this->resolveActiveStaffRole() !== null && ! TalaPanelTheme::isMandatoryMfaSetupRoute()
                    ? app(Vite::class)(['resources/js/tala-quick-tour.js'])
                    : new HtmlString(''),
            )
            ->resources([
                PublicNoticeResource::class,
                CampusPhotoResource::class,
                UserResource::class,
                FaqEntryResource::class,
                AdmissionApplicationResource::class,
                AdmissionCycleResource::class,
                EnrollmentResource::class,
                FeePlanResource::class,
                ProgramResource::class,
                CourseResource::class,
                CurriculumVersionResource::class,
                AcademicYearResource::class,
                TermResource::class,
                CalendarEventResource::class,
                RoomResource::class,
                FacultyQualificationResource::class,
                FacultyTermLoadOverrideResource::class,
                TermOfferingResource::class,
                SectionResource::class,
                GradeRosterResource::class,
                TranscriptRequestResource::class,
                SchedulingDemandResource::class,
                ScheduleGenerationRunResource::class,
                StudentProfileResource::class,
                StudentLifecycleChangeResource::class,
            ])
            ->pages([
                StaffEntry::class,
                RegistrarOverview::class,
                AssistedAdmissionApplication::class,
                CatalogCurriculaWorkbench::class,
                SchoolResources::class,
                TermPlanningWorkbench::class,
                TermOverview::class,
                TermCalendar::class,
                TermClasses::class,
                TermResources::class,
                TermTimetable::class,
                AcademicApprovals::class,
                FacultyOverview::class,
                FacultyAcademicCalendar::class,
                FacultyGradeRoster::class,
                ImportClassGrades::class,
                MyAvailability::class,
                FacultySchedule::class,
                GradesAndCompletion::class,
                CompletionAndTor::class,
                SystemHealth::class,
                GovernanceAudit::class,
                PaymentChannels::class,
            ])
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->authenticatedRoutes(function (): void {
                foreach (LegacyAdminRedirectController::TermPlanningResources as $legacySlug => $resource) {
                    foreach (['index' => '', 'create' => '/create', 'view' => '/{record}', 'edit' => '/{record}/edit'] as $page => $suffix) {
                        if (! array_key_exists($page, $resource::getPages())) {
                            continue;
                        }
                        Route::get($legacySlug.$suffix, [LegacyAdminRedirectController::class, 'termPlanning'])
                            ->defaults('legacySlug', $legacySlug)
                            ->defaults('page', $page)
                            ->whereNumber('record')
                            ->name('legacy-term-planning.'.$legacySlug.'.'.$page);
                    }
                }

                Route::get('faq-entries', [LegacyAdminRedirectController::class, 'faqIndex'])
                    ->name('legacy-faq.index');
                Route::get('faq-entries/create', [LegacyAdminRedirectController::class, 'faqCreate'])
                    ->name('legacy-faq.create');
                Route::get('faq-entries/{record}/edit', [LegacyAdminRedirectController::class, 'faqEdit'])
                    ->whereNumber('record')
                    ->name('legacy-faq.edit');

                Route::get('admissions', [LegacyAdminRedirectController::class, 'admissionApplicationsIndex'])
                    ->name('legacy-admissions.index');

                Route::get('admission-applications', [LegacyAdminRedirectController::class, 'admissionApplicationsIndex'])
                    ->name('resources.admission-applications.index');
                Route::get('admission-applications/{record}', [LegacyAdminRedirectController::class, 'admissionApplicationsView'])
                    ->whereNumber('record')
                    ->name('resources.admission-applications.view');

                Route::get('admission-cycles', [LegacyAdminRedirectController::class, 'admissionCyclesIndex'])
                    ->name('resources.admission-cycles.index');
                Route::get('admission-cycles/create', [LegacyAdminRedirectController::class, 'admissionCyclesCreate'])
                    ->name('resources.admission-cycles.create');
                Route::get('admission-cycles/{record}', [LegacyAdminRedirectController::class, 'admissionCyclesView'])
                    ->whereNumber('record')
                    ->name('resources.admission-cycles.view');
                Route::get('admission-cycles/{record}/edit', [LegacyAdminRedirectController::class, 'admissionCyclesEdit'])
                    ->whereNumber('record')
                    ->name('resources.admission-cycles.edit');
            })
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $this->staffNavigation($builder))
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnforceCanonicalSessionPolicy::class,
            ])
            ->persistentMiddleware([
                EnforceCanonicalSessionPolicy::class,
            ]);
    }

    private function resolveActiveStaffRole(): ?string
    {
        return app(AdminStaffNavigationBuilder::class)->resolveActiveStaffRole();
    }

    private function staffNavigation(NavigationBuilder $builder): NavigationBuilder
    {
        return app(AdminStaffNavigationBuilder::class)->build($builder);
    }
}
