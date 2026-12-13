<?php

namespace App\Filament\Resources\StudentProfiles\Pages;

use App\Actions\StudentProfiles\CohortGradeMatrixService;
use App\Actions\StudentProfiles\OngoingStudentSpreadsheetExportService;
use App\Actions\StudentProfiles\OngoingStudentSpreadsheetImportService;
use App\Actions\StudentProfiles\OngoingStudentSpreadsheetParser;
use App\Actions\StudentProfiles\UndoStudentImportBatch;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Models\AcademicYear;
use App\Models\CurriculumVersion;
use App\Models\CurriculumVersionBatch;
use App\Models\Enrollment;
use App\Models\Program;
use App\Models\StudentImportBatch;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCohort;
use App\Models\User;
use App\Support\CurriculumSpreadsheetWizard;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ImportOngoingStudentsSpreadsheet extends Page
{
    use WithFileUploads;

    protected static string $resource = StudentProfileResource::class;

    protected static ?string $navigationLabel = 'Import continuing students';

    protected string $view = 'filament.admin.student-profiles.import-ongoing-students';

    public string $workspaceMode = 'roster';

    public int $activeStep = 1;

    #[Locked]
    public int $maxUnlockedStep = 1;

    #[Locked]
    public bool $autoSkippedMapping = false;

    // Stage 1 — Cohort scope selections.
    public ?int $programId = null;

    public ?int $curriculumVersionId = null;

    public ?int $entryAcademicYearId = null;

    public bool $entryAcademicYearExplicitlyChosen = false;

    public string $completedThroughKey = 'none';

    public mixed $uploadedFile = null;

    public mixed $file = null;

    public ?int $sheetIndex = null;

    /** Default OFF per activation safety policy. */
    public bool $sendActivationEmails = false;

    /** @var array<string, int|string|null> */
    public array $columnMap = [];

    /** @var array<string, array<string, mixed>> */
    public array $rowOverrides = [];

    /** @var list<string> */
    #[Locked]
    public array $trackedFixRowKeys = [];

    public string $reviewTab = 'ready';

    public string $rosterSearch = '';

    public string $rosterFilter = 'all';

    public int $rosterPage = 1;

    public int $rosterPerPage = 25;

    #[Locked]
    public ?string $uploadError = null;

    #[Locked]
    public ?string $footerValidationMessage = null;

    /** @var array<string, string> */
    #[Locked]
    public array $mappingErrors = [];

    /** @var array<string, mixed>|null */
    private ?array $memoizedExtractedWorkbook = null;

    private ?string $memoizedExtractedWorkbookKey = null;

    #[Locked]
    public ?string $lastSkippedImportCsvPath = null;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $lastImportSummary = null;

    // Stage 2B — Unified Multi-Tab Cohort Grade Workbook state.
    public ?int $matrixProgramId = null;

    public ?int $matrixCurriculumVersionId = null;

    public ?int $matrixEntryAcademicYearId = null;

    public bool $matrixOverrideCurriculum = false;

    public ?int $matrixStudentSectionId = null;

    public ?string $matrixFromTermKey = null;

    public ?string $matrixTermKey = null;

    public bool $matrixTermRangeCustomized = false;

    public string $matrixAcademicYearLabel = '';

    public string $matrixSourceSchool = '';

    public mixed $matrixUploadedFile = null;

    #[Locked]
    public ?string $matrixUploadError = null;

    #[Locked]
    public ?string $matrixFooterMessage = null;

    public string $matrixSheetTab = 'all';

    public string $matrixSearch = '';

    public string $matrixTreatmentFilter = 'all';

    public int $matrixPage = 1;

    public int $matrixPerPage = 25;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $lastMatrixSummary = null;

    /** @var array<string, mixed>|null */
    private ?array $memoizedMatrixPreview = null;

    private ?string $memoizedMatrixPreviewKey = null;

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->initializeDefaultCohortScope();
        $this->initializeDefaultMatrixScope();

        $requestedMode = (string) request()->query('mode', '');
        if (in_array($requestedMode, ['roster', 'matrix'], true)) {
            $this->workspaceMode = $requestedMode;
        }

        $requestedProgram = request()->query('program');
        if (is_numeric($requestedProgram) && Program::query()->whereKey((int) $requestedProgram)->exists()) {
            $this->programId = (int) $requestedProgram;
            $this->selectDefaultCurriculumAndBatchForRoster();
            $this->matrixProgramId = (int) $requestedProgram;
            $this->selectDefaultBatchAndCurriculumForMatrix();
        }
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function canAccess(array $parameters = []): bool
    {
        return auth()->user()?->hasRole(User::StaffRoleRegistrar) ?? false;
    }

    public function getTitle(): string
    {
        return 'Import existing students';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Import existing students & prior grades';
    }

    public function getSubheading(): string|Htmlable
    {
        return 'Upload a student list by program and batch year, or update exact prior grades using a pre-filled Excel grade sheet.';
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [
            GradesAndCompletion::getUrl() => 'Students Record',
            $this->returnUrl() => 'Student records',
            'Import existing students',
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToProfiles')
                ->label('Back to student records')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url($this->returnUrl()),
        ];
    }

    public function returnUrl(): string
    {
        return GradesAndCompletion::canAccess()
            ? GradesAndCompletion::getUrl(['viewTab' => 'academic-progress'])
            : StudentProfileResource::getUrl('index');
    }

    public function setWorkspaceMode(string $mode): void
    {
        if (! in_array($mode, ['roster', 'matrix'], true)) {
            return;
        }

        $this->workspaceMode = $mode;
        $this->footerValidationMessage = null;
        $this->matrixFooterMessage = null;

        if ($mode === 'matrix' && $this->matrixProgramId === null) {
            $this->initializeDefaultMatrixScope();
        }
    }

    public function updatedProgramId(): void
    {
        $this->curriculumVersionId = null;
        $this->entryAcademicYearId = null;
        $this->entryAcademicYearExplicitlyChosen = false;
        $this->completedThroughKey = 'none';
        $this->footerValidationMessage = null;

        $this->selectDefaultCurriculumAndBatchForRoster();
        $this->resyncOverridesIfFileLoaded();
    }

    public function updatedCurriculumVersionId(): void
    {
        $this->entryAcademicYearExplicitlyChosen = false;
        $this->completedThroughKey = 'none';
        $this->footerValidationMessage = null;

        $this->autoSelectEntryAcademicYearForRoster($this->currentExtractedWorkbook());
        $this->resyncOverridesIfFileLoaded();
    }

    public function updatedEntryAcademicYearId(): void
    {
        $this->entryAcademicYearExplicitlyChosen = $this->entryAcademicYearId !== null;
        $this->footerValidationMessage = null;
        $this->resyncOverridesIfFileLoaded();
    }

    public function updatedCompletedThroughKey(): void
    {
        $this->footerValidationMessage = null;
        $this->resyncOverridesIfFileLoaded();
    }

    public function updatedUploadedFile(): void
    {
        $this->file = $this->uploadedFile;
        $this->handleFileUploaded();
    }

    public function updatedFile(): void
    {
        $this->uploadedFile = $this->file;
        $this->handleFileUploaded();
    }

    public function startAnotherImport(): void
    {
        $this->clearUploadedFile();
        $this->entryAcademicYearExplicitlyChosen = false;
        $this->lastImportSummary = null;
        $this->lastSkippedImportCsvPath = null;
        $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-1-heading');
    }

    public function clearUploadedFile(): void
    {
        $this->uploadedFile = null;
        $this->file = null;
        $this->sheetIndex = null;
        $this->columnMap = [];
        $this->rowOverrides = [];
        $this->trackedFixRowKeys = [];
        $this->activeStep = 1;
        $this->maxUnlockedStep = 1;
        $this->autoSkippedMapping = false;
        $this->uploadError = null;
        $this->footerValidationMessage = null;
        $this->mappingErrors = [];
        $this->rosterSearch = '';
        $this->rosterFilter = 'all';
        $this->rosterPage = 1;
        $this->invalidateExtractedWorkbookCache();
    }

    public function updatedSheetIndex(): void
    {
        $this->uploadError = null;
        $this->footerValidationMessage = null;
        $this->mappingErrors = [];
        $this->columnMap = [];
        $this->rowOverrides = [];
        $this->trackedFixRowKeys = [];
        $this->autoSkippedMapping = false;
        $this->rosterSearch = '';
        $this->rosterFilter = 'all';
        $this->rosterPage = 1;
        $this->invalidateExtractedWorkbookCache();

        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null) {
            return;
        }

        $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        if (! $this->entryAcademicYearExplicitlyChosen && $this->curriculumVersionId !== null) {
            $this->autoSelectEntryAcademicYearForRoster($extracted);
        }
        $this->syncRowOverridesFromExtracted($extracted);

        if ($extracted['parsed_row_count'] === 0) {
            $this->uploadError = 'No student rows were found in this worksheet. Check that you selected the right tab or download the template.';
            $this->maxUnlockedStep = 1;
        }
    }

    public function updatedColumnMap(): void
    {
        $this->mappingErrors = [];
        $this->footerValidationMessage = null;
        $this->rosterPage = 1;
        $this->invalidateExtractedWorkbookCache();
        $extracted = $this->currentExtractedWorkbook();

        if ($extracted !== null) {
            $this->syncRowOverridesFromExtracted($extracted);
        }
    }

    public function continueFromStep1(): void
    {
        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null) {
            $this->uploadError = 'Upload a valid Excel (.xlsx) or CSV (.csv) roster file to continue.';
            $this->activeStep = 1;

            return;
        }

        if ($extracted['parsed_row_count'] === 0) {
            $this->uploadError = 'No student rows were found in this worksheet. Check that you selected the right tab or download the template.';
            $this->activeStep = 1;

            return;
        }

        if (! $this->hasCohortScopeOrProgramColumn($extracted['suggested_mapping'])) {
            $this->uploadError = 'Select a Program and Curriculum Version in the cohort scope bar above before continuing.';
            $this->activeStep = 1;

            return;
        }

        if ($this->columnMap === []) {
            $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        }

        if (OngoingStudentSpreadsheetParser::hasAllRequiredHeadersMapped($this->columnMap)) {
            $this->autoSkippedMapping = true;
            $this->goToStep(3);

            return;
        }

        $this->autoSkippedMapping = false;
        $this->goToStep(2);
    }

    public function goToStep(int $step): void
    {
        $this->footerValidationMessage = null;

        if ($step <= 1) {
            $this->activeStep = 1;
            $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-1-heading');

            return;
        }

        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null) {
            $this->uploadError = 'Upload a valid Excel (.xlsx) or CSV (.csv) spreadsheet file to continue.';
            $this->activeStep = 1;

            return;
        }

        if ($extracted['parsed_row_count'] === 0) {
            $this->uploadError = 'No student rows were found in this worksheet. Check that you selected the right tab or download the template.';
            $this->activeStep = 1;

            return;
        }

        $this->uploadError = null;

        if ($this->columnMap === []) {
            $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        }

        if ($step === 2) {
            $this->activeStep = 2;
            $this->maxUnlockedStep = max($this->maxUnlockedStep, 2);
            $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-2-heading');

            return;
        }

        $errors = $this->validateColumnMapErrors($this->columnMap);

        if ($errors !== []) {
            $this->mappingErrors = $errors;
            $this->activeStep = 2;
            $this->maxUnlockedStep = max($this->maxUnlockedStep, 2);
            $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-2-heading');

            return;
        }

        $this->mappingErrors = [];
        $this->syncRowOverridesFromExtracted($extracted);

        $preview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
            parsedStudents: $extracted['parsed_students'],
            rowOverrides: $this->rowOverrides,
            cohortScope: $this->currentCohortScope($extracted['filename'] ?? null),
        );

        $this->reviewTab = $this->resolveDefaultReviewTab($preview['summary']);
        $this->activeStep = 3;
        $this->maxUnlockedStep = 3;
        $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-3-heading');
    }

    public function setReviewTab(string $tab): void
    {
        if (in_array($tab, ['fix_required', 'ready', 'update_unactivated', 'already_onboarded', 'all'], true)) {
            $this->reviewTab = $tab;
            $this->rosterFilter = 'all';
            $this->rosterPage = 1;
        }
    }

    public function updatedRosterSearch(): void
    {
        $this->rosterPage = 1;
    }

    public function updatedRosterPerPage(): void
    {
        if (! in_array($this->rosterPerPage, [25, 50, 100, 0], true)) {
            $this->rosterPerPage = 25;
        }
        $this->rosterPage = 1;
    }

    public function setRosterFilter(string $filter): void
    {
        if (! in_array($filter, ['all', 'ready', 'warnings', 'errors', 'irregulars'], true)) {
            return;
        }

        if ($filter === 'errors' && $this->reviewTab !== 'fix_required' && $this->reviewTab !== 'all') {
            $this->reviewTab = 'all';
        } elseif ($filter === 'ready' && $this->reviewTab !== 'all' && $this->reviewTab !== 'ready') {
            $this->reviewTab = 'ready';
            $this->rosterFilter = 'all';
            $this->rosterPage = 1;

            return;
        }

        $this->rosterFilter = $filter;
        $this->rosterPage = 1;
    }

    public function setRosterPage(int $page): void
    {
        $this->rosterPage = max(1, $page);
    }

    public function resetRosterFilters(): void
    {
        $this->rosterSearch = '';
        $this->rosterFilter = 'all';
        $this->rosterPage = 1;
    }

    public function toggleSkipRow(string $rowKey): void
    {
        $this->footerValidationMessage = null;

        if (! isset($this->rowOverrides[$rowKey])) {
            $extracted = $this->currentExtractedWorkbook();

            if ($extracted !== null) {
                $this->syncRowOverridesFromExtracted($extracted);
            }
        }

        if (! isset($this->rowOverrides[$rowKey])) {
            $this->rowOverrides[$rowKey] = [
                'row_key' => $rowKey,
                'skip' => true,
            ];
        } else {
            $this->rowOverrides[$rowKey]['skip'] = ! (bool) ($this->rowOverrides[$rowKey]['skip'] ?? false);
        }

        if (! in_array($rowKey, $this->trackedFixRowKeys, true)) {
            $this->trackedFixRowKeys[] = $rowKey;
        }
    }

    public function skipAllBlockedRows(): void
    {
        $this->footerValidationMessage = null;
        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null) {
            return;
        }

        $preview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
            parsedStudents: $extracted['parsed_students'],
            rowOverrides: $this->rowOverrides,
            cohortScope: $this->currentCohortScope($extracted['filename'] ?? null),
        );

        foreach ($preview['rows'] as $row) {
            if (($row['status'] ?? '') === OngoingStudentSpreadsheetImportService::StatusBlocked) {
                $rowKey = (string) $row['row_key'];
                $this->rowOverrides[$rowKey] ??= $this->overrideBaselineFromRow($row);
                $this->rowOverrides[$rowKey]['skip'] = true;

                if (! in_array($rowKey, $this->trackedFixRowKeys, true)) {
                    $this->trackedFixRowKeys[] = $rowKey;
                }
            }
        }
    }

    public function downloadTemplate(string $format = 'xlsx'): BinaryFileResponse
    {
        $exportService = app(OngoingStudentSpreadsheetExportService::class);
        $path = $exportService->exportTemplate($format);

        return $exportService->downloadAndDelete($path, basename($path), $format);
    }

    #[On('download-skipped-import-rows')]
    public function downloadSkippedRowsCsv(): ?BinaryFileResponse
    {
        $path = $this->lastSkippedImportCsvPath ?: session()->pull('tala.skipped_ongoing_students_csv_path');

        if (! is_string($path) || ! is_file($path)) {
            return null;
        }

        $this->lastSkippedImportCsvPath = null;
        session()->forget('tala.skipped_ongoing_students_csv_path');

        return app(OngoingStudentSpreadsheetExportService::class)->downloadAndDelete($path, basename($path), 'csv');
    }

    public function openConfirmImportModal(): void
    {
        $this->footerValidationMessage = null;
        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null || $extracted['parsed_row_count'] === 0) {
            $this->footerValidationMessage = 'Upload a spreadsheet containing at least one student row before importing.';

            return;
        }

        $preview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
            parsedStudents: $extracted['parsed_students'],
            rowOverrides: $this->rowOverrides,
            cohortScope: $this->currentCohortScope($extracted['filename'] ?? null),
        );

        $importable = (int) ($preview['summary']['ready_new'] ?? 0) + (int) ($preview['summary']['update_unactivated'] ?? 0);

        if ($importable === 0) {
            $this->footerValidationMessage = 'No rows are currently ready to onboard or update. Fix at least one highlighted row or include a skipped row to continue.';

            return;
        }

        $this->dispatch('open-modal', id: 'confirm-cohort-import-modal');
    }

    public function commitImport(): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        $this->footerValidationMessage = null;
        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null || $extracted['parsed_row_count'] === 0) {
            $this->footerValidationMessage = 'Upload a valid spreadsheet containing at least one student row.';
            $this->activeStep = 1;

            return;
        }

        $errors = $this->validateColumnMapErrors($this->columnMap);

        if ($errors !== []) {
            $this->mappingErrors = $errors;
            $this->activeStep = 2;

            return;
        }

        $cohortScope = $this->currentCohortScope($extracted['filename'] ?? null);
        $importService = app(OngoingStudentSpreadsheetImportService::class);
        $preview = $importService->buildPreview(
            parsedStudents: $extracted['parsed_students'],
            rowOverrides: $this->rowOverrides,
            cohortScope: $cohortScope,
        );

        $importableCount = (int) ($preview['summary']['ready_new'] ?? 0) + (int) ($preview['summary']['update_unactivated'] ?? 0);

        if ($importableCount === 0) {
            $this->footerValidationMessage = 'No valid rows are ready to onboard or update. Fix at least one row with issues before importing.';
            $this->dispatch('close-modal', id: 'confirm-cohort-import-modal');

            return;
        }

        try {
            $result = $importService->commitImport(
                actor: $actor,
                previewRows: $preview['rows'],
                sendActivationEmails: $this->sendActivationEmails,
                skipBlocked: true,
                cohortScope: $cohortScope,
            );
        } catch (ValidationException $exception) {
            $this->dispatch('close-modal', id: 'confirm-cohort-import-modal');
            Notification::make()
                ->title('Import could not be completed')
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->danger()
                ->send();

            return;
        }

        $this->dispatch('close-modal', id: 'confirm-cohort-import-modal');

        $skippedRows = $result['skipped_rows'] ?? [];
        $skippedCsvPath = null;

        if ($skippedRows !== []) {
            $skippedCsvPath = app(OngoingStudentSpreadsheetExportService::class)->exportSkippedRowsCsv($skippedRows);
            $this->lastSkippedImportCsvPath = $skippedCsvPath;
            session()->put('tala.skipped_ongoing_students_csv_path', $skippedCsvPath);
        } else {
            $this->lastSkippedImportCsvPath = null;
        }

        $this->lastImportSummary = [
            'import_batch_id' => $result['import_batch_id'],
            'program_id' => $cohortScope['program_id'] ?? $this->programId,
            'curriculum_version_id' => $cohortScope['curriculum_version_id'] ?? $this->curriculumVersionId,
            'entry_academic_year_id' => $cohortScope['entry_academic_year_id'] ?? $this->entryAcademicYearId,
            'completed_through_key' => $this->completedThroughKey,
            'created_students' => (int) ($result['created_students'] ?? 0),
            'updated_students' => (int) ($result['updated_students'] ?? 0),
            'linked_existing_applicants' => (int) ($result['linked_existing_applicants'] ?? 0),
            'skipped_existing_students' => (int) ($result['skipped_existing_students'] ?? 0),
            'prior_credits_recorded' => (int) ($result['prior_credits_recorded'] ?? 0),
            'activation_emails_sent' => (int) ($result['activation_emails_sent'] ?? 0),
            'activation_emails_failed' => (int) ($result['activation_emails_failed'] ?? 0),
            'skipped_rows_count' => count($skippedRows),
            'filename' => $extracted['filename'] ?? null,
            'reverted' => false,
        ];

        // Clear uploaded file state while keeping persistent completion summary + Undo Batch visible!
        $this->clearUploadedFile();

        $this->sendImportSummaryNotification($result, $skippedCsvPath);
    }

    public function undoImportBatch(int $batchId): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        $batch = StudentImportBatch::query()->find($batchId);

        if (! $batch instanceof StudentImportBatch) {
            Notification::make()
                ->title('Import batch not found')
                ->danger()
                ->send();

            return;
        }

        try {
            $result = app(UndoStudentImportBatch::class)->execute($batch, $actor);
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Import batch cannot be undone')
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->danger()
                ->send();

            return;
        }

        if (is_array($this->lastImportSummary) && (int) ($this->lastImportSummary['import_batch_id'] ?? 0) === $batchId) {
            $this->lastImportSummary['reverted'] = true;
            $this->lastImportSummary['reverted_profiles'] = (int) $result['reverted_profiles'];
        }

        Notification::make()
            ->title("Undid import batch #{$batchId}")
            ->body("{$result['reverted_profiles']} student ".Str::plural('profile', $result['reverted_profiles']).' removed cleanly.')
            ->success()
            ->send();
    }

    // -------------------------------------------------------------------------
    // Stage 2B — Unified Multi-Tab Cohort Grade Workbook Actions
    // -------------------------------------------------------------------------

    public function openMatrixForLastImport(): void
    {
        $summary = is_array($this->lastImportSummary) ? $this->lastImportSummary : [];

        $programId = isset($summary['program_id']) && is_numeric($summary['program_id'])
            ? (int) $summary['program_id']
            : $this->programId;
        $curriculumId = isset($summary['curriculum_version_id']) && is_numeric($summary['curriculum_version_id'])
            ? (int) $summary['curriculum_version_id']
            : $this->curriculumVersionId;
        $entryAyId = isset($summary['entry_academic_year_id']) && is_numeric($summary['entry_academic_year_id'])
            ? (int) $summary['entry_academic_year_id']
            : $this->entryAcademicYearId;
        $completedThrough = (string) ($summary['completed_through_key'] ?? $this->completedThroughKey ?? 'none');

        $this->workspaceMode = 'matrix';
        $this->matrixProgramId = $programId;
        $this->matrixEntryAcademicYearId = $entryAyId;
        $this->matrixStudentSectionId = null;
        $this->matrixUploadedFile = null;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->lastMatrixSummary = null;
        $this->matrixTermRangeCustomized = false;
        $this->resetMatrixPreviewFilters();
        $this->invalidateMatrixPreviewCache();

        $program = $programId !== null ? Program::query()->find($programId) : null;
        $resolvedCurriculum = $program instanceof Program
            ? $program->curriculumForAcademicYear($entryAyId)
            : null;

        if ($curriculumId !== null) {
            $this->matrixCurriculumVersionId = $curriculumId;
            $this->matrixOverrideCurriculum = ! ($resolvedCurriculum instanceof CurriculumVersion
                && (int) $resolvedCurriculum->id === $curriculumId);
        } elseif ($resolvedCurriculum instanceof CurriculumVersion) {
            $this->matrixCurriculumVersionId = (int) $resolvedCurriculum->id;
            $this->matrixOverrideCurriculum = false;
        } else {
            $fallback = $this->curriculaForProgram($programId)->first();
            $this->matrixCurriculumVersionId = $fallback instanceof CurriculumVersion ? (int) $fallback->id : null;
            $this->matrixOverrideCurriculum = $this->matrixCurriculumVersionId !== null;
        }

        $this->selectDefaultTermForMatrix();

        if ($completedThrough !== '' && $completedThrough !== 'none' && $this->matrixCurriculumVersionId !== null) {
            $terms = app(CohortGradeMatrixService::class)->availableTermsForCurriculum($this->matrixCurriculumVersionId);
            $termKeys = array_column($terms, 'key');
            if (in_array($completedThrough, $termKeys, true)) {
                $this->matrixTermKey = $completedThrough;
                $this->matrixTermRangeCustomized = true;
            }
        }
    }

    public function updatedMatrixProgramId(): void
    {
        $this->matrixEntryAcademicYearId = null;
        $this->matrixCurriculumVersionId = null;
        $this->matrixOverrideCurriculum = false;
        $this->matrixStudentSectionId = null;
        $this->matrixFromTermKey = null;
        $this->matrixTermKey = null;
        $this->matrixTermRangeCustomized = false;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->lastMatrixSummary = null;
        $this->resetMatrixPreviewFilters();
        $this->invalidateMatrixPreviewCache();

        $this->selectDefaultBatchAndCurriculumForMatrix();
    }

    public function updatedMatrixEntryAcademicYearId(): void
    {
        if (! $this->matrixEntryAcademicYearId) {
            $this->matrixEntryAcademicYearId = null;
        }

        $this->matrixStudentSectionId = null;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->lastMatrixSummary = null;
        $this->invalidateMatrixPreviewCache();

        if (! $this->matrixOverrideCurriculum) {
            $this->resolveCurriculumForMatrixBatch();
        }

        if (! $this->matrixTermRangeCustomized) {
            $this->selectDefaultTermForMatrix();
        }
    }

    public function toggleMatrixCurriculumOverride(): void
    {
        $this->matrixOverrideCurriculum = ! $this->matrixOverrideCurriculum;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->invalidateMatrixPreviewCache();

        if (! $this->matrixOverrideCurriculum) {
            $this->resolveCurriculumForMatrixBatch();
        }
    }

    public function updatedMatrixCurriculumVersionId(): void
    {
        $this->matrixStudentSectionId = null;
        $this->matrixFromTermKey = null;
        $this->matrixTermKey = null;
        $this->matrixTermRangeCustomized = false;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->lastMatrixSummary = null;
        $this->invalidateMatrixPreviewCache();

        if ($this->matrixProgramId !== null && $this->matrixCurriculumVersionId !== null) {
            $program = Program::query()->find($this->matrixProgramId);
            $batchCurriculum = $program?->curriculumForAcademicYear($this->matrixEntryAcademicYearId);
            $this->matrixOverrideCurriculum = ! ($batchCurriculum instanceof CurriculumVersion
                && (int) $batchCurriculum->id === (int) $this->matrixCurriculumVersionId);
        }

        $this->selectDefaultTermForMatrix();
    }

    public function updatedMatrixFromTermKey(): void
    {
        $this->matrixFooterMessage = null;
        $this->matrixTermRangeCustomized = true;
        $previousThrough = $this->matrixTermKey;
        $this->normalizeMatrixTermRange(preferThrough: false);
        if ($this->matrixTermKey !== $previousThrough) {
            $this->invalidateMatrixPreviewCache();
        }
    }

    public function updatedMatrixTermKey(): void
    {
        $this->matrixFooterMessage = null;
        $this->matrixTermRangeCustomized = true;
        $this->invalidateMatrixPreviewCache();
        $this->normalizeMatrixTermRange(preferThrough: true);
    }

    public function applyMatrixPeriodPreset(string $preset): void
    {
        if ($this->matrixCurriculumVersionId === null) {
            return;
        }

        $terms = app(CohortGradeMatrixService::class)->availableTermsForCurriculum($this->matrixCurriculumVersionId);
        if ($terms === []) {
            return;
        }

        $firstKey = $terms[0]['key'];
        $previousThrough = $this->matrixTermKey;
        $targetThrough = match ($preset) {
            'year_1' => $this->resolvePresetThroughTermKey($terms, 1),
            'years_1_2' => $this->resolvePresetThroughTermKey($terms, 2),
            'all_terms' => $terms[count($terms) - 1]['key'],
            default => $this->matrixTermKey,
        };

        $this->matrixFromTermKey = $firstKey;
        $this->matrixTermKey = $targetThrough;
        $this->matrixTermRangeCustomized = true;
        $this->matrixFooterMessage = null;

        if ($this->matrixTermKey !== $previousThrough) {
            $this->invalidateMatrixPreviewCache();
        }
    }

    public function updatedMatrixStudentSectionId(): void
    {
        if (! $this->matrixStudentSectionId) {
            $this->matrixStudentSectionId = null;
        }

        $this->matrixFooterMessage = null;
    }

    public function updatedMatrixAcademicYearLabel(): void
    {
        $this->matrixPage = 1;
        $this->invalidateMatrixPreviewCache();
    }

    public function updatedMatrixSourceSchool(): void
    {
        $this->matrixPage = 1;
        $this->invalidateMatrixPreviewCache();
    }

    public function updatedMatrixUploadedFile(): void
    {
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->lastMatrixSummary = null;
        $this->resetMatrixPreviewFilters();
        $this->invalidateMatrixPreviewCache();

        $resolved = CurriculumSpreadsheetWizard::resolveUploadedFile($this->matrixUploadedFile);
        if ($resolved === null) {
            $this->matrixUploadError = 'The uploaded Grade Workbook could not be read as a valid Excel (.xlsx) or CSV (.csv) file.';

            return;
        }

        $this->currentMatrixPreview();
    }

    public function clearMatrixUploadedFile(): void
    {
        $this->matrixUploadedFile = null;
        $this->matrixUploadError = null;
        $this->matrixFooterMessage = null;
        $this->resetMatrixPreviewFilters();
        $this->invalidateMatrixPreviewCache();
    }

    public function setMatrixSheetTab(string $sheetTab): void
    {
        $this->matrixSheetTab = $sheetTab;
        $this->matrixPage = 1;
    }

    public function setMatrixTreatmentFilter(string $filter): void
    {
        if (! in_array($filter, ['all', 'upgrades', 'new', 'deficiencies', 'tc', 'errors'], true)) {
            return;
        }

        $this->matrixTreatmentFilter = $filter;
        $this->matrixPage = 1;
    }

    public function updatedMatrixSearch(): void
    {
        $this->matrixPage = 1;
    }

    public function updatedMatrixPerPage(): void
    {
        if (! in_array($this->matrixPerPage, [25, 50, 100, 0], true)) {
            $this->matrixPerPage = 25;
        }
        $this->matrixPage = 1;
    }

    public function setMatrixPage(int $page): void
    {
        $this->matrixPage = max(1, $page);
    }

    public function resetMatrixPreviewFilters(): void
    {
        $this->matrixSheetTab = 'all';
        $this->matrixSearch = '';
        $this->matrixTreatmentFilter = 'all';
        $this->matrixPage = 1;
    }

    public function downloadGradeMatrix(): ?BinaryFileResponse
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        $selection = $this->resolveMatrixSelection();
        $periods = $this->resolveSelectedMatrixPeriods();

        if ($selection === null || $periods === []) {
            $this->matrixFooterMessage = 'Select a Program, Batch/Curriculum, and Prior Year & Term range before downloading a Grade Workbook.';

            return null;
        }

        $service = app(CohortGradeMatrixService::class);
        $path = $service->exportWorkbook(
            program: $selection['program'],
            curriculum: $selection['curriculum'],
            periods: $periods,
            entryAcademicYear: $selection['entry_academic_year'],
            studentSectionId: $this->matrixStudentSectionId,
        );

        return $service->downloadAndDelete($path, basename($path));
    }

    public function openConfirmMatrixModal(): void
    {
        $this->matrixFooterMessage = null;
        $preview = $this->currentMatrixPreview();

        if ($this->matrixUploadError !== null) {
            $this->matrixFooterMessage = $this->matrixUploadError;

            return;
        }

        if ($preview === null) {
            $this->matrixFooterMessage = 'Select a cohort scope and upload a completed Grade Workbook (.xlsx or .csv) first.';

            return;
        }

        if ((int) ($preview['summary']['changes_total'] ?? 0) === 0) {
            $this->matrixFooterMessage = 'No grade changes were detected in the uploaded workbook.';

            return;
        }

        $this->dispatch('open-modal', id: 'confirm-matrix-commit-modal');
    }

    public function commitGradeMatrix(): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole(User::StaffRoleRegistrar), 403);

        $this->matrixFooterMessage = null;
        $selection = $this->resolveMatrixSelection();
        $preview = $this->currentMatrixPreview();

        if ($selection === null || $preview === null || ($preview['changes'] ?? []) === []) {
            $this->matrixFooterMessage = $this->matrixUploadError ?: 'No valid grade updates were found to apply.';
            $this->dispatch('close-modal', id: 'confirm-matrix-commit-modal');

            return;
        }

        try {
            $result = app(CohortGradeMatrixService::class)->commitMatrix(
                actor: $actor,
                changes: $preview['changes'],
                program: $selection['program'],
            );
        } catch (ValidationException $exception) {
            $this->dispatch('close-modal', id: 'confirm-matrix-commit-modal');
            $this->invalidateMatrixPreviewCache();
            Notification::make()
                ->title('Grade workbook update failed')
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->danger()
                ->send();

            return;
        }

        $this->dispatch('close-modal', id: 'confirm-matrix-commit-modal');
        $this->matrixUploadedFile = null;
        $this->resetMatrixPreviewFilters();
        $this->invalidateMatrixPreviewCache();
        $this->lastMatrixSummary = [
            ...$result,
            'error_count' => (int) ($preview['summary']['error_count'] ?? 0),
        ];

        Notification::make()
            ->title("Applied {$result['total_applied']} prior ".Str::plural('grade', $result['total_applied']))
            ->body("{$result['updated_cells']} updated, {$result['created_cells']} recorded across {$result['students_affected']} ".Str::plural('student', $result['students_affected']).'. Completion readiness and official transcripts have been refreshed.')
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $programs = $this->availablePrograms();
        $rosterCurricula = $this->curriculaForProgram($this->programId);
        $selectedRosterCurriculum = $rosterCurricula->firstWhere('id', $this->curriculumVersionId);
        $rosterAcademicYears = $this->academicYearOptionsForCurriculum($selectedRosterCurriculum);
        $rosterTermOptions = $this->curriculumVersionId !== null
            ? app(CohortGradeMatrixService::class)->availableTermsForCurriculum($this->curriculumVersionId)
            : [];

        $rawState = $this->uploadedFile ?? $this->file;
        $extracted = $this->currentExtractedWorkbook();
        $cohortScope = $this->currentCohortScope($extracted['filename'] ?? null);

        $preview = $extracted !== null && $extracted['parsed_row_count'] > 0
            ? app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
                parsedStudents: $extracted['parsed_students'],
                rowOverrides: $this->rowOverrides,
                cohortScope: $cohortScope,
            )
            : [
                'summary' => [
                    'total' => 0,
                    'ready_new' => 0,
                    'update_unactivated' => 0,
                    'already_onboarded' => 0,
                    'blocked_count' => 0,
                    'skipped_count' => 0,
                    'warnings_count' => 0,
                    'applicant_collisions_blocked' => 0,
                    'applicant_links_opted_in' => 0,
                    'estimated_prior_credits' => 0,
                ],
                'rows' => [],
            ];

        // Recent import batches (with live canUndo status).
        $undoService = app(UndoStudentImportBatch::class);
        $recentBatches = StudentImportBatch::query()
            ->with(['program', 'curriculumVersion', 'entryAcademicYear'])
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function (StudentImportBatch $batch) use ($undoService): array {
                $check = $undoService->canUndo($batch);

                return [
                    'id' => (int) $batch->id,
                    'program_code' => (string) ($batch->program?->code ?? 'Program'),
                    'curriculum_code' => (string) ($batch->curriculumVersion?->version_code ?? ''),
                    'entry_ay_label' => $batch->entryAcademicYear?->label,
                    'student_count' => (int) $batch->student_count,
                    'filename' => $batch->filename,
                    'created_at_label' => $batch->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A') ?? '',
                    'is_reverted' => $batch->isReverted(),
                    'can_undo' => (bool) $check['allowed'],
                    'undo_reason' => $check['reason'],
                ];
            })
            ->all();

        $lastBatchUndoStatus = null;
        if (is_array($this->lastImportSummary) && filled($this->lastImportSummary['import_batch_id'] ?? null)) {
            $lastBatch = StudentImportBatch::query()->find((int) $this->lastImportSummary['import_batch_id']);
            if ($lastBatch instanceof StudentImportBatch) {
                $lastBatchUndoStatus = $undoService->canUndo($lastBatch);
            }
        }

        // Stage 2B — Unified Multi-Tab Cohort Grade Workbook view data.
        $matrixService = app(CohortGradeMatrixService::class);
        $matrixProgram = $this->matrixProgramId !== null ? $programs->firstWhere('id', $this->matrixProgramId) : null;
        $matrixCurricula = $this->curriculaForProgram($this->matrixProgramId);
        $matrixAcademicYears = $this->academicYearOptionsForProgram($this->matrixProgramId);
        $matrixResolvedCurriculum = $matrixProgram instanceof Program
            ? $matrixProgram->curriculumForAcademicYear($this->matrixEntryAcademicYearId)
            : null;
        $matrixSelectedCurriculum = $matrixCurricula->firstWhere('id', $this->matrixCurriculumVersionId)
            ?? $matrixResolvedCurriculum;
        $matrixTermOptions = $this->matrixCurriculumVersionId !== null
            ? $matrixService->availableTermsForCurriculum($this->matrixCurriculumVersionId)
            : [];
        $matrixSelection = $this->resolveMatrixSelection();
        $matrixSectionOptions = $matrixSelection !== null
            ? $this->matrixSectionOptionsForScope(
                $matrixSelection['program']->id,
                $matrixSelection['curriculum']->id,
                $this->matrixEntryAcademicYearId,
            )
            : [];
        if ($this->matrixStudentSectionId !== null && ! array_key_exists($this->matrixStudentSectionId, $matrixSectionOptions)) {
            $this->matrixStudentSectionId = null;
        }
        $matrixSelectedPeriods = $this->resolveSelectedMatrixPeriods($matrixTermOptions, $matrixSelection['entry_academic_year'] ?? null);
        $matrixCohortCount = $matrixSelection !== null
            ? $matrixService->cohortStudentsQuery(
                $matrixSelection['program']->id,
                $matrixSelection['curriculum']->id,
                $this->matrixEntryAcademicYearId,
                $this->matrixStudentSectionId,
            )->count()
            : 0;
        $matrixSubjectCount = collect($matrixSelectedPeriods)->sum('subject_count');
        $matrixPreview = $this->currentMatrixPreview();
        $rosterPreviewView = $this->buildFilteredRosterPreviewView($preview['rows'], $preview['summary']);
        $matrixPreviewView = $this->buildFilteredMatrixPreviewView($matrixPreview);
        $matrixPeriodPresets = $this->buildMatrixPeriodPresets($matrixTermOptions);

        $selectedScopeProgram = $programs->firstWhere('id', $this->programId);
        $selectedCompletedTerm = collect($rosterTermOptions)->firstWhere('key', $this->completedThroughKey);
        $selectedEntryAy = $this->entryAcademicYearId !== null
            ? AcademicYear::query()->find($this->entryAcademicYearId)
            : null;

        return [
            'workspaceMode' => $this->workspaceMode,
            'activeStep' => $this->activeStep,
            'maxUnlockedStep' => $this->maxUnlockedStep,
            'autoSkippedMapping' => $this->autoSkippedMapping,
            'programs' => $programs,
            'rosterCurricula' => $rosterCurricula,
            'rosterAcademicYears' => $rosterAcademicYears,
            'rosterTermOptions' => $rosterTermOptions,
            'selectedScopeSummary' => [
                'program_label' => $selectedScopeProgram instanceof Program ? "{$selectedScopeProgram->code} — {$selectedScopeProgram->name}" : null,
                'curriculum_label' => $selectedRosterCurriculum instanceof CurriculumVersion
                    ? "{$selectedRosterCurriculum->version_code} ({$selectedRosterCurriculum->batchLabel()})"
                    : null,
                'entry_ay_label' => $selectedEntryAy instanceof AcademicYear ? (string) $selectedEntryAy->label : null,
                'completed_through_label' => is_array($selectedCompletedTerm)
                    ? "{$selectedCompletedTerm['label']} ({$selectedCompletedTerm['cumulative_subject_count']} subjects · {$selectedCompletedTerm['cumulative_units']} units)"
                    : 'None — review subjects individually',
            ],
            'hasFile' => $rawState !== null && $extracted !== null,
            'filename' => $extracted['filename'] ?? null,
            'sheets' => $extracted['sheets'] ?? [],
            'sheetIndex' => $extracted['sheet_index'] ?? $this->sheetIndex ?? 0,
            'sheetName' => $extracted['sheet_name'] ?? null,
            'headerOptions' => $extracted['header_options'] ?? [],
            'parsedRowCount' => (int) ($extracted['parsed_row_count'] ?? 0),
            'fieldLabels' => OngoingStudentSpreadsheetParser::canonicalFieldLabels(),
            'requiredFields' => OngoingStudentSpreadsheetParser::requiredFields(),
            'columnMap' => $this->columnMap,
            'uploadError' => $this->uploadError,
            'footerValidationMessage' => $this->footerValidationMessage,
            'mappingErrors' => $this->mappingErrors,
            'summary' => $preview['summary'],
            'rows' => $preview['rows'],
            'reviewTab' => $this->reviewTab,
            'rosterSearch' => $this->rosterSearch,
            'rosterFilter' => $this->rosterFilter,
            'rosterPerPage' => $this->rosterPerPage,
            'rosterPreviewView' => $rosterPreviewView,
            'trackedFixRowKeys' => $this->trackedFixRowKeys,
            'sendActivationEmails' => $this->sendActivationEmails,
            'standingOptions' => $this->standingOptions(),
            'lifecycleOptions' => $this->lifecycleOptions(),
            'lastImportSummary' => $this->lastImportSummary,
            'lastBatchUndoStatus' => $lastBatchUndoStatus,
            'recentBatches' => $recentBatches,
            'hasSkippedRowsCsv' => $this->lastSkippedImportCsvPath !== null && is_file($this->lastSkippedImportCsvPath),
            'returnUrl' => $this->returnUrl(),

            // Stage 2B — Unified Multi-Tab Cohort Grade Workbook view data.
            'matrixCurricula' => $matrixCurricula,
            'matrixResolvedCurriculum' => $matrixResolvedCurriculum,
            'matrixSelectedCurriculum' => $matrixSelectedCurriculum,
            'matrixOverrideCurriculum' => $this->matrixOverrideCurriculum,
            'matrixAcademicYears' => $matrixAcademicYears,
            'matrixSectionOptions' => $matrixSectionOptions,
            'matrixTermOptions' => $matrixTermOptions,
            'matrixSelectedPeriods' => $matrixSelectedPeriods,
            'matrixPeriodPresets' => $matrixPeriodPresets,
            'matrixCohortCount' => $matrixCohortCount,
            'matrixSubjectCount' => $matrixSubjectCount,
            'matrixHasFile' => $this->matrixUploadedFile !== null && CurriculumSpreadsheetWizard::resolveUploadedFile($this->matrixUploadedFile) !== null,
            'matrixFilename' => $this->matrixUploadedFile !== null
                ? $this->extractUploadedFilename($this->matrixUploadedFile, 'grade-workbook.xlsx')
                : null,
            'matrixUploadError' => $this->matrixUploadError,
            'matrixFooterMessage' => $this->matrixFooterMessage,
            'matrixPreview' => $matrixPreview,
            'matrixPreviewView' => $matrixPreviewView,
            'matrixSheetTab' => $this->matrixSheetTab,
            'matrixSearch' => $this->matrixSearch,
            'matrixTreatmentFilter' => $this->matrixTreatmentFilter,
            'matrixPerPage' => $this->matrixPerPage,
            'lastMatrixSummary' => $this->lastMatrixSummary,
        ];
    }

    /**
     * @return Collection<int, Program>
     */
    private function availablePrograms(): Collection
    {
        return Program::query()
            ->whereHas('curriculumVersions', fn (Builder $query): Builder => $query
                ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded]))
            ->orderByDesc('is_active')
            ->orderBy('code')
            ->get();
    }

    /**
     * @return Collection<int, CurriculumVersion>
     */
    private function curriculaForProgram(?int $programId): Collection
    {
        if ($programId === null) {
            return collect();
        }

        return CurriculumVersion::query()
            ->with(['academicYears'])
            ->where('program_id', $programId)
            ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded])
            ->orderByRaw("CASE WHEN state = 'ACTIVE' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return list<array{id: int, label: string, is_linked: bool}>
     */
    private function academicYearOptionsForCurriculum(?CurriculumVersion $curriculum): array
    {
        $linkedIds = [];
        $options = [];

        if ($curriculum instanceof CurriculumVersion) {
            $linkedYears = $curriculum->academicYears
                ->sortBy(fn (AcademicYear $ay): int => CurriculumVersion::extractAcademicYearStart($ay) ?? PHP_INT_MAX)
                ->values();

            foreach ($linkedYears as $ay) {
                $linkedIds[(int) $ay->id] = true;
                $options[] = [
                    'id' => (int) $ay->id,
                    'label' => (string) $ay->label.' (Batch '.CurriculumVersion::formatBatchShort($ay).' — linked)',
                    'is_linked' => true,
                ];
            }
        }

        $otherYears = AcademicYear::query()
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        foreach ($otherYears as $ay) {
            if (isset($linkedIds[(int) $ay->id])) {
                continue;
            }
            $options[] = [
                'id' => (int) $ay->id,
                'label' => (string) $ay->label,
                'is_linked' => false,
            ];
        }

        return $options;
    }

    private function initializeDefaultCohortScope(): void
    {
        $programs = $this->availablePrograms();
        $firstProgram = $programs->first();
        if (! $firstProgram instanceof Program) {
            return;
        }

        $this->programId = (int) $firstProgram->id;
        $this->selectDefaultCurriculumAndBatchForRoster();
    }

    private function selectDefaultCurriculumAndBatchForRoster(): void
    {
        $curricula = $this->curriculaForProgram($this->programId);
        $firstCurriculum = $curricula->first();
        if (! $firstCurriculum instanceof CurriculumVersion) {
            $this->curriculumVersionId = null;
            $this->entryAcademicYearId = null;

            return;
        }

        $this->curriculumVersionId = (int) $firstCurriculum->id;
        $this->autoSelectEntryAcademicYearForRoster();
    }

    /**
     * @param  array<string, mixed>|null  $extracted
     */
    private function autoSelectEntryAcademicYearForRoster(?array $extracted = null): void
    {
        if ($this->curriculumVersionId === null) {
            $this->entryAcademicYearId = null;

            return;
        }

        $curriculum = CurriculumVersion::query()->with('academicYears')->find($this->curriculumVersionId);
        if (! $curriculum instanceof CurriculumVersion) {
            $this->entryAcademicYearId = null;

            return;
        }

        $linked = $curriculum->academicYears
            ->sortBy(fn (AcademicYear $ay): int => CurriculumVersion::extractAcademicYearStart($ay) ?? PHP_INT_MAX)
            ->values();

        if ($linked->isEmpty()) {
            $this->entryAcademicYearId = null;

            return;
        }

        if ($linked->count() === 1) {
            $this->entryAcademicYearId = (int) $linked->first()->id;

            return;
        }

        $inferredBatchYear = $this->resolveBatchYearFromStudentNumbers($extracted);
        if ($inferredBatchYear !== null) {
            $matched = $linked->first(
                fn (AcademicYear $ay): bool => CurriculumVersion::extractAcademicYearStart($ay) === $inferredBatchYear
            );

            if ($matched instanceof AcademicYear) {
                $this->entryAcademicYearId = (int) $matched->id;

                return;
            }
        }

        $latest = $linked->last();
        $this->entryAcademicYearId = $latest instanceof AcademicYear ? (int) $latest->id : null;
    }

    /**
     * @param  array<string, mixed>|null  $extracted
     */
    private function resolveBatchYearFromStudentNumbers(?array $extracted): ?int
    {
        $rows = is_array($extracted) ? ($extracted['parsed_students'] ?? null) : null;
        if (! is_array($rows) || $rows === []) {
            return null;
        }

        $years = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $studentNumber = trim((string) ($row[OngoingStudentSpreadsheetParser::FieldStudentNumber] ?? ''));
            if ($studentNumber === '') {
                continue;
            }

            if (preg_match('/(?:^|[^0-9])(20\d{2})(?:[^0-9]|$)/', $studentNumber, $matches) === 1) {
                $years[(int) $matches[1]] = true;
            }
        }

        if (count($years) !== 1) {
            return null;
        }

        return (int) array_key_first($years);
    }

    private function initializeDefaultMatrixScope(): void
    {
        $programs = $this->availablePrograms();
        $firstProgram = $programs->first();
        if (! $firstProgram instanceof Program) {
            return;
        }

        $this->matrixProgramId = (int) $firstProgram->id;
        $this->selectDefaultBatchAndCurriculumForMatrix();
    }

    private function selectDefaultBatchAndCurriculumForMatrix(): void
    {
        if ($this->matrixProgramId === null) {
            $this->matrixEntryAcademicYearId = null;
            $this->matrixCurriculumVersionId = null;
            $this->matrixFromTermKey = null;
            $this->matrixTermKey = null;

            return;
        }

        $linkedBatches = CurriculumVersionBatch::query()
            ->with('academicYear')
            ->where('program_id', $this->matrixProgramId)
            ->whereHas('curriculumVersion', fn (Builder $query): Builder => $query
                ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded]))
            ->get()
            ->filter(fn (CurriculumVersionBatch $batch): bool => $batch->academicYear instanceof AcademicYear)
            ->sortBy(fn (CurriculumVersionBatch $batch): int => CurriculumVersion::extractAcademicYearStart($batch->academicYear) ?? PHP_INT_MAX)
            ->values();

        if ($linkedBatches->isNotEmpty()) {
            $latest = $linkedBatches->last();
            $this->matrixEntryAcademicYearId = $latest instanceof CurriculumVersionBatch ? (int) $latest->academic_year_id : null;
        } else {
            $this->matrixEntryAcademicYearId = null;
        }

        $this->matrixOverrideCurriculum = false;
        $this->resolveCurriculumForMatrixBatch();
    }

    private function resolveCurriculumForMatrixBatch(): void
    {
        $program = $this->matrixProgramId !== null ? Program::query()->find($this->matrixProgramId) : null;
        if (! $program instanceof Program) {
            $this->matrixCurriculumVersionId = null;
            $this->matrixFromTermKey = null;
            $this->matrixTermKey = null;

            return;
        }

        $resolved = $program->curriculumForAcademicYear($this->matrixEntryAcademicYearId);
        if ($resolved instanceof CurriculumVersion) {
            $previousId = $this->matrixCurriculumVersionId;
            $this->matrixCurriculumVersionId = (int) $resolved->id;
            if ($previousId !== $this->matrixCurriculumVersionId || $this->matrixTermKey === null) {
                $this->selectDefaultTermForMatrix();
            }

            return;
        }

        $fallback = $this->curriculaForProgram($this->matrixProgramId)->first();
        $this->matrixCurriculumVersionId = $fallback instanceof CurriculumVersion ? (int) $fallback->id : null;
        $this->selectDefaultTermForMatrix();
    }

    private function selectDefaultTermForMatrix(): void
    {
        if ($this->matrixCurriculumVersionId === null) {
            $this->matrixFromTermKey = null;
            $this->matrixTermKey = null;

            return;
        }

        $terms = app(CohortGradeMatrixService::class)->availableTermsForCurriculum($this->matrixCurriculumVersionId);
        $firstKey = $terms[0]['key'] ?? null;
        if ($firstKey === null) {
            $this->matrixFromTermKey = null;
            $this->matrixTermKey = null;

            return;
        }

        $targetYears = 1;
        if ($this->matrixEntryAcademicYearId !== null) {
            $entryAy = AcademicYear::query()->find($this->matrixEntryAcademicYearId);
            $activeAy = AcademicYear::query()
                ->where('state', AcademicYear::StateActive)
                ->orderByDesc('starts_on')
                ->orderByDesc('id')
                ->first();

            $entryStart = $entryAy instanceof AcademicYear ? CurriculumVersion::extractAcademicYearStart($entryAy) : null;
            $activeStart = $activeAy instanceof AcademicYear ? CurriculumVersion::extractAcademicYearStart($activeAy) : null;

            if ($entryStart !== null && $activeStart !== null) {
                $targetYears = max(1, $activeStart - $entryStart);
            }
        }

        $this->matrixFromTermKey = $firstKey;
        $this->matrixTermKey = $this->resolvePresetThroughTermKey($terms, $targetYears);
    }

    /**
     * @param  list<array<string, mixed>>  $terms
     */
    private function resolvePresetThroughTermKey(array $terms, int $maxYearLevel): ?string
    {
        if ($terms === []) {
            return null;
        }

        $regularThrough = null;
        $anyThrough = null;

        foreach ($terms as $term) {
            $yl = (int) ($term['year_level'] ?? 0);
            if ($yl <= 0 || $yl > $maxYearLevel) {
                continue;
            }

            $key = (string) ($term['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $anyThrough = $key;
            if (in_array($term['term_type'] ?? '', [Term::TypeFirstSemester, Term::TypeSecondSemester], true)) {
                $regularThrough = $key;
            }
        }

        return $regularThrough ?? $anyThrough ?? ($terms[0]['key'] ?? null);
    }

    private function normalizeMatrixTermRange(bool $preferThrough): void
    {
        if ($this->matrixCurriculumVersionId === null) {
            return;
        }

        $terms = app(CohortGradeMatrixService::class)->availableTermsForCurriculum($this->matrixCurriculumVersionId);
        $keys = array_column($terms, 'key');
        if ($keys === []) {
            $this->matrixFromTermKey = null;
            $this->matrixTermKey = null;

            return;
        }

        $fromIndex = array_search($this->matrixFromTermKey, $keys, true);
        $throughIndex = array_search($this->matrixTermKey, $keys, true);

        if ($fromIndex === false) {
            $fromIndex = $throughIndex !== false ? (int) $throughIndex : 0;
            $this->matrixFromTermKey = $keys[$fromIndex];
        }

        if ($throughIndex === false) {
            $throughIndex = (int) $fromIndex;
            $this->matrixTermKey = $keys[$throughIndex];
        }

        if ((int) $fromIndex > (int) $throughIndex) {
            if ($preferThrough) {
                $this->matrixFromTermKey = $keys[(int) $throughIndex];
            } else {
                $this->matrixTermKey = $keys[(int) $fromIndex];
            }
        }
    }

    /**
     * @return list<array{id: int, label: string, is_linked: bool}>
     */
    private function academicYearOptionsForProgram(?int $programId): array
    {
        if ($programId === null) {
            return [];
        }

        $batches = CurriculumVersionBatch::query()
            ->with(['academicYear', 'curriculumVersion'])
            ->where('program_id', $programId)
            ->whereHas('curriculumVersion', fn (Builder $query): Builder => $query
                ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded]))
            ->get()
            ->filter(fn (CurriculumVersionBatch $batch): bool => $batch->academicYear instanceof AcademicYear)
            ->sortByDesc(fn (CurriculumVersionBatch $batch): int => CurriculumVersion::extractAcademicYearStart($batch->academicYear) ?? -1)
            ->values();

        $linkedIds = [];
        $options = [];

        foreach ($batches as $batch) {
            $ay = $batch->academicYear;
            if (! $ay instanceof AcademicYear || isset($linkedIds[(int) $ay->id])) {
                continue;
            }
            $linkedIds[(int) $ay->id] = true;
            $currCode = (string) ($batch->curriculumVersion?->version_code ?? '');
            $options[] = [
                'id' => (int) $ay->id,
                'label' => $currCode !== ''
                    ? "{$ay->label} (Batch ".CurriculumVersion::formatBatchShort($ay)." · {$currCode})"
                    : "{$ay->label} (Batch ".CurriculumVersion::formatBatchShort($ay).')',
                'is_linked' => true,
            ];
        }

        $otherYears = AcademicYear::query()
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        foreach ($otherYears as $ay) {
            if (isset($linkedIds[(int) $ay->id])) {
                continue;
            }
            $options[] = [
                'id' => (int) $ay->id,
                'label' => (string) $ay->label,
                'is_linked' => false,
            ];
        }

        return $options;
    }

    /**
     * Return optional Section filter options ONLY when the selected batch already has TALA Enrollment rows
     * in an active or past term with an assigned TermCohort section.
     *
     * @return array<int, string>
     */
    private function matrixSectionOptionsForScope(int $programId, int $curriculumVersionId, ?int $entryAcademicYearId): array
    {
        $studentIdsQuery = app(CohortGradeMatrixService::class)
            ->cohortStudentsQuery($programId, $curriculumVersionId, $entryAcademicYearId)
            ->select('id');

        $sectionIds = Enrollment::query()
            ->whereIn('student_profile_id', $studentIdsQuery)
            ->whereNotNull('student_section_id')
            ->whereIn('canonical_outcome', [
                Enrollment::OutcomeOfficiallyEnrolled,
                Enrollment::OutcomeInProgress,
            ])
            ->whereHas('term', fn (Builder $termQuery): Builder => $termQuery
                ->whereIn('state', [Term::StateActive, Term::StateClosed]))
            ->distinct()
            ->pluck('student_section_id');

        if ($sectionIds->isEmpty()) {
            return [];
        }

        return TermCohort::query()
            ->with(['term.academicYear'])
            ->whereIn('id', $sectionIds)
            ->orderByDesc('term_id')
            ->orderBy('reference')
            ->get()
            ->mapWithKeys(function (TermCohort $section): array {
                $termParts = collect([$section->term?->academicYear?->label, $section->term?->label])->filter()->implode(' · ');
                $label = $termParts !== '' ? "{$section->reference} ({$termParts})" : (string) $section->reference;

                return [(int) $section->id => $label];
            })
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>|null  $termOptions
     * @return list<array{
     *     key: string,
     *     year_level: int,
     *     term_type: string,
     *     term_label: string,
     *     label: string,
     *     tab_name: string,
     *     derived_ay: ?string,
     *     subject_count: int
     * }>
     */
    private function resolveSelectedMatrixPeriods(?array $termOptions = null, ?AcademicYear $entryAcademicYear = null): array
    {
        if ($this->matrixCurriculumVersionId === null || blank($this->matrixTermKey)) {
            return [];
        }

        $service = app(CohortGradeMatrixService::class);
        $terms = $termOptions ?? $service->availableTermsForCurriculum($this->matrixCurriculumVersionId);
        if ($terms === []) {
            return [];
        }

        $keys = array_column($terms, 'key');
        $throughIndex = array_search($this->matrixTermKey, $keys, true);
        if ($throughIndex === false) {
            return [];
        }

        $fromIndex = array_search($this->matrixFromTermKey, $keys, true);
        if ($fromIndex === false || (int) $fromIndex > (int) $throughIndex) {
            $fromIndex = 0;
        }

        if (! $entryAcademicYear instanceof AcademicYear && $this->matrixEntryAcademicYearId !== null) {
            $entryAcademicYear = AcademicYear::query()->find($this->matrixEntryAcademicYearId);
        }

        $slice = array_slice($terms, (int) $fromIndex, ((int) $throughIndex - (int) $fromIndex) + 1);

        return array_map(function (array $term) use ($service, $entryAcademicYear): array {
            $yl = (int) $term['year_level'];
            $tt = (string) $term['term_type'];

            return [
                'key' => (string) $term['key'],
                'year_level' => $yl,
                'term_type' => $tt,
                'term_label' => (string) $term['term_label'],
                'label' => (string) $term['label'],
                'tab_name' => $service->sheetNameForPeriod($yl, $tt),
                'derived_ay' => $service->deriveAcademicYearLabel($entryAcademicYear, $yl),
                'subject_count' => (int) $term['subject_count'],
            ];
        }, $slice);
    }

    /**
     * @return array{program: Program, curriculum: CurriculumVersion, entry_academic_year: ?AcademicYear, year_level: int, term_type: string}|null
     */
    private function resolveMatrixSelection(): ?array
    {
        if ($this->matrixProgramId === null || $this->matrixCurriculumVersionId === null || blank($this->matrixTermKey)) {
            return null;
        }

        $parsedTerm = $this->parseTermKey((string) $this->matrixTermKey);
        if ($parsedTerm === null) {
            return null;
        }

        $program = Program::query()->find($this->matrixProgramId);
        $curriculum = CurriculumVersion::query()->find($this->matrixCurriculumVersionId);

        if (! $program instanceof Program || ! $curriculum instanceof CurriculumVersion) {
            return null;
        }

        $entryAcademicYear = $this->matrixEntryAcademicYearId !== null
            ? AcademicYear::query()->find($this->matrixEntryAcademicYearId)
            : null;

        return [
            'program' => $program,
            'curriculum' => $curriculum,
            'entry_academic_year' => $entryAcademicYear,
            'year_level' => $parsedTerm['year_level'],
            'term_type' => $parsedTerm['term_type'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentMatrixPreview(): ?array
    {
        if ($this->matrixUploadedFile === null) {
            return null;
        }

        $selection = $this->resolveMatrixSelection();
        if ($selection === null) {
            return null;
        }

        $resolved = CurriculumSpreadsheetWizard::resolveUploadedFile($this->matrixUploadedFile);
        if ($resolved === null) {
            return null;
        }

        $signature = $this->matrixPreviewCacheSignature($resolved['path'], $resolved['extension']);

        if ($this->memoizedMatrixPreviewKey === $signature && $this->memoizedMatrixPreview !== null) {
            return $this->memoizedMatrixPreview;
        }

        $cacheKey = $this->matrixPreviewCacheKey($signature);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $this->memoizedMatrixPreviewKey = $signature;
            $this->memoizedMatrixPreview = $cached;

            return $cached;
        }

        try {
            $preview = app(CohortGradeMatrixService::class)->previewMatrix(
                path: $resolved['path'],
                program: $selection['program'],
                curriculum: $selection['curriculum'],
                yearLevel: $selection['year_level'],
                termType: $selection['term_type'],
                extension: $resolved['extension'],
                academicYearLabel: filled($this->matrixAcademicYearLabel) ? $this->matrixAcademicYearLabel : null,
                sourceSchool: filled($this->matrixSourceSchool) ? $this->matrixSourceSchool : null,
                entryAcademicYear: $selection['entry_academic_year'],
            );
        } catch (Throwable) {
            $this->matrixUploadError = 'The uploaded Grade Workbook could not be read. Verify the file is a valid, uncorrupted Excel (.xlsx) or CSV (.csv) workbook and try again.';

            return null;
        }

        $this->matrixUploadError = null;
        Cache::put($cacheKey, $preview, now()->addMinutes(20));
        $this->memoizedMatrixPreviewKey = $signature;
        $this->memoizedMatrixPreview = $preview;

        return $preview;
    }

    private function matrixPreviewCacheSignature(string $path, string $extension): string
    {
        $size = @filesize($path);
        $contentHash = is_file($path) ? (@hash_file('sha256', $path) ?: '') : '';

        return sha1((string) json_encode([
            'hash' => $contentHash !== '' ? $contentHash : $path,
            'ext' => $extension,
            'size' => $size === false ? 0 : $size,
            'program' => $this->matrixProgramId,
            'curriculum' => $this->matrixCurriculumVersionId,
            'entry_ay' => $this->matrixEntryAcademicYearId,
            'through' => $this->matrixTermKey,
            'ay_label' => trim($this->matrixAcademicYearLabel),
            'source_school' => trim($this->matrixSourceSchool),
        ]));
    }

    private function matrixPreviewCacheKey(string $signature): string
    {
        return 'tala:cohort_matrix_preview:'.((string) (auth()->id() ?? 'guest')).':'.$signature;
    }

    private function invalidateMatrixPreviewCache(): void
    {
        if ($this->memoizedMatrixPreviewKey !== null) {
            Cache::forget($this->matrixPreviewCacheKey($this->memoizedMatrixPreviewKey));
        }

        $this->memoizedMatrixPreview = null;
        $this->memoizedMatrixPreviewKey = null;
    }

    /**
     * @return array{year_level: int, term_type: string}|null
     */
    private function parseTermKey(?string $key): ?array
    {
        if ($key === null || $key === '' || $key === 'none' || ! str_contains($key, '|')) {
            return null;
        }

        [$yearRaw, $termType] = explode('|', $key, 2);
        if (! ctype_digit($yearRaw) || trim($termType) === '') {
            return null;
        }

        return [
            'year_level' => (int) $yearRaw,
            'term_type' => trim($termType),
        ];
    }

    /**
     * @return array{
     *     program_id: int|null,
     *     curriculum_version_id: int|null,
     *     entry_academic_year_id: int|null,
     *     completed_through_year_level: int|null,
     *     completed_through_term_type: string|null,
     *     filename: string|null
     * }
     */
    private function currentCohortScope(?string $filename = null): array
    {
        $completed = $this->parseTermKey($this->completedThroughKey);

        return [
            'program_id' => $this->programId,
            'curriculum_version_id' => $this->curriculumVersionId,
            'entry_academic_year_id' => $this->entryAcademicYearId,
            'completed_through_year_level' => $completed['year_level'] ?? null,
            'completed_through_term_type' => $completed['term_type'] ?? null,
            'filename' => $filename,
        ];
    }

    /**
     * @param  array<string, int|string|null>  $mapping
     */
    private function hasCohortScopeOrProgramColumn(array $mapping): bool
    {
        if ($this->programId !== null && $this->curriculumVersionId !== null) {
            return true;
        }

        $progCol = $mapping[OngoingStudentSpreadsheetParser::FieldProgramCode] ?? null;

        return $progCol !== null && $progCol !== '' && $progCol !== 'ignore' && $progCol !== 'none';
    }

    private function resyncOverridesIfFileLoaded(): void
    {
        $extracted = $this->currentExtractedWorkbook();
        if ($extracted !== null) {
            $this->syncRowOverridesFromExtracted($extracted);
        }
    }

    private function handleFileUploaded(): void
    {
        $this->uploadError = null;
        $this->footerValidationMessage = null;
        $this->mappingErrors = [];
        $this->columnMap = [];
        $this->rowOverrides = [];
        $this->trackedFixRowKeys = [];
        $this->activeStep = 1;
        $this->maxUnlockedStep = 1;
        $this->autoSkippedMapping = false;
        $this->lastImportSummary = null;
        $this->lastSkippedImportCsvPath = null;
        $this->rosterSearch = '';
        $this->rosterFilter = 'all';
        $this->rosterPage = 1;
        $this->invalidateExtractedWorkbookCache();

        $rawState = $this->uploadedFile ?? $this->file;
        $resolved = CurriculumSpreadsheetWizard::resolveUploadedFile($rawState);

        if ($resolved === null) {
            $this->uploadError = 'The uploaded file could not be read as a valid Excel (.xlsx) or CSV (.csv) spreadsheet.';

            return;
        }

        try {
            $inspected = app(OngoingStudentSpreadsheetParser::class)->inspectWorkbook(
                $resolved['path'],
                $resolved['extension'],
            );
        } catch (Throwable) {
            $this->uploadError = 'The uploaded file could not be read as a valid Excel (.xlsx) or CSV (.csv) spreadsheet.';

            return;
        }

        $this->sheetIndex = (int) $inspected['students_sheet_index'];

        $extracted = $this->currentExtractedWorkbook();

        if ($extracted === null) {
            $this->uploadError = 'The selected worksheet could not be read.';

            return;
        }

        $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        if (! $this->entryAcademicYearExplicitlyChosen && $this->curriculumVersionId !== null) {
            $this->autoSelectEntryAcademicYearForRoster($extracted);
        }
        $this->syncRowOverridesFromExtracted($extracted);

        if ($extracted['parsed_row_count'] === 0) {
            $this->uploadError = 'No student rows were found in this worksheet. Check that you selected the right tab or download the template.';

            return;
        }

        // Auto-skip Step 2 when all required headers match cleanly AND cohort scope is selected (or Program column present).
        if (! empty($extracted['all_required_mapped']) && $this->hasCohortScopeOrProgramColumn($extracted['suggested_mapping'])) {
            $preview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
                parsedStudents: $extracted['parsed_students'],
                rowOverrides: $this->rowOverrides,
                cohortScope: $this->currentCohortScope($extracted['filename'] ?? null),
            );

            $this->autoSkippedMapping = true;
            $this->reviewTab = $this->resolveDefaultReviewTab($preview['summary']);
            $this->activeStep = 3;
            $this->maxUnlockedStep = 3;
            $this->dispatch('import-step-changed', targetId: 'ongoing-import-step-3-heading');
        } else {
            $this->maxUnlockedStep = 2;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentExtractedWorkbook(): ?array
    {
        $rawState = $this->uploadedFile ?? $this->file;

        if ($rawState === null) {
            return null;
        }

        $resolved = CurriculumSpreadsheetWizard::resolveUploadedFile($rawState);

        if ($resolved === null) {
            return null;
        }

        $path = $resolved['path'];
        $extension = $resolved['extension'];
        $size = @filesize($path);
        $contentHash = is_file($path) ? (@hash_file('sha256', $path) ?: '') : '';
        $fileKey = $contentHash !== '' ? $contentHash : $path;

        $extractSignature = sha1((string) json_encode([
            'hash' => $fileKey,
            'ext' => $extension,
            'size' => $size === false ? 0 : $size,
            'sheet' => $this->sheetIndex,
        ]));

        $parser = app(OngoingStudentSpreadsheetParser::class);
        $extractCacheKey = 'tala:ongoing_roster_extract:'.((string) (auth()->id() ?? 'guest')).':'.$extractSignature;

        try {
            $extractBundle = Cache::get($extractCacheKey);
            if (! is_array($extractBundle)) {
                $workbook = $parser->inspectWorkbook($path, $extension);
                $sheetIndex = $this->sheetIndex ?? (int) $workbook['students_sheet_index'];
                $extracted = $parser->extractSheet($path, $sheetIndex, $extension);
                $extractBundle = [
                    'workbook' => $workbook,
                    'extracted' => $extracted,
                ];
                Cache::put($extractCacheKey, $extractBundle, now()->addMinutes(20));
            }

            $workbook = $extractBundle['workbook'];
            $extracted = $extractBundle['extracted'];
            $sheetIndex = (int) $extracted['sheet_index'];

            $effectiveMap = $this->columnMap !== []
                ? $this->columnMap
                : $extracted['suggested_mapping'];
            $normalizedMap = $this->normalizeColumnMapForCache($effectiveMap);
            $filename = $this->extractUploadedFilename($rawState, $path);

            $fullSignature = sha1((string) json_encode([
                'extract' => $extractSignature,
                'sheet' => $sheetIndex,
                'map' => $normalizedMap,
                'filename' => $filename,
            ]));

            if ($this->memoizedExtractedWorkbookKey === $fullSignature && $this->memoizedExtractedWorkbook !== null) {
                return $this->memoizedExtractedWorkbook;
            }

            $workbookCacheKey = $this->extractedWorkbookCacheKey($fullSignature);
            $cachedWorkbook = Cache::get($workbookCacheKey);
            if (is_array($cachedWorkbook)) {
                $this->memoizedExtractedWorkbookKey = $fullSignature;
                $this->memoizedExtractedWorkbook = $cachedWorkbook;

                return $cachedWorkbook;
            }

            $parsedStudents = $parser->parseStudentRows(
                path: $path,
                sheetIndex: $sheetIndex,
                columnMap: $effectiveMap,
                extension: $extension,
            );
        } catch (Throwable) {
            $this->uploadError = 'The selected spreadsheet could not be read. Verify the file is a valid Excel (.xlsx) or CSV (.csv) workbook.';

            return null;
        }

        $result = [
            'filename' => $filename,
            'sheets' => $workbook['sheets'],
            'sheet_index' => (int) $extracted['sheet_index'],
            'sheet_name' => (string) $extracted['sheet_name'],
            'header_options' => $extracted['header_options'],
            'suggested_mapping' => $extracted['suggested_mapping'],
            'all_required_mapped' => (bool) $extracted['all_required_mapped'],
            'parsed_students' => $parsedStudents,
            'parsed_row_count' => count($parsedStudents),
        ];

        Cache::put($workbookCacheKey, $result, now()->addMinutes(20));
        $this->memoizedExtractedWorkbookKey = $fullSignature;
        $this->memoizedExtractedWorkbook = $result;

        return $result;
    }

    private function extractedWorkbookCacheKey(string $signature): string
    {
        return 'tala:ongoing_roster_workbook:'.((string) (auth()->id() ?? 'guest')).':'.$signature;
    }

    private function invalidateExtractedWorkbookCache(): void
    {
        if ($this->memoizedExtractedWorkbookKey !== null) {
            Cache::forget($this->extractedWorkbookCacheKey($this->memoizedExtractedWorkbookKey));
        }

        $this->memoizedExtractedWorkbook = null;
        $this->memoizedExtractedWorkbookKey = null;
    }

    /**
     * @param  array<string, int|string|null>  $columnMap
     * @return array<string, int|null>
     */
    private function normalizeColumnMapForCache(array $columnMap): array
    {
        $normalized = [];

        foreach (array_keys(OngoingStudentSpreadsheetParser::fieldAliases()) as $field) {
            $value = $columnMap[$field] ?? null;
            if ($value === null || $value === '' || $value === 'ignore' || $value === 'none') {
                $normalized[$field] = null;
            } elseif (is_int($value) && $value >= 0) {
                $normalized[$field] = $value;
            } elseif (is_string($value) && ctype_digit($value)) {
                $normalized[$field] = (int) $value;
            } else {
                $normalized[$field] = null;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function syncRowOverridesFromExtracted(array $extracted): void
    {
        if (($extracted['parsed_students'] ?? []) === []) {
            $this->rowOverrides = [];
            $this->trackedFixRowKeys = [];

            return;
        }

        $basePreview = app(OngoingStudentSpreadsheetImportService::class)->buildPreview(
            parsedStudents: $extracted['parsed_students'],
            rowOverrides: [],
            cohortScope: $this->currentCohortScope($extracted['filename'] ?? null),
        );

        $newOverrides = [];
        $trackedKeys = $this->trackedFixRowKeys;

        foreach ($basePreview['rows'] as $row) {
            $rowKey = (string) $row['row_key'];
            $isBlocked = ($row['status'] ?? '') === OngoingStudentSpreadsheetImportService::StatusBlocked;
            $prior = $this->rowOverrides[$rowKey] ?? null;

            if (! $isBlocked && $prior === null && ! in_array($rowKey, $trackedKeys, true)) {
                continue;
            }

            if ($isBlocked && ! in_array($rowKey, $trackedKeys, true)) {
                $trackedKeys[] = $rowKey;
            }

            $base = $this->overrideBaselineFromRow($row);
            $newOverrides[$rowKey] = [
                'row_key' => $rowKey,
                'source_row' => $base['source_row'],
                'student_number' => is_array($prior) && array_key_exists('student_number', $prior) ? (string) $prior['student_number'] : $base['student_number'],
                'first_name' => is_array($prior) && array_key_exists('first_name', $prior) ? (string) $prior['first_name'] : $base['first_name'],
                'last_name' => is_array($prior) && array_key_exists('last_name', $prior) ? (string) $prior['last_name'] : $base['last_name'],
                'email' => is_array($prior) && array_key_exists('email', $prior) ? (string) $prior['email'] : $base['email'],
                'academic_standing' => is_array($prior) && array_key_exists('academic_standing', $prior) ? (string) ($prior['academic_standing'] ?? '') : $base['academic_standing'],
                'prior_exceptions' => is_array($prior) && array_key_exists('prior_exceptions', $prior) ? (string) ($prior['prior_exceptions'] ?? '') : $base['prior_exceptions'],
                'lifecycle_status' => is_array($prior) && array_key_exists('lifecycle_status', $prior) ? (string) ($prior['lifecycle_status'] ?? '') : $base['lifecycle_status'],
                'birth_date' => is_array($prior) && array_key_exists('birth_date', $prior) ? (string) ($prior['birth_date'] ?? '') : $base['birth_date'],
                'prior_identifier' => is_array($prior) && array_key_exists('prior_identifier', $prior) ? (string) ($prior['prior_identifier'] ?? '') : $base['prior_identifier'],
                'phone' => is_array($prior) && array_key_exists('phone', $prior) ? (string) ($prior['phone'] ?? '') : $base['phone'],
                'financial_hold_note' => is_array($prior) && array_key_exists('financial_hold_note', $prior) ? (string) ($prior['financial_hold_note'] ?? '') : $base['financial_hold_note'],
                'program_code' => is_array($prior) && array_key_exists('program_code', $prior) ? (string) ($prior['program_code'] ?? '') : $base['program_code'],
                'curriculum_version_code' => is_array($prior) && array_key_exists('curriculum_version_code', $prior) ? (string) ($prior['curriculum_version_code'] ?? '') : $base['curriculum_version_code'],
                'link_existing_applicant' => is_array($prior) ? (bool) ($prior['link_existing_applicant'] ?? false) : false,
                'skip' => is_array($prior) ? (bool) ($prior['skip'] ?? false) : false,
            ];
        }

        $this->rowOverrides = $newOverrides;
        $this->trackedFixRowKeys = array_values(array_unique($trackedKeys));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function overrideBaselineFromRow(array $row): array
    {
        return [
            'row_key' => (string) $row['row_key'],
            'source_row' => (int) $row['source_row'],
            'student_number' => (string) ($row['student_number'] ?? ''),
            'first_name' => (string) ($row['first_name'] ?? ''),
            'last_name' => (string) ($row['last_name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'academic_standing' => (string) ($row['raw_academic_standing'] ?? $row['academic_standing'] ?? StudentProfile::StandingRegular),
            'prior_exceptions' => (string) ($row['raw_prior_exceptions'] ?? ''),
            'lifecycle_status' => (string) ($row['raw_lifecycle_status'] ?? $row['lifecycle_status'] ?? StudentProfile::LifecycleActive),
            'birth_date' => (string) ($row['birth_date'] ?? ''),
            'prior_identifier' => (string) ($row['prior_identifier'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'financial_hold_note' => (string) ($row['financial_hold_note'] ?? ''),
            'program_code' => (string) ($row['program_code'] ?? ''),
            'curriculum_version_code' => (string) ($row['curriculum_version_code'] ?? ''),
            'link_existing_applicant' => (bool) ($row['link_existing_applicant'] ?? false),
            'skip' => false,
        ];
    }

    /**
     * @param  array<string, int|string|null>  $columnMap
     * @return array<string, string>
     */
    private function validateColumnMapErrors(array $columnMap): array
    {
        $labels = OngoingStudentSpreadsheetParser::canonicalFieldLabels();
        $errors = [];

        foreach (OngoingStudentSpreadsheetParser::requiredFields() as $field) {
            $val = $columnMap[$field] ?? null;

            if ($val === null || $val === '' || $val === 'ignore' || $val === 'none') {
                $cleanLabel = rtrim((string) ($labels[$field] ?? $field), '* ');
                $errors[$field] = "Select the spreadsheet column for {$cleanLabel}.";
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveDefaultReviewTab(array $summary): string
    {
        if (($summary['blocked_count'] ?? 0) > 0) {
            return 'fix_required';
        }

        if (($summary['ready_new'] ?? 0) > 0) {
            return 'ready';
        }

        if (($summary['update_unactivated'] ?? 0) > 0) {
            return 'update_unactivated';
        }

        if (($summary['already_onboarded'] ?? 0) > 0) {
            return 'already_onboarded';
        }

        return 'all';
    }

    /**
     * @param  array<string, int|string|null>  $map
     * @return array<string, string>
     */
    private function stringifyColumnMap(array $map): array
    {
        $result = [];

        foreach ($map as $key => $val) {
            $result[$key] = $val !== null && $val !== '' ? (string) $val : 'ignore';
        }

        return $result;
    }

    private function extractUploadedFilename(mixed $rawState, string $fallbackPath): string
    {
        $candidate = $rawState;

        while (is_array($candidate)) {
            if ($candidate === []) {
                break;
            }

            $candidate = Arr::first($candidate);
        }

        if ($candidate instanceof TemporaryUploadedFile || $candidate instanceof UploadedFile) {
            $original = trim((string) $candidate->getClientOriginalName());

            if ($original !== '') {
                return $original;
            }
        }

        return basename($fallbackPath);
    }

    /**
     * @return array<string, string>
     */
    private function standingOptions(): array
    {
        return [
            StudentProfile::StandingRegular => 'Regular',
            StudentProfile::StandingIrregular => 'Irregular',
            StudentProfile::StandingProbationary => 'Probationary',
            StudentProfile::StandingDeficient => 'Deficient',
            StudentProfile::StandingCompletionCandidate => 'Completion Candidate',
            StudentProfile::StandingGraduationCandidate => 'Graduation Candidate',
            StudentProfile::StandingBlockedByPrerequisite => 'Blocked by Prerequisite',
            StudentProfile::StandingMustRepeatYear => 'Must Repeat Year Level',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function lifecycleOptions(): array
    {
        return [
            StudentProfile::LifecycleActive => 'Active (ACTIVE)',
            StudentProfile::LifecycleLeaveOfAbsence => 'Leave of Absence (LEAVE_OF_ABSENCE)',
            StudentProfile::LifecycleInactive => 'Inactive (INACTIVE)',
            StudentProfile::LifecycleWithdrawn => 'Withdrawn (WITHDRAWN)',
            StudentProfile::LifecycleTransferredOut => 'Transferred Out (TRANSFERRED_OUT)',
            StudentProfile::LifecycleCompleted => 'Completed (COMPLETED)',
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function sendImportSummaryNotification(array $result, ?string $skippedCsvPath): void
    {
        $created = (int) ($result['created_students'] ?? 0);
        $updated = (int) ($result['updated_students'] ?? 0);
        $priorRecorded = (int) ($result['prior_credits_recorded'] ?? 0);
        $emailsSent = (int) ($result['activation_emails_sent'] ?? 0);
        $skippedCount = count((array) ($result['skipped_rows'] ?? []));

        $title = $created > 0
            ? "Onboarded {$created} ".Str::plural('student', $created)
            : ($updated > 0
                ? "Updated {$updated} unactivated ".Str::plural('profile', $updated)
                : 'No student records changed');

        $parts = [];
        if ($created > 0) {
            $parts[] = "{$created} new ".Str::plural('student', $created);
        }
        if ($updated > 0) {
            $parts[] = "{$updated} unactivated ".Str::plural('profile', $updated).' updated';
        }
        if ($priorRecorded > 0) {
            $parts[] = "{$priorRecorded} prior ".Str::plural('subject', $priorRecorded).' auto-credited';
        }
        if ($emailsSent > 0) {
            $parts[] = "{$emailsSent} activation ".Str::plural('email', $emailsSent).' sent';
        }
        if ($skippedCount > 0) {
            $parts[] = "{$skippedCount} ".Str::plural('row', $skippedCount).' skipped';
        }

        $notification = Notification::make()
            ->title($title)
            ->body($parts !== [] ? implode(' · ', $parts).'.' : 'Import finished.');

        if ($created > 0 || $updated > 0) {
            $notification->success();
        } else {
            $notification->warning();
        }

        if ($skippedCount > 0 && $skippedCsvPath !== null) {
            $notification->actions([
                Action::make('downloadSkippedRowsCsv')
                    ->label('Download skipped rows (.csv)')
                    ->button()
                    ->color('gray')
                    ->size('sm')
                    ->dispatch('download-skipped-import-rows'),
            ]);
        }

        $notification->send();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     * @return array{
     *     fix_rows_all_count: int,
     *     items: list<array<string, mixed>>,
     *     page_state: array{from: int, to: int, total: int, page: int, lastPage: int},
     *     total_in_tab: int,
     *     filtered_count: int,
     *     chip_counts: array<string, int>,
     *     has_active_filters: bool
     * }
     */
    private function buildFilteredRosterPreviewView(array $rows, array $summary): array
    {
        $fixRows = [];
        $readyRows = [];
        $updateRows = [];
        $alreadyOnboardedRows = [];

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            $rowKey = (string) ($row['row_key'] ?? '');

            if ($status === OngoingStudentSpreadsheetImportService::StatusBlocked
                || in_array($rowKey, $this->trackedFixRowKeys, true)
                || ! empty($row['is_applicant_collision'])) {
                $fixRows[] = $row;
            }

            if ($status === OngoingStudentSpreadsheetImportService::StatusReady) {
                $readyRows[] = $row;
            } elseif ($status === OngoingStudentSpreadsheetImportService::StatusUpdateUnactivated) {
                $updateRows[] = $row;
            } elseif ($status === OngoingStudentSpreadsheetImportService::StatusAlreadyOnboarded) {
                $alreadyOnboardedRows[] = $row;
            }
        }

        $activeTab = $this->reviewTab;
        $tabRows = match ($activeTab) {
            'fix_required' => $fixRows,
            'ready' => $readyRows,
            'update_unactivated' => $updateRows,
            'already_onboarded' => $alreadyOnboardedRows,
            default => $rows,
        };

        $chipCounts = [
            'all' => count($tabRows),
            'ready' => $activeTab === 'all'
                ? count($readyRows) + count($updateRows)
                : (int) ($summary['ready_new'] ?? 0),
            'warnings' => count(array_filter($tabRows, static fn (array $r): bool => ! empty($r['warnings']))),
            'errors' => in_array($activeTab, ['fix_required', 'all'], true)
                ? count(array_filter($tabRows, static fn (array $r): bool => ($r['status'] ?? '') === OngoingStudentSpreadsheetImportService::StatusBlocked))
                : (int) ($summary['blocked_count'] ?? 0),
            'irregulars' => count(array_filter($tabRows, fn (array $r): bool => $this->isIrregularRosterRow($r))),
        ];

        $searchNeedle = strtolower(trim($this->rosterSearch));
        $filtered = [];

        foreach ($tabRows as $row) {
            $status = (string) ($row['status'] ?? '');

            $matchesChip = match ($this->rosterFilter) {
                'ready' => in_array($status, [
                    OngoingStudentSpreadsheetImportService::StatusReady,
                    OngoingStudentSpreadsheetImportService::StatusUpdateUnactivated,
                ], true),
                'warnings' => ! empty($row['warnings']),
                'errors' => $status === OngoingStudentSpreadsheetImportService::StatusBlocked,
                'irregulars' => $this->isIrregularRosterRow($row),
                default => true,
            };

            if (! $matchesChip) {
                continue;
            }

            if ($searchNeedle !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    (string) ($row['student_number'] ?? ''),
                    (string) ($row['student_name'] ?? ''),
                    (string) ($row['email'] ?? ''),
                    (string) ($row['program_code'] ?? ''),
                    (string) ($row['academic_standing'] ?? ''),
                    (string) ($row['raw_prior_exceptions'] ?? ''),
                ])));

                if (! str_contains($haystack, $searchNeedle)) {
                    continue;
                }
            }

            $filtered[] = $row;
        }

        $paginated = $this->paginatePreviewRows($filtered, $this->rosterPage, $this->rosterPerPage);
        $this->rosterPage = $paginated['page_state']['page'];

        return [
            'fix_rows_all_count' => count($fixRows),
            'items' => $paginated['items'],
            'page_state' => $paginated['page_state'],
            'total_in_tab' => count($tabRows),
            'filtered_count' => count($filtered),
            'chip_counts' => $chipCounts,
            'has_active_filters' => $searchNeedle !== '' || $this->rosterFilter !== 'all',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isIrregularRosterRow(array $row): bool
    {
        $standing = trim((string) ($row['academic_standing'] ?? StudentProfile::StandingRegular));
        $standardStandings = [
            StudentProfile::StandingRegular,
            StudentProfile::StandingCompletionCandidate,
            StudentProfile::StandingGraduationCandidate,
        ];

        return ! in_array($standing, $standardStandings, true) || ! empty($row['prior_exceptions']);
    }

    /**
     * @param  array<string, mixed>|null  $matrixPreview
     * @return array{
     *     sheets: list<array<string, mixed>>,
     *     active_sheet_tab: string,
     *     chip_counts: array<string, int>,
     *     changes_items: list<array<string, mixed>>,
     *     error_items: list<array<string, mixed>>,
     *     hidden_errors_count: int,
     *     total_matching: int,
     *     page_state: array{from: int, to: int, total: int, page: int, lastPage: int},
     *     has_active_filters: bool
     * }
     */
    private function buildFilteredMatrixPreviewView(?array $matrixPreview): array
    {
        if (! is_array($matrixPreview)) {
            return [
                'sheets' => [],
                'active_sheet_tab' => 'all',
                'chip_counts' => [
                    'all' => 0,
                    'upgrades' => 0,
                    'new' => 0,
                    'deficiencies' => 0,
                    'tc' => 0,
                    'errors' => 0,
                ],
                'changes_items' => [],
                'error_items' => [],
                'hidden_errors_count' => 0,
                'total_matching' => 0,
                'page_state' => ['from' => 0, 'to' => 0, 'total' => 0, 'page' => 1, 'lastPage' => 1],
                'has_active_filters' => false,
            ];
        }

        $allChanges = is_array($matrixPreview['changes'] ?? null) ? $matrixPreview['changes'] : [];
        $allErrors = is_array($matrixPreview['errors'] ?? null) ? $matrixPreview['errors'] : [];
        $sheets = is_array($matrixPreview['sheets'] ?? null) ? $matrixPreview['sheets'] : [];

        if ($sheets === [] && ($allChanges !== [] || $allErrors !== [])) {
            $byName = [];
            foreach ($allChanges as $c) {
                $name = (string) ($c['sheet_name'] ?? 'Sheet 1');
                $byName[$name] ??= ['name' => $name, 'period_label' => (string) ($c['period_label'] ?? $name), 'changes_count' => 0, 'errors_count' => 0];
                $byName[$name]['changes_count']++;
            }
            foreach ($allErrors as $e) {
                $name = (string) ($e['sheet_name'] ?? 'Sheet 1');
                $byName[$name] ??= ['name' => $name, 'period_label' => $name, 'changes_count' => 0, 'errors_count' => 0];
                $byName[$name]['errors_count']++;
            }
            $sheets = array_values($byName);
        }

        $validSheetNames = array_column($sheets, 'name');
        $activeSheet = $this->matrixSheetTab;
        if ($activeSheet !== 'all' && ! in_array($activeSheet, $validSheetNames, true)) {
            $activeSheet = 'all';
            $this->matrixSheetTab = 'all';
        }

        $sheetChanges = $activeSheet === 'all'
            ? $allChanges
            : array_values(array_filter($allChanges, static fn (array $c): bool => ($c['sheet_name'] ?? '') === $activeSheet));
        $sheetErrors = $activeSheet === 'all'
            ? $allErrors
            : array_values(array_filter($allErrors, static fn (array $e): bool => ($e['sheet_name'] ?? '') === $activeSheet));

        $chipCounts = [
            'all' => count($sheetChanges),
            'upgrades' => count(array_filter($sheetChanges, static fn (array $c): bool => ($c['change_type'] ?? '') === 'upgrade')),
            'new' => count(array_filter($sheetChanges, static fn (array $c): bool => ($c['change_type'] ?? '') === 'create')),
            'deficiencies' => count(array_filter($sheetChanges, static fn (array $c): bool => in_array($c['result_status'] ?? '', ['failed', 'inc', 'dropped'], true))),
            'tc' => count(array_filter($sheetChanges, static fn (array $c): bool => ! empty($c['is_external_transfer']))),
            'errors' => count($sheetErrors),
        ];

        $needle = strtolower(trim($this->matrixSearch));
        $searchedErrors = $this->filterMatrixItemsBySearch($sheetErrors, $needle);
        $searchedChanges = $this->filterMatrixItemsBySearch($sheetChanges, $needle);

        $filteredChanges = match ($this->matrixTreatmentFilter) {
            'upgrades' => array_values(array_filter($searchedChanges, static fn (array $c): bool => ($c['change_type'] ?? '') === 'upgrade')),
            'new' => array_values(array_filter($searchedChanges, static fn (array $c): bool => ($c['change_type'] ?? '') === 'create')),
            'deficiencies' => array_values(array_filter($searchedChanges, static fn (array $c): bool => in_array($c['result_status'] ?? '', ['failed', 'inc', 'dropped'], true))),
            'tc' => array_values(array_filter($searchedChanges, static fn (array $c): bool => ! empty($c['is_external_transfer']))),
            'errors' => [],
            default => $searchedChanges,
        };

        if ($this->matrixTreatmentFilter === 'errors') {
            $paginated = $this->paginatePreviewRows($searchedErrors, $this->matrixPage, $this->matrixPerPage);
            $this->matrixPage = $paginated['page_state']['page'];

            return [
                'sheets' => $sheets,
                'active_sheet_tab' => $activeSheet,
                'chip_counts' => $chipCounts,
                'changes_items' => [],
                'error_items' => $paginated['items'],
                'hidden_errors_count' => 0,
                'total_matching' => count($searchedErrors),
                'page_state' => $paginated['page_state'],
                'has_active_filters' => $needle !== '' || $activeSheet !== 'all' || $this->matrixTreatmentFilter !== 'all',
            ];
        }

        $visibleErrors = $this->matrixTreatmentFilter === 'all' ? $searchedErrors : [];
        $hiddenErrorsCount = $this->matrixTreatmentFilter === 'all' ? 0 : count($searchedErrors);

        $paginated = $this->paginatePreviewRows($filteredChanges, $this->matrixPage, $this->matrixPerPage);
        $this->matrixPage = $paginated['page_state']['page'];

        return [
            'sheets' => $sheets,
            'active_sheet_tab' => $activeSheet,
            'chip_counts' => $chipCounts,
            'changes_items' => $paginated['items'],
            'error_items' => $visibleErrors,
            'hidden_errors_count' => $hiddenErrorsCount,
            'total_matching' => count($filteredChanges),
            'page_state' => $paginated['page_state'],
            'has_active_filters' => $needle !== '' || $activeSheet !== 'all' || $this->matrixTreatmentFilter !== 'all',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function filterMatrixItemsBySearch(array $items, string $needle): array
    {
        if ($needle === '') {
            return $items;
        }

        $filtered = [];
        foreach ($items as $item) {
            $haystack = strtolower(implode(' ', array_filter([
                (string) ($item['sheet_name'] ?? ''),
                (string) ($item['student_number'] ?? ''),
                (string) ($item['student_name'] ?? ''),
                (string) ($item['subject_code'] ?? ''),
                (string) ($item['subject_title'] ?? ''),
                (string) ($item['current_grade'] ?? ''),
                (string) ($item['final_grade'] ?? ''),
                (string) ($item['raw_value'] ?? ''),
                (string) ($item['message'] ?? ''),
            ])));

            if (str_contains($haystack, $needle)) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    /**
     * @param  list<array<string, mixed>>  $termOptions
     * @return list<array{key: string, label: string, active: bool}>
     */
    private function buildMatrixPeriodPresets(array $termOptions): array
    {
        if ($termOptions === []) {
            return [];
        }

        $firstKey = (string) ($termOptions[0]['key'] ?? '');
        $lastKey = (string) ($termOptions[count($termOptions) - 1]['key'] ?? '');
        $year1Through = $this->resolvePresetThroughTermKey($termOptions, 1);
        $hasYear2 = collect($termOptions)->contains(fn (array $term): bool => (int) ($term['year_level'] ?? 0) >= 2);

        $presets = [];
        if ($year1Through !== null) {
            $presets[] = [
                'key' => 'year_1',
                'label' => 'Year 1',
                'active' => $this->matrixFromTermKey === $firstKey && $this->matrixTermKey === $year1Through,
            ];
        }

        if ($hasYear2) {
            $year2Through = $this->resolvePresetThroughTermKey($termOptions, 2);
            if ($year2Through !== null && $year2Through !== $year1Through) {
                $presets[] = [
                    'key' => 'years_1_2',
                    'label' => 'Years 1–2',
                    'active' => $this->matrixFromTermKey === $firstKey && $this->matrixTermKey === $year2Through,
                ];
            }
        }

        if (count($termOptions) > 1 && $lastKey !== '') {
            $presets[] = [
                'key' => 'all_terms',
                'label' => 'All terms',
                'active' => $this->matrixFromTermKey === $firstKey && $this->matrixTermKey === $lastKey,
            ];
        }

        return $presets;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{
     *     items: list<array<string, mixed>>,
     *     page_state: array{from: int, to: int, total: int, page: int, lastPage: int}
     * }
     */
    private function paginatePreviewRows(array $items, int $requestedPage, int $perPage): array
    {
        $total = count($items);
        if ($total === 0) {
            return [
                'items' => [],
                'page_state' => [
                    'from' => 0,
                    'to' => 0,
                    'total' => 0,
                    'page' => 1,
                    'lastPage' => 1,
                ],
            ];
        }

        if ($perPage <= 0) {
            return [
                'items' => $items,
                'page_state' => [
                    'from' => 1,
                    'to' => $total,
                    'total' => $total,
                    'page' => 1,
                    'lastPage' => 1,
                ],
            ];
        }

        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($requestedPage, $lastPage));
        $offset = ($page - 1) * $perPage;
        $sliced = array_slice($items, $offset, $perPage);

        return [
            'items' => $sliced,
            'page_state' => [
                'from' => $offset + 1,
                'to' => $offset + count($sliced),
                'total' => $total,
                'page' => $page,
                'lastPage' => $lastPage,
            ],
        ];
    }
}
