<?php

namespace App\Filament\Resources\Enrollments\Pages;

use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithAccountingEnrollmentActions;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithEnrollmentAdjustmentsAndLateAuthority;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithEnrollmentPresentation;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithRegistrarEnrollmentActions;
use App\Models\CourseDropRecord;
use App\Models\Enrollment;
use App\Models\Section;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class ViewEnrollment extends ViewRecord
{
    use HasAcademicOversightReturn;
    use InteractsWithAccountingEnrollmentActions;
    use InteractsWithEnrollmentAdjustmentsAndLateAuthority;
    use InteractsWithEnrollmentPresentation;
    use InteractsWithRegistrarEnrollmentActions;
    use WithPagination;

    protected static string $resource = EnrollmentResource::class;

    /** @var array<string, array{reason: string, resolved: bool}|null> */
    private array $regularPreparationBlockers = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $advisedSuggestions = [];

    /** @var array{sections: Collection<int, Section>, meetings: Collection}|null */
    protected ?array $classChoiceContext = null;

    /** @var array{initial:bool,adjustment:bool,course_drop:?CourseDropRecord,categories:list<string>}|null */
    protected ?array $individualAssessmentContext = null;

    protected ?bool $reservedInitialContext = null;

    /** @var array<string, mixed>|null */
    protected ?array $accountingContext = null;

    /** @var array<string, mixed> */
    private array $accountingMemo = [];

    private bool $nextQueueRecordResolved = false;

    private ?int $nextQueueRecordCache = null;

    #[Url(as: 'view', except: 'overview', history: true)]
    public string $enrollmentView = 'overview';

    #[Url(as: 'queue')]
    public ?string $returnQueue = null;

    #[Locked]
    public ?string $fromTab = null;

    #[Locked]
    public ?string $fromTerm = null;

    #[Locked]
    public ?string $fromProgram = null;

    #[Locked]
    public ?string $fromSearch = null;

    /** @var array{event_id:int,source_fingerprint:string,current_result_id:?int,account_id:int}|array{} */
    #[Locked]
    public array $reviewedLifecycleChange = [];

    /** @var array<string, string> */
    #[Locked]
    public array $reviewedLifecycleFinancialSources = [];

    /** @var array<string, string> */
    #[Locked]
    public array $lifecycleFinancialSourceOptions = [];

    #[Url(as: 'proof')]
    public ?int $paymentProofId = null;

    #[Locked]
    public bool $financeExportFailed = false;

    /** @var array<int, string> Reviewed coverage ID to source fingerprint, fixed when the reversal form opens. */
    #[Locked]
    public array $reviewedCoverage = [];

    /** @var array<int, string> Reviewed payment ID to source fingerprint, fixed when the refund form opens. */
    #[Locked]
    public array $reviewedPayments = [];

    /** @var array<string, mixed> Reviewed assessment and retained sources, fixed when the reconciliation form opens. */
    #[Locked]
    public array $reviewedReconciliation = [];

    /** @var array<string, mixed> Exact confirmed registration change reviewed when Accounting opens the form. */
    #[Locked]
    public array $reviewedNoCostChange = [];

    /** @var array<string, mixed> Exact registration change fixed when its late-approval form opens. */
    #[Locked]
    public array $reviewedLateChange = [];

    /** @var array<string, mixed> Exact eligible change/drop approvals reviewed by the current action. */
    #[Locked]
    public array $reviewedRegistrationLateAuthorities = [];

    /** @var array<string, mixed> Exact unused reopening authorities reviewed by the current action. */
    #[Locked]
    public array $reviewedLateReopenAuthorities = [];

    /** @var int|null Exact source bound after recording approval in this mounted flow. */
    #[Locked]
    public ?int $continuedLateReopenAuthorityId = null;

    #[Locked]
    public ?int $reviewedProposalVersionId = null;

    /** @var array{submission:int,lock:int,evaluation:?int}|null */
    #[Locked]
    public ?array $reviewedAcademicEvaluation = null;

    /** @var array{change_type:string,current_course_enrollment_id:?int,cor_id:int,lock_version:int,pending_adjustment_id:?int,revise_proposal_id:?int}|null */
    #[Locked]
    public ?array $reviewedAdjustmentRequest = null;

    /** @var array<string, mixed> */
    #[Url]
    public array $returnFilters = [];

    #[Url]
    public ?string $returnSearch = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if ($this->isAccountingActor() && ! $this->isAccountingWorkspace()) {
            $tab = request()->query('from_tab') ?? request()->query('tab');
            if ($this->fromTab === null && is_string($tab) && $tab !== 'overview' && in_array($tab, ListEnrollments::ACCOUNTING_TAB_KEYS, true)) {
                $this->fromTab = $tab;
            }
            $term = request()->query('from_term') ?? request()->query('term');
            if ($this->fromTerm === null && is_string($term) && $term !== '') {
                $this->fromTerm = $term;
            }
            $program = request()->query('from_program');
            if ($this->fromProgram === null && is_string($program) && $program !== '') {
                $this->fromProgram = $program;
            }
            $search = request()->query('from_search');
            if ($this->fromSearch === null && is_string($search) && $search !== '') {
                $this->fromSearch = $search;
            }
        }
        $this->reviewedProposalVersionId = $this->getRecord()->current_proposal_version_id;
    }

    public function getRecord(): Enrollment
    {
        $record = parent::getRecord();
        abort_unless($record instanceof Enrollment, 404);

        return $record;
    }

    protected function getHeaderActions(): array
    {
        $actions = $this->enrollmentHeaderActions();

        return $this->usesEnrollmentRecordLayout()
            ? array_values(array_filter($actions, fn ($action): bool => ! ($action instanceof Action && $action->getName() === 'backToEnrollment')))
            : $actions;
    }
}
