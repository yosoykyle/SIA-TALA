<?php

namespace App\Filament\Pages;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Grades\CurrentClassRosterOutput;
use App\Actions\Grades\FinalResultPolicy;
use App\Actions\Grades\GradeChangeRequestService;
use App\Actions\Grades\GradeRosterLockedException;
use App\Actions\Grades\GradeWindowService;
use App\Actions\Grades\IncDeadlineService;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Actions\Grades\SubmitGradeRoster;
use App\Actions\Grades\SubmitIncCompletion;
use App\Filament\Resources\GradeRosters\Actions\ExportClassRosterAction;
use App\Filament\Resources\GradeRosters\Tables\ReleasedResultsTable;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\GradeChangeRequest;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\IncCompletionSubmission;
use App\Models\IncDeadlineAmendment;
use App\Models\LateGradeAuthorization;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\FacultyActiveTermResolver;
use App\Support\FacultyGradeWork;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;
use RuntimeException;

/** @property Schema $form */
class FacultyGradeRoster extends Page implements HasTable
{
    use InteractsWithTable {
        handleTableFilterUpdates as protected parentHandleTableFilterUpdates;
    }

    private const EditableStates = [
        GradeRoster::StateDraft,
        GradeRoster::StateReturned,
        GradeRoster::StateLateNotSubmitted,
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static string|\UnitEnum|null $navigationGroup = 'Faculty';

    protected static ?string $navigationLabel = 'Class list & grades';

    protected static ?string $title = 'Class list & grades';

    protected string $view = 'filament.pages.faculty-grade-roster';

    protected array $extraBodyAttributes = ['class' => 'tala-faculty-membership-page'];

    #[Url(except: 'all')]
    public string $queue = 'all';

    #[Url(as: 'term', except: '')]
    public string $classTerm = '';

    #[Url(as: 'q', except: '')]
    public string $classSearch = '';

    public int $classPage = 1;

    #[Locked]
    public ?int $rosterId = null;

    #[Locked]
    public bool $rosterEditable = false;

    #[Locked]
    public int $reviewedVersion = 0;

    /** @var list<int> */
    #[Locked]
    public array $editableRowIds = [];

    #[Locked]
    public ?int $selectedStudentId = null;

    public string $studentSearch = '';

    public bool $needsChangesOnly = false;

    public bool $ungradedOnly = false;

    public int $studentPage = 1;

    #[Locked]
    public string $savedDraftSignature = '';

    #[Locked]
    public ?string $draftSaveError = null;

    /**
     * True when the last save or submit failed in a way a retry can never fix
     * (class changed, grade entry closed, access changed); the page offers Reload.
     */
    #[Locked]
    public bool $draftSaveBlocked = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    private static ?int $registeredToolbarHookManagerId = null;

    /** @var array<int,array<string,mixed>> */
    private array $membershipSnapshots = [];

    /** @var array<int, string>|null */
    private ?array $cachedIncCompletionOptions = null;

    /** @var array<int, array<string, mixed>> */
    private array $rowPresentationCache = [];

    /** @var array<string, string>|null */
    private ?array $cachedFinalResultOptions = null;

    /** @var Collection<int, Term>|null */
    private ?Collection $cachedAssignedTerms = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $indexRowMetaCache = null;

    private ?Term $cachedActiveScopeTerm = null;

    private bool $resolvedActiveScopeTerm = false;

    /** @var array<int, int>|null */
    private ?array $cachedQueueRosterIds = null;

    private ?string $cachedQueueKey = null;

    private ?int $cachedAccessibleRosterCount = null;

    private ?bool $cachedHasCoFacultyAssignments = null;

    public function getTitle(): string
    {
        return $this->selectedRoster()?->termOffering?->curriculumEntry?->courseSpecification?->title ?? 'Class list & grades';
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        $roster = $this->selectedRoster();

        if (! $roster instanceof GradeRoster) {
            return [];
        }

        $classCrumb = collect([
            $roster->termOffering?->curriculumEntry?->courseSpecification?->course?->code,
            $roster->section?->code,
        ])->filter()->implode(' · ') ?: $this->getTitle();

        if ($this->accessibleRosterCount() > 1) {
            $queueParam = request()->query('queue');
            $backLabel = match ($queueParam) {
                'needs-action' => 'Needs action',
                'inc' => 'INC follow-up',
                default => 'All classes',
            };
            $backParams = in_array($queueParam, ['needs-action', 'inc'], true)
                ? ['queue' => $queueParam]
                : ['classes' => 1];

            return [
                static::getUrl($backParams) => $backLabel,
                $classCrumb,
            ];
        }

        return [$classCrumb];
    }

    public function getSubheading(): string|HtmlString|null
    {
        $roster = $this->selectedRoster();

        if ($roster === null) {
            return 'Choose a class to view students or enter grades.';
        }

        $contextLine = collect([
            $roster->termOffering?->term?->academicYear?->label,
            $roster->termOffering?->term?->label,
        ])->filter()->implode(' · ');

        $statusColor = match ($roster->state) {
            GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted => 'warning',
            GradeRoster::StateReleased => 'success',
            GradeRoster::StateSubmitted => 'info',
            default => 'gray',
        };

        $statusLabel = match ($roster->state) {
            GradeRoster::StateReturned => 'Changes requested',
            GradeRoster::StateReleased => $roster->released_at
                ? 'Released · '.$roster->released_at->copy()->timezone('Asia/Manila')->format('M j, Y')
                : 'Released',
            GradeRoster::StateSubmitted => $roster->submitted_at
                ? 'Submitted · '.$roster->submitted_at->copy()->timezone('Asia/Manila')->format('M j, Y')
                : 'Submitted for Registrar review',
            GradeRoster::StateLateNotSubmitted => 'Submission overdue',
            default => 'Draft',
        };

        $entryWindow = app(GradeWindowService::class)->entryContext($roster);
        $isEntryOpen = (bool) ($entryWindow['is_open'] ?? false);
        $isLateAuthorized = $isEntryOpen && ($entryWindow['basis'] ?? '') === 'Authorized late grade entry';
        $closesAt = $entryWindow['closes_at'] ?? null;
        $entryHeadline = $isEntryOpen
            ? ($isLateAuthorized ? 'Authorized late grade entry open' : 'Grade entry open')
            : ($closesAt ? 'Grade entry closed' : 'Grade entry not open');
        $entryTimeText = $closesAt
            ? ($isEntryOpen ? 'Closes ' : 'Closed ').$closesAt->copy()->timezone('Asia/Manila')->format('M j, Y, g:i A')
            : 'Dates not configured';

        $badgesHtml = Blade::render(
            '<div class="faculty-class-header-badges" role="status">'
            .'<x-filament::badge :color="$statusColor">{{ $statusLabel }}</x-filament::badge>'
            .'<span @class([\'faculty-entry-window-pill\', \'tabular-nums\', \'is-open\' => $isEntryOpen && ! $isLateAuthorized, \'is-late\' => $isLateAuthorized, \'is-closed\' => ! $isEntryOpen])>'
            .'<x-filament::icon :icon="$isEntryOpen ? \'heroicon-m-clock\' : \'heroicon-m-lock-closed\'" class="size-4" aria-hidden="true" />'
            .'<strong>{{ $entryHeadline }}</strong>'
            .'<span>· {{ $entryTimeText }}</span>'
            .'</span>'
            .'</div>',
            compact('statusColor', 'statusLabel', 'isEntryOpen', 'isLateAuthorized', 'entryHeadline', 'entryTimeText'),
        );

        return new HtmlString('<span>'.e($contextLine).'</span>'.$badgesHtml);
    }

    /** @return array<string,mixed>|null */
    private function classMembership(): ?array
    {
        if ($this->rosterId === null) {
            return null;
        }
        if (! array_key_exists($this->rosterId, $this->membershipSnapshots)) {
            $roster = $this->accessibleRosters()->find($this->rosterId);
            if (! $roster instanceof GradeRoster) {
                return null;
            }
            $this->authorize('view', $roster);
            $this->membershipSnapshots[$this->rosterId] = app(CurrentClassRosterOutput::class)->membershipSnapshot($roster, $this->authenticatedUser());
            $this->membershipSnapshots[$this->rosterId]['roster']->loadMissing(['teachingAssignment', 'termOffering.term.academicYear']);
        }

        return $this->membershipSnapshots[$this->rosterId];
    }

    protected function getViewData(): array
    {
        $this->normalizeQueue();
        $explicitTermFilter = $this->resolvedExplicitTermFilter();
        $search = $this->resolvedClassSearch();
        $terms = collect();
        $classRows = collect();
        $classPaginator = null;
        $activeScopeTerm = null;
        $scopeTitle = null;
        $scopeMeta = null;

        if ($this->rosterId === null) {
            $terms = $this->assignedTerms();
            $resolver = app(FacultyActiveTermResolver::class);
            $activeScopeTerm = $this->resolvedActiveScopeTerm($terms, $resolver);

            [$scopeTitle, $scopeMeta] = $this->buildIndexScopeSummary(
                $resolver,
                $terms,
                $activeScopeTerm,
                $explicitTermFilter,
            );

            $tableRecords = $this->getTableRecords();
            if ($tableRecords instanceof AbstractPaginator) {
                $classPaginator = $tableRecords;
                $classPaginator
                    ->withPath(static::getUrl())
                    ->appends(array_filter([
                        'classes' => 1,
                        'queue' => $this->queue !== 'all' ? $this->queue : null,
                        'term' => $explicitTermFilter > 0 ? $explicitTermFilter : null,
                        'q' => $search !== '' ? $search : null,
                    ], fn (mixed $value): bool => $value !== null));
            }

            $metaMap = $this->ensureIndexRowMetaLoaded();
            $recordCollection = $tableRecords instanceof Paginator ? $tableRecords->getCollection() : $tableRecords;
            $classRows = $recordCollection
                ->map(fn (GradeRoster $roster): ?array => $metaMap[$roster->id] ?? null)
                ->filter()
                ->values();
        }

        $membership = $this->classMembership();
        $selectedRoster = $membership['roster'] ?? null;
        $changeRequestService = app(GradeChangeRequestService::class);
        $openReopeningRequest = $selectedRoster instanceof GradeRoster
            ? $changeRequestService->openReopeningRequest($selectedRoster)
            : null;
        $latestReopeningRequest = $selectedRoster instanceof GradeRoster
            ? ($openReopeningRequest ?? $changeRequestService->latestReopeningRequest($selectedRoster))
            : null;
        $canRequestReopening = $selectedRoster instanceof GradeRoster
            && ! $openReopeningRequest instanceof GradeChangeRequest
            && $changeRequestService->canRequestReopening($selectedRoster, $this->authenticatedUser());

        return [
            'entryWindow' => $membership ? app(GradeWindowService::class)->entryContext($membership['roster']) : null,
            'membership' => $membership,
            'openReopeningRequest' => $openReopeningRequest,
            'latestReopeningRequest' => $latestReopeningRequest,
            'canRequestReopening' => $canRequestReopening,
            'classRows' => $classRows,
            'classPaginator' => $classPaginator,
            'classTerms' => $terms,
            'classTermFilter' => $explicitTermFilter,
            'classSearch' => $search,
            'activeScopeTerm' => $activeScopeTerm,
            'scopeTitle' => $scopeTitle,
            'scopeMeta' => $scopeMeta,
            'hasActiveClassFilters' => $this->hasActiveClassIndexFilters(),
            'isStudentListFiltered' => $this->rosterId !== null && $this->isStudentListFiltered(),
            'workspace' => $this->rosterId !== null ? $this->studentWorkspace() : null,
        ];
    }

    public static function canAccess(): bool
    {
        return FacultyOverview::canAccess();
    }

    public function booted(): void
    {
        $this->registerStudentToolbarHeadingHook();
    }

    public function mount(): void
    {
        $this->normalizeQueue();

        if ($this->classTerm === '' && request()->query('term') !== null) {
            $this->classTerm = (string) request()->query('term');
        } elseif ($this->classTerm === '' && request()->integer('termId') > 0) {
            $requestedTermId = request()->integer('termId');
            $hasAssignedTerm = $this->accessibleRosters()
                ->whereHas('termOffering', fn (Builder $query): Builder => $query->where('term_id', $requestedTermId))
                ->exists();
            if ($hasAssignedTerm) {
                $this->classTerm = (string) $requestedTermId;
            }
        }
        if ($this->classSearch === '' && request()->query('q') !== null) {
            $this->classSearch = (string) request()->query('q');
        }

        $this->classPage = max(1, request()->integer('page', 1));

        $requestedRosterId = request()->integer('roster');
        $this->rosterId = $requestedRosterId > 0
            ? $this->accessibleRosters()->findOrFail($requestedRosterId)->id
            : ($this->rosterId !== null && ! request()->boolean('classes')
                ? $this->accessibleRosters()->findOrFail($this->rosterId)->id
                : (! request()->boolean('classes') && $this->queue === 'all' && $this->accessibleRosters()->count() === 1
                    ? $this->accessibleRosters()->value('grade_rosters.id')
                    : null));

        if ($this->rosterId === null) {
            $this->tableRecordsPerPage = 8;
            if (is_numeric($this->classTerm) && (int) $this->classTerm > 0 && $this->assignedTerms()->contains('id', (int) $this->classTerm)) {
                $this->tableFilters = array_replace_recursive($this->tableFilters ?? [], [
                    'term' => ['value' => (string) (int) $this->classTerm],
                ]);
            }
            if (trim($this->classSearch) !== '') {
                $this->tableSearch = trim($this->classSearch);
            }
            if ($this->classPage > 1) {
                $this->setLivewirePage($this->classPage, 'page');
            }
        }

        $this->fillRosterForm();
        $selected = $this->selectedRoster();
        $this->needsChangesOnly = $this->canEditSelectedRoster() && $selected instanceof GradeRoster && FacultyGradeWork::hasChangesRequested($selected);
        if ($this->rosterId !== null && $this->needsChangesOnly) {
            $this->tableFilters = array_replace_recursive($this->tableFilters ?? [], [
                'result_status' => ['value' => 'needs_changes'],
            ]);
        }
        $this->selectFirstVisibleStudent();
    }

    public function setQueue(string $queue): void
    {
        $this->queue = $queue;
        $this->updatedQueue();
    }

    public function updatedQueue(): void
    {
        $this->normalizeQueue();
        $this->resetIndexTableState();
    }

    public function updatedClassTerm(): void
    {
        $this->tableFilters = array_replace_recursive($this->tableFilters ?? [], [
            'term' => ['value' => $this->classTerm !== '' ? $this->classTerm : null],
        ]);
        $this->resetIndexTableState();
    }

    protected function handleTableFilterUpdates(): void
    {
        if ($this->rosterId !== null) {
            $status = (string) ($this->tableFilters['result_status']['value'] ?? '');
            $this->needsChangesOnly = $status === 'needs_changes';
            $this->ungradedOnly = $status === 'ungraded';
            $this->studentPage = 1;
            $this->flushCachedTableRecords();

            $this->parentHandleTableFilterUpdates();
            $this->selectFirstVisibleStudent();

            return;
        }

        $this->classTerm = (string) ($this->tableFilters['term']['value'] ?? '');
        $this->resetIndexTableState(resetPage: false);

        $this->parentHandleTableFilterUpdates();
    }

    public function updatedClassSearch(): void
    {
        $this->classSearch = mb_substr($this->classSearch, 0, 200);
        $this->tableSearch = $this->classSearch;
        $this->resetIndexTableState();
    }

    public function updatedTableSearch(): void
    {
        if ($this->rosterId !== null) {
            $this->studentSearch = mb_substr((string) ($this->tableSearch ?? ''), 0, 200);
            $this->studentPage = 1;
            $this->flushCachedTableRecords();
            $this->resetPage($this->getTablePaginationPageName());
            $this->selectFirstVisibleStudent();

            return;
        }

        $this->classSearch = mb_substr((string) ($this->tableSearch ?? ''), 0, 200);
        $this->resetIndexTableState(resetPage: false);
    }

    public function clearClassFilters(): void
    {
        $this->queue = 'all';
        $this->classTerm = '';
        $this->classSearch = '';
        $this->tableSearch = '';
        $this->tableFilters = null;
        $this->resetIndexTableState();
    }

    public function table(Table $table): Table
    {
        if ($this->rosterId !== null) {
            return $this->studentGradeSheetTable($table);
        }

        return $this->classIndexTable($table);
    }

    private function classIndexTable(Table $table): Table
    {
        return $table
            ->extraAttributes(['class' => 'tala-data-table'])
            ->defaultPaginationPageOption(8)
            ->paginationPageOptions([8, 10, 25, 50])
            ->query(fn (): Builder => $this->indexTableQuery())
            ->searchable([fn (Builder $query, string $search): Builder => $this->applyIndexSearch($query, $search)])
            ->searchPlaceholder('Search subject or section')
            ->stackedOnMobile()
            ->deferFilters(false)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filters')->color('gray')->labeledFrom(null))
            ->filters([
                SelectFilter::make('term')
                    ->label('Term')
                    ->placeholder('All assigned terms')
                    ->options(fn (): array => $this->assignedTerms()
                        ->mapWithKeys(fn (Term $term): array => [
                            (string) $term->id => collect([$term->academicYear?->label, $term->label])->filter()->implode(' · '),
                        ])
                        ->all())
                    ->visible(fn (): bool => $this->assignedTerms()->count() > 1 || in_array($this->queue, ['needs-action', 'inc'], true))
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('grade_status')
                    ->label('Grade status')
                    ->placeholder('All statuses')
                    ->options([
                        GradeRoster::StateDraft => 'Draft',
                        GradeRoster::StateReturned => 'Changes requested',
                        GradeRoster::StateSubmitted => 'Submitted for review',
                        GradeRoster::StateReleased => 'Released',
                        GradeRoster::StateLateNotSubmitted => 'Overdue',
                    ])
                    ->hidden(fn (): bool => $this->queue === 'inc')
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('grade_rosters.state', (string) $data['value'])
                        : $query),
                SelectFilter::make('assignment_role')
                    ->label('Teaching role')
                    ->placeholder('All roles')
                    ->options([
                        'designated' => 'Designated faculty',
                        'co_faculty' => 'Co-faculty (view-only)',
                    ])
                    ->visible(fn (): bool => $this->hasCoFacultyAssignments())
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'designated' => $query->whereIn(
                            'grade_rosters.section_id',
                            ClassOfferingTeachingAssignment::query()
                                ->select('section_id')
                                ->where('faculty_user_id', Auth::id())
                                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                                ->where('role', ClassOfferingTeachingAssignment::RoleDesignated),
                        ),
                        'co_faculty' => $query->whereIn(
                            'grade_rosters.section_id',
                            ClassOfferingTeachingAssignment::query()
                                ->select('section_id')
                                ->where('faculty_user_id', Auth::id())
                                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                                ->where('role', ClassOfferingTeachingAssignment::RoleCoFaculty),
                        ),
                        default => $query,
                    }),
            ])
            ->columns([
                TextColumn::make('subject')
                    ->label('Subject')
                    ->state(fn (GradeRoster $record): string => $record->termOffering?->curriculumEntry?->courseSpecification?->title ?? 'Untitled subject')
                    ->description(fn (GradeRoster $record): ?string => $record->termOffering?->curriculumEntry?->courseSpecification?->course?->code)
                    ->weight('semibold')
                    ->wrap(),
                TextColumn::make('section.code')
                    ->label('Section')
                    ->description(function (GradeRoster $record): ?string {
                        if (! $this->showTermPerIndexRow()) {
                            return null;
                        }

                        $term = $record->termOffering?->term;

                        return collect([$term?->academicYear?->label, $term?->label])->filter()->implode(' · ') ?: null;
                    })
                    ->wrap(),
                TextColumn::make('students')
                    ->label('Students')
                    ->state(function (GradeRoster $record): string {
                        $meta = $this->indexRowMeta($record);
                        if (! ($meta['current'] ?? false)) {
                            return 'Update needed';
                        }

                        $count = (int) ($meta['count'] ?? 0);

                        return $count > 0 ? number_format($count) : '0 students';
                    })
                    ->description(function (GradeRoster $record): ?string {
                        $meta = $this->indexRowMeta($record);
                        if (! ($meta['current'] ?? false) || (int) ($meta['count'] ?? 0) === 0) {
                            return null;
                        }

                        return ($meta['graded'] ?? 0).' of '.($meta['count'] ?? 0).' graded';
                    })
                    ->extraHeaderAttributes(['class' => 'text-end'])
                    ->extraCellAttributes(['class' => 'text-end tabular-nums'])
                    ->alignEnd(),
                TextColumn::make('grade_status')
                    ->label('Grade status')
                    ->badge()
                    ->state(fn (GradeRoster $record): string => $this->indexRowStatus($record)['label'])
                    ->color(fn (GradeRoster $record): string => $this->indexRowStatus($record)['color'])
                    ->description(fn (GradeRoster $record): ?string => $this->indexRowStatus($record)['detail'])
                    ->wrap(),
            ])
            ->recordUrl(fn (?GradeRoster $record): ?string => $record instanceof GradeRoster ? static::getUrl(array_filter(['roster' => $record->id, 'queue' => in_array($this->queue, ['needs-action', 'inc'], true) ? $this->queue : null])) : null)
            ->recordActions([
                Action::make('openGrades')
                    ->label(fn (?GradeRoster $record): string => $record instanceof GradeRoster && $this->isIndexRowPrimary($record) ? 'Enter grades' : 'View class')
                    ->button()
                    ->size('sm')
                    ->color(fn (?GradeRoster $record): string => $record instanceof GradeRoster && $this->isIndexRowPrimary($record) ? 'primary' : 'gray')
                    ->icon(fn (?GradeRoster $record): Heroicon => $record instanceof GradeRoster && $this->isIndexRowPrimary($record) ? Heroicon::OutlinedPencilSquare : Heroicon::OutlinedEye)
                    ->url(fn (?GradeRoster $record): ?string => $record instanceof GradeRoster ? static::getUrl(array_filter(['roster' => $record->id, 'queue' => in_array($this->queue, ['needs-action', 'inc'], true) ? $this->queue : null])) : null),
                ActionGroup::make([
                    Action::make('printMasterlist')
                        ->label('Print class list')
                        ->icon(Heroicon::OutlinedPrinter)
                        ->visible(fn (?GradeRoster $record): bool => $record instanceof GradeRoster && $this->canOutputIndexRow($record))
                        ->url(fn (?GradeRoster $record): ?string => $record instanceof GradeRoster ? route('grade-rosters.print', $record) : null)
                        ->openUrlInNewTab(),
                    Action::make('exportGradeSheet')
                        ->label('Export grade sheet (.xlsx)')
                        ->icon(Heroicon::OutlinedDocumentArrowDown)
                        ->visible(fn (?GradeRoster $record): bool => $record instanceof GradeRoster && $this->canOutputIndexRow($record))
                        ->url(fn (?GradeRoster $record): ?string => $record instanceof GradeRoster ? route('grade-rosters.grade-sheet', $record) : null),
                    Action::make('exportMasterlistCsv')
                        ->label('Export CSV')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->visible(fn (?GradeRoster $record): bool => $record instanceof GradeRoster && $this->canOutputIndexRow($record))
                        ->url(fn (?GradeRoster $record): ?string => $record instanceof GradeRoster ? route('grade-rosters.csv', $record) : null),
                ])
                    ->button()
                    ->size('sm')
                    ->color('gray')
                    ->label('More'),
            ])
            ->toolbarActions([])
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn (): string => $this->indexEmptyStateCopy()['heading'])
            ->emptyStateDescription(fn (): string => $this->indexEmptyStateCopy()['description'])
            ->emptyStateActions([
                Action::make('refreshClasses')
                    ->label('Refresh classes')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (): bool => $this->assignedTerms()->isEmpty())
                    ->url(static::getUrl(['classes' => 1])),
                Action::make('showFirstClassPage')
                    ->label('Show first page')
                    ->color('gray')
                    ->visible(fn (): bool => $this->isOutOfRangeClassPage())
                    ->url(fn (): string => $this->firstClassPageUrl()),
                Action::make('clearClassTableFilters')
                    ->label(fn (): string => $this->queue !== 'all' && $this->resolvedExplicitTermFilter() === 0 && $this->resolvedClassSearch() === '' ? 'Show all classes' : 'Clear filters')
                    ->color('gray')
                    ->visible(fn (): bool => ! $this->isOutOfRangeClassPage() && $this->hasActiveClassIndexFilters() && ! $this->hasTableSearch())
                    ->action(fn () => $this->clearClassFilters()),
            ]);
    }

    private function studentGradeSheetTable(Table $table): Table
    {
        $hasStudents = $this->hasCurrentRosterLearners();

        return $table
            ->identifier('faculty-class-grade-sheet')
            ->queryStringIdentifier('')
            ->extraAttributes(['class' => 'tala-data-table faculty-grade-sheet-native'])
            ->defaultPaginationPageOption(10)
            ->paginationPageOptions([10, 25, 50])
            ->query(fn (): Builder => $this->studentTableQuery())
            ->searchable($hasStudents ? [fn (Builder $query, string $search): Builder => $this->applyStudentSearch($query, $search)] : false)
            ->searchPlaceholder('Search student name or number')
            ->stackedOnMobile()
            ->columnManager(false)
            ->deferFilters(false)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filters')->color('gray')->labeledFrom(null))
            ->filtersResetAction(fn (Action $action): Action => $action->color('gray'))
            ->filters([
                SelectFilter::make('result_status')
                    ->label('Result status')
                    ->placeholder('All students')
                    ->visible(fn (): bool => $this->hasCurrentRosterLearners())
                    ->options(function (): array {
                        $roster = $this->selectedRoster();
                        $options = [];

                        if ($roster instanceof GradeRoster && FacultyGradeWork::hasChangesRequested($roster)) {
                            $options['needs_changes'] = 'Needs changes';
                        }

                        $options['ungraded'] = 'Ungraded';
                        $options['recorded'] = 'Recorded';
                        $options['inc'] = 'INC';

                        return $options;
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        $roster = $this->selectedRoster();
                        $resultColumn = $roster?->state === GradeRoster::StateReleased
                            ? 'grade_roster_rows.current_outcome_code'
                            : 'grade_roster_rows.final_result';

                        return match ($data['value'] ?? null) {
                            'needs_changes' => $query->whereNotNull('grade_roster_rows.returned_at'),
                            'ungraded' => $query->whereNull($resultColumn),
                            'recorded' => $query->whereNotNull($resultColumn),
                            'inc' => $query->where($resultColumn, 'INC'),
                            default => $query,
                        };
                    }),
            ])
            ->columns([
                TextColumn::make('row_index')
                    ->label('#')
                    ->rowIndex()
                    ->color('gray')
                    ->extraHeaderAttributes(['class' => 'faculty-grade-sheet-col--num'])
                    ->extraCellAttributes(['class' => 'faculty-grade-sheet-col--num tabular-nums']),
                ViewColumn::make('student')
                    ->label('Student')
                    ->view('filament.components.faculty-grade-sheet-student'),
                ViewColumn::make('final_result')
                    ->label('Final result')
                    ->view('filament.components.faculty-grade-sheet-result')
                    ->extraHeaderAttributes(['class' => 'faculty-grade-sheet-col--result'])
                    ->extraCellAttributes(['class' => 'faculty-grade-sheet-col--result']),
                ViewColumn::make('remarks')
                    ->label('Remarks & follow-up')
                    ->view('filament.components.faculty-grade-sheet-remarks')
                    ->extraHeaderAttributes(['class' => 'faculty-grade-sheet-col--remarks'])
                    ->extraCellAttributes(['class' => 'faculty-grade-sheet-col--remarks']),
            ])
            ->recordClasses(fn (GradeRosterRow $record): ?string => $record->returned_at !== null ? 'faculty-grade-sheet-row--returned' : null)
            ->recordUrl(null)
            ->recordAction(null)
            ->recordActions([])
            ->toolbarActions([])
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn (): string => $this->studentEmptyStateCopy()['heading'])
            ->emptyStateDescription(fn (): string => $this->studentEmptyStateCopy()['description'])
            ->emptyStateActions([]);
    }

    /** @return Builder<GradeRosterRow> */
    private function studentTableQuery(): Builder
    {
        if ($this->rosterId === null || ! $this->hasCurrentRosterLearners()) {
            return GradeRosterRow::query()->whereRaw('1 = 0');
        }

        $roster = $this->selectedRoster();
        $relations = ['courseEnrollment.enrollment.studentProfile.user'];

        if ($roster?->state === GradeRoster::StateReleased) {
            $relations = [
                ...$relations,
                'outcomeEvents' => fn (Relation $events): Builder => $events->getQuery()->whereNotNull('released_at')->latest('id')->limit(1),
                'outcomeEvents.completionSubmissions',
                'outcomeEvents.deadlineAmendments',
                'latestReleasedOutcome.completionSubmissions',
                'changeRequests' => fn (Relation $requests): Builder => $requests->getQuery()->where('request_type', GradeChangeRequest::TypeCorrection)->latest('id'),
            ];
        }

        return GradeRosterRow::query()
            ->select('grade_roster_rows.*')
            ->join('course_enrollments', 'course_enrollments.id', '=', 'grade_roster_rows.course_enrollment_id')
            ->join('enrollments', 'enrollments.id', '=', 'course_enrollments.enrollment_id')
            ->join('student_profiles', 'student_profiles.id', '=', 'enrollments.student_profile_id')
            ->where('grade_roster_rows.grade_roster_id', $this->rosterId)
            ->where('grade_roster_rows.is_current_membership', true)
            ->with($relations)
            ->orderBy('student_profiles.last_name')
            ->orderBy('student_profiles.first_name')
            ->orderBy('student_profiles.middle_name')
            ->orderBy('student_profiles.student_number')
            ->orderBy('grade_roster_rows.id');
    }

    /** @param Builder<GradeRosterRow> $query */
    private function applyStudentSearch(Builder $query, string $search): Builder
    {
        $trimmed = trim($search);
        if ($trimmed === '') {
            return $query;
        }

        $pattern = '%'.addcslashes($trimmed, '\\%_').'%';

        return $query->where(function (Builder $scope) use ($pattern): void {
            $scope->whereLike('student_profiles.student_number', $pattern)
                ->orWhereLike('student_profiles.last_name', $pattern)
                ->orWhereLike('student_profiles.first_name', $pattern)
                ->orWhereLike('student_profiles.middle_name', $pattern)
                ->orWhereRaw(
                    "CONCAT_WS(', ', student_profiles.last_name, CONCAT_WS(' ', student_profiles.first_name, NULLIF(student_profiles.middle_name, ''))) LIKE ?",
                    [$pattern],
                );
        });
    }

    /** @return array{heading: string, description: string} */
    private function studentEmptyStateCopy(): array
    {
        if (! $this->hasCurrentRosterLearners()) {
            return [
                'heading' => 'No students enrolled yet',
                'description' => 'Officially enrolled students appear after the Registrar finalizes their enrollment.',
            ];
        }

        $status = (string) ($this->tableFilters['result_status']['value'] ?? '');
        $search = trim((string) ($this->tableSearch ?? ''));

        return match (true) {
            ($this->needsChangesOnly || $status === 'needs_changes') && $search === '' => [
                'heading' => 'No changes requested',
                'description' => 'Clear filters to review the saved class results.',
            ],
            ($this->ungradedOnly || $status === 'ungraded') && $search === '' => [
                'heading' => 'All students graded',
                'description' => 'Clear filters to review all results.',
            ],
            default => [
                'heading' => 'No matching students',
                'description' => 'Try another name or student number, or clear the filter.',
            ],
        };
    }

    private function registerStudentToolbarHeadingHook(): void
    {
        $manager = FilamentView::getFacadeRoot();
        $managerId = is_object($manager) ? spl_object_id($manager) : null;

        if ($managerId !== null && self::$registeredToolbarHookManagerId === $managerId) {
            return;
        }

        self::$registeredToolbarHookManagerId = $managerId;

        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_START,
            function (): Htmlable {
                $current = ExtendBlade::currentRendering();

                return $current instanceof self
                    ? $current->studentToolbarHeadingHtml()
                    : new HtmlString('');
            },
            scopes: static::class,
        );
    }

    public function studentToolbarHeadingHtml(): Htmlable
    {
        if ($this->rosterId === null) {
            return new HtmlString('');
        }

        $total = $this->classMembership()['count'] ?? 0;

        return new HtmlString(
            '<div class="faculty-grade-sheet-toolbar-heading">'
            .'<h2 id="faculty-students-heading" class="fi-ta-header-heading">Students ('.e((string) $total).')</h2>'
            .'</div>'
        );
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Hidden::make('lock_version'),
                Hidden::make('membership_signature'),
            ])
            ->statePath('data');
    }

    public function updatedStudentSearch(): void
    {
        $this->studentSearch = mb_substr($this->studentSearch, 0, 200);
        $this->studentPage = 1;

        if ($this->rosterId !== null && isset($this->table)) {
            $this->tableSearch = $this->studentSearch;
            $this->flushCachedTableRecords();
            $this->resetPage($this->getTablePaginationPageName());
        }

        $this->selectFirstVisibleStudent();
    }

    public function updatedNeedsChangesOnly(): void
    {
        if ($this->needsChangesOnly) {
            $this->ungradedOnly = false;
        }

        $this->syncStudentStatusFilterFromFlags();
        $this->selectFirstVisibleStudent();
    }

    public function updatedUngradedOnly(): void
    {
        if ($this->ungradedOnly) {
            $this->needsChangesOnly = false;
        }

        $this->syncStudentStatusFilterFromFlags();
        $this->selectFirstVisibleStudent();
    }

    private function syncStudentStatusFilterFromFlags(): void
    {
        $this->studentPage = 1;

        if ($this->rosterId === null || ! isset($this->table)) {
            return;
        }

        $value = match (true) {
            $this->needsChangesOnly => 'needs_changes',
            $this->ungradedOnly => 'ungraded',
            default => null,
        };

        $this->tableFilters = array_replace_recursive($this->tableFilters ?? [], [
            'result_status' => ['value' => $value],
        ]);
        $this->getTableFiltersForm()->fill($this->tableFilters);
        $this->flushCachedTableRecords();
        $this->resetPage($this->getTablePaginationPageName());
    }

    private function studentPerPage(): int
    {
        return $this->rosterId !== null && is_numeric($this->tableRecordsPerPage)
            ? max(1, (int) $this->tableRecordsPerPage)
            : 10;
    }

    public function selectStudent(int $rowId): void
    {
        $students = $this->filteredStudents();
        $position = $students->search(fn (array $student): bool => $student['id'] === $rowId);
        abort_if($position === false, 404);

        $perPage = $this->studentPerPage();
        $this->selectedStudentId = $rowId;
        $this->studentPage = intdiv($position, $perPage) + 1;

        if ($this->rosterId !== null && isset($this->table)) {
            $this->setLivewirePage($this->studentPage, $this->getTablePaginationPageName());
            $this->flushCachedTableRecords();
        }

        $this->resetErrorBag();
        $this->rowPresentationCache = [];
        $this->dispatch('roster-student-selected');
    }

    public function goToStudentPage(int $page): void
    {
        $perPage = $this->studentPerPage();
        $students = $this->filteredStudents();
        $lastPage = max(1, (int) ceil($students->count() / $perPage));
        $this->studentPage = max(1, min($page, $lastPage));
        $this->selectedStudentId = $students->forPage($this->studentPage, $perPage)->first()['id'] ?? null;

        if ($this->rosterId !== null && isset($this->table)) {
            $this->setLivewirePage($this->studentPage, $this->getTablePaginationPageName());
            $this->flushCachedTableRecords();
        }

        $this->resetErrorBag();
        $this->rowPresentationCache = [];
    }

    private function selectFirstVisibleStudent(): void
    {
        $students = $this->filteredStudents();
        $position = $students->search(fn (array $student): bool => $student['id'] === $this->selectedStudentId);
        if ($position === false) {
            $this->selectedStudentId = $students->first()['id'] ?? null;
            $position = 0;
        }
        $this->studentPage = intdiv($position, $this->studentPerPage()) + 1;
    }

    /** @return array{key: int|string|null, final_result: mixed, inc_completion_note: mixed} */
    private function draftRowEntryFor(GradeRosterRow $row): array
    {
        foreach ($this->data['rows'] ?? [] as $key => $draftRow) {
            if ((int) ($draftRow['id'] ?? 0) === (int) $row->id) {
                return [
                    'key' => $key,
                    'final_result' => $draftRow['final_result'] ?? null,
                    'inc_completion_note' => $draftRow['inc_completion_note'] ?? null,
                ];
            }
        }

        $roster = $this->selectedRoster();

        return [
            'key' => null,
            'final_result' => $roster?->state === GradeRoster::StateReleased ? $row->current_outcome_code : $row->final_result,
            'inc_completion_note' => $row->inc_completion_note,
        ];
    }

    /** @return array<string, mixed> */
    public function studentRowPresentation(GradeRosterRow $record): array
    {
        if (array_key_exists($record->id, $this->rowPresentationCache)) {
            return $this->rowPresentationCache[$record->id];
        }

        $roster = $this->selectedRoster();
        $student = $record->courseEnrollment?->enrollment?->studentProfile;
        $memberUser = $student?->user;
        $legalName = collect([
            $student?->last_name,
            collect([$student?->first_name, $student?->middle_name])->filter()->implode(' '),
        ])->filter()->implode(', ');
        $initials = str($student?->first_name)->substr(0, 1).str($student?->last_name)->substr(0, 1);
        $photoUrl = ($memberUser instanceof User && filled($memberUser->avatar_path))
            ? route('grade-rosters.student-photo', ['roster' => $this->rosterId, 'row' => $record->id])
            : null;

        $draft = $this->draftRowEntryFor($record);
        $rowKey = $draft['key'];
        $finalResult = $draft['final_result'];
        $incCompletionNote = $draft['inc_completion_note'];

        $canEditRoster = $this->canEditSelectedRoster();
        $editable = $canEditRoster && in_array($record->id, $this->editableRowIds, true);
        $isReleased = $roster?->state === GradeRoster::StateReleased;
        $incContext = ($isReleased && $finalResult === 'INC')
            ? ReleasedResultsTable::followUp($record)
            : null;

        if ($isReleased && $this->cachedIncCompletionOptions === null && $roster instanceof GradeRoster) {
            $this->cachedIncCompletionOptions = $this->incCompletionOptionsFor($roster);
        }

        $errors = $this->getErrorBag();
        $resultError = $rowKey !== null ? $errors->first('data.rows.'.$rowKey.'.final_result') : null;
        $noteError = $rowKey !== null ? $errors->first('data.rows.'.$rowKey.'.inc_completion_note') : null;
        $this->cachedFinalResultOptions ??= app(FinalResultPolicy::class)->options();
        $correctionRequests = $isReleased && $record->relationLoaded('changeRequests')
            ? $record->changeRequests->where('request_type', GradeChangeRequest::TypeCorrection)
            : collect();
        $openCorrectionRequest = $correctionRequests->first(fn (GradeChangeRequest $req): bool => $req->isOpen());
        $latestCorrectionRequest = $openCorrectionRequest ?? $correctionRequests->first();
        $canRequestCorrection = $isReleased
            && ! $openCorrectionRequest instanceof GradeChangeRequest
            && app(GradeChangeRequestService::class)->canRequestCorrection($record, $this->authenticatedUser());

        return $this->rowPresentationCache[$record->id] = [
            'key' => $rowKey,
            'legal_name' => $legalName,
            'student_number' => $student?->student_number,
            'initials' => $initials,
            'photo_url' => $photoUrl,
            'returned' => $record->returned_at !== null,
            'return_reason' => $record->return_reason ?? $roster?->return_reason,
            'final_result' => $finalResult,
            'inc_completion_note' => $incCompletionNote,
            'editable' => $editable,
            'can_edit_roster' => $canEditRoster,
            'is_released' => $isReleased,
            'inc_context' => $incContext,
            'can_submit_inc' => $isReleased && array_key_exists($record->id, $this->cachedIncCompletionOptions ?? []),
            'open_correction_request' => $openCorrectionRequest,
            'latest_correction_request' => $latestCorrectionRequest,
            'can_request_correction' => $canRequestCorrection,
            'result_error' => $resultError,
            'note_error' => $noteError,
            'final_result_options' => $this->cachedFinalResultOptions,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rosterStudents(): Collection
    {
        $roster = $this->selectedRoster();
        $drafts = collect($this->data['rows'] ?? [])->mapWithKeys(fn (array $row, int|string $key): array => [
            (int) ($row['id'] ?? 0) => [
                'key' => $key,
                'result' => $row['final_result'] ?? null,
                'inc_completion_note' => $row['inc_completion_note'] ?? null,
            ],
        ]);

        return collect($roster?->rows ?? [])
            ->where('is_current_membership', true)
            ->map(function (GradeRosterRow $row) use ($drafts): array {
                $student = $row->courseEnrollment?->enrollment?->studentProfile;
                $draft = $drafts->get($row->id);

                return [
                    'id' => $row->id,
                    'key' => $draft['key'] ?? null,
                    'legal_name' => collect([$student?->last_name, collect([$student?->first_name, $student?->middle_name])->filter()->implode(' ')])->filter()->implode(', '),
                    'student_number' => $student?->student_number,
                    'initials' => str($student?->first_name)->substr(0, 1).str($student?->last_name)->substr(0, 1),
                    'final_result' => $draft !== null ? $draft['result'] : $row->final_result,
                    'inc_completion_note' => $draft !== null ? $draft['inc_completion_note'] : $row->inc_completion_note,
                    'returned' => $row->returned_at !== null,
                    'return_reason' => $row->return_reason ?? $this->selectedRoster()?->return_reason,
                ];
            })->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function filteredStudents(): Collection
    {
        $search = mb_strtolower(trim($this->studentSearch !== '' ? $this->studentSearch : (string) ($this->tableSearch ?? '')));
        $status = (string) ($this->tableFilters['result_status']['value'] ?? '');

        return $this->rosterStudents()->filter(function (array $student) use ($search, $status): bool {
            $matchesStatus = match (true) {
                $this->needsChangesOnly || $status === 'needs_changes' => (bool) $student['returned'],
                $this->ungradedOnly || $status === 'ungraded' => blank($student['final_result']),
                $status === 'recorded' => filled($student['final_result']),
                $status === 'inc' => ($student['final_result'] ?? null) === 'INC',
                default => true,
            };

            return $matchesStatus
                && ($search === '' || str_contains(mb_strtolower($student['legal_name'].' '.$student['student_number']), $search));
        })->values();
    }

    public function isStudentListFiltered(): bool
    {
        return trim($this->studentSearch !== '' ? $this->studentSearch : (string) ($this->tableSearch ?? '')) !== ''
            || $this->needsChangesOnly
            || $this->ungradedOnly
            || filled($this->tableFilters['result_status']['value'] ?? null);
    }

    public function openIncCompletionForRow(int $rowId): void
    {
        $this->selectStudent($rowId);
        $this->mountAction('submitIncCompletion');
    }

    public function openGradeCorrectionRequestForRow(int $rowId): void
    {
        $this->selectStudent($rowId);
        $this->mountAction('requestGradeCorrection');
    }

    /** @return array<string, mixed> */
    private function studentWorkspace(): array
    {
        $all = $this->rosterStudents();
        $missingFinalResults = $all->filter(fn (array $student): bool => blank($student['final_result']))->count();
        $missingIncNotes = $all->filter(
            fn (array $student): bool => $student['final_result'] === 'INC' && blank($student['inc_completion_note'] ?? null),
        )->count();

        return [
            'total' => $all->count(),
            'hasUnsavedChanges' => $this->savedDraftSignature !== $this->draftSignature(),
            'recorded' => $all->count() - $missingFinalResults,
            'missingFinalResults' => $missingFinalResults,
            'missingIncNotes' => $missingIncNotes,
            'returned' => $all->where('returned', true)->count(),
        ];
    }

    private function draftSignature(): string
    {
        return hash('sha256', serialize(collect($this->data['rows'] ?? [])->map(fn (array $row): array => [
            $row['id'] ?? null,
            filled($row['final_result'] ?? null) ? $row['final_result'] : null,
            ($row['final_result'] ?? null) === 'INC' && filled($row['inc_completion_note'] ?? null) ? trim($row['inc_completion_note']) : null,
        ])->all()));
    }

    /** @return list<Action|ActionGroup> */
    protected function getHeaderActions(): array
    {
        if ($this->rosterId === null) {
            return [];
        }

        return [
            Action::make('requestGradeReopening')
                ->label(fn (): string => $this->selectedRoster()?->state === GradeRoster::StateSubmitted
                    ? 'Request return for changes'
                    : 'Request grade reopening')
                ->color('warning')
                ->outlined()
                ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                ->modalHeading(fn (): string => $this->selectedRoster()?->state === GradeRoster::StateSubmitted
                    ? 'Request return for grade updates'
                    : 'Request grade entry reopening')
                ->modalWidth(Width::TwoExtraLarge)
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->modalDescription('Ask the Registrar to reopen grade entry or return this class so you can update student grades. You will be notified once the Registrar reopens entry or responds.')
                ->modalSubmitActionLabel('Send request to Registrar')
                ->visible(fn (): bool => $this->canRequestGradeReopening())
                ->schema([
                    View::make('filament.components.auto-attribution-strip')
                        ->viewData(['label' => 'Requested automatically by']),
                    Textarea::make('reason')
                        ->label('Reason for reopening or updating grades')
                        ->placeholder('Explain which student grade(s) need updating and why.')
                        ->required()
                        ->minLength(10)
                        ->maxLength(1000)
                        ->rows(4),
                ])
                ->action(function (array $data): void {
                    $roster = $this->selectedRoster();
                    if (! $roster instanceof GradeRoster) {
                        return;
                    }

                    try {
                        app(GradeChangeRequestService::class)->submitReopeningRequest(
                            $roster,
                            $this->authenticatedUser(),
                            (string) ($data['reason'] ?? ''),
                        );
                    } catch (AuthorizationException|RuntimeException $exception) {
                        Notification::make()
                            ->title('Request was not sent')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        throw new Halt;
                    }

                    $this->membershipSnapshots = [];
                    Notification::make()
                        ->title('Grade reopening request sent')
                        ->body('The Registrar has been notified and will review your request.')
                        ->success()
                        ->send();
                }),
            Action::make('importGrades')
                ->label('Import grades')
                ->color('gray')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->visible(fn (): bool => $this->canEditSelectedRoster() && $this->editableRowIds !== [])
                ->url(fn (): ?string => $this->rosterId === null ? null : ImportClassGrades::getUrl(['roster' => $this->rosterId])),
            ActionGroup::make([
                Action::make('printRoster')
                    ->label('Print class list')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->visible(fn (): bool => $this->hasCurrentRosterLearners())
                    ->url(fn (): ?string => $this->rosterId === null ? null : route('grade-rosters.print', $this->rosterId))
                    ->openUrlInNewTab(),
                Action::make('exportGradeSheet')
                    ->label('Export grade sheet (.xlsx)')
                    ->icon(Heroicon::OutlinedDocumentArrowDown)
                    ->visible(fn (): bool => $this->hasCurrentRosterLearners())
                    ->url(fn (): ?string => $this->rosterId === null ? null : route('grade-rosters.grade-sheet', $this->rosterId)),
                ExportClassRosterAction::make('downloadRoster')
                    ->label('Export CSV')
                    ->modalHeading('Export class list')
                    ->record(fn (): GradeRoster => $this->selectedRosterOrFail())
                    ->authorize(fn (): bool => $this->selectedRoster() instanceof GradeRoster
                        && Auth::user()?->can('view', $this->selectedRoster()) === true)
                    ->visible(fn (): bool => $this->hasCurrentRosterLearners()
                        || ($this->isRestoredMountedAction('downloadRoster')
                            && ($this->selectedRoster()?->rows()->where('is_current_membership', true)->exists() ?? false))),
            ])
                ->label('Class list')
                ->button()
                ->color('gray')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => $this->hasCurrentRosterLearners()
                    || ($this->isRestoredMountedAction('downloadRoster')
                        && ($this->selectedRoster()?->rows()->where('is_current_membership', true)->exists() ?? false))),
        ];
    }

    public function submitIncCompletionAction(): Action
    {
        return Action::make('submitIncCompletion')
            ->label('Submit INC completion')
            ->modalHeading('Submit INC completion')
            ->modalDescription(function (): ?string {
                $row = $this->selectedIncRow();
                if (! $row instanceof GradeRosterRow) {
                    return null;
                }

                $student = $row->courseEnrollment?->enrollment?->studentProfile;
                $studentLabel = collect([
                    collect([$student?->last_name, $student?->first_name])->filter()->implode(', '),
                    $student?->student_number,
                ])->filter()->implode(' · ');
                $incEvent = $row->latestReleasedOutcome;
                $deadline = $incEvent !== null
                    ? app(IncDeadlineService::class)->currentDeadline($incEvent)?->timezone(config('app.display_timezone', 'Asia/Manila'))->format('M j, Y')
                    : null;
                $parts = array_values(array_filter([
                    $studentLabel !== '' ? "Student: {$studentLabel}" : null,
                    filled($incEvent?->inc_completion_note) ? 'Requirement: '.$incEvent->inc_completion_note : null,
                    $deadline !== null ? "Deadline: {$deadline}" : null,
                ]));

                return $parts !== [] ? implode(' · ', $parts) : null;
            })
            ->modalSubmitActionLabel('Submit completion for review')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (): bool => $this->selectedStudentCanSubmitIncCompletion())
            ->schema([
                View::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Submitted automatically by']),
                Select::make('proposed_result')
                    ->label('Completed final result')
                    ->options(fn (): array => collect(app(FinalResultPolicy::class)->options())->except('INC')->all())
                    ->required(),
                Textarea::make('completion_note')
                    ->label('Completion evidence note')
                    ->helperText('Summarize what the student completed (e.g., final exam or lab report) without sensitive details.')
                    ->required()
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->action(function (array $data): void {
                $row = $this->selectedIncRow();
                if (! $row instanceof GradeRosterRow || ! $this->selectedStudentCanSubmitIncCompletion()) {
                    Notification::make()->title('Completion was not submitted')->body('Select an eligible INC student before submitting a completion.')->danger()->send();
                    throw new Halt;
                }

                $inc = $row->outcomeEvents()->where('result_code', 'INC')->whereNotNull('released_at')->latest('id')->firstOrFail();
                try {
                    app(SubmitIncCompletion::class)->execute($inc, (string) $data['proposed_result'], (string) $data['completion_note'], $this->authenticatedUser());
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Completion was not submitted')->body($exception->getMessage())->danger()->send();
                    throw new Halt;
                }

                $this->membershipSnapshots = [];
                $this->cachedIncCompletionOptions = null;
                $this->rowPresentationCache = [];
                $this->flushCachedTableRecords();
                Notification::make()->title('INC completion submitted for Registrar review')->success()->send();
            });
    }

    public function canRequestGradeReopening(): bool
    {
        $roster = $this->selectedRoster();
        if (! $roster instanceof GradeRoster) {
            return false;
        }

        $service = app(GradeChangeRequestService::class);

        return ! $service->openReopeningRequest($roster) instanceof GradeChangeRequest
            && $service->canRequestReopening($roster, $this->authenticatedUser());
    }

    private function selectedCorrectionRow(): ?GradeRosterRow
    {
        $roster = $this->selectedRoster();
        if (! $roster instanceof GradeRoster || $roster->state !== GradeRoster::StateReleased || $this->selectedStudentId === null) {
            return null;
        }

        $row = GradeRosterRow::query()
            ->with(['roster.termOffering.term', 'roster.teachingAssignment', 'courseEnrollment.enrollment.studentProfile'])
            ->where('grade_roster_id', $roster->id)
            ->where('is_current_membership', true)
            ->find($this->selectedStudentId);

        if (! $row instanceof GradeRosterRow) {
            return null;
        }

        $service = app(GradeChangeRequestService::class);

        return $service->canRequestCorrection($row, $this->authenticatedUser())
            && ! $service->openCorrectionRequest($row) instanceof GradeChangeRequest
            ? $row
            : null;
    }

    public function requestGradeCorrectionAction(): Action
    {
        return Action::make('requestGradeCorrection')
            ->label('Request grade correction')
            ->modalHeading('Request grade correction')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription(function (): ?string {
                $row = $this->selectedCorrectionRow();
                if (! $row instanceof GradeRosterRow) {
                    return null;
                }

                $student = $row->courseEnrollment?->enrollment?->studentProfile;
                $studentLabel = collect([
                    collect([$student?->last_name, $student?->first_name])->filter()->implode(', '),
                    $student?->student_number,
                ])->filter()->implode(' · ');

                return collect([
                    $studentLabel !== '' ? "Student: {$studentLabel}" : null,
                    filled($row->current_outcome_code) ? 'Current official result: '.$row->current_outcome_code : null,
                    'The Registrar reviews this request before recording an official grade correction.',
                ])->filter()->implode(' · ');
            })
            ->modalSubmitActionLabel('Send correction request')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (): bool => $this->selectedCorrectionRow() instanceof GradeRosterRow)
            ->schema([
                View::make('filament.components.auto-attribution-strip')
                    ->viewData(['label' => 'Requested automatically by']),
                Select::make('proposed_result')
                    ->label('Proposed corrected result')
                    ->options(fn (): array => app(FinalResultPolicy::class)->options())
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason for grade correction')
                    ->placeholder('Explain the encoding error or verified grade adjustment.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->rows(4),
            ])
            ->action(function (array $data): void {
                $row = $this->selectedCorrectionRow();
                if (! $row instanceof GradeRosterRow) {
                    Notification::make()
                        ->title('Request was not sent')
                        ->body('Select an eligible released student grade before requesting a correction.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                try {
                    app(GradeChangeRequestService::class)->submitCorrectionRequest(
                        $row,
                        $this->authenticatedUser(),
                        (string) ($data['proposed_result'] ?? ''),
                        (string) ($data['reason'] ?? ''),
                    );
                } catch (AuthorizationException|RuntimeException $exception) {
                    Notification::make()
                        ->title('Request was not sent')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $this->membershipSnapshots = [];
                $this->rowPresentationCache = [];
                $this->flushCachedTableRecords();
                Notification::make()
                    ->title('Grade correction request sent')
                    ->body('The Registrar has been notified to review and record the correction.')
                    ->success()
                    ->send();
            });
    }

    public function isReadyToSubmit(): bool
    {
        if (! $this->canEditSelectedRoster()) {
            return false;
        }

        $rows = collect($this->data['rows'] ?? []);

        if ($rows->isEmpty()) {
            return false;
        }

        return $rows->every(function (array $row): bool {
            $result = $row['final_result'] ?? null;

            if (blank($result)) {
                return false;
            }

            return $result !== 'INC' || filled($row['inc_completion_note'] ?? null);
        });
    }

    public function submitAction(): Action
    {
        return Action::make('submit')
            ->label('Submit class grades')
            ->color(fn (): string => $this->isReadyToSubmit() ? 'primary' : 'gray')
            ->modalHeading('Submit class grades?')
            ->modalSubmitActionLabel('Submit class grades')
            ->modalDescription(fn (): HtmlString => $this->submissionConfirmation())
            ->requiresConfirmation()
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->visible(fn (): bool => $this->canEditSelectedRoster())
            ->action(function (): void {
                $current = $this->rosterId === null ? null : GradeRoster::query()->find($this->rosterId);
                if (in_array($current?->state, [GradeRoster::StateSubmitted, GradeRoster::StateReleased], true)) {
                    $this->fillRosterForm();
                    Notification::make()->title('This class was already submitted')->body('The Registrar is reviewing it. You’ll be notified if anything is returned.')->info()->send();

                    return;
                }

                try {
                    $saved = $this->persistDraft(submitting: true);
                    app(SubmitGradeRoster::class)->execute($saved, $this->authenticatedUser(), $this->reviewedVersion);
                } catch (GradeRosterLockedException $exception) {
                    $this->blockSaving($exception);
                    if ($exception->reason === GradeRosterLockedException::ReasonAlreadySubmitted) {
                        Notification::make()->title('This class was already submitted')->body($exception->facultyMessage())->info()->send();

                        return;
                    }
                    Notification::make()->title('Class grades were not submitted')->body($exception->facultyMessage())->danger()
                        ->actions([Action::make('reload')->label('Reload')->url($this->reloadUrl())])
                        ->send();

                    return;
                } catch (ValidationException $exception) {
                    $this->setErrorBag($exception->errors());
                    $this->rowPresentationCache = [];
                    $this->draftSaveError = 'Check the highlighted result. Your latest changes are not saved.';
                    $message = collect($exception->errors())->flatten()->first();
                    Notification::make()->title('Class grades were not submitted')
                        ->body(array_key_exists('term', $exception->errors())
                            ? 'This term is closed, so grades can no longer be submitted.'
                            : 'Check the highlighted result, then submit again.'.(filled($message) ? ' '.$message : ''))
                        ->danger()->send();

                    return;
                } catch (QueryException $exception) {
                    report($exception);
                    Notification::make()->title('Class grades were not submitted')->body('Submitting is unavailable right now. Keep this page open and try again.')->danger()->send();

                    return;
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Class grades were not submitted')->body($this->facultySubmitMessage($exception))->danger()->send();

                    return;
                }
                $this->fillRosterForm();
                Notification::make()->title('Class grades submitted for Registrar review')->success()->send();
            });
    }

    public function saveDraft(): void
    {
        if ($this->draftSaveBlocked) {
            return;
        }

        $this->rowPresentationCache = [];
        $this->cachedIncCompletionOptions = null;

        try {
            $saved = $this->persistDraft();
            $this->data['lock_version'] = $saved->lock_version;
            $this->savedDraftSignature = $this->draftSignature();
            $this->draftSaveError = null;
            $this->membershipSnapshots = [];
            $this->resetErrorBag();
            $this->flushCachedTableRecords();
            $this->dispatch('roster-draft-saved');
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->errors());
            $this->draftSaveError = 'Check the highlighted result. Your latest changes are not saved.';
        } catch (QueryException $exception) {
            report($exception);
            $this->draftSaveError = 'Saving is unavailable. Keep this page open and retry.';
        } catch (GradeRosterLockedException $exception) {
            $this->blockSaving($exception);
        } catch (RuntimeException $exception) {
            $this->draftSaveError = $this->facultySubmitMessage($exception);
        }
    }

    /**
     * Stop autosave after a failure no retry can fix, show why, and re-check
     * whether this class can still be edited (grade entry may have closed).
     */
    private function blockSaving(GradeRosterLockedException $exception): void
    {
        $this->draftSaveError = $exception->facultyMessage();
        $this->draftSaveBlocked = true;
        $this->membershipSnapshots = [];
        $this->refreshEditability();
    }

    public function reloadUrl(): string
    {
        return static::getUrl(array_filter(['roster' => $this->rosterId]));
    }

    private function facultySubmitMessage(RuntimeException $exception): string
    {
        return match ($exception->getMessage()) {
            'Every current roster row requires one final result before submission.' => 'Every student needs a final result before you can submit.',
            'Each INC result requires a safe completion note before submission.' => 'Add a completion note for each INC result before you submit.',
            'A roster cannot be submitted without grade rows.' => 'This class has no students to submit yet.',
            'Only named returned rows may be changed.' => 'Only results the Registrar returned can be changed. Put this result back to keep saving your other changes.',
            default => $exception->getMessage(),
        };
    }

    public function updatedData(mixed $value, ?string $key): void
    {
        if ($key !== null && preg_match('/^rows\.\d+\.(final_result|inc_completion_note)$/', $key)) {
            $this->saveDraft();
        }
    }

    /** @return Builder<GradeRoster> */
    private function accessibleRosters(): Builder
    {
        return GradeRoster::query()->whereIn('section_id', ClassOfferingTeachingAssignment::query()
            ->select('section_id')
            ->where('faculty_user_id', Auth::id())
            ->where('state', ClassOfferingTeachingAssignment::StateActive));
    }

    private function selectedRoster(): ?GradeRoster
    {
        return $this->classMembership()['roster'] ?? null;
    }

    private function selectedRosterOrFail(): GradeRoster
    {
        return $this->selectedRoster() ?? throw new RuntimeException('Select an accessible class first.');
    }

    private function hasCurrentRosterLearners(): bool
    {
        $snapshot = $this->classMembership();

        return $snapshot !== null && $snapshot['isCurrent'] && $snapshot['count'] > 0;
    }

    /**
     * Keep an already-open modal reachable long enough for ExportClassRosterAction
     * to detect stale membership (409) and show the refresh state instead of unmounting.
     */
    private function isRestoredMountedAction(string $name): bool
    {
        if ($this->originallyMountedActionIndex === null || blank($this->mountedActions ?? [])) {
            return false;
        }

        return collect($this->mountedActions)
            ->slice(0, $this->originallyMountedActionIndex + 1)
            ->contains(fn (array $mounted): bool => ($mounted['name'] ?? null) === $name);
    }

    public function canEditSelectedRoster(): bool
    {
        return $this->rosterEditable && $this->hasCurrentRosterLearners();
    }

    /**
     * Recompute whether the selected class and each of its results can be edited now.
     */
    private function refreshEditability(): void
    {
        $roster = $this->selectedRoster();

        $this->rosterEditable = $roster instanceof GradeRoster
            && (int) $roster->teachingAssignment?->faculty_user_id === (int) Auth::id()
            && in_array($roster->state, self::EditableStates, true)
            && app(GradeWindowService::class)->isOpen($roster, 'final');
        $onlyReturnedRows = $roster instanceof GradeRoster && SaveGradeRosterDraft::limitsEditsToReturnedRows($roster);
        $this->editableRowIds = $roster instanceof GradeRoster && $this->rosterEditable
            ? $roster->rows->filter(fn (GradeRosterRow $row): bool => (bool) $row->is_current_membership
                && (! $onlyReturnedRows || $row->returned_at !== null))->modelKeys()
            : [];
    }

    private function fillRosterForm(): void
    {
        $this->membershipSnapshots = [];
        $this->cachedIncCompletionOptions = null;
        $this->rowPresentationCache = [];
        $this->draftSaveBlocked = false;
        $this->draftSaveError = null;
        $roster = $this->selectedRoster();

        $this->reviewedVersion = (int) ($roster?->current_version_number ?? 0);
        $this->refreshEditability();
        if (! $this->canEditSelectedRoster()) {
            $this->ungradedOnly = false;
        }

        $this->form->fill($roster instanceof GradeRoster ? [
            'lock_version' => $roster->lock_version,
            'membership_signature' => $roster->membership_signature,
            'rows' => $roster->rows->where('is_current_membership', true)->sortBy(fn (GradeRosterRow $row): string => collect([
                $row->courseEnrollment?->enrollment?->studentProfile?->last_name,
                $row->courseEnrollment?->enrollment?->studentProfile?->first_name,
                $row->courseEnrollment?->enrollment?->studentProfile?->middle_name,
                $row->courseEnrollment?->enrollment?->studentProfile?->student_number,
            ])->filter()->implode('|'))->map(function (GradeRosterRow $row) use ($roster): array {
                $student = $row->courseEnrollment?->enrollment?->studentProfile;

                return [
                    'id' => $row->id,
                    'student_number' => $student?->student_number,
                    'legal_name' => collect([$student?->last_name, collect([$student?->first_name, $student?->middle_name])->filter()->implode(' ')])->filter()->implode(', '),
                    'enrollment_state' => str($row->courseEnrollment?->enrollment->canonical_outcome ?? $row->courseEnrollment?->enrollment->status)->headline()->toString(),
                    'returned_for_review' => $row->returned_at !== null,
                    'final_result' => $roster->state === GradeRoster::StateReleased ? $row->current_outcome_code : $row->final_result,
                    'inc_completion_note' => $row->inc_completion_note,
                ];
            })->values()->all(),
        ] : ['rows' => []]);
        $this->savedDraftSignature = $this->draftSignature();
        $this->selectFirstVisibleStudent();
    }

    private function persistDraft(bool $submitting = false): GradeRoster
    {
        if (! ($this->classMembership()['isCurrent'] ?? false)) {
            Notification::make()->title('Class membership changed')->body('Ask the Registrar to refresh this class list, then reload before saving.')->danger()->send();
            throw ValidationException::withMessages(['rows' => 'Current official class membership must be refreshed before saving.']);
        }
        $state = $this->form->getRawState();
        $validator = Validator::make(['data' => $state], [
            'data.rows' => ['required', 'array'],
            'data.rows.*.id' => ['required', 'integer'],
            'data.rows.*.final_result' => ['nullable', Rule::in(array_keys(app(FinalResultPolicy::class)->options()))],
            'data.rows.*.inc_completion_note' => ['nullable', 'string', 'max:1000', ...($submitting ? ['required_if:data.rows.*.final_result,INC'] : [])],
        ], attributes: [
            'data.rows.*.final_result' => 'final result',
            'data.rows.*.inc_completion_note' => 'INC completion note',
        ]);
        if ($validator->fails()) {
            $key = explode('.', $validator->errors()->keys()[0])[2] ?? null;
            $rowId = (int) ($state['rows'][$key]['id'] ?? 0);
            if ($this->rosterStudents()->contains('id', $rowId)) {
                $this->studentSearch = '';
                $this->needsChangesOnly = false;
                $this->ungradedOnly = false;
                if ($this->rosterId !== null && isset($this->table)) {
                    $this->tableSearch = '';
                    $this->tableFilters = null;
                    $this->getTableFiltersForm()->fill();
                    $this->flushCachedTableRecords();
                }
                $this->selectStudent($rowId);
            }
            throw new ValidationException($validator);
        }
        if ($submitting) {
            $this->form->getState();
        }

        return app(SaveGradeRosterDraft::class)->execute(
            $this->selectedRosterOrFail(),
            array_values($state['rows'] ?? []),
            (int) ($state['lock_version'] ?? -1),
            filled($state['membership_signature'] ?? null) ? (string) $state['membership_signature'] : null,
            $this->authenticatedUser(),
        );
    }

    /** @return array<string, mixed>|null */
    public function selectedIncContext(): ?array
    {
        $roster = $this->selectedRoster();
        $row = $roster?->rows->firstWhere('id', $this->selectedStudentId);

        if ($roster?->state !== GradeRoster::StateReleased || $row?->current_outcome_code !== 'INC') {
            return null;
        }

        return ReleasedResultsTable::followUp($row);
    }

    public function selectedStudentCanSubmitIncCompletion(): bool
    {
        $roster = $this->selectedRoster();

        if (! $roster instanceof GradeRoster || $this->selectedStudentId === null) {
            return false;
        }

        return array_key_exists($this->selectedStudentId, $this->incCompletionOptionsFor($roster));
    }

    private function selectedIncRow(): ?GradeRosterRow
    {
        if ($this->selectedStudentId === null) {
            return null;
        }

        return $this->selectedRoster()?->rows->firstWhere('id', $this->selectedStudentId);
    }

    /** @return array<int, string> */
    private function incCompletionOptionsFor(GradeRoster $roster): array
    {
        if ($roster->state !== GradeRoster::StateReleased
            || $roster->teachingAssignment?->state !== ClassOfferingTeachingAssignment::StateActive
            || $roster->teachingAssignment?->role !== ClassOfferingTeachingAssignment::RoleDesignated
            || (int) $roster->teachingAssignment?->faculty_user_id !== (int) Auth::id()) {
            return [];
        }

        $roster->rows->loadMissing('latestReleasedOutcome.completionSubmissions');

        return $roster->rows->filter(fn (GradeRosterRow $row): bool => (bool) $row->is_current_membership
            && $row->current_outcome_code === 'INC'
            && $row->latestReleasedOutcome?->result_code === 'INC'
            && ! $row->latestReleasedOutcome->completionSubmissions->contains('state', IncCompletionSubmission::StateSubmitted)
            && app(IncDeadlineService::class)->state($row->latestReleasedOutcome) === IncDeadlineService::StateCompletionOpen)
            ->mapWithKeys(function (GradeRosterRow $row): array {
                $student = $row->courseEnrollment?->enrollment?->studentProfile;

                return [$row->id => collect([$student?->student_number, $student?->last_name, $student?->first_name])->filter()->implode(' · ')];
            })->all();
    }

    /**
     * @param  Collection<int, Term>  $assignedTerms
     */
    private function resolveActiveScopeTerm(Collection $assignedTerms, FacultyActiveTermResolver $resolver): ?Term
    {
        $resolved = $resolver->resolve($this->authenticatedUser());

        if ($resolved instanceof Term && $assignedTerms->contains('id', $resolved->id)) {
            return $resolved;
        }

        $assignedActive = $assignedTerms->first(
            fn (Term $term): bool => $term->state === Term::StateActive,
        );

        if ($assignedActive instanceof Term) {
            return $assignedActive;
        }

        return $resolved;
    }

    /** @return Collection<int, Term> */
    private function assignedTerms(): Collection
    {
        if ($this->cachedAssignedTerms instanceof Collection) {
            return $this->cachedAssignedTerms;
        }

        return $this->cachedAssignedTerms = Term::query()
            ->whereIn('id', TermOffering::query()->select('term_id')
                ->whereIn('id', $this->accessibleRosters()->select('term_offering_id')))
            ->with('academicYear')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();
    }

    private function accessibleRosterCount(): int
    {
        return $this->cachedAccessibleRosterCount ??= $this->accessibleRosters()->count();
    }

    private function resolvedExplicitTermFilter(): int
    {
        $candidate = filled($this->tableFilters['term']['value'] ?? null)
            ? $this->tableFilters['term']['value']
            : $this->classTerm;

        return is_numeric($candidate) && (int) $candidate > 0 ? (int) $candidate : 0;
    }

    private function hasCoFacultyAssignments(): bool
    {
        return $this->cachedHasCoFacultyAssignments ??= ClassOfferingTeachingAssignment::query()
            ->where('faculty_user_id', Auth::id())
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->where('role', ClassOfferingTeachingAssignment::RoleCoFaculty)
            ->exists();
    }

    private function resolvedClassSearch(): string
    {
        $search = filled($this->tableSearch ?? null) ? (string) $this->tableSearch : $this->classSearch;

        return trim($search);
    }

    /** @param Collection<int, Term> $assignedTerms */
    private function resolvedActiveScopeTerm(Collection $assignedTerms, FacultyActiveTermResolver $resolver): ?Term
    {
        if ($this->resolvedActiveScopeTerm) {
            return $this->cachedActiveScopeTerm;
        }

        $this->resolvedActiveScopeTerm = true;

        return $this->cachedActiveScopeTerm = $this->resolveActiveScopeTerm($assignedTerms, $resolver);
    }

    private function hasActiveClassIndexFilters(): bool
    {
        return $this->resolvedExplicitTermFilter() > 0
            || $this->resolvedClassSearch() !== ''
            || $this->queue !== 'all'
            || filled($this->tableFilters['grade_status']['value'] ?? null)
            || filled($this->tableFilters['assignment_role']['value'] ?? null);
    }

    private function resetIndexTableState(bool $resetPage = true): void
    {
        $this->indexRowMetaCache = null;
        $this->cachedQueueRosterIds = null;
        $this->cachedQueueKey = null;
        $this->classPage = 1;
        $this->flushCachedTableRecords();

        if ($resetPage) {
            $this->resetPage($this->getTablePaginationPageName());
        }
    }

    public function updatedPaginators(): void
    {
        if ($this->rosterId !== null) {
            $this->studentPage = max(1, (int) $this->getTablePage());
            $this->rowPresentationCache = [];
            $this->flushCachedTableRecords();

            return;
        }

        $this->indexRowMetaCache = null;
        $this->flushCachedTableRecords();
    }

    /** @return Builder<GradeRoster> */
    private function indexTableQuery(): Builder
    {
        if ($this->rosterId !== null) {
            return GradeRoster::query()->whereRaw('1 = 0');
        }

        $this->normalizeQueue();
        $explicitTermFilter = $this->resolvedExplicitTermFilter();
        $terms = $this->assignedTerms();
        $activeScopeTerm = $this->resolvedActiveScopeTerm($terms, app(FacultyActiveTermResolver::class));

        $effectiveTermFilter = match (true) {
            $explicitTermFilter > 0 => $explicitTermFilter,
            in_array($this->queue, ['inc', 'needs-action'], true) => 0,
            default => $activeScopeTerm?->id ?? 0,
        };

        $classes = $this->accessibleRosters()
            ->select('grade_rosters.*')
            ->join('term_offerings', 'term_offerings.id', '=', 'grade_rosters.term_offering_id')
            ->join('terms', 'terms.id', '=', 'term_offerings.term_id')
            ->with(['termOffering.term.academicYear', 'termOffering.curriculumEntry.courseSpecification.course', 'section', 'teachingAssignment'])
            ->when($effectiveTermFilter > 0, fn (Builder $query): Builder => $query->where('term_offerings.term_id', $effectiveTermFilter));

        if ($this->queue !== 'all') {
            $queueKey = $this->queue.':'.$effectiveTermFilter;
            if ($this->cachedQueueKey !== $queueKey) {
                $this->cachedQueueKey = $queueKey;
                $this->cachedQueueRosterIds = $this->queueMatchingRosterIds($this->queue, $effectiveTermFilter);
            }

            $matchingIds = $this->cachedQueueRosterIds ?? [];
            if ($matchingIds === []) {
                $classes->whereRaw('1 = 0');
            } else {
                $classes->whereIn('grade_rosters.id', $matchingIds);
            }
        }

        return $classes
            ->orderByDesc('terms.starts_on')
            ->orderByDesc('terms.id')
            ->orderBy('grade_rosters.id');
    }

    /** @param Builder<GradeRoster> $query */
    private function applyIndexSearch(Builder $query, string $search): Builder
    {
        $trimmed = trim($search);
        if ($trimmed === '') {
            return $query;
        }

        $pattern = '%'.addcslashes($trimmed, '\\%_').'%';

        return $query->where(function (Builder $matches) use ($pattern): void {
            $matches->whereHas('section', fn (Builder $section): Builder => $section->whereLike('code', $pattern))
                ->orWhereHas('termOffering.curriculumEntry.courseSpecification', fn (Builder $course): Builder => $course->whereLike('title', $pattern))
                ->orWhereHas('termOffering.curriculumEntry.courseSpecification.course', fn (Builder $course): Builder => $course->whereLike('code', $pattern))
                ->orWhereHas('termOffering.term', fn (Builder $term): Builder => $term->whereLike('label', $pattern))
                ->orWhereHas('termOffering.term.academicYear', fn (Builder $year): Builder => $year->whereLike('label', $pattern));
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function ensureIndexRowMetaLoaded(): array
    {
        if ($this->indexRowMetaCache !== null) {
            return $this->indexRowMetaCache;
        }

        $records = $this->getTableRecords();
        $collection = $records instanceof Paginator ? $records->getCollection() : $records;

        return $this->indexRowMetaCache = $this->buildClassIndexRows($collection)
            ->mapWithKeys(fn (array $item): array => [(int) $item['roster']->id => $item])
            ->all();
    }

    /** @return array<string, mixed> */
    private function indexRowMeta(GradeRoster $record): array
    {
        return $this->ensureIndexRowMetaLoaded()[$record->id] ?? [
            'roster' => $record,
            'current' => false,
            'count' => null,
            'graded' => null,
            'openIncCount' => 0,
            'changesRequested' => false,
            'entryWindow' => [
                'is_open' => false,
                'basis' => 'Grade Entry dates not configured',
                'opens_at' => null,
                'closes_at' => null,
                'reference' => null,
            ],
        ];
    }

    private function showTermPerIndexRow(): bool
    {
        if (in_array($this->queue, ['inc', 'needs-action'], true)) {
            return true;
        }

        $meta = $this->ensureIndexRowMetaLoaded();

        return collect($meta)->pluck('roster.termOffering.term_id')->filter()->unique()->count() > 1;
    }

    /** @return array{label: string, color: string, detail: ?string} */
    private function indexRowStatus(GradeRoster $record): array
    {
        $meta = $this->indexRowMeta($record);
        $current = (bool) ($meta['current'] ?? false);
        $changesRequested = (bool) ($meta['changesRequested'] ?? false);
        $cardWindow = $meta['entryWindow'] ?? null;
        $rowTerm = $record->termOffering?->term;
        $activeScopeTerm = $this->resolvedActiveScopeTerm($this->assignedTerms(), app(FacultyActiveTermResolver::class));

        $waitingOnRegistrar = $current
            && (int) $record->teachingAssignment?->faculty_user_id === (int) Auth::id()
            && ($changesRequested || $record->state === GradeRoster::StateLateNotSubmitted)
            && ! ($cardWindow['is_open'] ?? false)
            && ($cardWindow['basis'] ?? null) !== 'Term is closed';

        $label = $current ? match (true) {
            $changesRequested => 'Changes requested',
            $record->state === GradeRoster::StateReleased => 'Released',
            $record->state === GradeRoster::StateSubmitted => 'Submitted for Registrar review',
            $record->state === GradeRoster::StateLateNotSubmitted => 'Overdue',
            default => 'Draft',
        } : 'Class list needs update';

        $color = $current ? match ($record->state) {
            GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted => 'warning',
            GradeRoster::StateReleased => 'success',
            GradeRoster::StateSubmitted => 'info',
            default => 'gray',
        } : 'warning';

        $dateCue = null;
        if ($cardWindow && $cardWindow['is_open'] && $cardWindow['closes_at']) {
            $dateCue = 'Closes '.$cardWindow['closes_at']->copy()->timezone('Asia/Manila')->format('M j');
        } elseif ($record->state === GradeRoster::StateReleased && $record->released_at) {
            $dateCue = 'Released '.$record->released_at->copy()->timezone('Asia/Manila')->format('M j');
        } elseif ($record->state === GradeRoster::StateSubmitted && $record->submitted_at) {
            $dateCue = 'Submitted '.$record->submitted_at->copy()->timezone('Asia/Manila')->format('M j');
        } elseif ($cardWindow && $cardWindow['closes_at']) {
            $dateCue = 'Closed '.$cardWindow['closes_at']->copy()->timezone('Asia/Manila')->format('M j');
        }

        $earlierTermCue = $activeScopeTerm instanceof Term
            && $rowTerm?->starts_on !== null
            && $activeScopeTerm->starts_on !== null
            && $rowTerm->starts_on->lt($activeScopeTerm->starts_on)
            && ! in_array($record->state, [GradeRoster::StateReleased, GradeRoster::StateSubmitted], true);

        $detail = $current ? collect([
            $waitingOnRegistrar ? 'Waiting on Registrar to reopen grade entry' : null,
            $earlierTermCue ? 'Earlier term' : null,
            ($meta['openIncCount'] ?? 0) > 0 ? ($meta['openIncCount'].' open INC') : null,
            $dateCue,
        ])->filter()->implode(' · ') : null;

        return [
            'label' => $label,
            'color' => $color,
            'detail' => filled($detail) ? $detail : null,
        ];
    }

    private function isIndexRowPrimary(GradeRoster $record): bool
    {
        $meta = $this->indexRowMeta($record);
        $isDesignated = (int) $record->teachingAssignment?->faculty_user_id === (int) Auth::id();

        return (bool) ($meta['current'] ?? false)
            && (int) ($meta['count'] ?? 0) > 0
            && $isDesignated
            && in_array($record->state, self::EditableStates, true)
            && (bool) ($meta['entryWindow']['is_open'] ?? false);
    }

    private function canOutputIndexRow(GradeRoster $record): bool
    {
        $meta = $this->indexRowMeta($record);

        return (bool) ($meta['current'] ?? false) && (int) ($meta['count'] ?? 0) > 0;
    }

    private function isOutOfRangeClassPage(): bool
    {
        if ($this->rosterId !== null) {
            return false;
        }

        $records = $this->getTableRecords();

        return $records instanceof AbstractPaginator
            && method_exists($records, 'total')
            && $records->total() > 0
            && $records->isEmpty();
    }

    private function firstClassPageUrl(): string
    {
        $records = $this->getTableRecords();
        if ($records instanceof AbstractPaginator) {
            return $records->url(1);
        }

        return static::getUrl(['classes' => 1]);
    }

    /** @return array{heading: string, description: string} */
    private function indexEmptyStateCopy(): array
    {
        $terms = $this->assignedTerms();
        $explicitTermFilter = $this->resolvedExplicitTermFilter();
        $search = $this->resolvedClassSearch();
        $activeScopeTerm = $this->resolvedActiveScopeTerm($terms, app(FacultyActiveTermResolver::class));

        if ($terms->isEmpty()) {
            return [
                'heading' => 'No assigned classes yet',
                'description' => 'Your classes will appear here after the Registrar sets up the term and teaching assignments. Expecting a class? Ask the Registrar to check your teaching assignment.',
            ];
        }

        if ($this->isOutOfRangeClassPage()) {
            return [
                'heading' => 'No classes on this page',
                'description' => 'The class list has changed. Return to the first page to continue.',
            ];
        }

        if ($this->queue === 'inc' && $explicitTermFilter === 0 && $search === '') {
            return [
                'heading' => 'No open INC follow-ups',
                'description' => 'None of your released classes currently have open Faculty INC completions.',
            ];
        }

        if ($this->queue === 'needs-action' && $explicitTermFilter === 0 && $search === '') {
            return [
                'heading' => 'No classes need action',
                'description' => 'Nothing needs your attention right now. Classes show up here when grade entry opens, a class is overdue, or the Registrar asks for changes.',
            ];
        }

        if ($explicitTermFilter === 0 && $search === '' && $this->queue === 'all' && $activeScopeTerm !== null) {
            return [
                'heading' => 'No assigned classes in this term',
                'description' => 'You have no classes assigned in the active term. Switch to INC follow-up if you need to submit a prior-term INC completion.',
            ];
        }

        return [
            'heading' => 'No classes match your filters',
            'description' => 'Try another subject title, section code, or queue.',
        ];
    }

    /**
     * @param  Collection<int, Term>  $assignedTerms
     * @return array{0: string, 1: string}
     */
    private function buildIndexScopeSummary(
        FacultyActiveTermResolver $resolver,
        Collection $assignedTerms,
        ?Term $activeScopeTerm,
        int $explicitTermFilter,
    ): array {
        if ($explicitTermFilter > 0) {
            $scopedTerm = $assignedTerms->firstWhere('id', $explicitTermFilter);

            if (! $scopedTerm instanceof Term) {
                return [
                    'Term no longer assigned',
                    'Clear filters to return to your active term classes.',
                ];
            }

            return [
                $resolver->scopeTitle($scopedTerm),
                match ($this->queue) {
                    'inc' => 'Showing classes with open INC completions in this term.',
                    'needs-action' => 'Showing classes that need your attention in this term.',
                    default => 'Showing your classes in this term.',
                },
            ];
        }

        if ($this->queue === 'inc') {
            return [
                'All assigned terms',
                'Showing classes with open INC completions across terms.',
            ];
        }

        if ($this->queue === 'needs-action') {
            return [
                'All assigned terms',
                'Showing classes that need your attention, including earlier terms.',
            ];
        }

        if ($activeScopeTerm instanceof Term) {
            $hasActiveCalendar = TermCalendarPackage::query()
                ->where('term_id', $activeScopeTerm->id)
                ->where('state', TermCalendarPackage::StateActive)
                ->exists();

            return [
                $resolver->scopeTitle($activeScopeTerm),
                $resolver->scopeMeta($activeScopeTerm, $hasActiveCalendar),
            ];
        }

        return [
            'No active term',
            'Assigned classes will appear once an active term is configured.',
        ];
    }

    /**
     * @param  Collection<int, GradeRoster>  $pageRosters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildClassIndexRows(Collection $pageRosters): Collection
    {
        if ($pageRosters->isEmpty()) {
            return collect();
        }

        $pageRosters->load([
            'rows' => fn (HasMany $query): HasMany => $query
                ->where('is_current_membership', true)
                ->select(['id', 'grade_roster_id', 'course_enrollment_id', 'final_result', 'current_outcome_code', 'is_current_membership', 'returned_at'])
                ->with([
                    'latestReleasedOutcome' => fn ($outcome) => $outcome->with([
                        'completionSubmissions:id,grade_outcome_event_id,state',
                        'deadlineAmendments:id,grade_outcome_event_id,new_deadline,recorded_at',
                    ]),
                ]),
        ]);

        $officialIdsByRosterKey = $this->batchedOfficialEnrollmentIds($pageRosters);
        $openIncCounts = $this->batchedOpenIncCounts($pageRosters);
        $entryContexts = $this->batchedEntryContexts($pageRosters);

        return $pageRosters->map(function (GradeRoster $roster) use ($officialIdsByRosterKey, $openIncCounts, $entryContexts): array {
            $rosterKey = $roster->term_offering_id.':'.$roster->section_id;
            $officialIds = $officialIdsByRosterKey[$rosterKey] ?? [];
            $rosterIds = $roster->rows
                ->pluck('course_enrollment_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->sort()
                ->values()
                ->all();
            $isCurrent = $officialIds === $rosterIds;
            $count = $isCurrent ? $roster->rows->count() : null;
            $gradedCount = null;
            $openIncCount = 0;

            if ($isCurrent) {
                $gradedCount = $roster->rows->filter(
                    fn (GradeRosterRow $row): bool => filled($roster->state === GradeRoster::StateReleased ? $row->current_outcome_code : $row->final_result),
                )->count();

                if ($roster->state === GradeRoster::StateReleased) {
                    $openIncCount = $openIncCounts[$roster->id] ?? 0;
                }
            }

            return [
                'roster' => $roster,
                'current' => $isCurrent,
                'count' => $count,
                'graded' => $gradedCount,
                'openIncCount' => $openIncCount,
                'changesRequested' => FacultyGradeWork::hasChangesRequested($roster),
                'entryWindow' => $entryContexts[$roster->id] ?? [
                    'is_open' => false,
                    'basis' => 'Grade Entry dates not configured',
                    'opens_at' => null,
                    'closes_at' => null,
                    'reference' => null,
                ],
            ];
        });
    }

    /**
     * @param  Collection<int, GradeRoster>  $rosters
     * @return array<string, list<int>>
     */
    private function batchedOfficialEnrollmentIds(Collection $rosters): array
    {
        $offeringIds = $rosters->pluck('term_offering_id')->filter()->unique()->values();
        $sectionIds = $rosters->pluck('section_id')->filter()->unique()->values();

        if ($offeringIds->isEmpty() || $sectionIds->isEmpty()) {
            return [];
        }

        $enrollments = CourseEnrollment::query()
            ->select(['id', 'term_offering_id', 'section_id'])
            ->whereIn('term_offering_id', $offeringIds)
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->whereHas('enrollment', fn (Builder $query): Builder => $query->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled))
            ->where(function (Builder $query) use ($sectionIds): void {
                $query->whereIn('section_id', $sectionIds)
                    ->orWhereHas('seatReservations', fn (Builder $reservations): Builder => $reservations->whereIn('section_id', $sectionIds)->where('status', 'ACTIVE'));
            })
            ->with(['seatReservations' => fn (HasMany $reservations): HasMany => $reservations
                ->select(['id', 'course_enrollment_id', 'section_id', 'status'])
                ->whereIn('section_id', $sectionIds)
                ->where('status', 'ACTIVE')])
            ->orderBy('id')
            ->get();

        $sectionLookup = array_flip($sectionIds->map(fn (mixed $id): int => (int) $id)->all());
        $grouped = [];

        foreach ($enrollments as $courseEnrollment) {
            $matchedSectionIds = [];

            if ($courseEnrollment->section_id !== null && isset($sectionLookup[(int) $courseEnrollment->section_id])) {
                $matchedSectionIds[(int) $courseEnrollment->section_id] = true;
            }

            foreach ($courseEnrollment->seatReservations as $reservation) {
                if ($reservation->section_id !== null && isset($sectionLookup[(int) $reservation->section_id])) {
                    $matchedSectionIds[(int) $reservation->section_id] = true;
                }
            }

            foreach (array_keys($matchedSectionIds) as $sectionId) {
                $key = $courseEnrollment->term_offering_id.':'.$sectionId;
                $grouped[$key][] = (int) $courseEnrollment->id;
            }
        }

        foreach ($grouped as $key => $ids) {
            $unique = array_values(array_unique($ids));
            sort($unique);
            $grouped[$key] = $unique;
        }

        return $grouped;
    }

    /**
     * @param  Collection<int, GradeRoster>  $rosters
     * @return array<int, int>
     */
    private function batchedOpenIncCounts(Collection $rosters): array
    {
        $userId = (int) Auth::id();
        $eligibleRosters = $rosters->filter(fn (GradeRoster $roster): bool => $roster->state === GradeRoster::StateReleased
            && $roster->teachingAssignment?->state === ClassOfferingTeachingAssignment::StateActive
            && $roster->teachingAssignment?->role === ClassOfferingTeachingAssignment::RoleDesignated
            && (int) $roster->teachingAssignment?->faculty_user_id === $userId);

        if ($eligibleRosters->isEmpty()) {
            return [];
        }

        $incOutcomeIds = $eligibleRosters
            ->flatMap(fn (GradeRoster $roster) => $roster->rows)
            ->filter(fn (GradeRosterRow $row): bool => (bool) $row->is_current_membership
                && $row->current_outcome_code === 'INC'
                && $row->latestReleasedOutcome?->result_code === 'INC'
                && $row->latestReleasedOutcome->deadline !== null)
            ->map(fn (GradeRosterRow $row): int => (int) $row->latestReleasedOutcome->id)
            ->unique()
            ->values();

        if ($incOutcomeIds->isEmpty()) {
            return [];
        }

        $resolvedOutcomeIds = GradeOutcomeEvent::query()
            ->whereIn('predecessor_event_id', $incOutcomeIds)
            ->whereNotNull('released_at')
            ->pluck('predecessor_event_id')
            ->flip();

        $todayManila = now('Asia/Manila')->toDateString();
        $counts = [];

        foreach ($eligibleRosters as $roster) {
            $count = 0;

            foreach ($roster->rows as $row) {
                if (! $row->is_current_membership || $row->current_outcome_code !== 'INC') {
                    continue;
                }

                $outcome = $row->latestReleasedOutcome;
                if (! $outcome instanceof GradeOutcomeEvent || $outcome->result_code !== 'INC' || $outcome->deadline === null) {
                    continue;
                }

                if ($resolvedOutcomeIds->has($outcome->id)) {
                    continue;
                }

                if ($outcome->completionSubmissions->contains('state', IncCompletionSubmission::StateSubmitted)) {
                    continue;
                }

                /** @var IncDeadlineAmendment|null $amended */
                $amended = $outcome->deadlineAmendments
                    ->sort(function (IncDeadlineAmendment $left, IncDeadlineAmendment $right): int {
                        $timeCompare = ($right->recorded_at?->getTimestamp() ?? 0) <=> ($left->recorded_at?->getTimestamp() ?? 0);

                        return $timeCompare !== 0 ? $timeCompare : ($right->id <=> $left->id);
                    })
                    ->first();

                $deadline = $amended instanceof IncDeadlineAmendment
                    ? $amended->new_deadline
                    : $outcome->deadline;

                if ($todayManila <= $deadline->copy()->startOfDay()->toDateString()) {
                    $count++;
                }
            }

            $counts[$roster->id] = $count;
        }

        return $counts;
    }

    /**
     * @param  Collection<int, GradeRoster>  $rosters
     * @return array<int, array{is_open: bool, basis: string, opens_at: mixed, closes_at: mixed, reference: ?string}>
     */
    private function batchedEntryContexts(Collection $rosters): array
    {
        if ($rosters->isEmpty()) {
            return [];
        }

        $nowUtc = now()->copy()->utc();
        $calendarGate = app(CalendarPhaseGateService::class);

        $openTermIds = $rosters
            ->map(fn (GradeRoster $roster): ?Term => $roster->termOffering?->term)
            ->filter(fn (?Term $term): bool => $term instanceof Term && $term->state !== Term::StateClosed)
            ->pluck('id')
            ->unique()
            ->values();

        /** @var Collection<int, TermCalendarWindow> $windowsByTermId */
        $windowsByTermId = collect();

        if ($openTermIds->isNotEmpty()) {
            $windows = TermCalendarWindow::query()
                ->select('term_calendar_windows.*')
                ->join('term_calendar_packages', 'term_calendar_packages.id', '=', 'term_calendar_windows.term_calendar_package_id')
                ->whereIn('term_calendar_packages.term_id', $openTermIds)
                ->where('term_calendar_packages.state', TermCalendarPackage::StateActive)
                ->where('term_calendar_windows.window_type', TermCalendarWindow::TypeGradeEntry)
                ->with('package:id,term_id,version,authority_reference')
                ->orderByDesc('term_calendar_packages.version')
                ->orderBy('term_calendar_windows.id')
                ->get();

            foreach ($windows as $window) {
                $termId = (int) ($window->package?->term_id ?? 0);
                if ($termId > 0 && ! $windowsByTermId->has($termId)) {
                    $windowsByTermId->put($termId, $window);
                }
            }
        }

        $lateAuthsByRosterId = LateGradeAuthorization::query()
            ->whereIn('grade_roster_id', $rosters->pluck('id')->all())
            ->where('grading_period', LateGradeAuthorization::PeriodFinal)
            ->where('state', LateGradeAuthorization::StateActive)
            ->whereHas('approver.roles', fn (Builder $query): Builder => $query
                ->where('name', User::StaffRoleRegistrar)
                ->where('guard_name', 'web'))
            ->where('opens_at', '<=', $nowUtc)
            ->where('closes_at', '>=', $nowUtc)
            ->latest('id')
            ->get()
            ->groupBy('grade_roster_id');

        $contexts = [];

        foreach ($rosters as $roster) {
            $term = $roster->termOffering?->term;

            if ($term instanceof Term && $term->state === Term::StateClosed) {
                $contexts[$roster->id] = [
                    'is_open' => false,
                    'basis' => 'Term is closed',
                    'opens_at' => null,
                    'closes_at' => null,
                    'reference' => null,
                ];

                continue;
            }

            $termId = (int) ($roster->termOffering?->term_id ?? 0);
            $window = $termId > 0 ? $windowsByTermId->get($termId) : null;
            $bounds = $window instanceof TermCalendarWindow ? $calendarGate->windowBounds($window) : null;

            if ($bounds !== null && $nowUtc->betweenIncluded($bounds['opens_at'], $bounds['closes_at'])) {
                $contexts[$roster->id] = [
                    'is_open' => true,
                    'basis' => 'Grade Entry window',
                    ...$bounds,
                    'reference' => $window->package?->authority_reference,
                ];

                continue;
            }

            /** @var LateGradeAuthorization|null $late */
            $late = $lateAuthsByRosterId
                ->get($roster->id, collect())
                ->first(fn (LateGradeAuthorization $auth): bool => (int) $auth->term_offering_id === (int) $roster->term_offering_id
                    && (int) $auth->faculty_user_id === (int) $roster->faculty_user_id);

            if ($late instanceof LateGradeAuthorization) {
                $contexts[$roster->id] = [
                    'is_open' => true,
                    'basis' => 'Authorized late grade entry',
                    'opens_at' => $late->opens_at,
                    'closes_at' => $late->closes_at,
                    'reference' => null,
                ];

                continue;
            }

            $contexts[$roster->id] = [
                'is_open' => false,
                'basis' => $window instanceof TermCalendarWindow ? 'Grade Entry window closed' : 'Grade Entry dates not configured',
                'opens_at' => $bounds['opens_at'] ?? null,
                'closes_at' => $bounds['closes_at'] ?? null,
                'reference' => $window?->package?->authority_reference,
            ];
        }

        return $contexts;
    }

    /** @return list<int> */
    private function queueMatchingRosterIds(string $queue, int $termFilter = 0): array
    {
        if ($queue === 'inc') {
            $rosters = $this->accessibleRosters()
                ->where('state', GradeRoster::StateReleased)
                ->when($termFilter > 0, fn (Builder $query): Builder => $query->whereHas(
                    'termOffering',
                    fn (Builder $offering): Builder => $offering->where('term_id', $termFilter),
                ))
                ->with([
                    'teachingAssignment',
                    'rows' => fn (HasMany $query): HasMany => $query
                        ->where('is_current_membership', true)
                        ->select(['id', 'grade_roster_id', 'current_outcome_code', 'is_current_membership'])
                        ->with([
                            'latestReleasedOutcome' => fn ($outcome) => $outcome->with([
                                'completionSubmissions:id,grade_outcome_event_id,state',
                                'deadlineAmendments:id,grade_outcome_event_id,new_deadline,recorded_at',
                            ]),
                        ]),
                ])
                ->get();

            $counts = $this->batchedOpenIncCounts($rosters);

            return $rosters
                ->filter(fn (GradeRoster $roster): bool => ($counts[$roster->id] ?? 0) > 0)
                ->pluck('id')
                ->all();
        }

        if ($queue === 'needs-action') {
            return app(FacultyGradeWork::class)->rosterIdsFor($this->authenticatedUser(), $termFilter);
        }

        return [];
    }

    private function normalizeQueue(): void
    {
        if (! in_array($this->queue, ['all', 'needs-action', 'inc'], true)) {
            $this->queue = 'all';
        }
    }

    private function submissionSummary(): string
    {
        $rows = collect($this->form->getRawState()['rows'] ?? []);
        $missingResults = $rows->filter(fn (array $row): bool => blank($row['final_result'] ?? null))->count();
        $missingIncNotes = $rows->filter(
            fn (array $row): bool => ($row['final_result'] ?? null) === 'INC' && blank($row['inc_completion_note'] ?? null),
        )->count();

        if ($missingResults > 0 && $missingIncNotes > 0) {
            return "Complete {$missingResults} missing final ".str('result')->plural($missingResults)." and {$missingIncNotes} missing INC completion ".str('note')->plural($missingIncNotes).' before submission.';
        }

        if ($missingResults > 0) {
            return "Complete {$missingResults} of {$rows->count()} current rows before submission.";
        }

        if ($missingIncNotes > 0) {
            return "Add {$missingIncNotes} missing INC completion ".str('note')->plural($missingIncNotes).' before submission.';
        }

        return "All {$rows->count()} current results will be saved and submitted to the Registrar for review.";
    }

    /**
     * Submit confirmation: readiness, the consequence of submitting, and what happens next.
     */
    private function submissionConfirmation(): HtmlString
    {
        return new HtmlString(
            '<p>'.e($this->submissionSummary()).'</p>'
            .'<p><strong>'.e('After you submit, you can’t change these results unless the Registrar returns the class.').'</strong></p>'
            .'<p>'.e('What happens next: the Registrar reviews your results, then students see them once they’re released. You’ll be notified if anything is returned.').'</p>'
        );
    }

    private function authenticatedUser(): User
    {
        return Auth::user() instanceof User ? Auth::user() : throw new AuthorizationException('Authentication is required.');
    }
}
