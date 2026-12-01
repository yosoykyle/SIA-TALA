<?php

namespace App\Filament\Applicant\Pages;

use App\Models\AdmissionApplication;
use App\Models\AdmissionRequirement;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApplicationCorrectionRequest;
use App\Models\DocumentEvidence;
use App\Models\OfficialCredentialResult;
use App\Models\PreliminaryEvidenceReview;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\User;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use App\Support\AdmissionEvidenceViewer;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class Requirements extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Requirements';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.applicant.pages.requirements';

    #[Url(as: 'application')]
    public ?int $sourceApplicationId = null;

    /** @var array<string, mixed> */
    protected array $requestCache = [];

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getBreadcrumbs(): array
    {
        return [Dashboard::getUrl(['application' => $this->sourceApplicationId ?? $this->application()?->id]) => 'Application status', 'Documents'];
    }

    public function getTitle(): string
    {
        return 'Documents';
    }

    public function getSubheading(): ?string
    {
        $application = $this->application();
        if (! $application instanceof AdmissionApplication) {
            return null;
        }

        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $clearance = app(ReadyApplicantProjectionQuery::class)->forApplication($application)['clearance_result'] ?? null;

            return match ($clearance) {
                RegistrarEnrollmentClearance::ResultCleared => 'You are admitted and cleared for enrollment. Your uploaded copies and paper checks stay here for your records.',
                'ActionNeeded' => 'You are admitted, and the Registrar needs something before enrollment clearance.',
                default => 'You are admitted. Bring the papers below so the Registrar can clear you for enrollment.',
            };
        }

        if ($application->application_state === AdmissionApplication::StateActionNeeded) {
            $activeCorrection = $application->correctionRequests
                ->where('state', ApplicationCorrectionRequest::StateActive)
                ->sortByDesc('sequence')
                ->first();
            $hasEvidenceCorrection = $activeCorrection?->items
                ->where('scope_type', ApplicationCorrectionItem::ScopeEvidence)
                ->isNotEmpty() ?? false;

            return $hasEvidenceCorrection
                ? 'The Registrar asked you to replace a copy. The one to fix is marked below.'
                : 'The Registrar asked you to update details in your application form.';
        }

        return match ($application->application_state) {
            AdmissionApplication::StateDraft => 'Your uploads appear here after you submit your application.',
            AdmissionApplication::StateSubmitted => 'The copies you uploaded, the papers to bring, and what the Registrar thinks of each.',
            AdmissionApplication::StateNotAdmitted => 'Your application was rejected. Your uploaded copies stay here for your records.',
            AdmissionApplication::StateWithdrawn => 'You withdrew this application. Your uploaded copies stay here for your records.',
            default => null,
        };
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('receipt')->label('View receipt')->icon('heroicon-o-document-text')->color('gray')->outlined()
            ->visible(fn (): bool => $this->application()?->current_submission_version_id !== null)
            ->url(fn (): string => SubmissionReceipt::getUrl(['application' => $this->application()->id, 'version' => $this->application()->current_submission_version_id]))];
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasRole('applicant');
    }

    public function application(): ?AdmissionApplication
    {
        if (array_key_exists('application', $this->requestCache)) {
            return $this->requestCache['application'];
        }

        $query = AdmissionApplication::query()
            ->canonical()
            ->with([
                'admissionCycle',
                'currentSubmissionVersion.requirementSet.requirements',
                'evidenceVersions.admissionRequirement',
                'evidenceVersions.preliminaryReviews',
                'credentialResults.requirement',
                'credentialResults.successor',
                'enrollmentClearances.recorder',
                'correctionRequests.items.admissionRequirement',
            ])
            ->where('user_id', Auth::id());

        return $this->requestCache['application'] = $this->sourceApplicationId !== null
            ? $query->findOrFail($this->sourceApplicationId)
            : $query->latest('updated_at')->first();
    }

    public function table(Table $table): Table
    {
        $application = $this->application();
        $rows = collect($application ? $this->preliminaryRows($application) : [])
            ->keyBy(fn (array $row): int => $row['requirement']->id);
        $row = fn (AdmissionRequirement $record): array => $rows->get($record->id, []);

        return $table
            ->query(AdmissionRequirement::query()->whereIn('id', $rows->keys()))
            ->defaultSort('display_order')
            ->paginated(false)
            ->heading('Uploaded copies')
            ->description($application !== null && in_array($application->application_state, [AdmissionApplication::StateNotAdmitted, AdmissionApplication::StateWithdrawn], true)
                ? 'These copies remain with your submitted application history.'
                : 'The Registrar checks each copy you uploaded. If one needs fixing, it is marked here.')
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('label')->label('Review copy')->weight('semibold')->wrap(),
                        TextColumn::make('review_result')
                            ->label('Result')
                            ->state(fn (AdmissionRequirement $record): string => $this->resultLabel($row($record)['result'] ?? 'NotSubmitted'))
                            ->badge()
                            ->color(fn (AdmissionRequirement $record): string => $this->resultColor($row($record)['result'] ?? 'NotSubmitted')),
                        TextColumn::make('last_review_update')
                            ->label('Last update')
                            ->state(fn (AdmissionRequirement $record) => $row($record)['updated_at'] ?? null)
                            ->dateTime('M j, Y · g:i A')->timezone('Asia/Manila')
                            ->placeholder('No copy submitted'),
                    ])->space(1),
                    TextColumn::make('instruction')
                        ->label('Instruction')
                        ->state(fn (AdmissionRequirement $record): string => ($row($record)['instruction'] ?? '') ?: ($row($record)['action'] ?? ''))
                        ->description(fn (AdmissionRequirement $record): string => filled($row($record)['instruction'] ?? null) ? $row($record)['action'] : '')
                        ->wrap()
                        ->visible($rows->contains(fn (array $item): bool => filled($item['instruction']) || filled($item['action']))),
                ])->from('md'),
            ])
            ->recordActions([
                AdmissionEvidenceViewer::configure(Action::make('viewReviewCopy')
                    ->label('View copy')
                    ->color('gray')->outlined()->button()
                    ->icon('heroicon-o-eye')
                    ->extraAttributes(fn (AdmissionRequirement $record): array => ['aria-label' => e('View '.$record->label.' private copy')])
                    ->visible(fn (AdmissionRequirement $record): bool => AdmissionEvidenceViewer::canView($row($record)['evidence'] ?? null)),
                    fn (AdmissionRequirement $record): ?DocumentEvidence => $row($record)['evidence'] ?? null),
                Action::make('downloadReviewCopy')
                    ->label('Download private copy')
                    ->color('gray')->outlined()->button()
                    ->icon('heroicon-o-arrow-down-tray')
                    ->extraAttributes(fn (AdmissionRequirement $record): array => ['aria-label' => e('Download '.$record->label.' private copy')])
                    ->visible(fn (AdmissionRequirement $record): bool => ($row($record)['evidence'] ?? null) instanceof DocumentEvidence)
                    ->url(fn (AdmissionRequirement $record): ?string => ($row($record)['evidence'] ?? null) instanceof DocumentEvidence
                        ? route('admissions.evidence.download', ['evidence' => $row($record)['evidence']])
                        : null),
            ])
            ->emptyStateHeading('No uploads needed')
            ->emptyStateDescription('Your application did not need any uploaded copies.')
            ->emptyState(view('filament.partials.collection-empty-state'));
    }

    /** Opens one of the Applicant's own copies in the shared document viewer sheet (#94). */
    public function viewEvidenceAction(): Action
    {
        $resolveEvidence = function (array $arguments): ?DocumentEvidence {
            $evidenceId = (int) ($arguments['evidence'] ?? 0);
            $loaded = $this->application()?->evidenceVersions->firstWhere('id', $evidenceId);

            if ($loaded instanceof DocumentEvidence) {
                return $loaded;
            }

            return DocumentEvidence::query()
                ->with('admissionRequirement')
                ->whereKey($evidenceId)
                ->whereHas('admissionApplication', fn ($query) => $query->where('user_id', Auth::id()))
                ->first();
        };

        return AdmissionEvidenceViewer::privateCopyName(
            AdmissionEvidenceViewer::configure(Action::make('viewEvidence')->label('View')->color('gray')->outlined()->size('sm')->icon('heroicon-m-eye'), $resolveEvidence),
            $resolveEvidence,
        );
    }

    /** Applicant-facing tone for a review result: success, warning or neutral. */
    public function resultTone(string $result): string
    {
        return match ($this->resultColor($result)) {
            'success' => 'success',
            'warning' => 'warning',
            default => 'neutral',
        };
    }

    /** @return array<int, array{requirement: AdmissionRequirement, evidence: ?DocumentEvidence, result: string, instruction: string, updated_at: mixed, action: string}> */
    public function preliminaryRows(AdmissionApplication $application): array
    {
        $requirements = $application->currentSubmissionVersion?->requirementSet?->requirements
            ?->where('requires_preliminary_evidence', true)
            ->sortBy('display_order') ?? collect();

        return $requirements->map(function (AdmissionRequirement $requirement) use ($application): array {
            $evidence = $application->evidenceVersions
                ->where('admission_requirement_id', $requirement->id)
                ->sortByDesc('id')
                ->first();
            $review = $evidence instanceof DocumentEvidence ? $application->currentPreliminaryReview($evidence) : null;
            $result = $review instanceof PreliminaryEvidenceReview
                ? $review->result
                : ($evidence instanceof DocumentEvidence
                    ? ($evidence->reviewed_by !== null && $evidence->reviewed_at !== null ? 'LegacyReviewRecorded' : 'AwaitingReview')
                    : 'NotSubmitted');

            return [
                'requirement' => $requirement,
                'evidence' => $evidence,
                'result' => $result,
                'instruction' => $review instanceof PreliminaryEvidenceReview && filled($review->reason)
                    ? $review->reason
                    : ($evidence === null ? $requirement->applicant_instructions : ''),
                'updated_at' => $review instanceof PreliminaryEvidenceReview
                    ? $review->reviewed_at
                    : ($evidence instanceof DocumentEvidence ? $evidence->uploaded_at : null),
                'action' => $application->application_state === AdmissionApplication::StateActionNeeded
                    && $application->correctionRequests->where('state', ApplicationCorrectionRequest::StateActive)
                        ->contains(fn (ApplicationCorrectionRequest $request): bool => $request->items
                            ->where('scope_type', ApplicationCorrectionItem::ScopeEvidence)
                            ->contains('admission_requirement_id', $requirement->id))
                    ? 'Open the application form to replace this copy.'
                    : '',
            ];
        })->values()->all();
    }

    /**
     * Official papers the submitted requirement set asks the Applicant to hand over in person. A paper due before
     * enrollment reads as passed once the current, source-matching Registrar clearance is recorded as Cleared.
     *
     * @return list<array{requirement_id: int, label: string, state: string, color: string, onsite: bool, due: string, instructions: ?string}>
     */
    public function onSiteItems(AdmissionApplication $application): array
    {
        $requirements = $application->currentSubmissionVersion?->requirementSet?->requirements
            ?->filter(fn (AdmissionRequirement $requirement): bool => $requirement->isOnSite())
            ->sortBy('display_order') ?? collect();

        if ($requirements->isEmpty()) {
            return [];
        }

        $isCleared = app(ReadyApplicantProjectionQuery::class)->forApplication($application)['clearance_result'] === RegistrarEnrollmentClearance::ResultCleared;
        $currentResults = $application->relationLoaded('credentialResults')
            ? $application->credentialResults->filter(fn (OfficialCredentialResult $result): bool => $result->relationLoaded('successor') ? $result->successor === null : ! $result->successor()->exists())
            : $application->credentialResults()->whereDoesntHave('successor')->get();
        $held = $currentResults
            ->where('result', OfficialCredentialResult::ResultAuthorizedException)
            ->keyBy('admission_requirement_id');
        $passed = $currentResults
            ->where('result', OfficialCredentialResult::ResultVerified)
            ->pluck('admission_requirement_id')
            ->map(fn (mixed $id): int => (int) $id);

        return $requirements->map(function (AdmissionRequirement $requirement) use ($held, $passed, $isCleared): array {
            $heldResult = $held->get($requirement->id);
            $due = $heldResult instanceof OfficialCredentialResult
                ? ($heldResult->exception_expires_at !== null
                    ? 'Still owed · bring it by '.$heldResult->exception_expires_at->timezone(config('app.display_timezone'))->format('M j, Y')
                    : 'Still owed')
                : $requirement->applicantOnSiteDueLabel();

            return [
                'requirement_id' => (int) $requirement->id,
                'label' => $requirement->label,
                'onsite' => true,
                'due' => $due,
                'instructions' => $requirement->applicant_instructions,
                // #103 Scope 7: after clearance, a paper the Registrar has not ticked is still To be followed.
                ...match (true) {
                    $passed->contains((int) $requirement->id) => ['state' => 'Passed on-site', 'color' => 'success'],
                    $heldResult instanceof OfficialCredentialResult || $isCleared => ['state' => 'To be followed', 'color' => 'warning'],
                    default => ['state' => 'To be passed on-site', 'color' => 'info'],
                },
            ];
        })->values()->all();
    }

    public function resultLabel(string $result): string
    {
        return match ($result) {
            'AwaitingReview' => 'Waiting for Registrar',
            'NotSubmitted' => 'Not uploaded',
            'LegacyReviewRecorded' => 'Checked earlier',
            PreliminaryEvidenceReview::ResultAccepted => 'Accepted',
            OfficialCredentialResult::ResultAuthorizedException => 'On hold — still owed',
            default => ucfirst(str($result)->headline()->lower()->toString()),
        };
    }

    public function resultColor(string $result): string
    {
        return match ($result) {
            PreliminaryEvidenceReview::ResultAccepted,
            OfficialCredentialResult::ResultVerified => 'success',
            OfficialCredentialResult::ResultAuthorizedException,
            PreliminaryEvidenceReview::ResultActionNeeded,
            OfficialCredentialResult::ResultActionNeeded => 'warning',
            OfficialCredentialResult::ResultNotYetDue => 'gray',
            default => 'gray',
        };
    }
}
