<?php

namespace App\Actions\Grades;

use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\User;
use DateInterval;
use DateTimeInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\SheetInterface;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use Throwable;

class GradeRosterSpreadsheetService
{
    public const SheetGradeSheet = 'Grade Sheet';

    public const SheetValidGrades = 'Valid Grades';

    public const FieldStudentNumber = 'student_number';

    public const FieldStudentName = 'student_name';

    public const FieldFinalResult = 'final_result';

    public const FieldIncNote = 'inc_completion_note';

    public function __construct(
        private readonly CurrentClassRosterOutput $rosterOutput,
        private readonly FinalResultPolicy $resultPolicy,
    ) {}

    /**
     * Canonical field labels for Step 2 column mapping.
     *
     * @return array<string, string>
     */
    public static function canonicalFieldLabels(): array
    {
        return [
            self::FieldFinalResult => 'Final Result',
            self::FieldStudentNumber => 'Student Number',
            self::FieldStudentName => 'Student Name',
            self::FieldIncNote => 'INC Completion Note',
        ];
    }

    /**
     * Header aliases used to auto-detect the header row and suggest column mappings.
     *
     * @return array<string, list<string>>
     */
    public static function fieldAliases(): array
    {
        return [
            self::FieldStudentNumber => [
                'Student Number',
                'Student No',
                'Student No.',
                'Student_Number',
                'Stud No',
                'Stud. No',
                'Stud ID',
                'Student ID',
                'Student_ID',
                'Student Code',
                'Student Ref',
                'Learner ID',
                'Learner No',
                'Learner No.',
                'Learner Number',
                'Learner #',
                'ID Number',
                'ID No',
                'ID No.',
                'Student #',
                'LRN',
                'Learner Reference Number',
                'ID',
                'SN',
            ],
            self::FieldFinalResult => [
                'Final Result',
                'Final_Result',
                'Final Grade',
                'Final_Grade',
                'Final Rating',
                'Numeric Grade',
                'Grade',
                'Result',
                'Rating',
                'Mark',
                'Final',
                'Equiv',
            ],
            self::FieldStudentName => [
                'Student Name',
                'Student_Name',
                'Full Name',
                'Full_Name',
                'Learner Name',
                'Complete Name',
                'Learner',
                'Name',
                'Student',
            ],
            self::FieldIncNote => [
                'INC Completion Note',
                'INC_Completion_Note',
                'INC Note',
                'INC_Note',
                'Completion Note',
                'Completion Requirement',
                'INC Requirement',
                'Remarks',
                'Notes',
                'Note',
                'Comments',
                'Comment',
            ],
        ];
    }

    /**
     * Determine whether required columns (Final Result + Student Number or Student Name) are mapped.
     *
     * @param  array<string, int|string|null>  $columnMap
     */
    public static function hasRequiredColumnsMapped(array $columnMap): bool
    {
        $grade = self::parseMappedIndex($columnMap[self::FieldFinalResult] ?? null);
        $studentNumber = self::parseMappedIndex($columnMap[self::FieldStudentNumber] ?? null);
        $studentName = self::parseMappedIndex($columnMap[self::FieldStudentName] ?? null);

        return $grade !== null && ($studentNumber !== null || $studentName !== null);
    }

    /**
     * Generate a pre-filled Excel (.xlsx) grade sheet for offline entry and re-import.
     *
     * @return array{path: string, filename: string, count: int}
     */
    public function exportGradeSheet(GradeRoster $roster, User $actor): array
    {
        $snapshot = $this->rosterOutput->forRoster($roster, $actor);
        /** @var GradeRoster $resolvedRoster */
        $resolvedRoster = $snapshot['roster'];
        $resolvedRoster->loadMissing(['teachingAssignment', 'termOffering.term.academicYear']);
        $generatedAt = $snapshot['generatedAt'];

        $onlyReturned = SaveGradeRosterDraft::limitsEditsToReturnedRows($resolvedRoster);
        $canEditAny = (int) ($resolvedRoster->teachingAssignment?->faculty_user_id ?? 0) === (int) $actor->id
            && in_array($resolvedRoster->state, [
                GradeRoster::StateDraft,
                GradeRoster::StateReturned,
                GradeRoster::StateLateNotSubmitted,
            ], true)
            && app(GradeWindowService::class)->isOpen($resolvedRoster, 'final');

        $course = $resolvedRoster->termOffering?->curriculumEntry?->courseSpecification;
        $courseLabel = collect([
            $course?->course?->code,
            $resolvedRoster->section?->code,
            $course?->title,
        ])->filter()->implode(' · ');
        $termLabel = collect([
            $resolvedRoster->termOffering?->term?->academicYear?->label,
            $resolvedRoster->termOffering?->term?->label,
        ])->filter()->implode(' · ');

        $rowsToWrite = [
            ['Class', $this->safeCell($courseLabel), 'Term', $this->safeCell($termLabel), ''],
            ['Student Number', 'Student Name', 'Final Result', 'INC Completion Note', 'Row Status'],
        ];

        foreach ($resolvedRoster->rows as $row) {
            if (! $row instanceof GradeRosterRow) {
                continue;
            }

            $student = $row->courseEnrollment?->enrollment?->studentProfile;
            $givenNames = collect([$student?->first_name, $student?->middle_name])->filter()->implode(' ');
            $legalName = collect([$student?->last_name, $givenNames])->filter()->implode(', ');
            $currentResult = $resolvedRoster->state === GradeRoster::StateReleased
                ? $row->current_outcome_code
                : $row->final_result;

            $rowStatus = match (true) {
                $resolvedRoster->state === GradeRoster::StateReleased => 'Released (read-only)',
                $resolvedRoster->state === GradeRoster::StateSubmitted => 'Submitted (in review)',
                ! $canEditAny => 'Read-only',
                $onlyReturned && $row->returned_at === null => 'Locked (unchanged)',
                $row->returned_at !== null => 'Editable (changes requested)',
                default => 'Editable',
            };

            $rowsToWrite[] = [
                $this->safeCell((string) ($student?->student_number ?? '')),
                $this->safeCell($legalName),
                $currentResult !== null ? (string) $currentResult : '',
                $this->safeCell((string) ($row->inc_completion_note ?? '')),
                $rowStatus,
            ];
        }

        $tmpDir = storage_path('app/private/tmp');
        File::ensureDirectoryExists($tmpDir);

        $classReference = Str::slug((string) ($resolvedRoster->section?->code ?? $resolvedRoster->id));
        $filename = "tala-grade-sheet-{$classReference}-{$generatedAt->format('Ymd-His')}-PHT.xlsx";
        $path = $tmpDir.DIRECTORY_SEPARATOR.'grade-sheet-'.$resolvedRoster->id.'-'.Str::random(10).'.xlsx';

        $writer = new XlsxWriter;
        $writer->openToFile($path);

        try {
            $writer->getCurrentSheet()->setName(self::SheetGradeSheet);
            foreach ($rowsToWrite as $values) {
                $writer->addRow(Row::fromValues($values));
            }

            $guideSheet = $writer->addNewSheetAndMakeItCurrent();
            $guideSheet->setName(self::SheetValidGrades);
            $writer->addRow(Row::fromValues(['Allowed Final Result', 'Description']));
            foreach ($this->resultPolicy->options() as $code => $label) {
                $writer->addRow(Row::fromValues([(string) $code, (string) $label]));
            }
            $writer->addRow(Row::fromValues(['', '']));
            $writer->addRow(Row::fromValues(['Instructions', 'Enter grades in the "Final Result" column on the Grade Sheet tab.']));
            $writer->addRow(Row::fromValues(['INC rule', 'When entering INC, provide a short completion note in "INC Completion Note" before submitting.']));
            $writer->addRow(Row::fromValues(['Blank cells', 'Leaving "Final Result" blank keeps whatever is already in your draft.']));
        } finally {
            $writer->close();
        }

        return [
            'path' => $path,
            'filename' => $filename,
            'count' => $snapshot['count'],
        ];
    }

