<?php

namespace App\Support;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Applicant\Pages\Application as ApplicantApplication;
use App\Filament\Applicant\Pages\ApplicationHistory as ApplicantApplicationHistory;
use App\Filament\Applicant\Pages\Auth\ApplicantEmailVerification;
use App\Filament\Applicant\Pages\Dashboard as ApplicantDashboard;
use App\Filament\Applicant\Pages\Enrollment as ApplicantEnrollment;
use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Components\AccessibleSidebar;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Pages\Auth\AccountSecurity;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\FacultyAcademicCalendar;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\FacultyOverview;
use App\Filament\Pages\FacultySchedule;
use App\Filament\Pages\GovernanceAudit;
use App\Filament\Pages\ImportClassGrades;
use App\Filament\Pages\MyAvailability;
use App\Filament\Pages\SchoolResources;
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
use App\Filament\Resources\Courses\CourseResource;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Resources\FacultyQualifications\FacultyQualificationResource;
use App\Filament\Resources\FacultyTermLoadOverrides\FacultyTermLoadOverrideResource;
use App\Filament\Resources\Programs\ProgramResource;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource;
use App\Filament\Resources\SchedulingDemands\SchedulingDemandResource;
use App\Filament\Resources\Sections\SectionResource;
use App\Filament\Resources\StudentLifecycleChanges\StudentLifecycleChangeResource;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Filament\Resources\TermOfferings\TermOfferingResource;
use App\Filament\Resources\Terms\TermResource;
use App\Filament\Student\Pages\Enrollment as StudentEnrollmentPage;
use App\Filament\Student\Pages\Profile as StudentProfilePage;
use App\Filament\Student\Pages\ScheduleView as StudentScheduleViewPage;
use App\Models\User;
use Caresome\FilamentAuthDesigner\Data\AuthPageConfig;
use Caresome\FilamentAuthDesigner\Enums\MediaPosition;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Enums\GlobalSearchPosition;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;

class TalaPanelTheme
{
    public static function authLayout(AuthPageConfig $config): AuthPageConfig
    {
        return $config
            ->media(is_file(public_path('images/auth/admin.webp')) ? asset('images/auth/admin.webp') : null, alt: '')
            ->mediaPosition(MediaPosition::Top)
            ->mediaSize('clamp(10rem, 31svh, 21rem)');
    }

    /** Connect the native dialog label when the vendor heading omits its referenced id. */
    public static function configureActionModal(Action $action): void
    {
        if (! $action->hasIcon()) {
            $icon = match (true) {
                $action instanceof CreateAction => Heroicon::Plus,
                $action instanceof EditAction => Heroicon::PencilSquare,
                $action instanceof ViewAction => Heroicon::Eye,
                $action instanceof DeleteAction => Heroicon::Trash,
                str_starts_with((string) $action->getName(), 'record') => Heroicon::Plus,
                in_array($action->getName(), ['create', 'createAnother'], true) => Heroicon::Plus,
                in_array($action->getName(), ['save', 'apply'], true) => Heroicon::Check,
                default => null,
            };

            if ($icon !== null) {
                $action->icon($icon);
            }
        }

        $action->labeledFrom(fn (): ?string => $action->getView() === Action::BUTTON_VIEW
            && filled($action->getIcon())
            && in_array($action->getName(), ['openFilters', 'openColumnManager', 'previous', 'next', 'back'], true)
                ? 'sm' : null);

        $action->extraAttributes(fn (): array => filled($action->getIcon())
            && ($action->getTable() === null
                || $action->getRecord() !== null
                || in_array($action->getName(), ['openFilters', 'openColumnManager'], true))
            ? ['aria-label' => trim(strip_tags((string) $action->getLabel()))] : [], merge: true);

        $action->modalFooterActionsAlignment(Alignment::End);
        $action->stickyModalHeader();
        $action->stickyModalFooter();

        $action->closeModalByClickingAway(static function (Action $action): bool {
            if ($action->isSchemaDisabled() || $action->getModalSubmitAction() === false) {
                return true;
            }

            $hasDefinedSchema = Closure::bind(
                static fn (Action $target): bool => $target->schema !== null && $target->schema !== [],
                null,
                Action::class,
            )($action);

            return ! $hasDefinedSchema;
        });

        $action->extraModalWindowAttributes([
            'x-effect' => <<<'JS'
                if (typeof isOpen !== 'undefined' && isOpen) {
                    $nextTick(() => {
                        const modalRoot = $el.closest('.fi-modal');
                        if (modalRoot) {
                            modalRoot.classList.remove('fi-absolute-positioning-context');
                        }
                        $el.classList.add('fi-fixed-positioning-context');
                        const dialog = $el.closest('[role=dialog]');
                        const heading = $el.querySelector('.fi-modal-heading');
                        const headingId = dialog?.getAttribute('aria-labelledby');
                        if (heading && headingId && ! document.getElementById(headingId)) {
                            heading.id = headingId;
                        }
                    });
                }
                JS,
        ], merge: true);
    }

