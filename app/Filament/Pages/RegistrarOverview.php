<?php

namespace App\Filament\Pages;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\AdmissionCycles\AdmissionCycleResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\Term;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class RegistrarOverview extends Page
{
    protected static ?string $slug = 'registrar-overview';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = -10;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.registrar-overview';

    public string $lookupSearch = '';

    private bool $activeTermResolved = false;

    private ?Term $activeTermMemo = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->hasRole(User::StaffRoleRegistrar)) {
            return false;
        }

        $contexts = app(WorkspaceContextResolver::class);
        $selected = $contexts->selected($user);

        if ($selected === null) {
            $available = $contexts->availableContexts($user);
            $selected = count($available) === 1 ? array_key_first($available) : null;
        }

        return $selected === User::StaffRoleRegistrar;
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function getHeading(): string|Htmlable
    {
        return 'Registrar Overview';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $activeTerm = $this->activeTerm();

        return $activeTerm instanceof Term
            ? collect([$activeTerm->label, $activeTerm->academicYear?->name])->filter()->implode(' · ')
            : 'Daily learner operations and institutional setup status.';
    }

    public function searchLearner(): void
    {
        $query = trim($this->lookupSearch);
        if ($query === '') {
            return;
        }

        if (str_starts_with(strtoupper($query), 'APP-')) {
            $application = AdmissionApplication::query()
                ->where('application_reference', strtoupper($query))
                ->first();

            if ($application instanceof AdmissionApplication) {
                $url = AdmissionApplicationResource::getUrl('view', ['record' => $application]);
                $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

                return;
            }

            $url = ListAdmissionApplications::getUrl(['search' => $query]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }

        $url = GradesAndCompletion::getUrl(['viewTab' => 'academic-progress', 'search' => $query]);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $badgeCounts = app(NavigationBadgeCounts::class);
        $admissions = $badgeCounts->admissions();
        $enrollment = $badgeCounts->registrarEnrollment();
        $grades = $badgeCounts->registrarGrades();

        $admissionsAction = (int) ($admissions['action'] ?? 0);
        $enrollmentAction = (int) ($enrollment['total'] ?? 0);
        $gradesAction = (int) ($grades['grade_review'] ?? 0) + (int) ($grades['inc_corrections'] ?? 0);
        $torAction = (int) ($grades['completion_tor'] ?? 0);

        $priorityLane = match (true) {
            $admissionsAction > 0 => 'admissions',
            $enrollmentAction > 0 => 'enrollment',
            $gradesAction > 0 => 'grades',
            $torAction > 0 => 'tor',
            default => null,
        };

        $activeTerm = $this->activeTerm();
        $setupFindings = [];

        if ($activeTerm instanceof Term) {
            $missingPlans = app(EnrollmentStartReadinessQuery::class)->accountingReadinessAlerts();
            if ($missingPlans !== []) {
                $setupFindings[] = [
                    'reason' => count($missingPlans).' '.(count($missingPlans) === 1 ? 'term has' : 'terms have').' programs without a published Fee Plan.',
                    'owner' => 'Accounting Office',
                    'next_action' => 'Coordinate with Accounting to publish missing Fee Plans so students can enroll.',
                    'fix' => [
                        'label' => 'Open Term Planning',
                        'url' => TermOverview::getUrl(),
                    ],
                ];
            }
        } else {
            $setupFindings[] = [
                'reason' => 'No active term is currently published.',
                'owner' => 'Registrar Office',
                'next_action' => 'Open Term Planning to set up and activate the current academic term.',
                'fix' => [
                    'label' => 'Open Term Planning',
                    'url' => TermOverview::getUrl(),
                ],
            ];
        }

        $openCycles = AdmissionCycle::query()
            ->where('state', AdmissionCycle::StatePublished)
            ->count();

        return [
            'activeTerm' => $activeTerm,
            'totalPending' => $admissionsAction + $enrollmentAction + $gradesAction + $torAction,
            'admissionsAction' => $admissionsAction,
            'admissionsDetail' => ($admissions['needs_review'] ?? 0).' to review · '.($admissions['official_credentials'] ?? 0).' clearance',
            'enrollmentAction' => $enrollmentAction,
            'enrollmentDetail' => collect([
                ($enrollment['prepare'] ?? 0).' to prepare',
                ($enrollment['issues'] ?? 0).' issues',
                ($enrollment['ready'] ?? 0) > 0 ? ($enrollment['ready'] ?? 0).' ready to finalize' : null,
            ])->filter()->implode(' · '),
            'gradesAction' => $gradesAction,
            'gradesDetail' => ($grades['grade_review'] ?? 0).' class rosters · '.($grades['inc_corrections'] ?? 0).' INC',
            'torAction' => $torAction,
            'priorityLane' => $priorityLane,
            'setupFindings' => $setupFindings,
            'openCycles' => $openCycles,
            'urls' => [
                'admissions' => ListAdmissionApplications::getUrl(['tab' => 'needs_review']),
                'enrollment' => EnrollmentResource::getUrl('index', [
                    'tab' => ($enrollment['prepare'] ?? 0) > 0
                        ? 'ready_to_prepare'
                        : (((int) ($enrollment['issues'] ?? 0) + (int) ($enrollment['ready'] ?? 0)) > 0 ? 'placement_shortages' : 'ready_to_prepare'),
                ]),
                'grades' => GradesAndCompletion::getUrl(['viewTab' => 'grade-review']),
                'records' => GradesAndCompletion::getUrl(['viewTab' => 'academic-progress']),
                'tor' => CompletionAndTor::getUrl(),
                'catalog' => CatalogCurriculaWorkbench::getUrl(),
                'resources' => SchoolResources::getUrl(),
                'planning' => TermOverview::getUrl(),
                'cycles' => AdmissionCycleResource::getUrl(),
                'applications' => AdmissionApplicationResource::getUrl('index'),
            ],
        ];
    }

    private function activeTerm(): ?Term
    {
        if ($this->activeTermResolved) {
            return $this->activeTermMemo;
        }

        $this->activeTermResolved = true;

        return $this->activeTermMemo = Term::query()
            ->with('academicYear')
            ->where('state', Term::StateActive)
            ->orderByDesc('starts_on')
            ->first();
    }
}
