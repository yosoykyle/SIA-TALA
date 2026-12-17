<?php

namespace App\Providers;

use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Integrations\SchedulingSolver\CloudRunIdTokenProvider;
use App\Actions\Integrations\SchedulingSolver\CloudRunSchedulingSolverClient;
use App\Actions\Integrations\SchedulingSolver\GoogleServiceAccountCloudRunIdTokenProvider;
use App\Actions\Integrations\SchedulingSolver\LocalHttpSchedulingSolverClient;
use App\Actions\Integrations\SchedulingSolver\LocalStubSchedulingSolverClient;
use App\Actions\Integrations\SchedulingSolver\SchedulingSolverClient;
use App\Filament\Pages\FacultySchedule;
use App\Http\Responses\ContextualFilamentLoginResponse;
use App\Listeners\LogAuthenticationActivity;
use App\Models\AcademicYear;
use App\Models\AccountingAdjustment;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\CalendarEvent;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseDropRecord;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumVersion;
use App\Models\DuplicateProfileResolution;
use App\Models\Enrollment;
use App\Models\FacultyQualification;
use App\Models\FacultyTermLoadOverride;
use App\Models\FeeRule;
use App\Models\FinancialAccommodation;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\IncCompletionSubmission;
use App\Models\IncDeadlineAmendment;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\PaymentScheduleRow;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\ProgramShiftCreditEntry;
use App\Models\RegistrationCreditEvaluation;
use App\Models\RegistrationCreditLine;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Policies\AcademicYearPolicy;
use App\Policies\AccountingAdjustmentPolicy;
use App\Policies\ActivityPolicy;
use App\Policies\AssessmentLinePolicy;
use App\Policies\AssessmentPolicy;
use App\Policies\CalendarEventPolicy;
use App\Policies\CoursePolicy;
use App\Policies\CourseSpecificationPolicy;
use App\Policies\CurriculumVersionPolicy;
use App\Policies\DuplicateProfileResolutionPolicy;
use App\Policies\FacultyQualificationPolicy;
use App\Policies\FacultyTermLoadOverridePolicy;
use App\Policies\FeeRulePolicy;
use App\Policies\FinancialAccommodationPolicy;
use App\Policies\LedgerEntryPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PaymentScheduleRowPolicy;
use App\Policies\ProgramPolicy;
use App\Policies\RolePolicy;
use App\Policies\RoomPolicy;
use App\Policies\ScheduleGenerationRunPolicy;
use App\Policies\SchedulingDemandPolicy;
use App\Policies\SectionDeliveryGroupPolicy;
use App\Policies\SectionMeetingPolicy;
use App\Policies\SectionPolicy;
use App\Policies\TermPolicy;
use App\Support\ActiveRoleSuspensionRegistry;
use App\Support\NavigationBadgeCounts;
use App\Support\SafeUserNotification;
use App\Support\TalaPanelTheme;
use Database\Seeders\Commands\SeedClientAcceptanceBaseline;
use Database\Seeders\Commands\SeedTAL96D4BAcceptanceState;
use Database\Seeders\Commands\SeedTAL96D5BAcceptanceState;
use Database\Seeders\Commands\SeedTAL96D5E1Exploration;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as FilamentLoginResponse;
use Filament\Pages\BasePage;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsIconAlias;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ActiveRoleSuspensionRegistry::class);
        $this->app->scoped(NavigationBadgeCounts::class);
        $this->app->rebinding('request', fn (): null => $this->app->forgetInstance(NavigationBadgeCounts::class));
        $this->app->rebinding('originalRequest', fn (): null => $this->app->forgetInstance(NavigationBadgeCounts::class));

        $this->app->singleton(FilamentLoginResponse::class, ContextualFilamentLoginResponse::class);

        $this->app->singleton(CloudRunIdTokenProvider::class, function (): CloudRunIdTokenProvider {
            return new GoogleServiceAccountCloudRunIdTokenProvider(
                credentialsPath: config('tala_integrations.scheduling_solver.credentials_path') !== null
                    ? (string) config('tala_integrations.scheduling_solver.credentials_path')
                    : null,
            );
        });

        $this->app->singleton(CloudRunSchedulingSolverClient::class, function ($app): CloudRunSchedulingSolverClient {
            return new CloudRunSchedulingSolverClient(
                idTokenProvider: $app->make(CloudRunIdTokenProvider::class),
                baseUrl: config('tala_integrations.scheduling_solver.url') !== null
                    ? (string) config('tala_integrations.scheduling_solver.url')
                    : null,
                audience: config('tala_integrations.scheduling_solver.audience') !== null
                    ? (string) config('tala_integrations.scheduling_solver.audience')
                    : null,
                timeoutSeconds: (int) config('tala_integrations.scheduling_solver.timeout_seconds', 330),
                connectTimeoutSeconds: (int) config('tala_integrations.scheduling_solver.connect_timeout_seconds', 10),
            );
        });

        $this->app->singleton(LocalHttpSchedulingSolverClient::class, function ($app): LocalHttpSchedulingSolverClient {
            return new LocalHttpSchedulingSolverClient(
                baseUrl: config('tala_integrations.scheduling_solver.url') !== null
                    ? (string) config('tala_integrations.scheduling_solver.url')
                    : null,
                timeoutSeconds: (int) config('tala_integrations.scheduling_solver.timeout_seconds', 330),
                connectTimeoutSeconds: (int) config('tala_integrations.scheduling_solver.connect_timeout_seconds', 10),
                environment: $app->environment(),
            );
        });

        $this->app->singleton(SchedulingSolverClient::class, function ($app): SchedulingSolverClient {
            return match (config('tala_integrations.scheduling_solver.driver', 'local_stub')) {
                'local_stub' => new LocalStubSchedulingSolverClient,
                'local_http' => $app->make(LocalHttpSchedulingSolverClient::class),
                'cloud_run' => $app->make(CloudRunSchedulingSolverClient::class),
                default => throw new InvalidArgumentException('Unsupported TALA scheduling solver driver configured.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentTimezone::set((string) config('app.display_timezone', 'Asia/Manila'));
        config(['livewire.navigate.progress_bar_color' => 'var(--tala-brand-foreground)']);
        Action::configureUsing(TalaPanelTheme::configureActionModal(...));
        BasePage::$reportValidationErrorUsing = static function (ValidationException $exception): void {
            SafeUserNotification::reportValidationException($exception);
        };
        Livewire::listen('exception', static function (object $component, Throwable $exception): void {
            if ($exception instanceof ValidationException) {
                SafeUserNotification::reportValidationException($exception, $component);
            }
        });
        Table::configureUsing(function (Table $table): void {
            $table
                ->columnManager(false)
                ->paginationPageOptions([10, 15, 25, 50])
                ->defaultPaginationPageOption(15);
        });
        FilamentView::registerRenderHook(
            TablesRenderHook::CONTENT_BEFORE,
            fn () => view('filament.components.table-loading'),
        );
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_START,
            fn () => view('filament.components.faculty-schedule-view-toggle'),
            scopes: FacultySchedule::class,
        );
        FilamentIcon::register([
            PanelsIconAlias::SIDEBAR_COLLAPSE_BUTTON => view('filament.components.icons.sidebar-collapse'),
            PanelsIconAlias::SIDEBAR_COLLAPSE_BUTTON_RTL => view('filament.components.icons.sidebar-collapse'),
            PanelsIconAlias::SIDEBAR_EXPAND_BUTTON => view('filament.components.icons.sidebar-expand'),
            PanelsIconAlias::SIDEBAR_EXPAND_BUTTON_RTL => view('filament.components.icons.sidebar-expand'),
        ]);

        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(AccountingAdjustment::class, AccountingAdjustmentPolicy::class);
        Gate::policy(FeeRule::class, FeeRulePolicy::class);
        Gate::policy(FinancialAccommodation::class, FinancialAccommodationPolicy::class);
        Gate::policy(Assessment::class, AssessmentPolicy::class);
        Gate::policy(AssessmentLine::class, AssessmentLinePolicy::class);
        Gate::policy(PaymentScheduleRow::class, PaymentScheduleRowPolicy::class);
        Gate::policy(LedgerEntry::class, LedgerEntryPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(SchedulingDemand::class, SchedulingDemandPolicy::class);
        Gate::policy(ScheduleGenerationRun::class, ScheduleGenerationRunPolicy::class);
        Gate::policy(Section::class, SectionPolicy::class);
        Gate::policy(SectionDeliveryGroup::class, SectionDeliveryGroupPolicy::class);
        Gate::policy(SectionMeeting::class, SectionMeetingPolicy::class);
        Gate::policy(Program::class, ProgramPolicy::class);
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
        Gate::policy(Term::class, TermPolicy::class);
        Gate::policy(CalendarEvent::class, CalendarEventPolicy::class);
        Gate::policy(Room::class, RoomPolicy::class);
        Gate::policy(FacultyQualification::class, FacultyQualificationPolicy::class);
        Gate::policy(FacultyTermLoadOverride::class, FacultyTermLoadOverridePolicy::class);
        Gate::policy(Course::class, CoursePolicy::class);
        Gate::policy(CourseSpecification::class, CourseSpecificationPolicy::class);
        Gate::policy(CurriculumVersion::class, CurriculumVersionPolicy::class);
        Gate::policy(DuplicateProfileResolution::class, DuplicateProfileResolutionPolicy::class);

        Event::listen(Login::class, [LogAuthenticationActivity::class, 'handleLogin']);
        Event::listen(Logout::class, [LogAuthenticationActivity::class, 'handleLogout']);
        Event::listen(Failed::class, [LogAuthenticationActivity::class, 'handleFailed']);
        Event::listen(Verified::class, [LogAuthenticationActivity::class, 'handleVerified']);
        Event::listen(RequestHandled::class, fn (): null => $this->app->forgetInstance(NavigationBadgeCounts::class));

        if ($this->app->runningInConsole() && ! $this->app->isProduction()) {
            $this->commands([
                SeedClientAcceptanceBaseline::class,
                SeedTAL96D4BAcceptanceState::class,
                SeedTAL96D5BAcceptanceState::class,
                SeedTAL96D5E1Exploration::class,
            ]);
        }

        foreach ([
            ClassOfferingTeachingAssignment::class,
            GradeOutcomeEvent::class,
            GradeRoster::class,
            GradeRosterRow::class,
            IncCompletionSubmission::class,
            IncDeadlineAmendment::class,
        ] as $facultyBadgeSourceModel) {
            $facultyBadgeSourceModel::saved(fn (): null => $this->app->forgetInstance(NavigationBadgeCounts::class));
            $facultyBadgeSourceModel::deleted(fn (): null => $this->app->forgetInstance(NavigationBadgeCounts::class));
        }

        foreach ([
            CourseEnrollment::class,
            CourseDropRecord::class,
            Enrollment::class,
            GradeOutcomeEvent::class,
            GradeRosterRow::class,
            IncDeadlineAmendment::class,
            PriorAcademicCredit::class,
            ProgramShiftCreditEntry::class,
            RegistrationCreditEvaluation::class,
            RegistrationCreditLine::class,
            StudentLifecycleChange::class,
            StudentProfile::class,
            Term::class,
        ] as $projectionSourceModel) {
            $projectionSourceModel::saved(static fn (): null => OfficialCourseResultProjection::clearCache());
            $projectionSourceModel::deleted(static fn (): null => OfficialCourseResultProjection::clearCache());
        }
    }
}