    public static function configure(Panel $panel): Panel
    {
        return $panel
            ->spa()
            ->spaUrlExceptions(fn (): array => [
                url('/'),
                url('/?*'),
                url('/').'/?*',
                url('/#*'),
                url('/').'/#*',
                url('/sign-in*'),
                url('/apply*'),
                url('/workspace-chooser*'),
                url('/staff-activation*'),
                url('/outputs/*'),
                url('/finance/*'),
                url('/admissions/evidence/*'),
                ...collect(['admin', 'student', 'applicant'])
                    ->reject(fn (string $panelId): bool => $panelId === $panel->getId())
                    ->map(fn (string $panelId): string => url('/'.$panelId.'*'))
                    ->all(),
                url('/'.$panel->getPath().'/login*'),
                url('/'.$panel->getPath().'/logout*'),
                url('/'.$panel->getPath().'/password-reset*'),
                url('/'.$panel->getPath().'/email-verification*'),
            ])
            ->viteTheme('resources/css/filament/tala/theme.css')
            ->brandLogo(fn (): View => self::brand($panel))
            ->brandLogoHeight('auto')
            ->favicon(asset('images/brand/servitech-crest-favicon.png'))
            ->colors([
                'primary' => Color::generatePalette('#2F7D3B'),
                'danger' => [
                    50 => '#fef2f2',
                    100 => '#fee2e2',
                    200 => '#fecaca',
                    300 => '#fca5a5',
                    400 => '#f87171',
                    500 => '#ef4444',
                    600 => '#b91c1c',
                    700 => '#7f1d1d',
                    800 => '#6b1616',
                    900 => '#450a0a',
                    950 => '#2c0505',
                ],
                'gray' => Color::Zinc,
                'info' => Color::Zinc,
            ])
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->renderHook(PanelsRenderHook::HEAD_START, fn (): HtmlString => $panel->auth()->check()
                ? new HtmlString(view('filament.components.workspace-switch-head-bootstrap')->render())
                : new HtmlString(''))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => new HtmlString(
                '<meta name="description" content="'.e(self::panelMetaDescription($panel)).'">',
            ))
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): HtmlString => $panel->auth()->check()
                ? new HtmlString('<link rel="stylesheet" href="'.e(asset('css/tala-workspace-switch.css').'?v='.self::publicAssetVersion('css/tala-workspace-switch.css')).'">')
                : new HtmlString(''))
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): HtmlString => app(Vite::class)(['resources/css/tala-catalog.css']),
                scopes: self::catalogStylesheetScopes(),
            )
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): HtmlString => app(Vite::class)(['resources/css/tala-timetable.css']),
                scopes: self::timetableStylesheetScopes(),
            )
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): HtmlString => app(Vite::class)(['resources/css/tala-term-planning.css']),
                scopes: self::termPlanningStylesheetScopes(),
            )
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): HtmlString => new HtmlString(
                '<script src="'.e(asset('js/tala-unsaved-changes.js').'?v='.self::publicAssetVersion('js/tala-unsaved-changes.js')).'" data-navigate-once></script>'
                .'<script data-navigate-once>(function(){var s=function(m){if(m!=="light"&&m!=="dark"&&m!=="system")return;try{localStorage.setItem("theme",m);localStorage.setItem("filament:theme:mode",m);}catch(_){}};try{var a=localStorage.getItem("theme"),b=localStorage.getItem("filament:theme:mode");if(a&&!b)s(a);else if(b&&!a)s(b);}catch(_){}window.addEventListener("theme-changed",function(e){s(e&&e.detail);});})();</script>',
            ))
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): HtmlString => $panel->auth()->check()
                ? new HtmlString('<script src="'.e(asset('js/tala-workspace-switch.js').'?v='.self::publicAssetVersion('js/tala-workspace-switch.js')).'" data-navigate-once></script>')
                : new HtmlString(''))
            ->userMenuItems([
                'logout' => fn (Action $action): Action => $action
                    ->url(null)
                    ->postToUrl(false)
                    ->alpineClickHandler(<<<'JS'
                        close();
                        const mobile = window.innerWidth < 1024;
                        if (mobile) {
                            $store.sidebar.close();
                        }
                        $nextTick(() => {
                            const trigger = mobile
                                ? document.querySelector('.fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn')
                                : ($el.closest('.fi-user-menu')?.querySelector('.fi-user-menu-trigger') ?? document.querySelector('.fi-user-menu-trigger'));
                            trigger?.focus({ preventScroll: true });
                            $dispatch('open-modal', { id: 'tala-sign-out' });
                        });
                        JS),
                'profile' => fn (Action $action): Action => $action
                    ->label('Profile')
                    ->icon('heroicon-o-user')
                    ->visible(fn (): bool => ! self::isMandatoryMfaSetupRoute()),
            ])
            ->topbar(false)
            ->globalSearch(WorkspaceNavigationSearchProvider::class, position: GlobalSearchPosition::Sidebar)
            ->globalSearchKeyBindings(['mod+k'])
            ->globalSearchDebounce('200ms')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('17rem')
            ->sidebarLivewireComponent(AccessibleSidebar::class)
            ->bootUsing(function (Panel $bootedPanel): void {
                if (! $bootedPanel->hasTopbar() && $bootedPanel->hasDatabaseNotifications()) {
                    // Topbar-less panels mount notifications in the off-screen mobile drawer; keep them eager so mobile topbar triggers always find #database-notifications.
                    $bootedPanel->lazyLoadedDatabaseNotifications(false);
                }
            })
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => new HtmlString('<script src="'.e(asset('js/tala-wizard.js').'?v='.self::publicAssetVersion('js/tala-wizard.js')).'"></script>'), scopes: [ApplicantApplication::class, AssistedAdmissionApplication::class])
            // The application form opens the same Data Privacy Notice dialog as sign-up instead of leaving for the landing page (#94).
            ->renderHook(PanelsRenderHook::BODY_END, fn (): HtmlString => new HtmlString(view('filament.components.auth-info-modals', ['teleport' => null])->render()), scopes: [ApplicantApplication::class, AssistedAdmissionApplication::class])
            ->renderHook(PanelsRenderHook::BODY_START, fn (): View => view('filament.components.skip-link'))
            ->renderHook(PanelsRenderHook::BODY_START, fn (): HtmlString => $panel->auth()->check()
                ? new HtmlString(view('filament.components.workspace-switch-overlay')->render())
                : new HtmlString(''))
            ->renderHook(PanelsRenderHook::LAYOUT_END, fn (): View => view('filament.components.idle-countdown'))
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): View => view('filament.components.content-anchor'))
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): View => view('filament.components.form-accessibility'))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_END, fn (): View => view('filament.components.form-accessibility'))
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.components.validation-summary'))
            ->renderHook(PanelsRenderHook::CONTENT_BEFORE, function () use ($panel): HtmlString {
                $contexts = self::availableContexts($panel);
                $workspaceUnreadCounts = self::unreadCountsByWorkspace($panel);
                $unreadCount = self::unreadNotificationsCount($panel);
                $showStaffTopbarBell = ! self::isMandatoryMfaSetupRoute()
                    && $panel->hasDatabaseNotifications()
                    && ! in_array(self::selectedStaffContext($panel), [
                        User::StaffRoleSystemSuperAdmin,
                        User::StaffRoleAcademicHead,
                    ], true);

                return new HtmlString(match (true) {
                    self::isApplicantPanel($panel) => view('filament.components.applicant-topbar', [
                        'brand' => new HtmlString(self::brand($panel)->render()),
                        'person' => self::applicantName($panel),
                        'roleLabel' => 'Applicant',
                        'user' => $panel->auth()->user(),
                        'topbarUtilities' => ! self::isMandatoryMfaSetupRoute(),
                        'showTopbarNotifications' => ! self::isMandatoryMfaSetupRoute() && $panel->hasDatabaseNotifications(),
                        'unreadNotificationsCount' => $unreadCount,
                        'workspaceUnreadCounts' => $workspaceUnreadCounts,
                        'profileUrl' => AccountSecurity::getUrl(panel: 'applicant'),
                        'historyUrl' => ApplicantApplicationHistory::getUrl(panel: 'applicant'),
                        'availableContexts' => $contexts,
                        'currentContext' => 'applicant',
                    ])->render(),
                    self::isRegistrarWorkspace($panel) => view('filament.components.registrar-topbar', [
                        'brand' => new HtmlString(self::brand($panel)->render()),
                        'person' => self::staffName($panel),
                        'roleLabel' => 'Registrar',
                        'showTopbarNotifications' => $showStaffTopbarBell,
                        'unreadNotificationsCount' => $unreadCount,
                        'workspaceUnreadCounts' => $workspaceUnreadCounts,
                        'availableContexts' => $contexts,
                        'currentContext' => User::StaffRoleRegistrar,
                    ])->render(),
                    self::otherStaffWorkspace($panel) !== null => view('filament.components.staff-workspace-topbar', [
                        'workspace' => self::otherStaffWorkspace($panel),
                        'brand' => new HtmlString(self::brand($panel)->render()),
                        'person' => self::staffName($panel),
                        'roleLabel' => self::otherStaffRoleLabel($panel),
                        'showTopbarNotifications' => $showStaffTopbarBell,
                        'unreadNotificationsCount' => $unreadCount,
                        'workspaceUnreadCounts' => $workspaceUnreadCounts,
                        'availableContexts' => $contexts,
                        'currentContext' => self::selectedStaffContext($panel),
                    ])->render(),
                    self::isStudentPanel($panel) => view('filament.components.staff-workspace-topbar', [
                        'workspace' => 'student',
                        'brand' => new HtmlString(self::brand($panel)->render()),
                        'person' => self::staffName($panel),
                        'user' => $panel->auth()->user(),
                        'studentNumber' => self::studentNumber($panel),
                        'roleLabel' => self::studentNumber($panel) === null ? 'Student' : null,
                        'studentTopbarUtilities' => ! self::isMandatoryMfaSetupRoute(),
                        'showTopbarNotifications' => ! self::isMandatoryMfaSetupRoute() && $panel->hasDatabaseNotifications(),
                        'unreadNotificationsCount' => $unreadCount,
                        'workspaceUnreadCounts' => $workspaceUnreadCounts,
                        'studentProfileUrl' => StudentProfilePage::getUrl(panel: 'student'),
                        'accountProfileUrl' => AccountSecurity::getUrl(panel: 'student'),
                        'availableContexts' => $contexts,
                        'currentContext' => 'student',
                    ])->render(),
                    default => '',
                });
            })
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): HtmlString => new HtmlString(
                self::hasWorkspaceTopBar($panel)
                    ? ''
                    : '<div class="tala-mobile-workspace-identity">'.self::brand($panel)->render().'</div>',
            ))
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn (array $scopes): View => view('filament.components.auth-main-start', [
                'usesAuthDesigner' => self::usesAuthDesigner($scopes),
                'isMandatoryMfaSetup' => self::isMandatoryMfaSetup($scopes),
            ]))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE, fn (): View => view('filament.components.auth-status-alert'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): HtmlString => new HtmlString(
                self::isApplicantPanel($panel) ? '' : '<p class="tala-workspace-context">'.e(self::workspaceContext($panel)).'</p>',
            ))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): View => view('filament.components.workspace-search'))
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_END, fn (array $scopes): View => view('filament.components.auth-main-end', [
                'usesAuthDesigner' => self::usesAuthDesigner($scopes),
            ]))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_END, fn (array $scopes): View => view('filament.components.auth-recovery-links', [
                'usesAuthDesigner' => self::usesAuthDesigner($scopes),
                'isMandatoryMfaSetup' => self::isMandatoryMfaSetup($scopes),
                'showRecoveryLinks' => ! in_array(ApplicantEmailVerification::class, $scopes, true),
            ]))
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_AFTER, fn (): HtmlString => new HtmlString(
                view('filament.components.drawer-close', ['inline' => true])->render(),
            ));
    }

    /** Concise panel-level meta description for auth and workspace pages. */
    private static function panelMetaDescription(Panel $panel): string
    {
        return match ($panel->getId()) {
            'admin' => 'Servitech Institute Asia Inc. — Sign in to the staff and academic operations workspace (TALA).',
            'student' => 'Servitech Institute Asia Inc. — Sign in to the Student Hub for enrollment, class schedules, grades, and fees.',
            'applicant' => 'Servitech Institute Asia Inc. — Apply online or track your admission application.',
            default => 'Servitech Institute Asia Inc. — Academic operations and admissions portal (TALA).',
        };
    }

    /** School-first identity; the Applicant top bar carries the signed-in Applicant's name instead (#59 F65, #61). */
    private static function brand(Panel $panel): View
    {
        return view('components.tala-panel-brand', [
            'workspace' => $panel->getBrandName(),
        ]);
    }

    /** @return array<string, array{label: string, destination: string, panel: string}> */
    private static function availableContexts(Panel $panel): array
    {
        if (self::isMandatoryMfaSetupRoute()) {
            return [];
        }

        $user = $panel->auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return app(WorkspaceContextResolver::class)->availableContexts($user);
    }

    private static function publicAssetVersion(string $relativePath): string
    {
        $path = public_path($relativePath);

        return is_file($path) ? (string) filemtime($path) : '1';
    }

    private static function isApplicantPanel(Panel $panel): bool
    {
        return $panel->getId() === 'applicant';
    }

    private static function isStudentPanel(Panel $panel): bool
    {
        return $panel->getId() === 'student';
    }

    /** The user's current selected staff workspace within the shared admin panel, not merely a held role. */
    private static function selectedStaffContext(Panel $panel): ?string
    {
        $user = $panel->auth()->user();
        if ($panel->getId() !== 'admin' || ! $user instanceof User) {
            return null;
        }

        $resolver = app(WorkspaceContextResolver::class);
        $contexts = $resolver->availableContexts($user);

        return $resolver->selected($user) ?? (count($contexts) === 1 ? array_key_first($contexts) : null);
    }

    /** The Registrar top bar (#80) only shows while Registrar is the user's current selected workspace. */
    private static function isRegistrarWorkspace(Panel $panel): bool
    {
        return self::selectedStaffContext($panel) === User::StaffRoleRegistrar;
    }

    /** The remaining staff workspaces (#80) share one generic top bar, keyed by a short workspace slug. */
    private static function otherStaffWorkspace(Panel $panel): ?string
    {
        return match (self::selectedStaffContext($panel)) {
            User::StaffRoleAccounting => 'accounting',
            User::StaffRoleFaculty => 'faculty',
            User::StaffRoleAcademicHead => 'academic-head',
            User::StaffRoleSystemSuperAdmin => 'system-admin',
            default => null,
        };
    }

    private static function otherStaffRoleLabel(Panel $panel): ?string
    {
        return match (self::selectedStaffContext($panel)) {
            User::StaffRoleAccounting => 'Accounting',
            User::StaffRoleFaculty => 'Faculty',
            User::StaffRoleAcademicHead => 'Academic Head',
            User::StaffRoleSystemSuperAdmin => 'System Admin',
            default => null,
        };
    }

    /** Whether this panel/workspace renders a sticky top bar instead of the plain mobile-only brand identity. */
    private static function hasWorkspaceTopBar(Panel $panel): bool
    {
        return self::isApplicantPanel($panel) || self::isRegistrarWorkspace($panel)
            || self::otherStaffWorkspace($panel) !== null || self::isStudentPanel($panel);
    }

    private static function staffName(Panel $panel): ?string
    {
        $user = $panel->auth()->user();

        return $user instanceof User && filled($user->name) ? (string) $user->name : null;
    }

    private static function studentNumber(Panel $panel): ?string
    {
        $user = $panel->auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $number = $user->studentProfile?->student_number;

        return filled($number) ? (string) $number : null;
    }

    private static function unreadNotificationsCount(Panel $panel): int
    {
        if (self::isMandatoryMfaSetupRoute() || ! $panel->hasDatabaseNotifications()) {
            return 0;
        }

        $user = $panel->auth()->user();

        if (! $user instanceof User) {
            return 0;
        }

        $query = $user->unreadNotifications()
            ->where('data->format', 'filament');

        $activeContext = match ($panel->getId()) {
            'student' => 'student',
            'applicant' => 'applicant',
            default => self::selectedStaffContext($panel),
        };

        if ($activeContext !== null) {
            WorkspaceNotificationMeta::applyWorkspaceScope($query, $activeContext);
        }

        return (int) $query->count();
    }

    /** @return array<string, int> */
    private static function unreadCountsByWorkspace(Panel $panel): array
    {
        if (self::isMandatoryMfaSetupRoute()) {
            return [];
        }

        $user = $panel->auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return WorkspaceNotificationMeta::unreadCountsByWorkspace($user);
    }

    private static function applicantName(Panel $panel): ?string
    {
        $user = $panel->auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        if (filled($user->name)) {
            return (string) $user->name;
        }

        $application = $user->currentAdmissionApplication;
        $name = trim(implode(' ', array_filter([$application?->first_name, $application?->last_name], filled(...))));

        return $name !== '' ? $name : null;
    }

    private static function workspaceContext(Panel $panel): string
    {
        if ($panel->getId() !== 'admin' || ! $panel->auth()->user() instanceof User) {
            return (string) str($panel->getBrandName())->after(' — ');
        }

        $label = User::staffRoleOptions()[self::selectedStaffContext($panel) ?? ''] ?? null;

        return $label !== null ? $label.' workspace' : 'Choose a workspace';
    }

    public static function isMandatoryMfaSetupRoute(): bool
    {
        return \Filament\Support\original_request()->routeIs('filament.*.auth.multi-factor-authentication.set-up-required');
    }

    /** @param array<class-string> $scopes */
    private static function isMandatoryMfaSetup(array $scopes): bool
    {
        return self::isMandatoryMfaSetupRoute()
            || collect($scopes)->contains(
                fn (string $scope): bool => $scope === SetUpRequiredMultiFactorAuthentication::class
                    || is_subclass_of($scope, SetUpRequiredMultiFactorAuthentication::class),
            );
    }

    /** @param array<class-string> $scopes */
    private static function usesAuthDesigner(array $scopes): bool
    {
        return collect($scopes)->contains(fn (string $scope): bool => method_exists($scope, 'getAuthDesignerConfig'));
    }

    /** @return list<class-string> */
    private static function catalogStylesheetScopes(): array
    {
        return [
            CatalogCurriculaWorkbench::class,
            ProgramResource::class,
            CourseResource::class,
            CurriculumVersionResource::class,
            ImportClassGrades::class,
            StudentProfileResource::class,
            AcademicApprovals::class,
        ];
    }

    /** @return list<class-string> */
    private static function timetableStylesheetScopes(): array
    {
        return [
            TermPlanningWorkbench::class,
            TermTimetable::class,
            ScheduleGenerationRunResource::class,
            SchedulingDemandResource::class,
            FacultyOverview::class,
            FacultySchedule::class,
            ViewEnrollment::class,
            AcademicApprovals::class,
            StudentEnrollmentPage::class,
            StudentScheduleViewPage::class,
            ApplicantDashboard::class,
            ApplicantEnrollment::class,
        ];
    }

    /** @return list<class-string> */
    private static function termPlanningStylesheetScopes(): array
    {
        return [
            TermPlanningCluster::class,
            TermPlanningWorkbench::class,
            TermOverview::class,
            TermCalendar::class,
            TermClasses::class,
            TermResources::class,
            TermTimetable::class,
            TermResource::class,
            AcademicYearResource::class,
            SectionResource::class,
            TermOfferingResource::class,
            SchedulingDemandResource::class,
            ScheduleGenerationRunResource::class,
            RoomResource::class,
            CalendarEventResource::class,
            FacultyQualificationResource::class,
            FacultyTermLoadOverrideResource::class,
            AdmissionApplicationResource::class,
            AdmissionCycleResource::class,
            SchoolResources::class,
            AcademicApprovals::class,
            FacultyOverview::class,
            FacultySchedule::class,
            FacultyAcademicCalendar::class,
            FacultyGradeRoster::class,
            MyAvailability::class,
            StudentScheduleViewPage::class,
            StudentLifecycleChangeResource::class,
            GovernanceAudit::class,
        ];
    }
}
