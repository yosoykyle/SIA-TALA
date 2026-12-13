<?php

namespace App\Filament\Pages;

use App\Actions\Grades\CurrentClassRosterOutput;
use App\Actions\Grades\GradeRosterLockedException;
use App\Actions\Grades\GradeRosterSpreadsheetService;
use App\Actions\Grades\GradeWindowService;
use App\Actions\Grades\SaveGradeRosterDraft;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\User;
use App\Support\CurriculumSpreadsheetWizard;
use App\Support\FacultyGradeWork;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use RuntimeException;
use Throwable;

class ImportClassGrades extends Page
{
    use WithFileUploads;

    private const EditableStates = [
        GradeRoster::StateDraft,
        GradeRoster::StateReturned,
        GradeRoster::StateLateNotSubmitted,
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?string $slug = 'faculty-grade-roster/import';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.import-class-grades';

    #[Url(as: 'roster')]
    public ?int $rosterId = null;

    public int $activeStep = 1;

    #[Locked]
    public int $maxUnlockedStep = 1;

    public mixed $uploadedFile = null;

    public mixed $file = null;

    public ?int $sheetIndex = null;

    public ?int $headerRowOverride = null;

    /** @var array<string, string> */
    public array $columnMap = [];

    public string $reviewTab = 'ready';

    #[Locked]
    public ?string $uploadError = null;

    /** @var array<string, string> */
    #[Locked]
    public array $mappingErrors = [];

    #[Locked]
    public int $expectedLockVersion = -1;

    #[Locked]
    public ?string $expectedMembershipSignature = null;

    #[Locked]
    public bool $hasExpectedMembershipSignature = false;

    /** @var list<int> */
    #[Locked]
    public array $editableRowIds = [];

    #[Locked]
    public bool $importLockBlocked = false;

    #[Locked]
    public ?string $importLockNotice = null;

    private ?GradeRoster $cachedRoster = null;

    /** @var array<string, mixed>|null */
    private ?array $cachedMembershipSnapshot = null;

    private ?int $cachedAccessibleRosterCount = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return FacultyOverview::canAccess();
    }

