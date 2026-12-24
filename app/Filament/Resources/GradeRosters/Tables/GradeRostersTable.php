<?php

namespace App\Filament\Resources\GradeRosters\Tables;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Models\GradeRoster;
use App\Models\Term;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class GradeRostersTable
{
    public static function configure(Table $table, ?string $defaultState = null): Table
    {
        $user = auth()->user();

        if (app(WorkspaceContextResolver::class)->isAcademicHeadWorkspace($user instanceof User ? $user : null)) {
            return self::headTable($table);
        }

        return $table
            ->extraAttributes(['class' => 'tala-registrar-class-grades-table'])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['termOffering.term.academicYear', 'termOffering.curriculumEntry.courseSpecification.course', 'section', 'faculty', 'teachingAssignment.faculty'])
                ->withCount([
                    'rows as current_members_count' => fn (Builder $rows): Builder => $rows->where('is_current_membership', true),
                    'rows as incomplete_results_count' => fn (Builder $rows): Builder => $rows->where('is_current_membership', true)->where('final_result', 'INC'),
                    'rows as recorded_results_count' => fn (Builder $rows): Builder => $rows->where('is_current_membership', true)->whereNotNull('final_result'),
                    'changeRequests as open_change_requests_count' => fn (Builder $requests): Builder => $requests->whereNull('closed_at'),
                ]))
            ->columns([
                TextColumn::make('termOffering.curriculumEntry.courseSpecification.title')
                    ->label('Subject & class')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('termOffering.curriculumEntry.courseSpecification', fn (Builder $specification): Builder => $specification
                            ->where('title', 'like', '%'.$search.'%')
                            ->orWhereHas('course', fn (Builder $course): Builder => $course->where('code', 'like', '%'.$search.'%'))))
                    ->wrap()
                    ->extraCellAttributes(['class' => 'tala-class-grades-col--subject'])
                    ->description(fn (GradeRoster $record): string => self::subjectClassSubtitle($record)),
                TextColumn::make('section.code')
                    ->label('Term')
                    ->searchable()
                    ->formatStateUsing(function (GradeRoster $record): string {
                        $term = $record->termOffering?->term;

                        return $term !== null ? (string) $term->label : '—';
                    })
                    ->description(fn (GradeRoster $record): ?string => $record->termOffering?->term?->academicYear?->label)
                    ->color('gray')
                    ->extraCellAttributes(['class' => 'tala-class-grades-col--term'])
                    ->wrap(),
                TextColumn::make('faculty.name')
                    ->label('Faculty')
                    ->searchable()
                    ->placeholder('Unassigned')
                    ->extraCellAttributes(['class' => 'tala-class-grades-col--faculty'])
                    ->wrap(),
                TextColumn::make('completion')
                    ->label('Results')
                    ->state(fn (GradeRoster $record): string => sprintf('%d of %d', $record->recorded_results_count, $record->current_members_count))
                    ->description(fn (GradeRoster $record): ?string => $record->incomplete_results_count > 0 ? $record->incomplete_results_count.' INC' : null)
                    ->extraCellAttributes(['class' => 'tabular-nums tala-class-grades-col--results']),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->color(fn (GradeRoster $record): string => self::stateColor($record->state))
                    ->formatStateUsing(fn (string $state): string => self::stateLabel($state))
                    ->description(fn (GradeRoster $record): ?string => ($record->open_change_requests_count ?? 0) > 0
                        ? $record->open_change_requests_count.' '.str('request')->plural((int) $record->open_change_requests_count).' pending'
                        : null)
                    ->extraCellAttributes(['class' => 'tala-class-grades-col--status']),
            ])
            ->filters([
                SelectFilter::make('term')->label('Term')->searchable()
                    ->options(fn (): array => self::termOptions())
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null,
                        fn (Builder $scope, mixed $termId): Builder => $scope->whereHas('termOffering', fn (Builder $offering): Builder => $offering->where('term_id', $termId)))),
                SelectFilter::make('state')->label('Show')->placeholder('All class states')->default($defaultState)->options(self::registrarStateOptions()),
                SelectFilter::make('requests')
                    ->label('Faculty requests')
                    ->placeholder('All classes')
                    ->options([
                        'open' => 'Pending Faculty request',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => ($data['value'] ?? null) === 'open'
                        ? $query->whereHas('changeRequests', fn (Builder $requests): Builder => $requests->whereNull('closed_at'))
                        : $query),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Open')
                    ->button()
                    ->outlined()
                    ->size('sm')
                    ->color('gray')
                    ->icon('heroicon-o-eye')
                    ->url(fn (GradeRoster $record, HasTable $livewire): string => self::rosterUrl($record, $livewire)),
            ])
            ->recordUrl(fn (GradeRoster $record, HasTable $livewire): string => self::rosterUrl($record, $livewire))
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn (HasTable $livewire): string => filled(trim((string) $livewire->getTableSearch())) || count($livewire->getTable()->getFilterIndicators()) > 0 ? 'No matching class rosters' : 'No class rosters yet')
            ->emptyStateDescription(fn (HasTable $livewire): string => filled(trim((string) $livewire->getTableSearch())) || count($livewire->getTable()->getFilterIndicators()) > 0
                ? 'Clear the search or adjust the term and state filters.'
                : 'Class records appear after teaching assignments and official enrollment are recorded. Submissions, returns and releases stay in each class history.')
            ->stackedOnMobile()
            ->searchPlaceholder('Course, class or Faculty')
            ->defaultSort('submitted_at', 'desc');
    }

    /**
     * Canonical Registrar badge definition [label, color, icon] aligned with GradeRoster::stateColor() and FacultyGradeRoster.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function stateBadge(string $state): array
    {
        return match ($state) {
            GradeRoster::StateDraft => ['Draft', 'gray', 'heroicon-m-document-text'],
            GradeRoster::StateSubmitted => ['Awaiting review', 'info', 'heroicon-m-clock'],
            GradeRoster::StateReturned => ['Returned to Faculty', 'warning', 'heroicon-m-arrow-uturn-left'],
            GradeRoster::StateReleased => ['Released', 'success', 'heroicon-m-check-circle'],
            GradeRoster::StateLateNotSubmitted => ['Submission overdue', 'warning', 'heroicon-m-exclamation-triangle'],
            default => [str($state)->lower()->headline()->toString(), 'gray', 'heroicon-m-question-mark-circle'],
        };
    }

    public static function stateLabel(string $state): string
    {
        return self::stateBadge($state)[0];
    }

    public static function stateColor(string $state): string
    {
        return (new GradeRoster(['state' => $state]))->stateColor();
    }

    /** @return array<string, string> */
    public static function registrarStateOptions(): array
    {
        return [
            GradeRoster::StateDraft => self::stateLabel(GradeRoster::StateDraft),
            GradeRoster::StateSubmitted => self::stateLabel(GradeRoster::StateSubmitted),
            GradeRoster::StateReturned => self::stateLabel(GradeRoster::StateReturned),
            GradeRoster::StateReleased => self::stateLabel(GradeRoster::StateReleased),
            GradeRoster::StateLateNotSubmitted => self::stateLabel(GradeRoster::StateLateNotSubmitted),
        ];
    }

    private static function subjectClassSubtitle(GradeRoster $record): string
    {
        $course = $record->termOffering?->curriculumEntry?->courseSpecification?->course;
        $section = $record->section;
        $courseCode = $course !== null ? trim((string) $course->code) : '';
        $sectionCode = $section !== null ? trim((string) $section->code) : '';

        if ($courseCode !== '' && $sectionCode !== '' && str_starts_with(strtoupper($sectionCode), strtoupper($courseCode))) {
            return $sectionCode;
        }

        return collect([$courseCode, $sectionCode])->filter()->implode(' · ');
    }

    private static function rosterUrl(GradeRoster $record, HasTable $livewire): string
    {
        return GradeRosterResource::getUrl('view', [
            'record' => $record,
            'viewTab' => 'grade-review',
            'queue' => GradesAndCompletion::classQueueParameters([
                'filters' => $livewire->tableFilters ?? [],
                'search' => $livewire->getTableSearch(),
                'sort' => $livewire->tableSort ?? null,
                'page' => $livewire->getTablePage(),
            ]),
        ]);
    }

    /** @return array<int, string> */
    public static function termOptions(): array
    {
        return Term::query()->with('academicYear')->orderByDesc('starts_on')->get()
            ->mapWithKeys(fn (Term $term): array => [$term->id => collect([$term->label, $term->academicYear?->label])->filter()->implode(' · ')])->all();
    }

    private static function headTable(Table $table): Table
    {
        return $table
            ->extraAttributes(['class' => 'accounting-records-table academic-rosters-table'])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['termOffering.term.academicYear', 'termOffering.curriculumEntry.courseSpecification.course', 'section', 'teachingAssignment.faculty', 'faculty'])
                ->withCount(['rows as current_members_count' => fn (Builder $rows): Builder => $rows->where('is_current_membership', true)]))
            ->columns([
                TextColumn::make('termOffering.curriculumEntry.courseSpecification.title')
                    ->label('Subject & class')
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (GradeRoster $record): string => collect([$record->termOffering?->curriculumEntry?->courseSpecification?->course?->code, $record->section?->code])->filter()->implode(' · ')),
                TextColumn::make('term')
                    ->label('Term')
                    ->state(fn (GradeRoster $record): string => collect([$record->termOffering?->term?->label, $record->termOffering?->term?->academicYear?->label])->filter()->implode(' · '))
                    ->color('gray')
                    ->wrap(),
                TextColumn::make('faculty.name')
                    ->label('Faculty')
                    ->placeholder('Unassigned')
                    ->wrap(),
                TextColumn::make('current_members_count')
                    ->label('Students')
                    ->extraCellAttributes(['class' => 'tabular-nums']),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->color(fn (GradeRoster $record): string => self::stateColor($record->state))
                    ->formatStateUsing(fn (string $state): string => self::stateLabel($state)),
            ])
            ->searchable([fn (Builder $query, string $search): Builder => $query->where(fn (Builder $scope): Builder => $scope
                ->whereHas('termOffering.term', fn (Builder $term): Builder => $term->where('label', 'like', "%{$search}%"))
                ->orWhereHas('termOffering.curriculumEntry.courseSpecification', fn (Builder $course): Builder => $course
                    ->where('title', 'like', "%{$search}%")
                    ->orWhereHas('course', fn (Builder $code): Builder => $code->where('code', 'like', "%{$search}%")))
                ->orWhereHas('section', fn (Builder $section): Builder => $section->where('code', 'like', "%{$search}%"))
                ->orWhereHas('faculty', fn (Builder $faculty): Builder => $faculty->where('name', 'like', "%{$search}%")))])
            ->searchPlaceholder('Course, class, term or faculty')
            ->filters([
                SelectFilter::make('term')->label('Term')->searchable()
                    ->options(fn (): array => self::termOptions())
                    ->default(fn (HasTable $livewire): ?int => $livewire->oversightTermId ?? null)
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null,
                        fn (Builder $scope, mixed $termId): Builder => $scope->whereHas('termOffering', fn (Builder $offering): Builder => $offering->where('term_id', $termId)))),
                SelectFilter::make('state')->options(self::registrarStateOptions()),
            ])
            ->recordUrl(null)->recordAction(null)->recordActions([])
            ->emptyState(view('filament.partials.collection-empty-state'))
            ->emptyStateHeading(fn (HasTable $livewire): string => filled($livewire->getTableSearch()) || $livewire->getTable()->isFiltered() ? 'No matching class rosters' : 'No class rosters yet')
            ->emptyStateDescription(fn (HasTable $livewire): string => filled($livewire->getTableSearch()) || $livewire->getTable()->isFiltered()
                ? 'Clear the search or adjust the term and state filters.'
                : 'Class records appear after teaching assignments and official enrollment are recorded. Ask the Registrar to check the class sources if a roster is expected.')
            ->defaultSort('id', 'desc');
    }
}
