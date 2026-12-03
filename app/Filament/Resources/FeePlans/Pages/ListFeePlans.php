<?php

namespace App\Filament\Resources\FeePlans\Pages;

use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\FeePlans\FeePlanResource;
use App\Filament\Resources\FeePlans\Schemas\FeePlanForm;
use App\Models\FeePlan;
use App\Models\Program;
use App\Models\Term;
use App\Models\User;
use App\Support\SafeUserNotification;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

class ListFeePlans extends ListRecords
{
    protected static string $resource = FeePlanResource::class;

    #[Url(as: 'scope')]
    public ?string $scope = null;

    protected bool $feePlanWorkspaceWasOpen = false;

    private ?bool $multipleTermsCache = null;

    private bool $activeTermResolved = false;

    private ?Term $activeTermCache = null;

    private ?int $draftFeePlanCountCache = null;

    private ?int $outsideDraftFeePlanCountCache = null;

    public function mount(): void
    {
        parent::mount();

        $explicitTerm = request()->query('term');
        if (filled($explicitTerm) && ! filled(data_get($this->tableFilters, 'term.value'))) {
            $termId = (int) $explicitTerm;
            if (Term::query()->whereKey($termId)->exists()) {
                $this->scope = null;
                $filters = $this->tableFilters ?? [];
                data_set($filters, 'term.value', (string) $termId);
                $this->tableFilters = $filters;
            }
        }

        $hasExplicitScope = $this->scope === 'all'
            || filled($this->tableSearch)
            || $this->hasActiveFilterValue('term')
            || $this->hasActiveFilterValue('program')
            || $this->hasActiveFilterValue('state');

        if (! $hasExplicitScope) {
            $activeTerm = $this->activeFeePlanTerm();
            if ($activeTerm instanceof Term) {
                $filters = $this->tableFilters ?? [];
                data_set($filters, 'term.value', (string) $activeTerm->id);
                $this->tableFilters = $filters;
            } else {
                $this->scope = $this->hasMultipleTerms() ? 'all' : null;
            }
        }

        $createProgram = request()->query('create_program');
        if (filled($createProgram) && Program::query()->whereKey((int) $createProgram)->exists()) {
            $resolvedTermId = filled($explicitTerm) && Term::query()->whereKey((int) $explicitTerm)->exists()
                ? (int) $explicitTerm
                : $this->activeFeePlanTerm()?->id;

            $this->mountAction('createDraft', array_filter([
                'program_id' => (int) $createProgram,
                'term_id' => $resolvedTermId,
            ], static fn (?int $value): bool => $value !== null));
        }
    }

    private function flushFeePlanScopeCache(): void
    {
        $this->draftFeePlanCountCache = null;
        $this->outsideDraftFeePlanCountCache = null;
    }

    public function updatingTableFilters(): void
    {
        $this->feePlanWorkspaceWasOpen = ! $this->feePlanGateActive();
    }

