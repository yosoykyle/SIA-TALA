<?php

namespace App\Filament\Resources\Enrollments\Tables;

use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CreateContextualFinanceExport;
use App\Actions\Finance\IndividualAssessmentSources;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\FinanceExport;
use App\Models\FinancialAccommodation;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\Term;
use App\Models\TermCohort;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use WeakMap;

class StudentAccountsTable
{
    /** @var WeakMap<Enrollment, array{fingerprint: string, position: ?array<string, mixed>}>|null */
    private static ?WeakMap $positionMemo = null;

    /** @var WeakMap<Enrollment, array{fingerprint: string, sources: array<string, mixed>}>|null */
    private static ?WeakMap $sourcesMemo = null;

    /** @var WeakMap<Enrollment, array<string, array{label: string, color: string, detail: ?string}>>|null */
    private static ?WeakMap $statusBadgeMemo = null;

    /** @var WeakMap<Enrollment, array{fingerprint: string, summary: array{amount: string, detail: ?string, color: ?string}}>|null */
    private static ?WeakMap $balanceSummaryMemo = null;

    public static function clearMemo(): void
    {
        self::$positionMemo = null;
        self::$sourcesMemo = null;
        self::$statusBadgeMemo = null;
        self::$balanceSummaryMemo = null;
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->deferFilters(false)
            ->extraAttributes([
                'class' => 'tala-data-table accounting-records-table student-accounts-table',
            ])
            ->modifyQueryUsing(fn (Builder $query, $livewire): Builder => $query->with([
                'credentialUser', 'admissionApplication.program', 'studentProfile.program', 'studentSection', 'term.academicYear',
                'currentProposalVersion.curriculumVersion', 'currentProposalVersion.items.reservation',
                'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.items.section.termOffering.curriculumEntry.courseSpecification.course',
                'currentProposalVersion.confirmation', 'currentCorVersion',
                'termAccount.enrollment', 'termAccount.assessments.obligations.paymentAllocations.payment',
                'termAccount.assessments.obligations.coverages', 'termAccount.paymentEvidenceVersions',
            ])->where(fn (Builder $scope): Builder => $scope->whereHas('termAccount')->orWhere('canonical_outcome', Enrollment::OutcomeInProgress)
                ->orWhereIn('id', $livewire instanceof ListEnrollments
                    ? $livewire->accountingPendingLifecycleIds()
                    : app(LifecycleAccountingReview::class)->pendingEnrollmentIds()))
                ->when($livewire instanceof ListEnrollments && $livewire->activeTab === 'overview', fn (Builder $gated): Builder => $gated->whereRaw('1 = 0')))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                ViewColumn::make('learner')
                    ->label('Student')
                    ->view('filament.components.student-record-label')
                    ->extraHeaderAttributes(['class' => 'accounting-col-student'])
                    ->extraCellAttributes(['class' => 'accounting-col-student'])
                    ->tooltip(fn (Enrollment $record): string => collect([
                        AccountingDisplay::learnerName($record),
                        AccountingDisplay::learnerIdentifier($record),
                        AccountingDisplay::learnerProgram($record),
                    ])->filter()->implode(' · ')),
                TextColumn::make('term.label')
                    ->label('Term')
                    ->state(fn (Enrollment $record): string => $record->term?->label ?? 'Term unavailable')
                    ->description(fn (Enrollment $record): ?string => $record->term?->academicYear?->label)
                    ->extraHeaderAttributes(['class' => 'accounting-col-term'])
                    ->extraCellAttributes(['class' => 'accounting-col-term'])
                    ->wrap(),
                TextColumn::make('account_status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Enrollment $record, $livewire): string => self::statusBadge($record, $livewire)['label'])
                    ->color(fn (Enrollment $record, $livewire): string => self::statusBadge($record, $livewire)['color'])
                    ->description(fn (Enrollment $record, $livewire): ?string => self::statusBadge($record, $livewire)['detail'])
                    ->extraHeaderAttributes(['class' => 'accounting-col-status'])
                    ->extraCellAttributes(['class' => 'accounting-col-status'])
                    ->wrap(),
                TextColumn::make('balance')
                    ->label('Balance')
                    ->state(fn (Enrollment $record): string => self::balanceSummary($record)['amount'])
                    ->description(fn (Enrollment $record): ?string => self::balanceSummary($record)['detail'])
                    ->color(fn (Enrollment $record): ?string => self::balanceSummary($record)['color'])
                    ->extraHeaderAttributes(['class' => 'accounting-col-money'])
                    ->extraCellAttributes(['class' => 'accounting-col-money tabular-nums'])
                    ->wrap()
                    ->alignStart(),
            ])
            ->searchable([fn (Builder $query, string $search): Builder => self::searchLearner($query, $search)])
            ->searchPlaceholder('Name, student no., or ref')
            ->filters([
                SelectFilter::make('term')
                    ->label('Term')
                    ->placeholder('All terms')
                    ->searchable()
                    ->preload()
                    ->options(fn (): array => self::termFilterOptions())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->where('term_id', (int) $data['value']),
                    )),
                SelectFilter::make('program')->options(fn (): array => Program::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null,
                        fn (Builder $query, string $programId): Builder => $query->where(fn (Builder $scope): Builder => $scope
                            ->whereHas('admissionApplication', fn (Builder $application): Builder => $application->where('program_id', $programId))
                            ->orWhereHas('studentProfile', fn (Builder $profile): Builder => $profile->where('program_id', $programId))),
                    )),
                SelectFilter::make('year_level')
                    ->label('Year level')
                    ->placeholder('All year levels')
                    ->options([
                        '1' => '1st Year',
                        '2' => '2nd Year',
                        '3' => '3rd Year',
                        '4' => '4th Year',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        function (Builder $query) use ($data): Builder {
                            $yearLevel = (int) $data['value'];

                            return $query->where(function (Builder $scope) use ($yearLevel): void {
                                $scope->whereHas('studentSection', fn (Builder $section): Builder => $section->where('year_level', $yearLevel));
                                if ($yearLevel === 1) {
                                    $scope->orWhere(fn (Builder $newEntrants): Builder => $newEntrants
                                        ->whereNull('student_section_id')
                                        ->where('student_type', 'NEW'));
                                }
                            });
                        },
                    )),
                SelectFilter::make('section')
                    ->label('Section / block')
                    ->placeholder('All sections')
                    ->searchable()
                    ->preload()
                    ->options(fn (): array => self::sectionFilterOptions())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->where('student_section_id', (int) $data['value']),
                    )),
                SelectFilter::make('balance_status')
                    ->label('Balance status')
                    ->placeholder('All balances')
                    ->options([
                        'with_balance' => 'Has remaining balance',
                        'cleared' => 'Fully paid / cleared',
                        'no_assessment' => 'Not yet assessed',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::applyBalanceStatusFilter($query, $data['value'] ?? null)),
                Filter::make('pending_promissory_notes')
                    ->label('Pending promissory notes')
                    ->query(fn (Builder $query): Builder => $query->whereExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('financial_accommodations')
                            ->whereColumn('financial_accommodations.student_profile_id', 'enrollments.student_profile_id')
                            ->whereColumn('financial_accommodations.term_id', 'enrollments.term_id')
                            ->where('financial_accommodations.promissory_required', true)
                            ->where('financial_accommodations.status', FinancialAccommodation::StatusPending);
                    })),
            ])
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filters')->color('gray'))
            ->recordUrl(fn (Enrollment $record, $livewire): string => self::accountUrl($record, $livewire))
            ->recordAction(null)
            ->recordActions([
                Action::make('openAccount')
                    ->button()
                    ->size('sm')
                    ->label('Open')
                    ->tooltip('Open student account')
                    ->icon(Heroicon::Eye)
                    ->color('gray')
                    ->url(fn (Enrollment $record, $livewire): string => self::accountUrl($record, $livewire)),
            ])
            ->toolbarActions([
                Action::make('exportAccountStatus')
                    ->label('Export filtered')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->extraAttributes(['x-show' => '! getSelectedRecordsCount()'])
                    ->authorize(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->isAccounting())
                    ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->activeTab !== 'overview')
                    ->disabled(fn ($livewire): bool => ! ($livewire instanceof ListEnrollments)
                        || $livewire->activeTab === 'overview'
                        || ! (clone $livewire->getFilteredSortedTableQuery())->whereHas('termAccount')->exists())
                    ->tooltip(fn ($livewire): ?string => ($livewire instanceof ListEnrollments
                        && $livewire->activeTab !== 'overview'
                        && ! (clone $livewire->getFilteredSortedTableQuery())->whereHas('termAccount')->exists())
                        ? 'No term accounts match the current view.'
                        : null)
                    ->modalHeading('Export accounting audit report')
                    ->modalDescription('Choose a contextual audit report and format for the current filtered cohort.')
                    ->modalIcon(null)
                    ->modalWidth(Width::FiveExtraLarge)
                    ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
                    ->stickyModalHeader()
                    ->modalFooterActionsAlignment(Alignment::End)
                    ->stickyModalFooter()
                    ->modalSubmitActionLabel(fn ($livewire): string => $livewire instanceof ListEnrollments && $livewire->financeExportFailed ? 'Try download again' : 'Download export')
                    ->modalCancelActionLabel('Close')
                    ->fillForm(function ($livewire): array {
                        if ($livewire instanceof ListEnrollments) {
                            $livewire->financeExportFailed = false;
                        }

                        return [
                            'export_type' => 'account_status',
                            'format' => 'xlsx',
                            'paid_from' => null,
                            'paid_until' => null,
                        ];
                    })
                    ->modalSubmitAction(fn (Action $action, $livewire): Action => $action->disabled(function () use ($livewire): bool {
                        if (! ($livewire instanceof ListEnrollments) || $livewire->activeTab === 'overview') {
                            return true;
                        }

                        $count = (clone $livewire->getFilteredSortedTableQuery())->whereHas('termAccount')->count();

                        return $count === 0 || $count > 10000;
                    }))
                    ->schema([
                        SchemaView::make('filament.admin.enrollments.finance-export-failure')
                            ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->financeExportFailed),
                        ...self::exportOptionsSchema(),
                        SchemaView::make('filament.admin.enrollments.account-status-export')
                            ->viewData(fn (Get $get, $livewire): array => $livewire instanceof ListEnrollments
                                ? $livewire->accountStatusExportData(
                                    selectedRecords: null,
                                    exportType: (string) ($get('export_type') ?: 'account_status'),
                                    format: (string) ($get('format') ?: 'xlsx'),
                                    paidFrom: filled($get('paid_from')) ? (string) $get('paid_from') : null,
                                    paidUntil: filled($get('paid_until')) ? (string) $get('paid_until') : null,
                                )
                                : []),
                    ])
                    ->action(function (array $data, Action $action, $livewire): void {
                        abort_unless($livewire instanceof ListEnrollments && $livewire->isAccounting(), 403);
                        try {
                            $query = clone $livewire->getFilteredSortedTableQuery();
                            $excluded = (clone $query)->whereDoesntHave('termAccount')->count();
                            /** @var EloquentCollection<int, Enrollment> $enrollments */
                            $enrollments = $query->whereHas('termAccount')->limit(10001)->get();
                            $exportType = (string) ($data['export_type'] ?? 'account_status');
                            $format = (string) ($data['format'] ?? 'csv');
                            $scope = [
                                'active_tab' => $livewire->activeTab,
                                'filters' => $livewire->tableFilters ?? [],
                                'search' => $livewire->getTableSearch(),
                                'sort' => [
                                    'column' => $livewire->getTableSortColumn(),
                                    'direction' => $livewire->getTableSortDirection(),
                                ],
                                'preparation_cases_excluded' => $excluded,
                            ];

                            $export = $exportType === 'verified_collections'
                                ? app(CreateContextualFinanceExport::class)->createBatchVerifiedCollections(
                                    auth()->user(),
                                    CreateContextualFinanceExport::BatchCollectionsPurpose,
                                    $enrollments,
                                    $scope,
                                    format: $format,
                                    paidFrom: filled($data['paid_from'] ?? null) ? (string) $data['paid_from'] : null,
                                    paidUntil: filled($data['paid_until'] ?? null) ? (string) $data['paid_until'] : null,
                                )
                                : app(CreateContextualFinanceExport::class)->createAccountStatus(
                                    auth()->user(),
                                    CreateContextualFinanceExport::AccountStatusPurpose,
                                    $enrollments,
                                    $scope,
                                    format: $format,
                                    includeSummary: $format === 'xlsx',
                                );

                            if ($export->outcome === FinanceExport::OutcomeNoRows) {
                                Notification::make()
                                    ->title($exportType === 'verified_collections' ? 'No verified payments to export' : 'No accounts to export')
                                    ->body($exportType === 'verified_collections'
                                        ? 'No verified payments match the current filters or date range.'
                                        : 'No matching cases have an account yet. Adjust the search or filters.')
                                    ->info()
                                    ->send();

                                return;
                            }
                            $livewire->redirect(route('finance.exports.download', $export));
                        } catch (ValidationException $exception) {
                            $livewire->financeExportFailed = true;
                            $action->halt();
                        } catch (Throwable $exception) {
                            report($exception);
                            $livewire->financeExportFailed = true;
                            $action->halt();
                        }
                    }),
                BulkAction::make('exportSelectedAccountStatus')
                    ->label('Export selected')
                    ->color('primary')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->authorize(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->isAccounting())
                    ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->activeTab !== 'overview')
                    ->deselectRecordsAfterCompletion()
                    ->modalHeading('Export selected accounting records')
                    ->modalDescription('Choose an audit report and file format for the selected student accounts.')
                    ->modalIcon(null)
                    ->modalWidth(Width::FiveExtraLarge)
                    ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
                    ->stickyModalHeader()
                    ->modalFooterActionsAlignment(Alignment::End)
                    ->stickyModalFooter()
                    ->modalSubmitActionLabel(fn ($livewire): string => $livewire instanceof ListEnrollments && $livewire->financeExportFailed ? 'Try download again' : 'Download export')
                    ->modalCancelActionLabel('Close')
                    ->fillForm(function ($livewire): array {
                        if ($livewire instanceof ListEnrollments) {
                            $livewire->financeExportFailed = false;
                        }

                        return [
                            'export_type' => 'account_status',
                            'format' => 'xlsx',
                            'paid_from' => null,
                            'paid_until' => null,
                        ];
                    })
                    ->modalSubmitAction(fn (Action $action, EloquentCollection $records): Action => $action->disabled(
                        fn (): bool => $records->filter(fn (Enrollment $record): bool => $record->termAccount !== null)->isEmpty()
                    ))
                    ->schema([
                        SchemaView::make('filament.admin.enrollments.finance-export-failure')
                            ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && $livewire->financeExportFailed),
                        ...self::exportOptionsSchema(),
                        SchemaView::make('filament.admin.enrollments.account-status-export')
                            ->viewData(fn (Get $get, EloquentCollection $records, $livewire): array => $livewire instanceof ListEnrollments
                                ? $livewire->accountStatusExportData(
                                    selectedRecords: $records,
                                    exportType: (string) ($get('export_type') ?: 'account_status'),
                                    format: (string) ($get('format') ?: 'xlsx'),
                                    paidFrom: filled($get('paid_from')) ? (string) $get('paid_from') : null,
                                    paidUntil: filled($get('paid_until')) ? (string) $get('paid_until') : null,
                                )
                                : []),
                    ])
                    ->action(function (array $data, EloquentCollection $records, BulkAction $action, $livewire): void {
                        abort_unless($livewire instanceof ListEnrollments && $livewire->isAccounting(), 403);
                        try {
                            /** @var EloquentCollection<int, Enrollment> $withAccounts */
                            $withAccounts = $records->filter(fn (Enrollment $record): bool => $record->termAccount !== null)->values();
                            $excluded = $records->count() - $withAccounts->count();

                            if ($withAccounts->isEmpty()) {
                                Notification::make()
                                    ->title('No term accounts selected')
                                    ->body('None of the selected students have a term account yet.')
                                    ->info()
                                    ->send();

                                return;
                            }

                            $exportType = (string) ($data['export_type'] ?? 'account_status');
                            $format = (string) ($data['format'] ?? 'csv');
                            $scope = [
                                'active_tab' => $livewire->activeTab,
                                'selected_enrollment_ids' => $withAccounts->pluck('id')->all(),
                                'preparation_cases_excluded' => $excluded,
                            ];

                            $export = $exportType === 'verified_collections'
                                ? app(CreateContextualFinanceExport::class)->createBatchVerifiedCollections(
                                    auth()->user(),
                                    CreateContextualFinanceExport::BatchCollectionsPurpose,
                                    $withAccounts,
                                    $scope,
                                    format: $format,
                                    paidFrom: filled($data['paid_from'] ?? null) ? (string) $data['paid_from'] : null,
                                    paidUntil: filled($data['paid_until'] ?? null) ? (string) $data['paid_until'] : null,
                                )
                                : app(CreateContextualFinanceExport::class)->createAccountStatus(
                                    auth()->user(),
                                    CreateContextualFinanceExport::AccountStatusPurpose,
                                    $withAccounts,
                                    $scope,
                                    format: $format,
                                    includeSummary: $format === 'xlsx',
                                );

                            if ($export->outcome === FinanceExport::OutcomeNoRows) {
                                Notification::make()
                                    ->title($exportType === 'verified_collections' ? 'No verified payments to export' : 'No accounts to export')
                                    ->body($exportType === 'verified_collections'
                                        ? 'No verified payments match the selected accounts or date range.'
                                        : 'None of the selected records could be exported.')
                                    ->info()
                                    ->send();

                                return;
                            }

                            $livewire->redirect(route('finance.exports.download', $export));
                        } catch (ValidationException $exception) {
                            $livewire->financeExportFailed = true;
                            $action->halt();
                        } catch (Throwable $exception) {
                            report($exception);
                            $livewire->financeExportFailed = true;
                            $action->halt();
                        }
                    }),
            ])
            ->emptyState(fn (Table $table, $livewire) => ! self::hasSearchOrFilters($livewire)
                ? view('filament.components.accounting-table-empty-state', ['table' => $table])
                : null)
            ->emptyStateIcon(Heroicon::OutlinedMagnifyingGlass)
            ->emptyStateHeading(fn ($livewire): string => self::hasSearchOrFilters($livewire) ? 'No matching accounts' : match ($livewire->activeTab) {
                'assessment_required' => 'No assessments waiting for review',
                'payment_proof' => 'No receipts waiting for review',
                'awaiting_payment' => 'No enrollments waiting for payment',
                'student_changes' => 'No student status changes waiting for review',
                default => 'No account records found',
            })
            ->emptyStateDescription(fn ($livewire): string => self::hasSearchOrFilters($livewire)
                ? 'Try another name or number, or clear the search and filters.'
                : match ($livewire->activeTab) {
                    'assessment_required' => 'Subjects without charges, changed subjects and earlier payments appear here when they need review.',
                    'payment_proof' => 'Submitted receipts appear here. Existing payments remain in account records.',
                    'awaiting_payment' => 'Assessed enrollments appear here until the enrollment payment is recorded or verified.',
                    'student_changes' => 'Recorded student status changes appear here until Accounting records the review result.',
                    default => 'No accounts match this view yet. Try another term or open Overview to check pending work.',
                })
            ->emptyStateActions([
                Action::make('clearAccountFilters')
                    ->label(fn ($livewire): string => filled($livewire->getTableSearch()) && ! self::hasActiveFilters($livewire)
                        ? 'Clear search'
                        : 'Clear filters')
                    ->color('gray')
                    ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && self::hasSearchOrFilters($livewire))
                    ->action(fn (ListEnrollments $livewire) => $livewire->clearAccountingFilters()),
                Action::make('openAccountRecords')
                    ->label(fn ($livewire): string => $livewire->activeTab === 'accounts' ? 'Back to Overview' : 'All student accounts')
                    ->color('gray')
                    ->visible(fn ($livewire): bool => $livewire instanceof ListEnrollments && ! self::hasSearchOrFilters($livewire))
                    ->url(fn ($livewire): string => $livewire->activeTab === 'accounts'
                        ? EnrollmentResource::getUrl('index')
                        : EnrollmentResource::getUrl('index', ['tab' => 'accounts'])),
            ]);
    }

    /**
     * Scope Accounting term selectors to non-Draft terms while preserving any historical
     * term that already carries an enrollment account or in-progress registration case.
     *
     * @return Builder<Term>
     */
    public static function applicableTermsQuery(): Builder
    {
        return Term::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('state', '!=', Term::StateDraft)
                ->orWhereHas('enrollments', fn (Builder $enrollment): Builder => $enrollment
                    ->whereHas('termAccount')
                    ->orWhere('canonical_outcome', Enrollment::OutcomeInProgress)));
    }

    public static function formatTermLabel(Term $term): string
    {
        return collect([$term->academicYear?->label, $term->label])
            ->filter()
            ->implode(' · ');
    }

    /** @return array<int, string> */
    public static function termFilterOptions(): array
    {
        return self::applicableTermsQuery()
            ->with('academicYear')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(fn (Term $term): array => [$term->getKey() => self::formatTermLabel($term)])
            ->all();
    }

    public static function accountUrl(Enrollment $record, mixed $livewire = null): string
    {
        $activeTab = $livewire instanceof ListEnrollments && filled($livewire->activeTab)
            ? $livewire->activeTab
            : 'accounts';
        if ($activeTab === 'overview') {
            $activeTab = 'accounts';
        }

        $termId = $livewire instanceof ListEnrollments
            ? data_get($livewire->tableFilters, 'term.value')
            : null;
        $programId = $livewire instanceof ListEnrollments
            ? data_get($livewire->tableFilters, 'program.value')
            : null;
        $search = $livewire instanceof ListEnrollments
            ? trim((string) $livewire->getTableSearch())
            : '';

        $fromTerm = filled($termId)
            ? (string) $termId
            : ($activeTab === 'accounts' ? 'all' : null);

        return EnrollmentResource::getUrl('view', array_filter([
            'record' => $record,
            'from_tab' => $activeTab,
            'from_term' => $fromTerm,
            'from_program' => filled($programId) ? (string) $programId : null,
            'from_search' => $search !== '' ? $search : null,
        ], fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /** @return array{label: string, color: string, detail: ?string} */
    public static function statusBadge(Enrollment $record, mixed $livewire = null): array
    {
        self::$statusBadgeMemo ??= new WeakMap;
        $context = $livewire instanceof ListEnrollments ? $livewire->activeTab : null;
        $inList = $livewire instanceof ListEnrollments;
        $cacheKey = implode('|', [
            self::recordFingerprint($record),
            (string) $context,
            $inList ? (string) spl_object_id($livewire) : '0',
        ]);

        $cachedByContext = self::$statusBadgeMemo[$record] ?? [];
        if (isset($cachedByContext[$cacheKey])) {
            return $cachedByContext[$cacheKey];
        }

        $badge = self::resolveStatusBadge($record, $livewire, $context, $inList);
        $cachedByContext[$cacheKey] = $badge;
        self::$statusBadgeMemo[$record] = $cachedByContext;

        return $badge;
    }

    /** @return array{label: string, color: string, detail: ?string} */
    private static function resolveStatusBadge(Enrollment $record, mixed $livewire, ?string $context, bool $inList): array
    {
        $hasLifecyclePending = $context === 'student_changes'
            || ($inList && in_array((int) $record->id, $livewire->accountingCaseIds('student_changes'), true));
        if ($hasLifecyclePending) {
            return [
                'label' => 'Status change',
                'color' => 'warning',
                'detail' => $record->termAccount === null ? 'Account unavailable' : null,
            ];
        }

        $hasSubmittedProof = $context === 'payment_proof'
            || ($inList
                ? in_array((int) $record->id, $livewire->accountingCaseIds('proof'), true)
                : (bool) $record->termAccount?->paymentEvidenceVersions->contains('state', PaymentEvidenceVersion::StateSubmitted));
        if ($hasSubmittedProof) {
            return [
                'label' => 'Receipt to review',
                'color' => 'warning',
                'detail' => null,
            ];
        }

        $hasPendingPromissory = $inList
            ? self::hasPendingPromissoryNote($record)
            : ($record->relationLoaded('studentProfile')
                && $record->studentProfile !== null
                && $record->studentProfile->relationLoaded('financialAccommodations')
                && $record->studentProfile->financialAccommodations->contains(
                    fn (FinancialAccommodation $item): bool => (bool) $item->promissory_required
                        && $item->status === FinancialAccommodation::StatusPending
                        && (int) $item->term_id === (int) $record->term_id
                ));
        if ($hasPendingPromissory) {
            return [
                'label' => 'Promissory note pending',
                'color' => 'warning',
                'detail' => 'Review request',
            ];
        }

        $assessment = $record->termAccount?->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();
        $position = self::termAccountPosition($record);
        $sources = self::assessmentSources($record);

        $inAssessmentQueue = $context === 'assessment_required'
            || ($inList && in_array((int) $record->id, $livewire->accountingCaseIds('assessment'), true));
        if ($inAssessmentQueue) {
            $detail = match (true) {
                $sources['course_drop'] !== null => 'Course drop',
                (bool) ($position['reconciliation_required'] ?? false) => 'Payment matching',
                $sources['adjustment'] && (int) $assessment?->source_proposal_version_id !== (int) $record->current_proposal_version_id => 'Subject change',
                $record->selection_basis === Enrollment::SelectionIndividuallyAdvised => 'Individually advised',
                default => null,
            };

            return [
                'label' => 'Assessment review',
                'color' => 'warning',
                'detail' => $detail,
            ];
        }

        $inPaymentQueue = $context === 'awaiting_payment'
            || ($inList && in_array((int) $record->id, $livewire->accountingCaseIds('payment'), true));
        if ($inPaymentQueue) {
            return [
                'label' => 'Waiting for payment',
                'color' => 'warning',
                'detail' => null,
            ];
        }

        if ($record->termAccount === null) {
            if ($record->canonical_outcome === Enrollment::OutcomeInProgress) {
                return [
                    'label' => 'Waiting for Registrar',
                    'color' => 'gray',
                    'detail' => null,
                ];
            }

            return [
                'label' => AccountingDisplay::enrollmentOutcomeLabel($record->canonical_outcome),
                'color' => 'gray',
                'detail' => 'No term account',
            ];
        }

        if ($assessment === null) {
            if ($record->canonical_outcome === Enrollment::OutcomeInProgress) {
                return [
                    'label' => 'Waiting for Registrar',
                    'color' => 'gray',
                    'detail' => null,
                ];
            }

            return [
                'label' => 'Assessment needed',
                'color' => 'warning',
                'detail' => null,
            ];
        }

        if ($position === null || $position['state'] === 'Unavailable') {
            return [
                'label' => 'Assessment needs review',
                'color' => 'danger',
                'detail' => null,
            ];
        }

        if ((float) ($position['remaining_balance'] ?? 0) === 0.0) {
            return [
                'label' => 'Cleared',
                'color' => 'success',
                'detail' => null,
            ];
        }

        if ((float) ($position['current_due'] ?? 0) > 0) {
            return [
                'label' => 'Balance due',
                'color' => 'gray',
                'detail' => null,
            ];
        }

        return [
            'label' => 'No payment due now',
            'color' => 'success',
            'detail' => null,
        ];
    }

    /** @return array{amount: string, detail: ?string, color: ?string} */
    public static function balanceSummary(Enrollment $record): array
    {
        self::$balanceSummaryMemo ??= new WeakMap;
        $fingerprint = self::recordFingerprint($record);
        $cached = self::$balanceSummaryMemo[$record] ?? null;
        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $cached['summary'];
        }

        $summary = self::resolveBalanceSummary($record);
        self::$balanceSummaryMemo[$record] = [
            'fingerprint' => self::recordFingerprint($record),
            'summary' => $summary,
        ];

        return $summary;
    }

    /** @return array{amount: string, detail: ?string, color: ?string} */
    private static function resolveBalanceSummary(Enrollment $record): array
    {
        $assessment = $record->termAccount?->assessments
            ->where('state', Assessment::StateActive)
            ->sortByDesc('version')
            ->first();

        if ($record->termAccount === null || $assessment === null) {
            return [
                'amount' => 'Not assessed',
                'detail' => null,
                'color' => 'gray',
            ];
        }

        $position = self::termAccountPosition($record);
        if ($position === null || ($position['state'] ?? 'Unavailable') === 'Unavailable') {
            return [
                'amount' => 'Unavailable',
                'detail' => null,
                'color' => 'danger',
            ];
        }

        $due = (float) ($position['current_due'] ?? 0);
        $remaining = (float) ($position['remaining_balance'] ?? 0);

        if ($due > 0) {
            return [
                'amount' => AccountingDisplay::money($position['current_due']),
                'detail' => $remaining > $due
                    ? 'Total left: '.AccountingDisplay::money($position['remaining_balance'])
                    : 'Due now',
                'color' => null,
            ];
        }

        if ($remaining > 0) {
            return [
                'amount' => AccountingDisplay::money($position['remaining_balance']),
                'detail' => 'Later term fees',
                'color' => null,
            ];
        }

        return [
            'amount' => 'Cleared',
            'detail' => null,
            'color' => 'success',
        ];
    }

    /** @return array<string, mixed>|null */
    private static function termAccountPosition(Enrollment $record): ?array
    {
        if ($record->termAccount === null) {
            return null;
        }

        self::$positionMemo ??= new WeakMap;
        $fingerprint = self::recordFingerprint($record);
        $cached = self::$positionMemo[$record] ?? null;
        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $cached['position'];
        }

        $position = app(TermAccountProjection::class)->forAccount($record->termAccount, useLoadedRelations: true);
        self::$positionMemo[$record] = [
            'fingerprint' => self::recordFingerprint($record),
            'position' => $position,
        ];

        return $position;
    }

    /** @return array<string, mixed> */
    private static function assessmentSources(Enrollment $record): array
    {
        self::$sourcesMemo ??= new WeakMap;
        $fingerprint = self::recordFingerprint($record);
        $cached = self::$sourcesMemo[$record] ?? null;
        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $cached['sources'];
        }

        $sources = app(IndividualAssessmentSources::class)->forEnrollment($record, useLoadedRelations: true);
        self::$sourcesMemo[$record] = [
            'fingerprint' => self::recordFingerprint($record),
            'sources' => $sources,
        ];

        return $sources;
    }

    private static function recordFingerprint(Enrollment $record): string
    {
        $account = $record->relationLoaded('termAccount') ? $record->termAccount : null;
        $assessments = $account !== null && $account->relationLoaded('assessments') ? $account->assessments : null;
        $evidence = $account !== null && $account->relationLoaded('paymentEvidenceVersions') ? $account->paymentEvidenceVersions : null;

        return implode('|', [
            (string) $record->getKey(),
            (string) $record->canonical_outcome,
            (string) $record->selection_basis,
            (string) $record->current_proposal_version_id,
            (string) ($record->updated_at?->format('U.u') ?? ''),
            (string) ($account?->getKey() ?? ''),
            (string) ($account?->state ?? ''),
            (string) ($account?->updated_at?->format('U.u') ?? ''),
            $assessments !== null ? $assessments->count().':'.($assessments->max('updated_at')?->format('U.u') ?? '') : '',
            $evidence !== null ? $evidence->count().':'.($evidence->max('updated_at')?->format('U.u') ?? '') : '',
        ]);
    }

    private static function searchLearner(Builder $query, string $search): Builder
    {
        $tokens = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $query->where(function (Builder $query) use ($search, $tokens): void {
            $query->where('case_reference', 'like', "%{$search}%")
                ->orWhereHas('credentialUser', fn (Builder $person): Builder => $person
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"))
                ->orWhereHas('studentProfile', function (Builder $profile) use ($search, $tokens): void {
                    $profile->where('student_number', 'like', "%{$search}%");
                    if ($tokens !== []) {
                        $profile->orWhere(function (Builder $nameQuery) use ($tokens): void {
                            foreach ($tokens as $part) {
                                $nameQuery->where(fn (Builder $partQuery): Builder => $partQuery
                                    ->where('first_name', 'like', "%{$part}%")
                                    ->orWhere('middle_name', 'like', "%{$part}%")
                                    ->orWhere('last_name', 'like', "%{$part}%"));
                            }
                        });
                    }
                })
                ->orWhereHas('admissionApplication', function (Builder $application) use ($search, $tokens): void {
                    $application->where('application_reference', 'like', "%{$search}%");
                    if ($tokens !== []) {
                        $application->orWhere(function (Builder $nameQuery) use ($tokens): void {
                            foreach ($tokens as $part) {
                                $nameQuery->where(fn (Builder $partQuery): Builder => $partQuery
                                    ->where('first_name', 'like', "%{$part}%")
                                    ->orWhere('middle_name', 'like', "%{$part}%")
                                    ->orWhere('last_name', 'like', "%{$part}%"));
                            }
                        });
                    }
                });
        });
    }

    private static function hasActiveFilters(ListEnrollments $livewire): bool
    {
        return collect(Arr::dot($livewire->tableFilters ?? []))
            ->contains(fn (mixed $value): bool => is_bool($value) ? $value : filled($value));
    }

    private static function hasSearchOrFilters(ListEnrollments $livewire): bool
    {
        return filled($livewire->getTableSearch()) || self::hasActiveFilters($livewire);
    }

    /** @return array{status:string,detail:?string,color:string,action:string,program:string} */
    public static function rowData(Enrollment $case, ?string $context): array
    {
        $assessment = $case->termAccount?->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->first();
        $position = self::termAccountPosition($case);
        $sources = self::assessmentSources($case);
        $status = match (true) {
            $sources['course_drop'] !== null => 'Course Drop needs assessment',
            $position['reconciliation_required'] ?? false => 'Earlier payments need matching',
            $sources['adjustment'] && (int) $assessment?->source_proposal_version_id !== (int) $case->current_proposal_version_id => 'Changed subjects need assessment',
            $assessment === null => 'Assessment needed',
            $position === null || $position['state'] === 'Unavailable' => 'Assessment needs review',
            (float) $position['current_due'] > 0 => AccountingDisplay::money($position['current_due']).' due now',
            default => 'No payment due now',
        };
        $detail = $position !== null && $position['state'] !== 'Unavailable' && (float) $position['remaining_balance'] > (float) $position['current_due']
            ? 'Later term fees: '.AccountingDisplay::money((float) $position['remaining_balance'] - (float) $position['current_due']) : null;
        if ($status === 'Assessment needed') {
            $proposal = $case->currentProposalVersion;
            $itemCount = $proposal?->items->count() ?? 0;
            $units = (float) ($proposal?->items->sum('units_snapshot') ?? 0);
            $detail = $case->selection_basis === Enrollment::SelectionIndividuallyAdvised
                ? 'Individually advised · '.$itemCount.' '.Str::plural('subject', $itemCount).' ('.$units.' units) — individual assessment'
                : 'Standard · Fee Plan needed';
        }
        if ($context === 'payment_proof') {
            $status = 'Receipt to review';
        } elseif ($context === 'student_changes') {
            $status = 'Accounting review pending';
            $detail = $case->termAccount === null ? 'Account unavailable · ask Accounting and Registrar to restore the source.' : null;
        }

        return [
            'status' => $status, 'detail' => $detail, 'color' => match (true) {
                $status === 'No payment due now' => 'success',
                str_starts_with($status, 'PHP ') => 'gray',
                $status === 'Assessment needs review' => 'danger',
                default => 'warning',
            },
            'action' => match ($context) {
                'assessment_required' => 'Review assessment',
                'payment_proof' => 'Review receipts',
                'awaiting_payment' => 'Record payment',
                'student_changes' => 'Review changes',
                default => 'Open account',
            },
            'program' => AccountingDisplay::learnerProgram($case),
        ];
    }

    /** @var ?array<string, true> */
    private static ?array $pendingPromissoryNoteKeys = null;

    public static function hasPendingPromissoryNote(Enrollment $record): bool
    {
        if ($record->student_profile_id === null || $record->term_id === null) {
            return false;
        }

        if (self::$pendingPromissoryNoteKeys === null) {
            self::$pendingPromissoryNoteKeys = FinancialAccommodation::query()
                ->where('promissory_required', true)
                ->where('status', FinancialAccommodation::StatusPending)
                ->get(['student_profile_id', 'term_id'])
                ->mapWithKeys(fn (FinancialAccommodation $item): array => ["{$item->student_profile_id}:{$item->term_id}" => true])
                ->all();
        }

        return isset(self::$pendingPromissoryNoteKeys["{$record->student_profile_id}:{$record->term_id}"]);
    }

    /** @return array<int, string> */
    public static function sectionFilterOptions(): array
    {
        return TermCohort::query()
            ->with(['program:id,code', 'term:id,label'])
            ->orderByDesc('term_id')
            ->orderBy('year_level')
            ->orderBy('reference')
            ->limit(250)
            ->get()
            ->mapWithKeys(function (TermCohort $cohort): array {
                $meta = collect([
                    $cohort->program?->code,
                    $cohort->year_level !== null ? 'Year '.$cohort->year_level : null,
                    $cohort->term?->label,
                ])->filter()->implode(' · ');

                return [$cohort->id => $meta !== '' ? "{$cohort->reference} ({$meta})" : $cohort->reference];
            })
            ->all();
    }

    public static function applyBalanceStatusFilter(Builder $query, mixed $status): Builder
    {
        if (! is_string($status) || $status === '') {
            return $query;
        }

        if ($status === 'no_assessment') {
            return $query->where(fn (Builder $scope): Builder => $scope
                ->whereDoesntHave('termAccount')
                ->orWhereHas('termAccount', fn (Builder $account): Builder => $account
                    ->whereDoesntHave('assessments', fn (Builder $assessment): Builder => $assessment->where('state', Assessment::StateActive))));
        }

        if (! in_array($status, ['with_balance', 'cleared'], true)) {
            return $query;
        }

        $candidates = (clone $query)
            ->whereHas('termAccount.assessments', fn (Builder $assessment): Builder => $assessment->where('state', Assessment::StateActive))
            ->with([
                'termAccount.enrollment',
                'termAccount.assessments.obligations.paymentAllocations.payment',
                'termAccount.assessments.obligations.coverages',
            ])
            ->get();

        $projection = app(TermAccountProjection::class);
        $matchingIds = [];
        foreach ($candidates as $enrollment) {
            if (! $enrollment instanceof Enrollment || $enrollment->termAccount === null) {
                continue;
            }

            $position = $projection->forAccount($enrollment->termAccount, useLoadedRelations: true);
            if ($position['state'] === 'Unavailable') {
                continue;
            }

            $hasBalance = (float) $position['remaining_balance'] > 0;
            if (($status === 'with_balance' && $hasBalance) || ($status === 'cleared' && ! $hasBalance)) {
                $matchingIds[] = $enrollment->id;
            }
        }

        return $matchingIds === []
            ? $query->whereRaw('1 = 0')
            : $query->whereKey($matchingIds);
    }

    /** @return list<Component> */
    private static function exportOptionsSchema(): array
    {
        return [
            Grid::make()->gridContainer()->columns(['default' => 1, '@md' => 2])->schema([
                Radio::make('export_type')
                    ->label('Report type')
                    ->options([
                        'account_status' => 'Account balances & audit summary',
                        'verified_collections' => 'Verified collections by channel (Cash / Bank / E-Wallet)',
                    ])
                    ->default('account_status')
                    ->live(),
                Radio::make('format')
                    ->label('File format')
                    ->options([
                        'xlsx' => 'Excel workbook (.xlsx) — Summary + Detail sheets',
                        'csv' => 'CSV (.csv) — Spreadsheet compatible',
                    ])
                    ->default('xlsx')
                    ->live(),
            ]),
            Grid::make()
                ->gridContainer()
                ->columns(['default' => 1, '@md' => 2])
                ->visible(fn (Get $get): bool => ($get('export_type') ?? 'account_status') === 'verified_collections')
                ->schema([
                    DatePicker::make('paid_from')
                        ->label('Verified from (optional)')
                        ->native(false)
                        ->displayFormat('M j, Y')
                        ->format('Y-m-d')
                        ->live(),
                    DatePicker::make('paid_until')
                        ->label('Verified through (optional)')
                        ->native(false)
                        ->displayFormat('M j, Y')
                        ->format('Y-m-d')
                        ->live(),
                ]),
        ];
    }
}