    /**
     * Inspect an uploaded `.xlsx` or `.csv` workbook and list its sheets, skipping guide sheets by default.
     *
     * @return array{
     *     sheets: list<array{index: int, name: string, row_count: int, is_guide_sheet: bool}>,
     *     default_sheet_index: int
     * }
     */
    public function inspectWorkbook(string $filePath, ?string $extension = null): array
    {
        $reader = $this->createReader($filePath, $extension);

        try {
            $reader->open($filePath);
        } catch (Throwable $exception) {
            throw new RuntimeException($this->unreadableFileMessage($exception), 0, $exception);
        }

        try {
            $sheets = [];
            $gradeSheetIndex = null;
            $firstNonGuideNonEmptyIndex = null;
            $firstNonGuideIndex = null;

            foreach ($reader->getSheetIterator() as $sheet) {
                /** @var SheetInterface $sheet */
                $index = $sheet->getIndex();
                $name = trim($sheet->getName());
                if ($name === '') {
                    $name = 'Sheet '.($index + 1);
                }

                $rowCount = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    if (! $this->isRowEmpty($this->extractRowStrings($row))) {
                        $rowCount++;
                    }
                }

                $isGuide = $this->isGuideSheetName($name);
                $sheets[] = [
                    'index' => $index,
                    'name' => $name,
                    'row_count' => $rowCount,
                    'is_guide_sheet' => $isGuide,
                ];

                if ($isGuide) {
                    continue;
                }

                if ($firstNonGuideIndex === null) {
                    $firstNonGuideIndex = $index;
                }

                if ($gradeSheetIndex === null && strcasecmp($name, self::SheetGradeSheet) === 0) {
                    $gradeSheetIndex = $index;
                }

                if ($firstNonGuideNonEmptyIndex === null && $rowCount > 0) {
                    $firstNonGuideNonEmptyIndex = $index;
                }
            }

            $defaultSheetIndex = $gradeSheetIndex
                ?? $firstNonGuideNonEmptyIndex
                ?? $firstNonGuideIndex
                ?? ($sheets[0]['index'] ?? 0);

            return [
                'sheets' => $sheets,
                'default_sheet_index' => $defaultSheetIndex,
            ];
        } catch (Throwable $exception) {
            throw new RuntimeException($this->unreadableFileMessage($exception), 0, $exception);
        } finally {
            $reader->close();
        }
    }

    /**
     * Extract header row, column options with sample values, suggested column map, and data rows from a worksheet.
     *
     * @return array{
     *     sheet_index: int,
     *     sheet_name: string,
     *     header_row_offset: int,
     *     header_row_number: int,
     *     candidate_header_rows: list<array{source_row: int, label: string}>,
     *     headers: list<array{index: int, letter: string, name: string, samples: list<string>}>,
     *     header_options: array<string, string>,
     *     samples_by_col: array<int, list<string>>,
     *     suggested_mapping: array<string, int|null>,
     *     data_row_count: int,
     *     data_rows: list<array{source_row: int, cells: list<string>}>
     * }
     */
    public function extractSheet(
        string $filePath,
        ?int $sheetIndex = null,
        ?string $extension = null,
        ?int $headerRowOverride = null,
    ): array {
        $resolvedSheetIndex = $sheetIndex;
        if ($resolvedSheetIndex === null) {
            $resolvedSheetIndex = $this->inspectWorkbook($filePath, $extension)['default_sheet_index'];
        }

        $sheetData = $this->readSheetRows($filePath, $resolvedSheetIndex, $extension);
        $rawRows = $sheetData['rows'];
        $headerMeta = $this->locateHeaderRow($rawRows, $headerRowOverride);
        $headerOffset = $headerMeta['offset'];
        $headerRowNumber = $headerMeta['source_row'];
        $headerCells = $headerMeta['cells'];

        $dataRows = [];
        $maxCol = count($headerCells) - 1;

        foreach ($rawRows as $offset => $entry) {
            if ($offset <= $headerOffset) {
                continue;
            }

            $cells = $entry['cells'];
            if ($this->isRowEmpty($cells)) {
                continue;
            }

            $dataRows[] = $entry;
            $maxCol = max($maxCol, count($cells) - 1);
        }

        $activeColumns = [];
        for ($col = 0; $col <= $maxCol; $col++) {
            $headerText = $this->cleanHeaderText($headerCells[$col] ?? '');
            $hasData = false;
            if ($headerText === '') {
                foreach ($dataRows as $entry) {
                    if ($this->normalizeCellText($entry['cells'][$col] ?? '') !== '') {
                        $hasData = true;

                        break;
                    }
                }
            }

            if ($headerText === '' && ! $hasData) {
                continue;
            }

            $activeColumns[$col] = $headerText !== ''
                ? $headerText
                : 'Column '.$this->columnLetter($col);
        }

        $samplesByCol = [];
        foreach (array_keys($activeColumns) as $colIndex) {
            $samplesByCol[$colIndex] = [];
        }

        foreach ($dataRows as $entry) {
            $cells = $entry['cells'];
            foreach (array_keys($activeColumns) as $colIndex) {
                if (count($samplesByCol[$colIndex]) >= 3) {
                    continue;
                }

                $val = $this->normalizeCellText($cells[$colIndex] ?? '');
                if ($val !== '') {
                    $samplesByCol[$colIndex][] = mb_strimwidth($val, 0, 36, '…');
                }
            }
        }

        $headers = [];
        $headerOptions = [];
        foreach ($activeColumns as $colIndex => $name) {
            $samples = $samplesByCol[$colIndex] ?? [];
            $letter = $this->columnLetter($colIndex);
            $headers[] = [
                'index' => $colIndex,
                'letter' => $letter,
                'name' => $name,
                'samples' => $samples,
            ];

            $sampleSuffix = $samples !== []
                ? ' (e.g. '.implode(', ', array_slice($samples, 0, 2)).')'
                : '';
            $headerOptions[(string) $colIndex] = $name.$sampleSuffix;
        }

        $suggestedMapping = $this->guessColumnMapping($activeColumns);

        return [
            'sheet_index' => $sheetData['sheet_index'],
            'sheet_name' => $sheetData['sheet_name'],
            'header_row_offset' => $headerOffset,
            'header_row_number' => $headerRowNumber,
            'candidate_header_rows' => $headerMeta['candidates'],
            'headers' => $headers,
            'header_options' => $headerOptions,
            'samples_by_col' => $samplesByCol,
            'suggested_mapping' => $suggestedMapping,
            'data_row_count' => count($dataRows),
            'data_rows' => $dataRows,
        ];
    }

    /**
     * Parse and validate an uploaded `.xlsx` or `.csv` grade sheet against the current roster draft.
     *
     * @param  list<array<string, mixed>>  $currentDraftRows
     * @param  list<int>  $editableRowIds
     * @param  array<string, int|string|null>  $columnMap
     * @return array{
     *     summary: array{
     *         total_rows: int,
     *         ready_count: int,
     *         new_count: int,
     *         updated_count: int,
     *         unchanged_count: int,
     *         skipped_blank_count: int,
     *         error_count: int,
     *         missing_inc_notes: int
     *     },
     *     changes: list<array{
     *         row_index: int,
     *         row_id: int,
     *         line: int,
     *         student_number: string,
     *         legal_name: string,
     *         matched_by: string,
     *         current_result: ?string,
     *         new_result: string,
     *         current_inc_note: ?string,
     *         new_inc_note: ?string,
     *         status: string
     *     }>,
     *     unchanged: list<array{
     *         line: int,
     *         student_number: string,
     *         legal_name: string,
     *         current_result: ?string,
     *         current_inc_note: ?string
     *     }>,
     *     skipped_blank: list<array{
     *         line: int,
     *         student_number: string,
     *         legal_name: string,
     *         current_result: ?string
     *     }>,
     *     errors: list<array{
     *         line: int,
     *         student_number: string,
     *         student_name: string,
     *         raw_grade: string,
     *         raw_note: string,
     *         message: string,
     *         code: string
     *     }>,
     *     rows: list<array{
     *         line: int,
     *         status: string,
     *         student_number: string,
     *         legal_name: string,
     *         matched_by: string,
     *         current_result: ?string,
     *         new_result: ?string,
     *         new_inc_note: ?string,
     *         raw_grade: string,
     *         message: string
     *     }>
     * }
     */
    public function previewImport(
        array $currentDraftRows,
        array $editableRowIds,
        string $filePath,
        string $extension,
        ?int $sheetIndex = null,
        array $columnMap = [],
        ?int $headerRowOverride = null,
    ): array {
        $extracted = $this->extractSheet($filePath, $sheetIndex, $extension, $headerRowOverride);
        $effectiveMap = $columnMap === []
            ? $extracted['suggested_mapping']
            : $this->normalizeColumnMap($columnMap);

        $studentCol = $effectiveMap[self::FieldStudentNumber] ?? null;
        $nameCol = $effectiveMap[self::FieldStudentName] ?? null;
        $gradeCol = $effectiveMap[self::FieldFinalResult] ?? null;
        $noteCol = $effectiveMap[self::FieldIncNote] ?? null;

        if ($gradeCol === null || ($studentCol === null && $nameCol === null)) {
            $missingMsg = 'Could not find a "Final Result" column and a student identifier ("Student Number" or "Student Name"). Map your columns in Step 2 or download the pre-filled grade sheet (.xlsx).';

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
                    'line' => $extracted['header_row_number'],
                    'student_number' => '',
                    'student_name' => '',
                    'raw_grade' => '',
                    'raw_note' => '',
                    'message' => $missingMsg,
                    'code' => 'missing_columns',
                ]],
                'rows' => [[
                    'line' => $extracted['header_row_number'],
                    'status' => 'error',
                    'student_number' => '',
                    'legal_name' => '',
                    'matched_by' => '',
                    'current_result' => null,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => '',
                    'message' => $missingMsg,
                ]],
            ];
        }

        $indexByStudentNumber = [];
        foreach ($currentDraftRows as $index => $row) {
            $number = mb_strtoupper(trim((string) ($row['student_number'] ?? '')));
            if ($number !== '') {
                $indexByStudentNumber[$number] = $index;
            }
        }

        $nameLookup = $this->buildStudentNameLookup($currentDraftRows);
        $editableLookup = array_flip($editableRowIds);

        $changes = [];
        $unchanged = [];
        $skippedBlank = [];
        $errors = [];
        $previewRows = [];
        $seenRowIds = [];
        $totalRows = 0;
        $readyCount = 0;
        $newCount = 0;
        $updatedCount = 0;
        $unchangedCount = 0;
        $skippedBlankCount = 0;
        $missingIncNotes = 0;

        foreach ($extracted['data_rows'] as $entry) {
            $lineNumber = (int) $entry['source_row'];
            $cells = $entry['cells'];

            $studentRaw = $studentCol !== null ? $this->normalizeCellText($cells[$studentCol] ?? '') : '';
            $nameRaw = $nameCol !== null ? $this->normalizeCellText($cells[$nameCol] ?? '') : '';
            $gradeRaw = $this->normalizeCellText($cells[$gradeCol] ?? '');
            $noteRaw = $noteCol !== null ? $this->normalizeCellText($cells[$noteCol] ?? '') : '';

            if ($studentRaw === '' && $nameRaw === '' && $gradeRaw === '' && $noteRaw === '') {
                continue;
            }

            $totalRows++;
            $studentNumber = mb_strtoupper($studentRaw);
            $matchedRowIndex = null;
            $matchedBy = '';

            if ($studentCol !== null && $studentNumber !== '') {
                if (! array_key_exists($studentNumber, $indexByStudentNumber)) {
                    $message = "Row {$lineNumber} ({$studentNumber}): Student number is not on the current official class list.";
                    $errors[] = [
                        'line' => $lineNumber,
                        'student_number' => $studentNumber,
                        'student_name' => $nameRaw,
                        'raw_grade' => $gradeRaw,
                        'raw_note' => $noteRaw,
                        'message' => $message,
                        'code' => 'unknown_student',
                    ];
                    $previewRows[] = [
                        'line' => $lineNumber,
                        'status' => 'error',
                        'student_number' => $studentNumber,
                        'legal_name' => $nameRaw,
                        'matched_by' => '',
                        'current_result' => null,
                        'new_result' => null,
                        'new_inc_note' => null,
                        'raw_grade' => $gradeRaw,
                        'message' => $message,
                    ];

                    continue;
                }

                $matchedRowIndex = $indexByStudentNumber[$studentNumber];
                $matchedBy = 'student_number';
            } elseif ($nameCol !== null && $nameRaw !== '') {
                $resolution = $this->resolveStudentRowByName($nameRaw, $nameLookup);

                if ($resolution['status'] === 'ambiguous') {
                    $message = "Row {$lineNumber} ({$nameRaw}): Multiple students match “{$nameRaw}” in this class. Map a Student Number column or use full names.";
                    $errors[] = [
                        'line' => $lineNumber,
                        'student_number' => $studentNumber,
                        'student_name' => $nameRaw,
                        'raw_grade' => $gradeRaw,
                        'raw_note' => $noteRaw,
                        'message' => $message,
                        'code' => 'ambiguous_student',
                    ];
                    $previewRows[] = [
                        'line' => $lineNumber,
                        'status' => 'error',
                        'student_number' => $studentNumber,
                        'legal_name' => $nameRaw,
                        'matched_by' => '',
                        'current_result' => null,
                        'new_result' => null,
                        'new_inc_note' => null,
                        'raw_grade' => $gradeRaw,
                        'message' => $message,
                    ];

                    continue;
                }

                if ($resolution['status'] === 'not_found') {
                    $message = "Row {$lineNumber} ({$nameRaw}): Student name does not match anyone on the current official class list.";
                    $errors[] = [
                        'line' => $lineNumber,
                        'student_number' => $studentNumber,
                        'student_name' => $nameRaw,
                        'raw_grade' => $gradeRaw,
                        'raw_note' => $noteRaw,
                        'message' => $message,
                        'code' => 'unknown_student',
                    ];
                    $previewRows[] = [
                        'line' => $lineNumber,
                        'status' => 'error',
                        'student_number' => $studentNumber,
                        'legal_name' => $nameRaw,
                        'matched_by' => '',
                        'current_result' => null,
                        'new_result' => null,
                        'new_inc_note' => null,
                        'raw_grade' => $gradeRaw,
                        'message' => $message,
                    ];

                    continue;
                }

                $matchedRowIndex = $resolution['index'];
                $matchedBy = 'student_name';
            } else {
                $missingIdentifierLabel = $studentCol !== null ? 'Student Number' : 'Student Name';
                $message = "Row {$lineNumber}: Missing {$missingIdentifierLabel}.";
                $errors[] = [
                    'line' => $lineNumber,
                    'student_number' => '',
                    'student_name' => '',
                    'raw_grade' => $gradeRaw,
                    'raw_note' => $noteRaw,
                    'message' => $message,
                    'code' => 'missing_identifier',
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'student_number' => '',
                    'legal_name' => '',
                    'matched_by' => '',
                    'current_result' => null,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => $gradeRaw,
                    'message' => $message,
                ];

                continue;
            }

            $draftRow = $currentDraftRows[$matchedRowIndex];
            $rowId = (int) ($draftRow['id'] ?? 0);
            $resolvedStudentNumber = (string) ($draftRow['student_number'] ?? $studentNumber);
            $resolvedLegalName = (string) ($draftRow['legal_name'] ?? $nameRaw);
            $displayIdentifier = $resolvedStudentNumber !== '' ? $resolvedStudentNumber : $resolvedLegalName;

            if (isset($seenRowIds[$rowId])) {
                $firstSeenLine = $seenRowIds[$rowId];
                $message = "Row {$lineNumber} ({$displayIdentifier}): Duplicate student row in spreadsheet (already appeared on Row {$firstSeenLine}).";
                $errors[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'student_name' => $resolvedLegalName,
                    'raw_grade' => $gradeRaw,
                    'raw_note' => $noteRaw,
                    'message' => $message,
                    'code' => 'duplicate_student',
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => filled($draftRow['final_result'] ?? null) ? (string) $draftRow['final_result'] : null,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => $gradeRaw,
                    'message' => $message,
                ];

                continue;
            }
            $seenRowIds[$rowId] = $lineNumber;

            $existingResult = filled($draftRow['final_result'] ?? null)
                ? (string) $draftRow['final_result']
                : null;
            $existingNote = filled($draftRow['inc_completion_note'] ?? null)
                ? trim((string) $draftRow['inc_completion_note'])
                : null;

            if ($gradeRaw === '') {
                $skippedBlankCount++;
                $skippedBlank[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'current_result' => $existingResult,
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'blank_skipped',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => $existingResult,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => '',
                    'message' => 'Blank grade cell — current draft value kept.',
                ];

                continue;
            }

            try {
                $normalizedGrade = $this->resultPolicy->normalize($gradeRaw);
            } catch (RuntimeException) {
                $message = "Row {$lineNumber} ({$displayIdentifier}): Invalid final result “{$gradeRaw}”. Valid Servitech grades: 1.00–3.00 (0.25 steps), 4.00, 5.00, or INC.";
                $errors[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'student_name' => $resolvedLegalName,
                    'raw_grade' => $gradeRaw,
                    'raw_note' => $noteRaw,
                    'message' => $message,
                    'code' => 'invalid_grade',
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => $existingResult,
                    'new_result' => null,
                    'new_inc_note' => null,
                    'raw_grade' => $gradeRaw,
                    'message' => $message,
                ];

                continue;
            }

            $resolvedNote = $normalizedGrade === 'INC'
                ? ($noteRaw !== '' ? mb_substr($noteRaw, 0, 1000) : $existingNote)
                : null;

            $isSameResult = $existingResult === $normalizedGrade;
            $isSameNote = $normalizedGrade !== 'INC' || $existingNote === $resolvedNote;

            if ($isSameResult && $isSameNote) {
                $unchangedCount++;
                $unchanged[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'current_result' => $existingResult,
                    'current_inc_note' => $existingNote,
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'unchanged',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => $existingResult,
                    'new_result' => $normalizedGrade,
                    'new_inc_note' => $resolvedNote,
                    'raw_grade' => $gradeRaw,
                    'message' => 'Matches current saved draft.',
                ];

                continue;
            }

            if (! isset($editableLookup[$rowId])) {
                $message = "Row {$lineNumber} ({$displayIdentifier}): This student’s result was not returned by the Registrar and cannot be edited.";
                $errors[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'student_name' => $resolvedLegalName,
                    'raw_grade' => $gradeRaw,
                    'raw_note' => $noteRaw,
                    'message' => $message,
                    'code' => 'locked_row',
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => $existingResult,
                    'new_result' => $normalizedGrade,
                    'new_inc_note' => $resolvedNote,
                    'raw_grade' => $gradeRaw,
                    'message' => $message,
                ];

                continue;
            }

            if ($normalizedGrade === 'INC' && ($resolvedNote === null || trim($resolvedNote) === '')) {
                $missingIncNotes++;
                $message = "Row {$lineNumber} ({$displayIdentifier}): INC result requires an INC completion note.";
                $errors[] = [
                    'line' => $lineNumber,
                    'student_number' => $resolvedStudentNumber,
                    'student_name' => $resolvedLegalName,
                    'raw_grade' => $gradeRaw,
                    'raw_note' => $noteRaw,
                    'message' => $message,
                    'code' => 'missing_inc_note',
                ];
                $previewRows[] = [
                    'line' => $lineNumber,
                    'status' => 'error',
                    'student_number' => $resolvedStudentNumber,
                    'legal_name' => $resolvedLegalName,
                    'matched_by' => $matchedBy,
                    'current_result' => $existingResult,
                    'new_result' => $normalizedGrade,
                    'new_inc_note' => null,
                    'raw_grade' => $gradeRaw,
                    'message' => $message,
                ];

                continue;
            }

            $readyCount++;
            $changeStatus = $existingResult === null ? 'new' : 'updated';
            if ($changeStatus === 'new') {
                $newCount++;
            } else {
                $updatedCount++;
            }

            $changes[] = [
                'row_index' => $matchedRowIndex,
                'row_id' => $rowId,
                'line' => $lineNumber,
                'student_number' => $resolvedStudentNumber,
                'legal_name' => $resolvedLegalName,
                'matched_by' => $matchedBy,
                'current_result' => $existingResult,
                'new_result' => $normalizedGrade,
                'current_inc_note' => $existingNote,
                'new_inc_note' => $resolvedNote,
                'status' => $changeStatus,
            ];
            $previewRows[] = [
                'line' => $lineNumber,
                'status' => 'ready',
                'student_number' => $resolvedStudentNumber,
                'legal_name' => $resolvedLegalName,
                'matched_by' => $matchedBy,
                'current_result' => $existingResult,
                'new_result' => $normalizedGrade,
                'new_inc_note' => $resolvedNote,
                'raw_grade' => $gradeRaw,
                'message' => $changeStatus === 'new' ? 'New grade' : 'Updated grade',
            ];
        }

        return [
            'summary' => [
                'total_rows' => $totalRows,
                'ready_count' => $readyCount,
                'new_count' => $newCount,
                'updated_count' => $updatedCount,
                'unchanged_count' => $unchangedCount,
                'skipped_blank_count' => $skippedBlankCount,
                'error_count' => count($errors),
                'missing_inc_notes' => $missingIncNotes,
            ],
            'changes' => $changes,
            'unchanged' => $unchanged,
            'skipped_blank' => $skippedBlank,
            'errors' => $errors,
            'rows' => $previewRows,
        ];
    }

    /**
     * @return array{sheet_index: int, sheet_name: string, rows: list<array{source_row: int, cells: list<string>}>}
     */
    private function readSheetRows(string $filePath, int $sheetIndex, ?string $extension): array
    {
        $reader = $this->createReader($filePath, $extension);

        try {
            $reader->open($filePath);
        } catch (Throwable $exception) {
            throw new RuntimeException($this->unreadableFileMessage($exception), 0, $exception);
        }

        try {
            $targetSheet = null;
            $firstNonGuideSheet = null;
            $firstSheet = null;

            foreach ($reader->getSheetIterator() as $sheet) {
                /** @var SheetInterface $sheet */
                if ($firstSheet === null) {
                    $firstSheet = $sheet;
                }

                if ($firstNonGuideSheet === null && ! $this->isGuideSheetName($sheet->getName())) {
                    $firstNonGuideSheet = $sheet;
                }

                if ($sheet->getIndex() === $sheetIndex) {
                    $targetSheet = $sheet;

                    break;
                }
            }

            $selectedSheet = $targetSheet ?? $firstNonGuideSheet ?? $firstSheet;
            if (! $selectedSheet instanceof SheetInterface) {
                return [
                    'sheet_index' => 0,
                    'sheet_name' => 'Sheet 1',
                    'rows' => [],
                ];
            }

            $rows = [];
            $counter = 0;

            foreach ($selectedSheet->getRowIterator() as $rowIndex => $row) {
                $counter++;
                $sourceRow = is_int($rowIndex) && $rowIndex > 0 ? $rowIndex : $counter;
                $rows[] = [
                    'source_row' => $sourceRow,
                    'cells' => $this->extractRowStrings($row),
                ];
            }

            $sheetName = trim($selectedSheet->getName());

            return [
                'sheet_index' => $selectedSheet->getIndex(),
                'sheet_name' => $sheetName !== '' ? $sheetName : 'Sheet '.($selectedSheet->getIndex() + 1),
                'rows' => $rows,
            ];
        } catch (Throwable $exception) {
            throw new RuntimeException($this->unreadableFileMessage($exception), 0, $exception);
        } finally {
            $reader->close();
        }
    }

    private function createReader(string $filePath, ?string $extension = null): ReaderInterface
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Uploaded spreadsheet file could not be read.');
        }

        $ext = strtolower(ltrim(trim((string) $extension), '.'));
        $handle = @fopen($filePath, 'rb');
        $headBytes = is_resource($handle) ? (string) fread($handle, 16) : '';
        if (is_resource($handle)) {
            fclose($handle);
        }

        if ($ext === 'xls' || str_starts_with($headBytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new RuntimeException('Legacy Excel 97–2003 (.xls) files cannot be read directly. Save your workbook as Excel (.xlsx) or CSV (.csv) and upload it again.');
        }

        $isZip = str_starts_with($headBytes, "PK\x03\x04");
        if ($ext === 'xlsx' || ($ext === '' && $isZip)) {
            if (! $isZip) {
                throw new RuntimeException('The uploaded .xlsx file is invalid or corrupted. Save a fresh Excel (.xlsx) or CSV (.csv) copy and upload it again.');
            }

            return new XlsxReader;
        }

        if ($ext === 'csv' || $ext === 'txt' || ($ext === '' && ! str_contains($headBytes, "\x00"))) {
            if (str_contains($headBytes, "\x00") || $isZip) {
                throw new RuntimeException('The uploaded file does not match a valid CSV (.csv) spreadsheet.');
            }

            $options = new CsvOptions;
            $options->FIELD_DELIMITER = $this->detectCsvDelimiter($filePath);

            return new CsvReader($options);
        }

        throw new RuntimeException('Unsupported file type. Upload an Excel (.xlsx) or CSV (.csv) spreadsheet.');
    }

    private function unreadableFileMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();
        if (str_contains($message, '.xls') || str_contains($message, 'Unsupported file type') || str_contains($message, 'invalid or corrupted')) {
            return $message;
        }

        return 'The uploaded file could not be read as a valid Excel (.xlsx) or CSV (.csv) spreadsheet.';
    }

    /**
     * Extract dense row values using cell indices so blank interior cells never shift columns.
     *
     * @return list<string>
     */
    private function extractRowStrings(Row $row): array
    {
        $numCells = $row->getNumCells();
        if ($numCells <= 0) {
            return [];
        }

        $values = [];
        for ($col = 0; $col < $numCells; $col++) {
            $values[] = $this->formatCell($row->getCellAtIndex($col));
        }

        while ($values !== [] && trim((string) end($values)) === '') {
            array_pop($values);
        }

        return $values;
    }

    private function formatCell(?Cell $cell): string
    {
        if (! $cell instanceof Cell || $cell instanceof Cell\EmptyCell) {
            return '';
        }

        if ($cell instanceof Cell\FormulaCell) {
            $computed = $cell->getComputedValue();
            if ($computed !== null && $computed !== '') {
                return $this->scalarToString($computed);
            }

            return $this->stripBom(trim((string) $cell->getValue()));
        }

        return $this->scalarToString($cell->getValue());
    }

    private function scalarToString(null|bool|DateInterval|DateTimeInterface|float|int|string $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value instanceof DateInterval) {
            return $value->format('%H:%I:%S');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return $this->formatNumericGradeCell($value);
        }

        return $this->stripBom((string) $value);
    }

    private function formatNumericGradeCell(int|float $number): string
    {
        if (is_int($number)) {
            return number_format((float) $number, 2, '.', '');
        }

        $formatted = number_format($number, 2, '.', '');
        if (abs((float) $formatted - $number) < 0.0001) {
            return $formatted;
        }

        return (string) $number;
    }

    /**
     * Locate the table header row, scanning past title/course banner rows (up to 25 non-empty rows).
     *
     * @param  list<array{source_row: int, cells: list<string>}>  $rawRows
     * @return array{
     *     offset: int,
     *     source_row: int,
     *     cells: list<string>,
     *     candidates: list<array{source_row: int, label: string}>
     * }
     */
    private function locateHeaderRow(array $rawRows, ?int $headerRowOverride = null): array
    {
        $candidates = [];
        $bestOffset = null;
        $bestScore = -1;
        $firstMultiColOffset = null;
        $firstNonEmptyOffset = null;
        $overrideOffset = null;
        $scannedNonEmpty = 0;

        foreach ($rawRows as $offset => $entry) {
            $cells = $entry['cells'];
            if ($this->isRowEmpty($cells)) {
                continue;
            }

            $scannedNonEmpty++;
            if ($firstNonEmptyOffset === null) {
                $firstNonEmptyOffset = $offset;
            }

            if ($headerRowOverride !== null && (int) $entry['source_row'] === $headerRowOverride) {
                $overrideOffset = $offset;
            }

            $nonEmptyCells = [];
            foreach ($cells as $colIndex => $rawCell) {
                $clean = $this->cleanHeaderText($rawCell);
                if ($clean !== '') {
                    $nonEmptyCells[$colIndex] = $clean;
                }
            }

            if ($nonEmptyCells !== [] && count($candidates) < 10) {
                $snippet = implode(' · ', array_map(
                    static fn (string $text): string => mb_strimwidth($text, 0, 24, '…'),
                    array_slice(array_values($nonEmptyCells), 0, 4),
                ));
                $candidates[] = [
                    'source_row' => (int) $entry['source_row'],
                    'label' => 'Row '.$entry['source_row'].': '.$snippet,
                ];
            }

            if (count($nonEmptyCells) >= 2 && $firstMultiColOffset === null) {
                $firstMultiColOffset = $offset;
            }

            if ($scannedNonEmpty > 25) {
                continue;
            }

            if (count($nonEmptyCells) < 2) {
                continue;
            }

            $mapping = $this->guessColumnMapping($nonEmptyCells);
            $score = 0;
            if (($mapping[self::FieldFinalResult] ?? null) !== null) {
                $score += 3;
            }
            if (($mapping[self::FieldStudentNumber] ?? null) !== null) {
                $score += 3;
            }
            if (($mapping[self::FieldStudentName] ?? null) !== null) {
                $score += 2;
            }
            if (($mapping[self::FieldIncNote] ?? null) !== null) {
                $score += 1;
            }

            if ($score > $bestScore && $score >= 2) {
                $bestScore = $score;
                $bestOffset = $offset;
            }
        }

        $chosenOffset = $overrideOffset
            ?? $bestOffset
            ?? $firstMultiColOffset
            ?? $firstNonEmptyOffset
            ?? 0;

        if (! isset($rawRows[$chosenOffset])) {
            return [
                'offset' => 0,
                'source_row' => 1,
                'cells' => [],
                'candidates' => $candidates,
            ];
        }

        return [
            'offset' => $chosenOffset,
            'source_row' => (int) $rawRows[$chosenOffset]['source_row'],
            'cells' => $rawRows[$chosenOffset]['cells'],
            'candidates' => $candidates,
        ];
    }

    /**
     * Auto-match column indices to canonical grade roster fields using exact then partial aliases.
     *
     * @param  array<int, string>  $headersByCol
     * @return array<string, int|null>
     */
    private function guessColumnMapping(array $headersByCol): array
    {
        $aliasesByField = self::fieldAliases();
        $mapping = array_fill_keys(array_keys($aliasesByField), null);
        $claimed = [];
        $normalizedHeaders = [];

        foreach ($headersByCol as $colIndex => $headerName) {
            $normalizedHeaders[$colIndex] = $this->normalizeAliasKey($headerName);
        }

        foreach ($aliasesByField as $field => $aliases) {
            foreach ($aliases as $alias) {
                $targetAlias = $this->normalizeAliasKey($alias);
                foreach ($normalizedHeaders as $colIndex => $headerNorm) {
                    if (isset($claimed[$colIndex]) || $headerNorm === '') {
                        continue;
                    }

                    if ($headerNorm === $targetAlias) {
                        $mapping[$field] = $colIndex;
                        $claimed[$colIndex] = true;

                        break 2;
                    }
                }
            }
        }

        foreach ($aliasesByField as $field => $aliases) {
            if ($mapping[$field] !== null) {
                continue;
            }

            if ($field === self::FieldStudentNumber) {
                foreach ($normalizedHeaders as $colIndex => $headerNorm) {
                    if (isset($claimed[$colIndex]) || $headerNorm === '') {
                        continue;
                    }

                    if (preg_match('/\b(learner|student|stud|pupil)\b.*\b(id|no|num|number|code|ref)\b/', $headerNorm) === 1) {
                        $mapping[$field] = $colIndex;
                        $claimed[$colIndex] = true;

                        break;
                    }
                }

                if ($mapping[$field] !== null) {
                    continue;
                }
            }

            foreach ($aliases as $alias) {
                $targetAlias = $this->normalizeAliasKey($alias);
                if (mb_strlen($targetAlias) < 4) {
                    continue;
                }

                foreach ($normalizedHeaders as $colIndex => $headerNorm) {
                    if (isset($claimed[$colIndex]) || $headerNorm === '') {
                        continue;
                    }

                    if (
                        $field === self::FieldStudentName
                        && preg_match('/\b(id|no|num|number|code|lrn|sn|ref)\b/', $headerNorm) === 1
                    ) {
                        continue;
                    }

                    if (str_contains($headerNorm, $targetAlias)) {
                        $mapping[$field] = $colIndex;
                        $claimed[$colIndex] = true;

                        break 2;
                    }
                }
            }
        }

        return $mapping;
    }

    /**
     * @param  array<string, int|string|null>  $columnMap
     * @return array<string, int|null>
     */
    private function normalizeColumnMap(array $columnMap): array
    {
        $normalized = [];
        foreach (array_keys(self::canonicalFieldLabels()) as $field) {
            $normalized[$field] = self::parseMappedIndex($columnMap[$field] ?? null);
        }

        return $normalized;
    }

    private static function parseMappedIndex(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'ignore' || $value === 'none') {
            return null;
        }

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Build unambiguous vs ambiguous normalized student name lookup tables from current draft rows.
     *
     * @param  list<array<string, mixed>>  $currentDraftRows
     * @return array{exact: array<string, list<int>>, loose: array<string, list<int>>}
     */
    private function buildStudentNameLookup(array $currentDraftRows): array
    {
        $exact = [];
        $loose = [];

        foreach ($currentDraftRows as $index => $row) {
            $variants = $this->studentNameVariantsForRow($row);

            foreach ($variants['exact'] as $key) {
                if (! in_array($index, $exact[$key] ?? [], true)) {
                    $exact[$key][] = $index;
                }
            }

            foreach ($variants['loose'] as $key) {
                if (! in_array($index, $loose[$key] ?? [], true)) {
                    $loose[$key][] = $index;
                }
            }
        }

        return [
            'exact' => $exact,
            'loose' => $loose,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{exact: list<string>, loose: list<string>}
     */
    private function studentNameVariantsForRow(array $row): array
    {
        $legalName = trim((string) ($row['legal_name'] ?? ''));
        $first = trim((string) ($row['first_name'] ?? ''));
        $middle = trim((string) ($row['middle_name'] ?? ''));
        $last = trim((string) ($row['last_name'] ?? ''));

        if ($last === '' && $first === '' && str_contains($legalName, ',')) {
            [$rawLast, $rawGiven] = array_pad(explode(',', $legalName, 2), 2, '');
            $last = trim($rawLast);
            $givenParts = preg_split('/\s+/', trim($rawGiven)) ?: [];
            if (count($givenParts) > 1) {
                $middle = (string) array_pop($givenParts);
                $first = implode(' ', $givenParts);
            } else {
                $first = trim($rawGiven);
            }
        }

        $exact = [];
        $loose = [];

        $addExact = static function (string $value) use (&$exact): void {
            if ($value !== '' && ! in_array($value, $exact, true)) {
                $exact[] = $value;
            }
        };
        $addLoose = static function (string $value) use (&$loose): void {
            if ($value !== '' && ! in_array($value, $loose, true)) {
                $loose[] = $value;
            }
        };

        $normLegal = $this->normalizeNameString($legalName);
        $addExact($normLegal);

        if ($last !== '' && $first !== '') {
            $given = trim($first.' '.$middle);
            $middleInitial = $middle !== '' ? mb_substr($middle, 0, 1) : '';
            $firstWord = explode(' ', $first)[0] ?? $first;

            $addExact($this->normalizeNameString("{$last} {$given}"));
            $addExact($this->normalizeNameString("{$given} {$last}"));
            $addExact($this->normalizeNameString("{$last}, {$given}"));

            if ($middleInitial !== '') {
                $addExact($this->normalizeNameString("{$last} {$first} {$middleInitial}"));
                $addExact($this->normalizeNameString("{$first} {$middleInitial} {$last}"));
                $addExact($this->normalizeNameString("{$last}, {$first} {$middleInitial}"));
            }

            $addLoose($this->normalizeNameString("{$last} {$first}"));
            $addLoose($this->normalizeNameString("{$first} {$last}"));
            $addLoose($this->normalizeNameString("{$last}, {$first}"));
            $addLoose($this->normalizeNameString("{$last} {$firstWord}"));
            $addLoose($this->normalizeNameString("{$firstWord} {$last}"));
        } elseif ($normLegal !== '') {
            $addLoose($normLegal);
        }

        return [
            'exact' => $exact,
            'loose' => $loose,
        ];
    }

    /**
     * @param  array{exact: array<string, list<int>>, loose: array<string, list<int>>}  $nameLookup
     * @return array{status: 'matched'|'ambiguous'|'not_found', index: ?int}
     */
    private function resolveStudentRowByName(string $rawName, array $nameLookup): array
    {
        $candidates = [$this->normalizeNameString($rawName)];

        if (str_contains($rawName, ',')) {
            [$left, $right] = array_pad(explode(',', $rawName, 2), 2, '');
            $flipped = $this->normalizeNameString(trim($right).' '.trim($left));
            if ($flipped !== '' && ! in_array($flipped, $candidates, true)) {
                $candidates[] = $flipped;
            }
            $spaceComma = $this->normalizeNameString(trim($left).' '.trim($right));
            if ($spaceComma !== '' && ! in_array($spaceComma, $candidates, true)) {
                $candidates[] = $spaceComma;
            }
        }

        foreach (['exact', 'loose'] as $tier) {
            foreach ($candidates as $key) {
                if ($key === '' || ! isset($nameLookup[$tier][$key])) {
                    continue;
                }

                $matches = $nameLookup[$tier][$key];
                if (count($matches) === 1) {
                    return ['status' => 'matched', 'index' => $matches[0]];
                }

                return ['status' => 'ambiguous', 'index' => null];
            }
        }

        return ['status' => 'not_found', 'index' => null];
    }

    private function normalizeNameString(string $value): string
    {
        $ascii = Str::ascii($this->stripInvisibleChars($value));
        $lower = mb_strtolower($ascii);
        $cleaned = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? $lower;

        return trim($cleaned);
    }

    private function normalizeAliasKey(string $text): string
    {
        $cleaned = mb_strtolower($this->cleanHeaderText($text));
        $cleaned = str_replace('#', ' number ', $cleaned);
        $cleaned = preg_replace('/[^a-z0-9]+/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    private function cleanHeaderText(string $text): string
    {
        $cleaned = $this->stripInvisibleChars($text);
        $cleaned = preg_replace('/\s+/', ' ', trim($cleaned)) ?? trim($cleaned);

        return trim($cleaned, " \t\n\r\0\x0B*");
    }

    private function isGuideSheetName(string $sheetName): bool
    {
        $norm = $this->normalizeAliasKey($sheetName);

        return in_array($norm, [
            'valid grades',
            'reference codes',
            'reference',
            'instructions',
            'legend',
            'grade scale',
        ], true);
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        $num = $index;
        while ($num >= 0) {
            $letter = chr(($num % 26) + 65).$letter;
            $num = intdiv($num, 26) - 1;
        }

        return $letter;
    }

    /**
     * @param  list<string>  $cells
     */
    private function isRowEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function detectCsvDelimiter(string $filePath): string
    {
        $handle = @fopen($filePath, 'rb');
        if (! is_resource($handle)) {
            return ',';
        }

        $sampleText = '';
        $nonEmptyLines = 0;

        try {
            while (! feof($handle) && $nonEmptyLines < 5) {
                $line = fgets($handle, 4096);
                if ($line === false) {
                    break;
                }
                $cleanLine = trim($this->stripBom($line));
                if ($cleanLine === '') {
                    continue;
                }
                $sampleText .= $cleanLine."\n";
                $nonEmptyLines++;
            }
        } finally {
            fclose($handle);
        }

        $counts = [
            ',' => substr_count($sampleText, ','),
            ';' => substr_count($sampleText, ';'),
            "\t" => substr_count($sampleText, "\t"),
        ];
        arsort($counts);
        $top = array_key_first($counts);

        return ($top !== null && $counts[$top] > 0) ? $top : ',';
    }

    private function normalizeCellText(string $value): string
    {
        $clean = trim($this->stripInvisibleChars($value));
        if (str_starts_with($clean, "'") && preg_match("/^'[=+\\-@]/", $clean) === 1) {
            return substr($clean, 1);
        }

        return $clean;
    }

    private function stripInvisibleChars(string $value): string
    {
        $clean = $this->stripBom($value);

        return preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $clean) ?? $clean;
    }

    private function stripBom(string $value): string
    {
        return str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;
    }

    private function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'{$value}" : $value;
    }
}