    public function updatedTableFilters(): void
    {
        parent::updatedTableFilters();

        if (filled(data_get($this->tableFilters, 'term.value'))) {
            $this->scope = null;
        } elseif ($this->feePlanWorkspaceWasOpen && $this->hasMultipleTerms() && ! $this->hasFeePlanScopeOrSearch()) {
            $this->scope = 'all';
        }

        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function updatedTableSearch(): void
    {
        parent::updatedTableSearch();

        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function getTitle(): string
    {
        return 'Fee plans';
    }

    public function getSubheading(): ?string
    {
        return 'Set tuition, fees, and due dates per program and term. Published plans auto-fill standard student assessments.';
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [
            EnrollmentResource::getUrl('index') => 'Overview',
            'Fee plans',
        ];
    }

    public function hasMultipleTerms(): bool
    {
        return $this->multipleTermsCache ??= Term::query()->count() > 1;
    }

    /** @return list<array<string, mixed>> */
    public function readinessAlerts(): array
    {
        return app(EnrollmentStartReadinessQuery::class)->accountingReadinessAlerts();
    }

    public function createFeePlanFor(int $programId, int $termId): void
    {
        $this->mountAction('createDraft', [
            'program_id' => $programId,
            'term_id' => $termId,
        ]);
    }

    public function hasActiveFilterValue(string $name): bool
    {
        $state = $this->tableFilters[$name] ?? null;

        if (! is_array($state)) {
            return filled($state);
        }

        return collect(Arr::dot($state))->contains(fn (mixed $value): bool => filled($value));
    }

    public function hasFeePlanScopeOrSearch(): bool
    {
        if ($this->scope === 'all') {
            return true;
        }

        if ($this->hasTableSearch()) {
            return true;
        }

        return $this->hasActiveFilterValue('term')
            || $this->hasActiveFilterValue('program')
            || $this->hasActiveFilterValue('state');
    }

    public function feePlanGateActive(): bool
    {
        return false;
    }

    public function activeFeePlanTerm(): ?Term
    {
        if (! $this->activeTermResolved) {
            $this->activeTermResolved = true;
            $this->activeTermCache = Term::query()
                ->where('state', Term::StateActive)
                ->latest('starts_on')
                ->first();
        }

        return $this->activeTermCache;
    }

    public function draftFeePlanCount(): int
    {
        return $this->draftFeePlanCountCache ??= FeePlan::query()
            ->where('state', FeePlan::StateDraft)
            ->count();
    }

    public function outsideDraftFeePlanCount(): int
    {
        if ($this->outsideDraftFeePlanCountCache !== null) {
            return $this->outsideDraftFeePlanCountCache;
        }

        $totalDrafts = $this->draftFeePlanCount();

        if ($totalDrafts === 0) {
            return $this->outsideDraftFeePlanCountCache = 0;
        }

        $termId = filled($this->tableFilters['term']['value'] ?? null) ? (int) $this->tableFilters['term']['value'] : null;
        $programId = filled($this->tableFilters['program']['value'] ?? null) ? (int) $this->tableFilters['program']['value'] : null;
        $state = filled($this->tableFilters['state']['value'] ?? null) ? (string) $this->tableFilters['state']['value'] : null;

        if ($state !== null && $state !== FeePlan::StateDraft) {
            return $this->outsideDraftFeePlanCountCache = $totalDrafts;
        }

        if ($termId === null && $programId === null) {
            return $this->outsideDraftFeePlanCountCache = 0;
        }

        $inScopeDrafts = FeePlan::query()
            ->where('state', FeePlan::StateDraft)
            ->when($termId !== null, fn ($query) => $query->where('term_id', $termId))
            ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
            ->count();

        return $this->outsideDraftFeePlanCountCache = max(0, $totalDrafts - $inScopeDrafts);
    }

    /**
     * @return array{title: ?string, meta: ?string, icon: string}
     */
    public function feePlanScopeDetails(): array
    {
        $termId = filled($this->tableFilters['term']['value'] ?? null) ? (int) $this->tableFilters['term']['value'] : null;
        $programId = filled($this->tableFilters['program']['value'] ?? null) ? (int) $this->tableFilters['program']['value'] : null;
        $state = filled($this->tableFilters['state']['value'] ?? null) ? (string) $this->tableFilters['state']['value'] : null;

        $term = $termId !== null ? Term::query()->with('academicYear')->find($termId) : null;
        $programLabel = $programId !== null ? Program::query()->whereKey($programId)->value('name') : null;
        $stateLabel = $state !== null ? AccountingDisplay::feePlanStatusPluralLabel($state) : null;

        if ($term !== null) {
            $metaParts = array_values(array_filter([
                $term->academicYear?->label,
                $programLabel,
                $stateLabel,
            ], filled(...)));

            return [
                'title' => $term->label,
                'meta' => $metaParts !== [] ? implode(' · ', $metaParts) : null,
                'icon' => 'heroicon-o-calendar-days',
            ];
        }

        $metaParts = array_values(array_filter([$programLabel, $stateLabel], filled(...)));

        return [
            'title' => $this->hasMultipleTerms() ? 'All terms' : 'All fee plans',
            'meta' => $metaParts !== [] ? implode(' · ', $metaParts) : null,
            'icon' => 'heroicon-o-funnel',
        ];
    }

    public function selectFeePlanTerm(int $termId): void
    {
        if (! Term::query()->whereKey($termId)->exists()) {
            return;
        }

        $this->scope = null;
        $filters = $this->tableFilters ?? [];
        data_set($filters, 'term.value', (string) $termId);
        $this->getTableFiltersForm()->fill($filters);
        $this->handleTableFilterUpdates();
        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function showAllTerms(): void
    {
        $this->scope = 'all';
        $this->tableFilters = [
            'term' => ['value' => null],
            'program' => ['value' => filled($this->tableFilters['program']['value'] ?? null) ? (string) $this->tableFilters['program']['value'] : null],
            'state' => ['value' => filled($this->tableFilters['state']['value'] ?? null) ? (string) $this->tableFilters['state']['value'] : null],
        ];
        $this->getTableFiltersForm()->fill($this->tableFilters);
        $this->handleTableFilterUpdates();
        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function showDraftFeePlans(): void
    {
        $this->scope = 'all';
        $this->tableSearch = '';
        $this->tableFilters = [
            'term' => ['value' => null],
            'program' => ['value' => null],
            'state' => ['value' => FeePlan::StateDraft],
        ];
        $this->getTableFiltersForm()->fill($this->tableFilters);
        $this->handleTableFilterUpdates();
        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function changeFeePlanTerm(): void
    {
        $this->showAllTerms();
    }

    public function clearFeePlanFilters(): void
    {
        $this->scope = $this->hasMultipleTerms() ? 'all' : null;
        $this->resetTableFiltersForm();
        $this->resetTableSearch();
        $this->resetPage();
        $this->flushFeePlanScopeCache();
        $this->flushCachedTableRecords();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            SchemaView::make('filament.admin.fee-plans.styles'),
            SchemaView::make('filament.admin.fee-plans.readiness-alerts')
                ->key('fee-plans-readiness-alerts'),
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            SchemaView::make('filament.admin.fee-plans.collection-controls')
                ->key('fee-plans-scope-bar'),
            EmbeddedTable::make()
                ->key('fee-plans-embedded-table'),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    /** @return list<Action|ActionGroup> */
    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('changeTerm')
                    ->label('Change term')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->visible(fn (): bool => $this->hasMultipleTerms())
                    ->modalHeading('Switch term')
                    ->modalDescription('Choose a term to filter fee plans, or show all terms.')
                    ->modalWidth(Width::Medium)
                    ->modalSubmitActionLabel('Apply term')
                    ->fillForm(fn (): array => [
                        'term_id' => filled(data_get($this->tableFilters, 'term.value'))
                            ? (int) data_get($this->tableFilters, 'term.value')
                            : null,
                    ])
                    ->schema([
                        Select::make('term_id')
                            ->label('Term')
                            ->placeholder('All terms')
                            ->searchable()
                            ->options(fn (): array => Term::query()
                                ->with('academicYear')
                                ->orderByDesc('starts_on')
                                ->get()
                                ->mapWithKeys(fn (Term $term): array => [
                                    $term->getKey() => collect([$term->academicYear?->label, $term->label])->filter()->implode(' · '),
                                ])
                                ->all()),
                    ])
                    ->action(function (array $data): void {
                        $termId = filled($data['term_id'] ?? null) ? (int) $data['term_id'] : null;
                        if ($termId === null) {
                            $this->showAllTerms();

                            return;
                        }

                        $this->selectFeePlanTerm($termId);
                    }),
                Action::make('showAllTerms')
                    ->label('All terms')
                    ->icon(Heroicon::OutlinedQueueList)
                    ->visible(fn (): bool => $this->hasActiveFilterValue('term'))
                    ->action(fn () => $this->showAllTerms()),
            ])
                ->label(fn (): string => $this->hasActiveFilterValue('term')
                    ? ($this->feePlanScopeDetails()['title'] ?? 'Term scope')
                    : 'All terms')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->button()
                ->visible(fn (): bool => $this->hasMultipleTerms() || $this->hasActiveFilterValue('term')),
            Action::make('createDraft')
                ->label('New draft')
                ->icon(Heroicon::Plus)
                ->modalHeading('New fee plan draft')->modalDescription('Set fixed or per-unit charges and when they must be paid. Approval is recorded before publication.')
                ->modalWidth(Width::FiveExtraLarge)->stickyModalHeader()->stickyModalFooter()->modalFooterActionsAlignment(Alignment::End)->modalSubmitActionLabel('Save draft')
                ->schema(fn (Action $action): array => FeePlanForm::components(
                    includeScope: true,
                    includeTermId: filled($action->getArguments()['term_id'] ?? null)
                        ? (int) $action->getArguments()['term_id']
                        : (filled(data_get($this->tableFilters, 'term.value')) ? (int) data_get($this->tableFilters, 'term.value') : null),
                    includeProgramId: filled($action->getArguments()['program_id'] ?? null)
                        ? (int) $action->getArguments()['program_id']
                        : null,
                ))
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    $rows = FeePlanForm::rows($data);
                    try {
                        $plan = app(CreateFeePlanDraft::class)->execute(
                            Program::query()->findOrFail($data['program_id']),
                            Term::query()->findOrFail($data['term_id']),
                            $rows['charges'],
                            $actor,
                            $rows['obligations'],
                        );
                    } catch (ValidationException $exception) {
                        SafeUserNotification::sendValidationError(
                            title: 'Draft was not saved',
                            exception: $exception,
                        );
                        throw $exception;
                    }
                    Notification::make()->title('Fee plan draft created')->body('Review the charges and payment schedule, then publish when approved.')->success()->send();
                    $url = FeePlanResource::getUrl('view', ['record' => $plan]);
                    $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
                }),
        ];
    }
}