    public function mount(): void
    {
        $this->authorizeAccess();

        if ($this->rosterId === null) {
            $requestedRoster = request()->integer('roster');
            if ($requestedRoster > 0) {
                $this->rosterId = $requestedRoster;
            }
        }

        if ($this->rosterId === null || $this->rosterId <= 0) {
            Notification::make()
                ->title('Select a class first')
                ->body('Choose an editable class from Class list & grades before importing a spreadsheet.')
                ->warning()
                ->send();

            $url = FacultyGradeRoster::getUrl(['classes' => 1]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }

        $context = $this->resolveAuthorizedContext(abortOnUnauthorized: true);
        if (! $context['editable']) {
            Notification::make()
                ->title('Import unavailable for this class')
                ->body((string) $context['reason'])
                ->warning()
                ->send();

            $url = (string) $context['redirect_url'];
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }

        /** @var GradeRoster $roster */
        $roster = $context['roster'];
        $this->captureRosterLockState($roster, $context['editable_row_ids']);
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    public function getTitle(): string
    {
        $crumb = $this->classCodeAndSection();

        return $crumb !== '' ? 'Import grades · '.$crumb : 'Import grades';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Import grades from spreadsheet';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $roster = $this->resolvedRoster();
        if (! $roster instanceof GradeRoster) {
            return null;
        }

        $courseTitle = $roster->termOffering?->curriculumEntry?->courseSpecification?->title;
        $termLabel = collect([
            $roster->termOffering?->term?->academicYear?->label,
            $roster->termOffering?->term?->label,
        ])->filter()->implode(' · ');

        return collect([$courseTitle, $termLabel])->filter()->implode(' · ');
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        $roster = $this->resolvedRoster();
        if (! $roster instanceof GradeRoster) {
            return [
                FacultyGradeRoster::getUrl(['classes' => 1]) => 'All classes',
                'Import grades',
            ];
        }

        $classCrumb = $this->classCodeAndSection() ?: 'Class grades';

        return [
            FacultyGradeRoster::getUrl(['classes' => 1]) => 'All classes',
            $this->returnUrl() => $classCrumb,
            'Import grades',
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToClass')
                ->label('Back to class')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url($this->returnUrl()),
        ];
    }

    public function returnUrl(): string
    {
        if ($this->rosterId === null || $this->rosterId <= 0) {
            return FacultyGradeRoster::getUrl(['classes' => 1]);
        }

        return FacultyGradeRoster::getUrl(['roster' => $this->rosterId]);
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

    public function clearUploadedFile(): void
    {
        $this->uploadedFile = null;
        $this->file = null;
        $this->sheetIndex = null;
        $this->headerRowOverride = null;
        $this->columnMap = [];
        $this->activeStep = 1;
        $this->maxUnlockedStep = 1;
        $this->uploadError = null;
        $this->mappingErrors = [];
        $this->reviewTab = 'ready';
    }

    public function updatedSheetIndex(): void
    {
        if ($this->ensureEditableContextOrRedirect() === null) {
            return;
        }

        $this->uploadError = null;
        $this->mappingErrors = [];
        $this->headerRowOverride = null;
        $this->columnMap = [];

        $extracted = $this->currentExtractedSheet();
        if ($extracted === null) {
            return;
        }

        $this->headerRowOverride = (int) $extracted['header_row_number'];
        $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);

        if ($extracted['data_row_count'] === 0) {
            $this->uploadError = 'No data rows were found in this worksheet. Select a different sheet tab or download the pre-filled grade sheet.';
            $this->maxUnlockedStep = 1;
        }
    }

    public function updatedHeaderRowOverride(): void
    {
        if ($this->ensureEditableContextOrRedirect() === null) {
            return;
        }

        $this->uploadError = null;
        $this->mappingErrors = [];
        $this->columnMap = [];

        if ($this->headerRowOverride !== null && $this->headerRowOverride <= 0) {
            $this->headerRowOverride = null;
        }

        $extracted = $this->currentExtractedSheet();
        if ($extracted === null) {
            return;
        }

        $this->headerRowOverride = (int) $extracted['header_row_number'];
        $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);

        if ($extracted['data_row_count'] === 0) {
            $this->uploadError = 'No data rows were found below that header row. Choose an earlier header row.';
        }
    }

    public function updatedColumnMap(): void
    {
        $this->mappingErrors = [];
    }

    public function setReviewTab(string $tab): void
    {
        if (in_array($tab, ['errors', 'ready', 'unchanged', 'blank_skipped', 'all'], true)) {
            $this->reviewTab = $tab;
        }
    }

    public function goToStep(int $step): void
    {
        if ($this->ensureEditableContextOrRedirect() === null) {
            return;
        }

        if ($step <= 1) {
            $this->activeStep = 1;
            $this->dispatch('import-step-changed', targetId: 'class-grade-import-step-1-heading');

            return;
        }

        $extracted = $this->currentExtractedSheet();
        if ($extracted === null) {
            $this->uploadError ??= 'Upload a valid Excel (.xlsx) or CSV (.csv) grade file to continue.';
            $this->activeStep = 1;

            return;
        }

        if ($extracted['data_row_count'] === 0) {
            $this->uploadError = 'No student grade rows were found in this worksheet. Check the worksheet tab or download the pre-filled grade sheet.';
            $this->activeStep = 1;

            return;
        }

        $this->uploadError = null;

        if ($this->headerRowOverride === null) {
            $this->headerRowOverride = (int) $extracted['header_row_number'];
        }

        if ($this->columnMap === []) {
            $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        }

        if ($step === 2) {
            $this->activeStep = 2;
            $this->maxUnlockedStep = max($this->maxUnlockedStep, 2);
            $this->dispatch('import-step-changed', targetId: 'class-grade-import-step-2-heading');

            return;
        }

        $errors = $this->validateColumnMapErrors($this->columnMap);
        if ($errors !== []) {
            $this->mappingErrors = $errors;
            $this->activeStep = 2;
            $this->maxUnlockedStep = max($this->maxUnlockedStep, 2);
            $this->dispatch('import-step-changed', targetId: 'class-grade-import-step-2-heading');

            return;
        }

        $this->mappingErrors = [];
        $preview = $this->buildPreview();
        $this->reviewTab = $this->resolveDefaultReviewTab($preview['summary'] ?? []);
        $this->activeStep = 3;
        $this->maxUnlockedStep = 3;
        $this->dispatch('import-step-changed', targetId: 'class-grade-import-step-3-heading');
    }

    /**
     * Refresh the live roster lock state and re-run Step 3 preview while preserving
     * the uploaded spreadsheet and column mapping.
     */
    public function refreshClassAndRecheck(): void
    {
        $context = $this->ensureEditableContextOrRedirect();
        if ($context === null) {
            return;
        }

        /** @var GradeRoster $roster */
        $roster = $context['roster'];
        $this->captureRosterLockState($roster, $context['editable_row_ids']);

        $extracted = $this->currentExtractedSheet();
        if ($extracted === null || $extracted['data_row_count'] === 0) {
            $this->uploadError ??= 'Upload a valid Excel (.xlsx) or CSV (.csv) spreadsheet before applying grades.';
            $this->activeStep = 1;

            return;
        }

        $mappingErrors = $this->validateColumnMapErrors($this->columnMap);
        if ($mappingErrors !== []) {
            $this->mappingErrors = $mappingErrors;
            $this->activeStep = 2;

            return;
        }

        $preview = $this->buildPreview();
        $this->reviewTab = $this->resolveDefaultReviewTab($preview['summary'] ?? []);
        $this->activeStep = 3;
        $this->maxUnlockedStep = 3;

        Notification::make()
            ->title('Class roster refreshed')
            ->body('Your spreadsheet was re-checked against the latest class list and draft grades.')
            ->info()
            ->send();
    }

    public function commitImport(): void
    {
        $context = $this->ensureEditableContextOrRedirect();
        if ($context === null) {
            return;
        }

        $extracted = $this->currentExtractedSheet();
        if ($extracted === null || $extracted['data_row_count'] === 0) {
            $this->uploadError = 'Upload a valid Excel (.xlsx) or CSV (.csv) spreadsheet before applying grades.';
            $this->activeStep = 1;

            return;
        }

        if ($this->columnMap === []) {
            $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);
        }

        $mappingErrors = $this->validateColumnMapErrors($this->columnMap);
        if ($mappingErrors !== []) {
            $this->mappingErrors = $mappingErrors;
            $this->activeStep = 2;

            return;
        }

        /** @var GradeRoster $roster */
        $roster = $context['roster'];

        try {
            $this->assertFreshRosterLock($roster, $context['editable_row_ids']);

            $preview = $this->buildPreview();
            if ($preview === null) {
                $this->uploadError = 'The uploaded spreadsheet could not be parsed. Please upload the file again.';
                $this->activeStep = 1;

                return;
            }

            $errorCount = (int) ($preview['summary']['error_count'] ?? 0);
            if ($errorCount > 0) {
                $this->activeStep = 3;
                $this->reviewTab = 'errors';
                $firstError = (string) ($preview['errors'][0]['message'] ?? 'Fix the highlighted spreadsheet errors before applying.');

                Notification::make()
                    ->title('Fix spreadsheet errors before applying')
                    ->body($firstError)
                    ->danger()
                    ->send();

                return;
            }

            $changes = $preview['changes'] ?? [];
            if ($changes === []) {
                $this->activeStep = 3;

                Notification::make()
                    ->title('No grade changes to apply')
                    ->body('No new or updated grades were found compared with your current saved draft.')
                    ->warning()
                    ->send();

                return;
            }

            $actor = $this->authenticatedUser();
            $draftRows = $this->rosterDraftRows($roster);
            $changesByRowId = collect($changes)->keyBy('row_id');

            $payload = collect($draftRows)->map(function (array $row) use ($changesByRowId): array {
                $rowId = (int) $row['id'];
                $change = $changesByRowId->get($rowId);

                return [
                    'id' => $rowId,
                    'final_result' => $change !== null ? $change['new_result'] : $row['final_result'],
                    'inc_completion_note' => $change !== null ? $change['new_inc_note'] : $row['inc_completion_note'],
                ];
            })->values()->all();

            $expectedSignature = $this->hasExpectedMembershipSignature
                ? $this->expectedMembershipSignature
                : $roster->membership_signature;

            app(SaveGradeRosterDraft::class)->execute(
                $roster,
                $payload,
                $this->expectedLockVersion >= 0 ? $this->expectedLockVersion : (int) $roster->lock_version,
                $expectedSignature,
                $actor,
            );
        } catch (GradeRosterLockedException $exception) {
            $this->handleCommitLockException($exception, $roster);

            return;
        } catch (ValidationException $exception) {
            $firstMessage = (string) (collect($exception->errors())->flatten()->first() ?: 'Check the uploaded grades and try again.');
            Notification::make()
                ->title('Imported grades were not saved')
                ->body($firstMessage)
                ->danger()
                ->send();

            return;
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title('Imported grades were not saved')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $count = count($changes);
        Notification::make()
            ->title("Imported {$count} ".Str::plural('grade', $count).' to draft')
            ->success()
            ->send();

        $url = $this->returnUrl();
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $roster = $this->resolvedRoster();
        $rawState = $this->uploadedFile ?? $this->file;
        $extracted = $this->currentExtractedSheet();
        $resolvedFile = $this->resolveUploadedSpreadsheet($rawState);
        $workbookInfo = null;

        if ($resolvedFile !== null) {
            try {
                $workbookInfo = app(GradeRosterSpreadsheetService::class)->inspectWorkbook($resolvedFile['path'], $resolvedFile['extension']);
            } catch (Throwable) {
                $workbookInfo = null;
            }
        }

        $preview = ($this->activeStep === 3 && $extracted !== null && $this->validateColumnMapErrors($this->columnMap) === [])
            ? $this->buildPreview()
            : null;

        $summary = $preview['summary'] ?? [
            'total_rows' => 0,
            'ready_count' => 0,
            'new_count' => 0,
            'updated_count' => 0,
            'unchanged_count' => 0,
            'skipped_blank_count' => 0,
            'error_count' => 0,
            'missing_inc_notes' => 0,
        ];

        $changesRequested = $roster instanceof GradeRoster && FacultyGradeWork::hasChangesRequested($roster);
        $autoMatchedRequired = $extracted !== null && GradeRosterSpreadsheetService::hasRequiredColumnsMapped($extracted['suggested_mapping']);

        return [
            'roster' => $roster,
            'classCrumb' => $this->classCodeAndSection(),
            'changesRequested' => $changesRequested,
            'returnedCount' => count($this->editableRowIds),
            'activeStep' => $this->activeStep,
            'maxUnlockedStep' => $this->maxUnlockedStep,
            'hasFile' => $rawState !== null && $extracted !== null && $resolvedFile !== null,
            'filename' => $resolvedFile['filename'] ?? null,
            'sheets' => $workbookInfo['sheets'] ?? [],
            'sheetIndex' => $extracted['sheet_index'] ?? $this->sheetIndex ?? 0,
            'sheetName' => $extracted['sheet_name'] ?? null,
            'headerRowNumber' => $extracted['header_row_number'] ?? 1,
            'candidateHeaderRows' => $extracted['candidate_header_rows'] ?? [],
            'headers' => $extracted['headers'] ?? [],
            'headerOptions' => $extracted['header_options'] ?? [],
            'samplesByCol' => $extracted['samples_by_col'] ?? [],
            'dataRowCount' => (int) ($extracted['data_row_count'] ?? 0),
            'autoMatchedRequired' => $autoMatchedRequired,
            'columnMap' => $this->columnMap,
            'uploadError' => $this->uploadError,
            'mappingErrors' => $this->mappingErrors,
            'importLockBlocked' => $this->importLockBlocked,
            'importLockNotice' => $this->importLockNotice,
            'preview' => $preview,
            'summary' => $summary,
            'reviewTab' => $this->reviewTab,
            'returnUrl' => $this->returnUrl(),
            'accessibleRosterCount' => $this->accessibleRosterCount(),
        ];
    }

    private function handleFileUploaded(): void
    {
        if ($this->ensureEditableContextOrRedirect() === null) {
            return;
        }

        $this->uploadError = null;
        $this->mappingErrors = [];
        $this->sheetIndex = null;
        $this->headerRowOverride = null;
        $this->columnMap = [];
        $this->activeStep = 1;
        $this->maxUnlockedStep = 1;
        $this->reviewTab = 'ready';

        $rawState = $this->uploadedFile ?? $this->file;
        $resolved = $this->resolveUploadedSpreadsheet($rawState);

        if ($resolved === null) {
            $this->uploadError = 'The uploaded file could not be read. Upload a valid Excel (.xlsx) or CSV (.csv) spreadsheet.';

            return;
        }

        $size = @filesize($resolved['path']);
        if (is_int($size) && $size > 10 * 1024 * 1024) {
            $this->uploadError = 'The uploaded spreadsheet exceeds the 10 MB size limit.';
            $this->uploadedFile = null;
            $this->file = null;

            return;
        }

        $service = app(GradeRosterSpreadsheetService::class);

        try {
            $workbook = $service->inspectWorkbook($resolved['path'], $resolved['extension']);
        } catch (Throwable $exception) {
            $this->uploadError = $exception->getMessage();

            return;
        }

        if (($workbook['sheets'] ?? []) === []) {
            $this->uploadError = 'The uploaded spreadsheet does not contain any readable worksheets.';

            return;
        }

        $this->sheetIndex = (int) $workbook['default_sheet_index'];
        $extracted = $this->currentExtractedSheet();

        if ($extracted === null) {
            $this->uploadError ??= 'The selected worksheet could not be read.';

            return;
        }

        $this->headerRowOverride = (int) $extracted['header_row_number'];
        $this->columnMap = $this->stringifyColumnMap($extracted['suggested_mapping']);

        if ($extracted['data_row_count'] === 0) {
            $this->uploadError = 'No data rows were found in this worksheet. Select a different tab or download the pre-filled grade sheet.';
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentExtractedSheet(): ?array
    {
        $rawState = $this->uploadedFile ?? $this->file;
        $resolved = $this->resolveUploadedSpreadsheet($rawState);

        if ($resolved === null) {
            return null;
        }

        try {
            return app(GradeRosterSpreadsheetService::class)->extractSheet(
                filePath: $resolved['path'],
                sheetIndex: $this->sheetIndex,
                extension: $resolved['extension'],
                headerRowOverride: $this->headerRowOverride,
            );
        } catch (Throwable $exception) {
            $this->uploadError = $exception->getMessage();

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPreview(): ?array
    {
        $roster = $this->resolvedRoster();
        $rawState = $this->uploadedFile ?? $this->file;
        $resolved = $this->resolveUploadedSpreadsheet($rawState);

        if (! $roster instanceof GradeRoster || $resolved === null) {
            return null;
        }

        try {
            return app(GradeRosterSpreadsheetService::class)->previewImport(
                currentDraftRows: $this->rosterDraftRows($roster),
                editableRowIds: $this->editableRowIds,
                filePath: $resolved['path'],
                extension: $resolved['extension'],
                sheetIndex: $this->sheetIndex,
                columnMap: $this->columnMap,
                headerRowOverride: $this->headerRowOverride,
            );
        } catch (Throwable $exception) {
            return [
                'summary' => [
                    'total_rows' => 0,
                    'ready_count' => 0,
                    'new_count' => 0,
                    'updated_count' => 0,
                    'unchanged_count' => 0,
                    'skipped_blank_count' => 0,
                    'error_count' => 1,
                    'missing_inc_notes' => 0,
                ],
                'changes' => [],
                'unchanged' => [],
                'skipped_blank' => [],
                'errors' => [[
                    'line' => 1,
                    'student_number' => '',
                    'student_name' => '',
                    'raw_grade' => '',
                    'raw_note' => '',
                    'message' => 'Could not read that spreadsheet: '.$exception->getMessage(),
                    'code' => 'unreadable',
                ]],
                'rows' => [[
                    'line' => 1,
                    'status' => 'error',
                    'student_number' => '',
                    'legal_name' => '',
                    'matched_by' => '',
                    'current_result' => null,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => '',
                    'message' => 'Could not read that spreadsheet: '.$exception->getMessage(),
                ]],
            ];
        }
    }

    /**
     * @return array{path: string, extension: string, filename: string}|null
     */
    private function resolveUploadedSpreadsheet(mixed $rawState): ?array
    {
        if (blank($rawState)) {
            return null;
        }

        $candidate = $rawState;
        while (is_array($candidate)) {
            if ($candidate === []) {
                return null;
            }
            $candidate = Arr::first($candidate);
        }

        if ($candidate instanceof TemporaryUploadedFile || $candidate instanceof UploadedFile) {
            $realPath = $candidate->getRealPath() ?: $candidate->path();
            if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
                return null;
            }

            $originalName = trim((string) $candidate->getClientOriginalName());
            $ext = strtolower(
                $candidate->getClientOriginalExtension()
                ?: pathinfo($originalName, PATHINFO_EXTENSION)
                ?: pathinfo($realPath, PATHINFO_EXTENSION),
            );

            return [
                'path' => $realPath,
                'extension' => $ext,
                'filename' => $originalName !== '' ? $originalName : basename($realPath),
            ];
        }

        $fallback = CurriculumSpreadsheetWizard::resolveUploadedFile($rawState);
        if ($fallback === null) {
            return null;
        }

        return [
            'path' => $fallback['path'],
            'extension' => $fallback['extension'],
            'filename' => basename($fallback['path']),
        ];
    }

    /**
     * @param  array<string, string>  $columnMap
     * @return array<string, string>
     */
    private function validateColumnMapErrors(array $columnMap): array
    {
        $errors = [];

        $gradeCol = $this->mappedColumnValue($columnMap[GradeRosterSpreadsheetService::FieldFinalResult] ?? null);
        $studentCol = $this->mappedColumnValue($columnMap[GradeRosterSpreadsheetService::FieldStudentNumber] ?? null);
        $nameCol = $this->mappedColumnValue($columnMap[GradeRosterSpreadsheetService::FieldStudentName] ?? null);
        $noteCol = $this->mappedColumnValue($columnMap[GradeRosterSpreadsheetService::FieldIncNote] ?? null);

        if ($gradeCol === null) {
            $errors[GradeRosterSpreadsheetService::FieldFinalResult] = 'Select the spreadsheet column that contains each student’s final grade.';
        }

        if ($studentCol === null && $nameCol === null) {
            $errors[GradeRosterSpreadsheetService::FieldStudentNumber] = 'Map Student Number or Student Name so rows can match students in this class.';
            $errors[GradeRosterSpreadsheetService::FieldStudentName] = 'Map Student Name if your file does not include Student Number.';
        }

        if ($gradeCol !== null && ($gradeCol === $studentCol || $gradeCol === $nameCol)) {
            $errors[GradeRosterSpreadsheetService::FieldFinalResult] = 'Final Result must use a different column from Student Number and Student Name.';
        }

        if ($noteCol !== null && ($noteCol === $gradeCol || $noteCol === $studentCol)) {
            $errors[GradeRosterSpreadsheetService::FieldIncNote] = 'INC Completion Note must use a separate column from Final Result and Student Number.';
        }

        return $errors;
    }

    private function mappedColumnValue(?string $value): ?string
    {
        if ($value === null || $value === '' || $value === 'ignore' || $value === 'none') {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, int|string|null>  $map
     * @return array<string, string>
     */
    private function stringifyColumnMap(array $map): array
    {
        $result = [];
        foreach (array_keys(GradeRosterSpreadsheetService::canonicalFieldLabels()) as $key) {
            $val = $map[$key] ?? null;
            $result[$key] = $val !== null && $val !== '' ? (string) $val : 'ignore';
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveDefaultReviewTab(array $summary): string
    {
        if (($summary['error_count'] ?? 0) > 0) {
            return 'errors';
        }

        if (($summary['ready_count'] ?? 0) > 0) {
            return 'ready';
        }

        if (($summary['unchanged_count'] ?? 0) > 0) {
            return 'unchanged';
        }

        if (($summary['skipped_blank_count'] ?? 0) > 0) {
            return 'blank_skipped';
        }

        return 'all';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rosterDraftRows(GradeRoster $roster): array
    {
        return $roster->rows
            ->where('is_current_membership', true)
            ->map(function (GradeRosterRow $row): array {
                $student = $row->courseEnrollment?->enrollment?->studentProfile;
                $givenNames = collect([$student?->first_name, $student?->middle_name])->filter()->implode(' ');
                $legalName = collect([$student?->last_name, $givenNames])->filter()->implode(', ');

                return [
                    'id' => $row->id,
                    'student_number' => (string) ($student?->student_number ?? ''),
                    'legal_name' => $legalName,
                    'first_name' => (string) ($student?->first_name ?? ''),
                    'middle_name' => (string) ($student?->middle_name ?? ''),
                    'last_name' => (string) ($student?->last_name ?? ''),
                    'returned_for_review' => $row->returned_at !== null,
                    'final_result' => $row->final_result,
                    'inc_completion_note' => $row->inc_completion_note,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Capture the mount-time or refreshed optimistic-lock state for this roster.
     *
     * @param  list<int>  $editableRowIds
     */
    private function captureRosterLockState(GradeRoster $roster, array $editableRowIds): void
    {
        $this->expectedLockVersion = (int) $roster->lock_version;
        $this->expectedMembershipSignature = $roster->membership_signature;
        $this->hasExpectedMembershipSignature = true;
        $this->editableRowIds = array_values(array_map('intval', $editableRowIds));
        $this->importLockBlocked = false;
        $this->importLockNotice = null;
    }

    /**
     * Verify that the live roster lock version, membership signature, and editable row IDs
     * match the state captured when this import session was loaded or refreshed.
     *
     * @param  list<int>  $liveEditableRowIds
     */
    private function assertFreshRosterLock(GradeRoster $roster, array $liveEditableRowIds): void
    {
        if ($this->expectedLockVersion >= 0 && (int) $roster->lock_version !== $this->expectedLockVersion) {
            throw new GradeRosterLockedException(
                'The roster changed while this import page was open.',
                GradeRosterLockedException::ReasonStale,
            );
        }

        if ($this->hasExpectedMembershipSignature && $roster->membership_signature !== $this->expectedMembershipSignature) {
            throw new GradeRosterLockedException(
                'The class membership changed while this import page was open.',
                GradeRosterLockedException::ReasonStale,
            );
        }

        $expectedIds = array_values(array_map('intval', $this->editableRowIds));
        $liveIds = array_values(array_map('intval', $liveEditableRowIds));
        sort($expectedIds);
        sort($liveIds);

        if ($expectedIds !== $liveIds) {
            throw new GradeRosterLockedException(
                'The editable student rows changed while this import page was open.',
                GradeRosterLockedException::ReasonStale,
            );
        }
    }

    private function handleCommitLockException(GradeRosterLockedException $exception, GradeRoster $roster): void
    {
        if ($exception->reason === GradeRosterLockedException::ReasonNotDesignated) {
            Notification::make()
                ->title('Class access changed')
                ->body($exception->facultyMessage())
                ->warning()
                ->send();

            $url = FacultyGradeRoster::getUrl(['classes' => 1]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }

        if (in_array($exception->reason, [
            GradeRosterLockedException::ReasonAlreadySubmitted,
            GradeRosterLockedException::ReasonWindowClosed,
            GradeRosterLockedException::ReasonTermClosed,
            GradeRosterLockedException::ReasonNotEditable,
        ], true)) {
            Notification::make()
                ->title('Import unavailable for this class')
                ->body($exception->facultyMessage())
                ->warning()
                ->send();

            $url = FacultyGradeRoster::getUrl(['roster' => $roster->id]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }

        $this->importLockBlocked = true;
        $this->importLockNotice = $exception->facultyMessage();
        $this->activeStep = 3;

        Notification::make()
            ->title('Imported grades were not saved')
            ->body($exception->facultyMessage())
            ->danger()
            ->send();
    }

    /**
     * Re-check authorization and roster editability during an in-flight wizard action,
     * redirecting with a warning notification instead of throwing a raw 403 when access
     * or editability changed mid-wizard.
     *
     * @return array{
     *     roster: GradeRoster,
     *     authorized: bool,
     *     editable: bool,
     *     reason: ?string,
     *     redirect_url: string,
     *     editable_row_ids: list<int>
     * }|null
     */
    private function ensureEditableContextOrRedirect(): ?array
    {
        $this->authorizeAccess();
        $this->cachedRoster = null;
        $this->cachedMembershipSnapshot = null;

        $context = $this->resolveAuthorizedContext(abortOnUnauthorized: false);
        if ($context['authorized'] && $context['editable']) {
            return $context;
        }

        Notification::make()
            ->title($context['authorized'] ? 'Import unavailable for this class' : 'Class access changed')
            ->body((string) $context['reason'])
            ->warning()
            ->send();

        $url = (string) $context['redirect_url'];
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

        return null;
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /**
     * Verify policy access, designated teaching assignment, current membership, editable state, and open grade window.
     *
     * @return array{
     *     roster: GradeRoster,
     *     authorized: bool,
     *     editable: bool,
     *     reason: ?string,
     *     redirect_url: string,
     *     editable_row_ids: list<int>
     * }
     */
    private function resolveAuthorizedContext(bool $abortOnUnauthorized = false): array
    {
        $actor = $this->authenticatedUser();

        $roster = $this->cachedRoster;
        if (! $roster instanceof GradeRoster) {
            $roster = GradeRoster::query()
                ->with([
                    'teachingAssignment',
                    'termOffering.term.academicYear',
                    'termOffering.curriculumEntry.courseSpecification.course',
                    'section',
                ])
                ->findOrFail((int) $this->rosterId);
        }

        $this->cachedRoster = $roster;

        if (! Gate::forUser($actor)->allows('view', $roster)) {
            if ($abortOnUnauthorized) {
                Gate::forUser($actor)->authorize('view', $roster);
            }

            return [
                'roster' => $roster,
                'authorized' => false,
                'editable' => false,
                'reason' => 'You are no longer assigned to this class, so your spreadsheet changes cannot be applied.',
                'redirect_url' => FacultyGradeRoster::getUrl(['classes' => 1]),
                'editable_row_ids' => [],
            ];
        }

        $isDesignated = $roster->teachingAssignment?->state === ClassOfferingTeachingAssignment::StateActive
            && $roster->teachingAssignment?->role === ClassOfferingTeachingAssignment::RoleDesignated
            && (int) $roster->teachingAssignment?->faculty_user_id === (int) $actor->id;

        if (! $isDesignated) {
            if ($abortOnUnauthorized) {
                abort(403, 'Only the designated faculty member can import grades for this class.');
            }

            return [
                'roster' => $roster,
                'authorized' => false,
                'editable' => false,
                'reason' => 'Only the designated faculty member can import or edit grades for this class.',
                'redirect_url' => FacultyGradeRoster::getUrl(['roster' => $roster->id]),
                'editable_row_ids' => [],
            ];
        }

        if ($this->cachedMembershipSnapshot === null) {
            $this->cachedMembershipSnapshot = app(CurrentClassRosterOutput::class)->membershipSnapshot($roster, $actor);
            $this->cachedMembershipSnapshot['roster']->loadMissing([
                'teachingAssignment',
                'termOffering.term.academicYear',
                'termOffering.curriculumEntry.courseSpecification.course',
                'section',
            ]);
        }

        /** @var GradeRoster $resolvedRoster */
        $resolvedRoster = $this->cachedMembershipSnapshot['roster'];
        $this->cachedRoster = $resolvedRoster;
        $rosterUrl = FacultyGradeRoster::getUrl(['roster' => $resolvedRoster->id]);

        if (! ($this->cachedMembershipSnapshot['isCurrent'] ?? false)) {
            return [
                'roster' => $resolvedRoster,
                'authorized' => true,
                'editable' => false,
                'reason' => 'Class membership changed. Ask the Registrar to refresh this class list before importing grades.',
                'redirect_url' => $rosterUrl,
                'editable_row_ids' => [],
            ];
        }

        if ((int) ($this->cachedMembershipSnapshot['count'] ?? 0) === 0) {
            return [
                'roster' => $resolvedRoster,
                'authorized' => true,
                'editable' => false,
                'reason' => 'This class has no officially enrolled students to grade yet.',
                'redirect_url' => $rosterUrl,
                'editable_row_ids' => [],
            ];
        }

        if (! in_array($resolvedRoster->state, self::EditableStates, true)) {
            $reason = $resolvedRoster->state === GradeRoster::StateReleased
                ? 'Grades for this class have already been released.'
                : 'This class was already submitted for Registrar review and cannot be edited.';

            return [
                'roster' => $resolvedRoster,
                'authorized' => true,
                'editable' => false,
                'reason' => $reason,
                'redirect_url' => $rosterUrl,
                'editable_row_ids' => [],
            ];
        }

        if (! app(GradeWindowService::class)->isOpen($resolvedRoster, 'final')) {
            return [
                'roster' => $resolvedRoster,
                'authorized' => true,
                'editable' => false,
                'reason' => 'Grade entry is currently closed for this class.',
                'redirect_url' => $rosterUrl,
                'editable_row_ids' => [],
            ];
        }

        $onlyReturned = SaveGradeRosterDraft::limitsEditsToReturnedRows($resolvedRoster);
        $editableRowIds = $resolvedRoster->rows
            ->filter(fn (GradeRosterRow $row): bool => (bool) $row->is_current_membership && (! $onlyReturned || $row->returned_at !== null))
            ->modelKeys();

        if ($editableRowIds === []) {
            return [
                'roster' => $resolvedRoster,
                'authorized' => true,
                'editable' => false,
                'reason' => 'No returned student rows are currently open for editing in this class.',
                'redirect_url' => $rosterUrl,
                'editable_row_ids' => [],
            ];
        }

        return [
            'roster' => $resolvedRoster,
            'authorized' => true,
            'editable' => true,
            'reason' => null,
            'redirect_url' => $rosterUrl,
            'editable_row_ids' => $editableRowIds,
        ];
    }

    private function resolvedRoster(): ?GradeRoster
    {
        if ($this->rosterId === null || $this->rosterId <= 0) {
            return null;
        }

        if ($this->cachedRoster instanceof GradeRoster) {
            return $this->cachedRoster;
        }

        $context = $this->resolveAuthorizedContext(abortOnUnauthorized: false);

        return $context['roster'];
    }

    private function classCodeAndSection(): string
    {
        $roster = $this->resolvedRoster();
        if (! $roster instanceof GradeRoster) {
            return '';
        }

        return collect([
            $roster->termOffering?->curriculumEntry?->courseSpecification?->course?->code,
            $roster->section?->code,
        ])->filter()->implode(' · ');
    }

    private function accessibleRosterCount(): int
    {
        if ($this->cachedAccessibleRosterCount !== null) {
            return $this->cachedAccessibleRosterCount;
        }

        return $this->cachedAccessibleRosterCount = GradeRoster::query()
            ->whereIn('section_id', ClassOfferingTeachingAssignment::query()
                ->select('section_id')
                ->where('faculty_user_id', Auth::id())
                ->where('state', ClassOfferingTeachingAssignment::StateActive))
            ->count();
    }

    private function authenticatedUser(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
