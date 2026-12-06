<?php

namespace App\Actions\StudentProfiles;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\AcademicSetup\CurriculumSpreadsheetExportService;
use App\Actions\AcademicSetup\CurriculumSpreadsheetParser;
use App\Models\AcademicDecision;
use App\Models\AcademicYear;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use DateInterval;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\SheetInterface;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CohortGradeMatrixService
{
    public const SheetMatrix = 'Grade Matrix';

    public const SheetLegend = 'Instructions & Legend';

    public const SheetInstructions = 'Instructions';

    public function __construct(
        private readonly RecordPriorAcademicCredits $priorCredits,
        private readonly ?IrregularStudentReasons $irregularReasons = null,
    ) {}

    /**
     * Return chronological (Year Level · Term) blocks present in the selected curriculum.
     * Powers both Stage 1 "Prior Terms Completed" quick-credit dropdown and Stage 2B Grade Matrix selector.
     *
     * @return list<array{
     *     key: string,
     *     year_level: int,
     *     term_type: string,
     *     term_label: string,
     *     label: string,
     *     subject_count: int,
     *     cumulative_subject_count: int,
     *     total_units: float,
     *     cumulative_units: float
     * }>
     */
    public function availableTermsForCurriculum(int $curriculumVersionId): array
    {
        $entries = CurriculumEntry::query()
            ->with('courseSpecification')
            ->where('curriculum_version_id', $curriculumVersionId)
            ->orderBy('year_level')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->filter(fn (CurriculumEntry $entry): bool => $entry->courseSpecification instanceof CourseSpecification
                && $entry->courseSpecification->state !== CourseSpecification::StateDraft
                && CurriculumEntry::parseYearLevelNumber($entry->year_level) > 0);

        $grouped = [];
        foreach ($entries as $entry) {
            $yearLevel = CurriculumEntry::parseYearLevelNumber($entry->year_level);
            $termType = (string) ($entry->term_type ?: Term::TypeFirstSemester);
            $termOrder = $this->termTypeOrder($termType);
            $key = $yearLevel.'|'.$termType;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'key' => $key,
                    'year_level' => $yearLevel,
                    'term_type' => $termType,
                    'term_order' => $termOrder,
                    'term_label' => $this->friendlyTermLabel($termType, $entry->term_label),
                    'spec_ids' => [],
                    'units' => 0.0,
                ];
            }

            $specId = (int) $entry->course_specification_id;
            if (! isset($grouped[$key]['spec_ids'][$specId])) {
                $grouped[$key]['spec_ids'][$specId] = true;
                $grouped[$key]['units'] += (float) ($entry->courseSpecification?->credit_units ?? 0);
            }
        }

        uasort($grouped, static fn (array $a, array $b): int => [$a['year_level'], $a['term_order']] <=> [$b['year_level'], $b['term_order']]);

        $result = [];
        $cumulativeSpecs = [];
        $cumulativeUnits = 0.0;

        foreach ($grouped as $item) {
            foreach (array_keys($item['spec_ids']) as $specId) {
                if (! isset($cumulativeSpecs[$specId])) {
                    $cumulativeSpecs[$specId] = true;
                }
            }
            $cumulativeUnits += $item['units'];

            $result[] = [
                'key' => $item['key'],
                'year_level' => $item['year_level'],
                'term_type' => $item['term_type'],
                'term_label' => $item['term_label'],
                'label' => "Year {$item['year_level']} · {$item['term_label']}",
                'subject_count' => count($item['spec_ids']),
                'cumulative_subject_count' => count($cumulativeSpecs),
                'total_units' => round($item['units'], 2),
                'cumulative_units' => round($cumulativeUnits, 2),
            ];
        }

        return $result;
    }

    /**
     * Build the query for non-archived students in a cohort (Program + Curriculum + optional Entry AY + optional Section).
     *
     * @return Builder<StudentProfile>
     */
    public function cohortStudentsQuery(
        int $programId,
        int $curriculumVersionId,
        ?int $entryAcademicYearId = null,
        ?int $studentSectionId = null,
    ): Builder {
        return StudentProfile::query()
            ->active()
            ->where('program_id', $programId)
            ->where('curriculum_version_id', $curriculumVersionId)
            ->when($entryAcademicYearId !== null, function (Builder $query) use ($entryAcademicYearId): void {
                $query->where(function (Builder $scoped) use ($entryAcademicYearId): void {
                    $scoped->where('entry_academic_year_id', $entryAcademicYearId)
                        ->orWhereHas('entryTerm', fn (Builder $termQuery): Builder => $termQuery->where('academic_year_id', $entryAcademicYearId));
                });
            })
            ->when($studentSectionId !== null, function (Builder $query) use ($studentSectionId): void {
                $query->whereHas('enrollments', fn (Builder $enrollments): Builder => $enrollments
                    ->whereIn('canonical_outcome', [
                        Enrollment::OutcomeOfficiallyEnrolled,
                        Enrollment::OutcomeInProgress,
                    ])
                    ->where('student_section_id', $studentSectionId));
            })
            ->orderBy('student_number')
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    /**
     * Derive the historical Academic Year label (e.g. `AY 2023-2024`) for a given year level from an Entry Academic Year.
     */
    public function deriveAcademicYearLabel(?AcademicYear $entryAcademicYear, int $yearLevel): ?string
    {
        if (! $entryAcademicYear instanceof AcademicYear) {
            return null;
        }

        $startYear = CurriculumVersion::extractAcademicYearStart($entryAcademicYear);
        if ($startYear === null) {
            return filled($entryAcademicYear->label) ? trim((string) $entryAcademicYear->label) : null;
        }

        $offsetStart = $startYear + max(0, $yearLevel - 1);
        $offsetEnd = $offsetStart + 1;

        return "AY {$offsetStart}-{$offsetEnd}";
    }

    /**
     * Build a safe <=31-character Excel tab name for a (Year Level, Term Type) block (e.g. `Y1 1st Sem`).
     */
    public function sheetNameForPeriod(int $yearLevel, string $termType): string
    {
        $suffix = match ($termType) {
            Term::TypeFirstSemester => '1st Sem',
            Term::TypeSecondSemester => '2nd Sem',
            Term::TypeSpecialTerm => 'Summer',
            default => 'Term',
        };

        return mb_substr("Y{$yearLevel} {$suffix}", 0, 31);
    }

    /**
     * Export a unified multi-tab Cohort Grade Workbook `.xlsx` containing one sheet per selected
     * `(Year Level · Term)` period plus an `Instructions` sheet.
     *
     * @param  list<array{year_level: int, term_type: string, term_label?: string}>  $periods
     */
    public function exportWorkbook(
        Program $program,
        CurriculumVersion $curriculum,
        array $periods,
        ?AcademicYear $entryAcademicYear = null,
        ?int $studentSectionId = null,
    ): string {
        if ($periods === []) {
            throw new InvalidArgumentException('Select at least one prior Year & Term period before exporting a grade workbook.');
        }

        $students = $this->cohortStudentsQuery(
            programId: $program->id,
            curriculumVersionId: $curriculum->id,
            entryAcademicYearId: $entryAcademicYear?->id,
            studentSectionId: $studentSectionId,
        )
            ->with(['user', 'entryAcademicYear', 'entryTerm.academicYear'])
            ->get();

        $studentIds = $students->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $indexedCredits = $this->loadPeriodIndexedCredits($studentIds);
        $studentWorkbookData = $this->sortAndAnnotateStudentsForWorkbook($students, $indexedCredits);
        $students = $studentWorkbookData['students'];
        $studentMetaById = $studentWorkbookData['meta'];

        $allEntries = CurriculumEntry::query()
            ->with(['courseSpecification.course'])
            ->where('curriculum_version_id', $curriculum->id)
            ->orderBy('year_level')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->filter(fn (CurriculumEntry $entry): bool => $entry->courseSpecification instanceof CourseSpecification
                && $entry->courseSpecification->state !== CourseSpecification::StateDraft);

        $entriesByPeriod = [];
        $specById = [];
        foreach ($allEntries as $entry) {
            $spec = $entry->courseSpecification;
            if ($spec instanceof CourseSpecification) {
                $specById[(int) $spec->id] = $spec;
            }
            $entryYear = CurriculumEntry::parseYearLevelNumber($entry->year_level);
            if ($entryYear > 0) {
                $pKey = $entryYear.'|'.(string) ($entry->term_type ?: Term::TypeFirstSemester);
                $entriesByPeriod[$pKey][] = $entry;
            }
        }

        $firstPeriod = $periods[0];
        $lastPeriod = $periods[count($periods) - 1];
        $rangeSlug = count($periods) === 1
            ? Str::slug("y{$firstPeriod['year_level']}-".$this->friendlyTermLabel($firstPeriod['term_type']))
            : Str::slug("y{$firstPeriod['year_level']}-".$this->friendlyTermLabel($firstPeriod['term_type'])."-to-y{$lastPeriod['year_level']}-".$this->friendlyTermLabel($lastPeriod['term_type']));
        $filename = Str::slug((string) $program->code.'-'.(string) $curriculum->version_code.'-'.$rangeSlug.'-grade-workbook').'.xlsx';
        $path = $this->prepareExportPath($filename);

        $writer = new XlsxWriter;
        $writer->openToFile($path);

        try {
            $isFirstSheet = true;
            $usedSheetNames = [];

            foreach ($periods as $period) {
                $yearLevel = (int) $period['year_level'];
                $termType = (string) $period['term_type'];
                $periodKey = $yearLevel.'|'.$termType;
                $friendlyTerm = $this->friendlyTermLabel($termType, $period['term_label'] ?? null);

                $baseName = $this->sheetNameForPeriod($yearLevel, $termType);
                $sheetName = $baseName;
                $suffix = 2;
                while (isset($usedSheetNames[$sheetName])) {
                    $sheetName = mb_substr($baseName, 0, 28)." ({$suffix})";
                    $suffix++;
                }
                $usedSheetNames[$sheetName] = true;

                /** @var list<CurriculumEntry> $termEntries */
                $termEntries = $entriesByPeriod[$periodKey] ?? [];
                $columnSpecs = [];
                $seenSpecIds = [];

                foreach ($termEntries as $entry) {
                    $spec = $entry->courseSpecification;
                    if (! $spec instanceof CourseSpecification || isset($seenSpecIds[(int) $spec->id])) {
                        continue;
                    }
                    $seenSpecIds[(int) $spec->id] = true;
                    $columnSpecs[] = $spec;
                }

                // Also include any extra subjects that students in this cohort took/retook in this period.
                foreach ($studentIds as $sid) {
                    foreach ($indexedCredits['by_period'][$sid] ?? [] as $specId => $periodCredits) {
                        if (! isset($periodCredits[$periodKey]) || isset($seenSpecIds[(int) $specId])) {
                            continue;
                        }
                        $extraSpec = $periodCredits[$periodKey]->courseSpecification ?? ($specById[(int) $specId] ?? null);
                        if ($extraSpec instanceof CourseSpecification && $extraSpec->state !== CourseSpecification::StateDraft) {
                            $seenSpecIds[(int) $specId] = true;
                            $columnSpecs[] = $extraSpec;
                        }
                    }
                }

                $derivedAyLabel = $this->deriveAcademicYearLabel($entryAcademicYear, $yearLevel);

                $sheetRows = [
                    ['Period', "Year {$yearLevel} · {$friendlyTerm}", 'Academic Year', self::neutralize($derivedAyLabel ?? '')],
                    ['Program / Curriculum', self::neutralize("{$program->code} · {$curriculum->version_code}"), 'Period Key (do not edit)', $periodKey],
                    ['', '', '', ''],
                ];

                $headers = ['Student Number', 'Student Name', 'Status', 'Prior History / Notes'];
                foreach ($columnSpecs as $spec) {
                    $code = (string) ($spec->course?->code ?? 'SUBJ-'.$spec->id);
                    $title = (string) ($spec->title ?? '');
                    $headers[] = self::neutralize($title !== '' ? "{$code} — {$title}" : $code);
                }
                $sheetRows[] = $headers;

                foreach ($students as $student) {
                    $fullName = collect([$student->last_name.',', $student->first_name, $student->middle_name])
                        ->filter()
                        ->implode(' ');
                    $fullName = trim($fullName, ', ');
                    $studentMeta = $studentMetaById[(int) $student->id] ?? [
                        'status_display' => (string) ($student->academic_standing ?: StudentProfile::StandingRegular),
                        'prior_history_notes' => '',
                    ];

                    $row = [
                        self::neutralize((string) $student->student_number),
                        self::neutralize($fullName),
                        self::neutralize($studentMeta['status_display']),
                        self::neutralize($studentMeta['prior_history_notes']),
                    ];

                    foreach ($columnSpecs as $spec) {
                        $existing = $this->matchCreditForCellExport($indexedCredits, (int) $student->id, (int) $spec->id, $periodKey);
                        $row[] = $existing instanceof PriorAcademicCredit
                            ? self::neutralize($existing->effectiveResultCode())
                            : '';
                    }

                    $sheetRows[] = $row;
                }

                $sheet = $isFirstSheet
                    ? $writer->getCurrentSheet()
                    : $writer->addNewSheetAndMakeItCurrent();
                $isFirstSheet = false;

                $sheet->setName($sheetName);
                foreach ($sheetRows as $values) {
                    $writer->addRow(Row::fromValues($values));
                }
            }

            $instructionsSheet = $writer->addNewSheetAndMakeItCurrent();
            $instructionsSheet->setName(self::SheetInstructions);
            foreach ($this->buildWorkbookLegendRows($program, $curriculum, $periods, $entryAcademicYear) as $values) {
                $writer->addRow(Row::fromValues($values));
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    /**
     * Export a pre-filled single-term Wide Cohort Grade Matrix `.xlsx` workbook for the chosen Program, Curriculum, and Prior Year/Term.
     */
    public function exportMatrix(
        Program $program,
        CurriculumVersion $curriculum,
        int $yearLevel,
        string $termType,
        ?int $entryAcademicYearId = null,
        ?int $studentSectionId = null,
    ): string {
        $entries = $this->curriculumEntriesForTerm($curriculum->id, $yearLevel, $termType);

        $students = $this->cohortStudentsQuery($program->id, $curriculum->id, $entryAcademicYearId, $studentSectionId)
            ->with(['user'])
            ->get();

        $specIds = $entries->pluck('course_specification_id')->unique()->values()->all();
        $studentIds = $students->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $targetPeriodKey = $yearLevel.'|'.$termType;
        $indexedCredits = $this->loadPeriodIndexedCredits($studentIds, $specIds);

        $termSlug = Str::slug("y{$yearLevel}-".$this->friendlyTermLabel($termType));
        $filename = Str::slug((string) $program->code.'-'.(string) $curriculum->version_code.'-'.$termSlug.'-grade-matrix').'.xlsx';
        $path = $this->prepareExportPath($filename);

        $headers = [
            'Student Number',
            'Student Name',
            'Status',
        ];
        foreach ($entries as $entry) {
            $code = (string) ($entry->courseSpecification?->course?->code ?? 'SUBJ-'.$entry->course_specification_id);
            $title = (string) ($entry->courseSpecification?->title ?? '');
            $headers[] = self::neutralize($title !== '' ? "{$code} — {$title}" : $code);
        }

        $matrixRows = [$headers];

        foreach ($students as $student) {
            $fullName = collect([$student->last_name.',', $student->first_name, $student->middle_name])
                ->filter()
                ->implode(' ');
            $fullName = trim($fullName, ', ');

            $row = [
                self::neutralize((string) $student->student_number),
                self::neutralize($fullName),
                self::neutralize((string) ($student->academic_standing ?: StudentProfile::StandingRegular)),
            ];

            foreach ($entries as $entry) {
                $existing = $this->matchCreditForCellExport(
                    $indexedCredits,
                    (int) $student->id,
                    (int) $entry->course_specification_id,
                    $targetPeriodKey,
                );
                $row[] = $existing instanceof PriorAcademicCredit
                    ? self::neutralize($existing->effectiveResultCode())
                    : '';
            }

            $matrixRows[] = $row;
        }

        $legendRows = $this->buildLegendRows($program, $curriculum, $yearLevel, $termType, $entries);

        $writer = new XlsxWriter;
        $writer->openToFile($path);

        try {
            $writer->getCurrentSheet()->setName(self::SheetMatrix);
            foreach ($matrixRows as $values) {
                $writer->addRow(Row::fromValues($values));
            }

            $legendSheet = $writer->addNewSheetAndMakeItCurrent();
            $legendSheet->setName(self::SheetLegend);
            foreach ($legendRows as $values) {
                $writer->addRow(Row::fromValues($values));
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    /**
     * Parse an uploaded Cohort Grade Workbook or single-sheet Matrix (`.xlsx` or `.csv`) and compute an exact dry-run diff
     * (`CREDIT -> 1.75`, new `5.00` / `INC` / `DRP` / `TC`, unchanged cells, and invalid cell errors).
     *
     * @return array{
     *     summary: array{
     *         sheets_scanned: int,
     *         students_scanned: int,
     *         students_with_changes: int,
     *         matched_subject_columns: int,
     *         unmatched_subject_columns: list<string>,
     *         changes_total: int,
     *         upgrades_count: int,
     *         new_credits_count: int,
     *         unchanged_count: int,
     *         error_count: int
     *     },
     *     sheets: list<array{
     *         name: string,
     *         period_label: string,
     *         changes_count: int,
     *         upgrades_count: int,
     *         new_credits_count: int,
     *         deficiencies_count: int,
     *         tc_count: int,
     *         errors_count: int,
     *         missing_header: bool
     *     }>,
     *     changes: list<array<string, mixed>>,
     *     errors: list<array<string, mixed>>
     * }
     */
    public function previewMatrix(
        string $path,
        Program $program,
        CurriculumVersion $curriculum,
        int $yearLevel,
        string $termType,
        ?string $extension = null,
        ?string $academicYearLabel = null,
        ?string $sourceSchool = null,
        ?AcademicYear $entryAcademicYear = null,
    ): array {
        $sheets = $this->readGradeWorkbookSheets($path, $extension);

        if ($sheets === []) {
            return $this->emptyPreviewWithError(
                'The uploaded Grade Matrix file is empty.',
                sheetName: '',
            );
        }

        // Load all curriculum entries once for subject matching across all tabs.
        $allCurriculumEntries = CurriculumEntry::query()
            ->with(['courseSpecification.course'])
            ->where('curriculum_version_id', $curriculum->id)
            ->orderBy('year_level')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->filter(fn (CurriculumEntry $entry): bool => $entry->courseSpecification instanceof CourseSpecification
                && $entry->courseSpecification->state !== CourseSpecification::StateDraft)
            ->values();

        // Parse each sheet's period, header, subject columns, and student rows.
        $parsedSheets = [];
        $allStudentNumberKeys = [];
        $allMatchedSpecIds = [];

        foreach ($sheets as $sheet) {
            $sheetName = $sheet['name'];
            $rawRows = $sheet['rows'];

            $headerOffset = null;
            $studentNumberCol = null;

            foreach ($rawRows as $offset => $entry) {
                foreach ($entry['cells'] as $colIndex => $cellText) {
                    $norm = $this->normalizeHeaderKey($cellText);
                    if (in_array($norm, ['student number', 'student no', 'student id', 'id number'], true)) {
                        $headerOffset = $offset;
                        $studentNumberCol = (int) $colIndex;
                        break 2;
                    }
                }
            }

            if ($headerOffset === null || $studentNumberCol === null) {
                $parsedSheets[] = [
                    'name' => $sheetName,
                    'missing_header' => true,
                    'rows' => $rawRows,
                ];

                continue;
            }

            $meta = $this->extractSheetPeriodMetadata(
                metaRows: array_slice($rawRows, 0, $headerOffset),
                sheetName: $sheetName,
                fallbackYearLevel: $yearLevel,
                fallbackTermType: $termType,
            );

            $sheetYearLevel = $meta['year_level'];
            $sheetTermType = $meta['term_type'];

            /** @var array<string, CurriculumEntry> $entryByMatchCode */
            $entryByMatchCode = [];
            foreach ($allCurriculumEntries as $entry) {
                $courseCode = (string) ($entry->courseSpecification?->course?->code ?? '');
                if ($courseCode === '') {
                    continue;
                }
                $matchKey = CurriculumSpreadsheetParser::normalizeMatchCode($courseCode);
                $isTargetPeriod = CurriculumEntry::parseYearLevelNumber($entry->year_level) === $sheetYearLevel
                    && (string) $entry->term_type === $sheetTermType;

                if ($isTargetPeriod || ! isset($entryByMatchCode[$matchKey])) {
                    $entryByMatchCode[$matchKey] = $entry;
                }
            }

            $headerCells = $rawRows[$headerOffset]['cells'];
            $metadataCols = [
                'student number',
                'student no',
                'student id',
                'id number',
                'student name',
                'name',
                'full name',
                'status',
                'standing',
                'academic standing',
                'prior history notes',
                'prior history',
                'prior notes',
                'history notes',
            ];

            /** @var array<int, array{header: string, entry: CurriculumEntry, course_code: string, title: string}> $subjectColumns */
            $subjectColumns = [];
            $unmatchedSubjectColumns = [];

            foreach ($headerCells as $colIndex => $rawHeader) {
                $headerText = trim($rawHeader);
                if ($headerText === '' || (int) $colIndex === $studentNumberCol) {
                    continue;
                }

                $normHeader = $this->normalizeHeaderKey($headerText);
                if (in_array($normHeader, $metadataCols, true)) {
                    continue;
                }

                $extractedCode = $this->extractCourseCodeFromHeader($headerText);
                $matchKey = CurriculumSpreadsheetParser::normalizeMatchCode($extractedCode);
                $entry = $entryByMatchCode[$matchKey] ?? null;

                if ($entry instanceof CurriculumEntry) {
                    $subjectColumns[(int) $colIndex] = [
                        'header' => $headerText,
                        'entry' => $entry,
                        'course_code' => (string) ($entry->courseSpecification?->course?->code ?? $extractedCode),
                        'title' => (string) ($entry->courseSpecification?->title ?? ''),
                    ];
                    $allMatchedSpecIds[(int) $entry->course_specification_id] = true;
                } else {
                    $unmatchedSubjectColumns[] = $headerText;
                }
            }

            $dataRows = array_slice($rawRows, $headerOffset + 1);
            foreach ($dataRows as $rowEntry) {
                $numKey = strtoupper(trim((string) ($rowEntry['cells'][$studentNumberCol] ?? '')));
                if ($numKey !== '') {
                    $allStudentNumberKeys[$numKey] = true;
                }
            }

            $parsedSheets[] = [
                'name' => $sheetName,
                'missing_header' => false,
                'year_level' => $sheetYearLevel,
                'term_type' => $sheetTermType,
                'sheet_ay_label' => $meta['academic_year_label'],
                'student_number_col' => $studentNumberCol,
                'subject_columns' => $subjectColumns,
                'unmatched_subject_columns' => $unmatchedSubjectColumns,
                'data_rows' => $dataRows,
            ];
        }

        // If every sheet lacked a Student Number header, fail fast with a clear error.
        $hasAnyValidSheet = collect($parsedSheets)->contains(fn (array $s): bool => empty($s['missing_header']));
        if (! $hasAnyValidSheet) {
            return $this->emptyPreviewWithError(
                'Could not find a "Student Number" column header. Download a fresh Cohort Grade Workbook template and try again.',
                sheetName: (string) ($parsedSheets[0]['name'] ?? ''),
            );
        }

        // Load active StudentProfiles with their program (for explicit cross-program rejection).
        /** @var array<string, StudentProfile> $profilesByNumber */
        $profilesByNumber = [];
        if ($allStudentNumberKeys !== []) {
            StudentProfile::query()
                ->active()
                ->with(['program:id,code,name'])
                ->get(['id', 'student_number', 'first_name', 'middle_name', 'last_name', 'program_id', 'curriculum_version_id', 'academic_standing'])
                ->each(function (StudentProfile $profile) use (&$profilesByNumber, $allStudentNumberKeys): void {
                    $numKey = strtoupper(trim((string) $profile->student_number));
                    if ($numKey !== '' && isset($allStudentNumberKeys[$numKey])) {
                        $profilesByNumber[$numKey] = $profile;
                    }
                });
        }

        $involvedSameProgramProfileIds = [];
        foreach ($profilesByNumber as $profile) {
            if ((int) $profile->program_id === (int) $program->id) {
                $involvedSameProgramProfileIds[] = (int) $profile->id;
            }
        }
        $involvedSameProgramProfileIds = array_values(array_unique($involvedSameProgramProfileIds));
        $matchedSpecIds = array_keys($allMatchedSpecIds);

        $indexedCredits = $this->loadPeriodIndexedCredits($involvedSameProgramProfileIds, $matchedSpecIds);
        $activeEnrollmentCollisions = $this->priorCredits->activeEnrollmentCollisionsByProfileAndCourse(
            studentProfileIds: $involvedSameProgramProfileIds,
            courseSpecificationIds: $matchedSpecIds,
        );

        $changes = [];
        $errors = [];
        $sheetSummaries = [];
        $scannedStudentKeys = [];
        $studentsWithChanges = [];
        $matchedColumnsTotal = 0;
        $unmatchedColumnsAll = [];
        $upgradesCount = 0;
        $newCreditsCount = 0;
        $unchangedCount = 0;
        $sheetsScanned = 0;

        $uiAyOverride = filled($academicYearLabel) ? trim((string) $academicYearLabel) : null;
        $resolvedSourceSchool = filled($sourceSchool) ? trim((string) $sourceSchool) : null;

        foreach ($parsedSheets as $sheet) {
            $sheetName = (string) $sheet['name'];
            if (! empty($sheet['missing_header'])) {
                $errors[] = [
                    'sheet_name' => $sheetName,
                    'source_row' => 1,
                    'student_number' => '',
                    'subject_code' => '',
                    'raw_value' => '',
                    'message' => "Sheet \"{$sheetName}\" is missing a \"Student Number\" header and was skipped.",
                ];
                $sheetSummaries[] = [
                    'name' => $sheetName,
                    'period_label' => $sheetName,
                    'changes_count' => 0,
                    'upgrades_count' => 0,
                    'new_credits_count' => 0,
                    'deficiencies_count' => 0,
                    'tc_count' => 0,
                    'errors_count' => 1,
                    'missing_header' => true,
                ];

                continue;
            }

            $sheetsScanned++;
            $sheetYearLevel = (int) $sheet['year_level'];
            $sheetTermType = (string) $sheet['term_type'];
            $periodKey = $sheetYearLevel.'|'.$sheetTermType;
            $defaultTermLabel = $this->friendlyTermLabel($sheetTermType);
            $periodLabel = "Year {$sheetYearLevel} · {$defaultTermLabel}";
            $sheetChangesCount = 0;
            $sheetUpgradesCount = 0;
            $sheetNewCreditsCount = 0;
            $sheetDeficienciesCount = 0;
            $sheetTcCount = 0;
            $sheetErrorsCount = 0;

            // Priority: sheet metadata Academic Year > explicit UI override > auto-derived from Entry AY.
            $resolvedSheetAy = filled($sheet['sheet_ay_label'])
                ? trim((string) $sheet['sheet_ay_label'])
                : ($uiAyOverride ?? $this->deriveAcademicYearLabel($entryAcademicYear, $sheetYearLevel));

            $studentNumberCol = (int) $sheet['student_number_col'];
            /** @var array<int, array{header: string, entry: CurriculumEntry, course_code: string, title: string}> $subjectColumns */
            $subjectColumns = $sheet['subject_columns'];
            $matchedColumnsTotal += count($subjectColumns);
            foreach ($sheet['unmatched_subject_columns'] as $unmatchedCol) {
                $unmatchedColumnsAll[] = $sheetsScanned > 1 || count($parsedSheets) > 1
                    ? "{$sheetName}: {$unmatchedCol}"
                    : $unmatchedCol;
            }

            foreach ($sheet['data_rows'] as $rowEntry) {
                $sourceRow = (int) $rowEntry['source_row'];
                $cells = $rowEntry['cells'];
                $studentNumber = trim((string) ($cells[$studentNumberCol] ?? ''));
                if ($studentNumber === '') {
                    continue;
                }

                $studentNumberKey = strtoupper($studentNumber);
                $scannedStudentKeys[$studentNumberKey] = true;
                $profile = $profilesByNumber[$studentNumberKey] ?? null;

                if (! $profile instanceof StudentProfile) {
                    $errors[] = [
                        'sheet_name' => $sheetName,
                        'source_row' => $sourceRow,
                        'student_number' => $studentNumber,
                        'subject_code' => '',
                        'raw_value' => $studentNumber,
                        'message' => "Student number \"{$studentNumber}\" was not found in TALA Student Records.",
                    ];
                    $sheetErrorsCount++;

                    continue;
                }

                // Cross-Program Guard: strictly reject students belonging to a different program.
                if ((int) $profile->program_id !== (int) $program->id) {
                    $otherProgramCode = $profile->program?->code ?? "Program #{$profile->program_id}";
                    $errors[] = [
                        'sheet_name' => $sheetName,
                        'source_row' => $sourceRow,
                        'student_number' => $studentNumber,
                        'subject_code' => '',
                        'raw_value' => $studentNumber,
                        'message' => "Student number \"{$studentNumber}\" belongs to {$otherProgramCode}, not the selected program ({$program->code}). Switch to {$otherProgramCode} or remove this row.",
                    ];
                    $sheetErrorsCount++;

                    continue;
                }

                $studentName = collect([$profile->first_name, $profile->middle_name, $profile->last_name])->filter()->implode(' ');

                foreach ($subjectColumns as $colIndex => $colMeta) {
                    $rawCell = trim((string) ($cells[$colIndex] ?? ''));
                    if ($rawCell === '') {
                        continue;
                    }

                    $parsedGrade = $this->parseMatrixCellToken($rawCell);
                    if ($parsedGrade['error'] !== null) {
                        $errors[] = [
                            'sheet_name' => $sheetName,
                            'source_row' => $sourceRow,
                            'student_number' => $studentNumber,
                            'student_name' => $studentName,
                            'subject_code' => $colMeta['course_code'],
                            'raw_value' => $rawCell,
                            'message' => $parsedGrade['error'],
                        ];
                        $sheetErrorsCount++;

                        continue;
                    }

                    /** @var CurriculumEntry $entry */
                    $entry = $colMeta['entry'];
                    $specId = (int) $entry->course_specification_id;
                    $sid = (int) $profile->id;

                    // Period-keyed lookup: match same (student, spec, year_level|term_type) OR consume an unperiodized CREDIT placeholder.
                    $usedPlaceholder = false;
                    $existing = $indexedCredits['by_period'][$sid][$specId][$periodKey] ?? null;
                    if (! $existing instanceof PriorAcademicCredit && isset($indexedCredits['unperiodized_placeholders'][$sid][$specId])) {
                        $existing = $indexedCredits['unperiodized_placeholders'][$sid][$specId];
                        $usedPlaceholder = true;
                    }

                    $newGrade = $parsedGrade['final_grade'];
                    $newStatus = $parsedGrade['result_status'];
                    $isExternalTransfer = $parsedGrade['is_external_transfer'];

                    $currentCode = null;
                    $isUnchanged = false;
                    if ($existing instanceof PriorAcademicCredit) {
                        $currentCode = $existing->effectiveResultCode();
                        $ayUnchanged = $resolvedSheetAy === null || $existing->academic_year_label === $resolvedSheetAy;

                        $isUnchanged = $currentCode === $newGrade
                            && $existing->result_status === $newStatus
                            && $existing->isExternalTransfer() === $isExternalTransfer
                            && $ayUnchanged;
                    }

                    if ($isUnchanged) {
                        if ($usedPlaceholder) {
                            unset($indexedCredits['unperiodized_placeholders'][$sid][$specId]);
                        }
                        $unchangedCount++;

                        continue;
                    }

                    $collision = $activeEnrollmentCollisions[$sid][$specId] ?? null;
                    if ($collision !== null) {
                        $errors[] = [
                            'sheet_name' => $sheetName,
                            'source_row' => $sourceRow,
                            'student_number' => $studentNumber,
                            'student_name' => $studentName,
                            'subject_code' => $colMeta['course_code'],
                            'raw_value' => $rawCell,
                            'message' => $this->priorCredits->formatActiveEnrollmentCollisionMessage(
                                profile: $profile,
                                courseCode: $colMeta['course_code'],
                                collision: $collision,
                            ),
                        ];
                        $sheetErrorsCount++;

                        continue;
                    }

                    if ($usedPlaceholder) {
                        unset($indexedCredits['unperiodized_placeholders'][$sid][$specId]);
                    }

                    if ($existing instanceof PriorAcademicCredit) {
                        $changeType = 'upgrade';
                        $upgradesCount++;
                        $sheetUpgradesCount++;
                    } else {
                        $changeType = 'create';
                        $newCreditsCount++;
                        $sheetNewCreditsCount++;
                    }

                    $sheetChangesCount++;
                    if (in_array($newStatus, [PriorAcademicCredit::ResultFailed, PriorAcademicCredit::ResultInc, PriorAcademicCredit::ResultDropped], true)) {
                        $sheetDeficienciesCount++;
                    }
                    if ($isExternalTransfer) {
                        $sheetTcCount++;
                    }

                    $studentsWithChanges[$sid] = true;

                    $effectiveAyLabel = $resolvedSheetAy
                        ?: ($existing?->academic_year_label ?: 'Prior Institutional Record');

                    $changes[] = [
                        'sheet_name' => $sheetName,
                        'period_label' => $periodLabel,
                        'source_row' => $sourceRow,
                        'student_profile_id' => $sid,
                        'student_number' => (string) $profile->student_number,
                        'student_name' => $studentName,
                        'existing_credit_id' => $existing?->id !== null ? (int) $existing->id : null,
                        'course_specification_id' => $specId,
                        'curriculum_entry_id' => (int) $entry->id,
                        'subject_code' => $colMeta['course_code'],
                        'subject_title' => $colMeta['title'],
                        'year_level' => $sheetYearLevel,
                        'term_label' => $defaultTermLabel,
                        'academic_year_label' => $effectiveAyLabel,
                        'source_school' => $isExternalTransfer
                            ? ($resolvedSourceSchool ?: ($existing?->source_school ?: 'External Transfer Institution'))
                            : ($resolvedSourceSchool ?: $existing?->source_school),
                        'current_grade' => $currentCode,
                        'final_grade' => $newGrade,
                        'result_status' => $newStatus,
                        'is_external_transfer' => $isExternalTransfer,
                        'change_type' => $changeType,
                    ];
                }
            }

            $sheetSummaries[] = [
                'name' => $sheetName,
                'period_label' => $periodLabel,
                'changes_count' => $sheetChangesCount,
                'upgrades_count' => $sheetUpgradesCount,
                'new_credits_count' => $sheetNewCreditsCount,
                'deficiencies_count' => $sheetDeficienciesCount,
                'tc_count' => $sheetTcCount,
                'errors_count' => $sheetErrorsCount,
                'missing_header' => false,
            ];
        }

        return [
            'summary' => [
                'sheets_scanned' => $sheetsScanned,
                'students_scanned' => count($scannedStudentKeys),
                'students_with_changes' => count($studentsWithChanges),
                'matched_subject_columns' => $matchedColumnsTotal,
                'unmatched_subject_columns' => array_values(array_unique($unmatchedColumnsAll)),
                'changes_total' => count($changes),
                'upgrades_count' => $upgradesCount,
                'new_credits_count' => $newCreditsCount,
                'unchanged_count' => $unchangedCount,
                'error_count' => count($errors),
            ],
            'sheets' => $sheetSummaries,
            'changes' => $changes,
            'errors' => $errors,
        ];
    }

    /**
     * Commit every validated Grade Matrix cell change via `RecordPriorAcademicCredits::upsertPriorCredit()`,
     * automatically refreshing CompletionReadinessProjection and superseding official TOR snapshots.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{
     *     updated_cells: int,
     *     created_cells: int,
     *     students_affected: int,
     *     total_applied: int
     * }
     */
    public function commitMatrix(User $actor, array $changes, ?Program $program = null): array
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only an authorized Registrar may commit prior grade matrix updates.');
        }

        if ($changes === []) {
            return [
                'updated_cells' => 0,
                'created_cells' => 0,
                'students_affected' => 0,
                'total_applied' => 0,
            ];
        }

        return DB::transaction(function () use ($actor, $changes, $program): array {
            $profileIds = array_values(array_unique(array_filter(array_map(
                fn (array $change): int => (int) ($change['student_profile_id'] ?? 0),
                $changes,
            ), fn (int $id): bool => $id > 0)));

            $profiles = StudentProfile::query()
                ->whereIn('id', $profileIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $involvedProfileIds = [];
            $involvedSpecIds = [];
            foreach ($changes as $change) {
                $profileId = (int) ($change['student_profile_id'] ?? 0);
                $profile = $profiles->get($profileId);
                if (! $profile instanceof StudentProfile) {
                    continue;
                }
                if ($program instanceof Program && (int) $profile->program_id !== (int) $program->id) {
                    continue;
                }

                $specId = (int) ($change['course_specification_id'] ?? 0);
                if ($specId > 0) {
                    $involvedProfileIds[$profileId] = true;
                    $involvedSpecIds[$specId] = true;
                }
            }

            $collisions = $this->priorCredits->activeEnrollmentCollisionsByProfileAndCourse(
                studentProfileIds: array_keys($involvedProfileIds),
                courseSpecificationIds: array_keys($involvedSpecIds),
                lock: true,
            );

            foreach ($changes as $change) {
                $profileId = (int) ($change['student_profile_id'] ?? 0);
                $specId = (int) ($change['course_specification_id'] ?? 0);
                $profile = $profiles->get($profileId);

                if (! $profile instanceof StudentProfile) {
                    continue;
                }
                if ($program instanceof Program && (int) $profile->program_id !== (int) $program->id) {
                    continue;
                }

                $collision = $collisions[$profileId][$specId] ?? null;
                if ($collision !== null) {
                    throw ValidationException::withMessages([
                        'matrix' => $this->priorCredits->formatActiveEnrollmentCollisionMessage(
                            profile: $profile,
                            courseCode: (string) ($change['subject_code'] ?? ''),
                            collision: $collision,
                        ),
                    ]);
                }
            }

            $updatedCells = 0;
            $createdCells = 0;
            $studentsAffected = [];

            foreach ($changes as $change) {
                $profileId = (int) ($change['student_profile_id'] ?? 0);
                $profile = $profiles->get($profileId);
                if (! $profile instanceof StudentProfile) {
                    continue;
                }
                if ($program instanceof Program && (int) $profile->program_id !== (int) $program->id) {
                    continue;
                }

                $payload = [
                    'id' => $change['existing_credit_id'] ?? null,
                    'course_specification_id' => (int) $change['course_specification_id'],
                    'curriculum_entry_id' => $change['curriculum_entry_id'] ?? null,
                    'academic_year_label' => $change['academic_year_label'] ?? 'Prior Institutional Record',
                    'term_label' => $change['term_label'] ?? null,
                    'year_level' => $change['year_level'] ?? null,
                    'final_grade' => (string) $change['final_grade'],
                    'result_status' => (string) $change['result_status'],
                    'is_external_transfer' => (bool) ($change['is_external_transfer'] ?? false),
                    'source_school' => $change['source_school'] ?? null,
                ];

                $this->priorCredits->upsertPriorCredit($profile, $payload, $actor);

                $studentsAffected[$profileId] = true;
                if (($change['change_type'] ?? 'create') === 'upgrade' || filled($change['existing_credit_id'] ?? null)) {
                    $updatedCells++;
                } else {
                    $createdCells++;
                }
            }

            $totalApplied = $updatedCells + $createdCells;

            if ($totalApplied > 0) {
                activity('academic_records')
                    ->causedBy($actor)
                    ->event('cohort_grade_matrix_committed')
                    ->withProperties([
                        'updated_cells' => $updatedCells,
                        'created_cells' => $createdCells,
                        'students_affected' => count($studentsAffected),
                    ])
                    ->log("Applied {$totalApplied} prior grade matrix cell(s) across ".count($studentsAffected).' student(s)');
            }

            return [
                'updated_cells' => $updatedCells,
                'created_cells' => $createdCells,
                'students_affected' => count($studentsAffected),
                'total_applied' => $totalApplied,
            ];
        }, attempts: 3);
    }

    public function downloadAndDelete(string $path, ?string $downloadName = null): BinaryFileResponse
    {
        return app(CurriculumSpreadsheetExportService::class)->downloadAndDelete($path, $downloadName, 'xlsx');
    }

    /**
     * @return Collection<int, CurriculumEntry>
     */
    public function curriculumEntriesForTerm(int $curriculumVersionId, int $yearLevel, string $termType): Collection
    {
        return CurriculumEntry::query()
            ->with(['courseSpecification.course'])
            ->where('curriculum_version_id', $curriculumVersionId)
            ->where('term_type', $termType)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->filter(fn (CurriculumEntry $entry): bool => $entry->courseSpecification instanceof CourseSpecification
                && $entry->courseSpecification->state !== CourseSpecification::StateDraft
                && CurriculumEntry::parseYearLevelNumber($entry->year_level) === $yearLevel)
            ->values();
    }

    /**
     * Parse a single Grade Matrix cell value (`1.00`-`5.00`, `INC`, `DRP`/`W`, `CREDIT`, or `TC`).
     *
     * @return array{final_grade: string, result_status: string, is_external_transfer: bool, error: ?string}
     */
    private function parseMatrixCellToken(string $raw): array
    {
        $clean = trim($raw);
        $upper = strtoupper($clean);

        if ($upper === 'TC') {
            return [
                'final_grade' => 'TC',
                'result_status' => PriorAcademicCredit::ResultCredited,
                'is_external_transfer' => true,
                'error' => null,
            ];
        }

        if (in_array($upper, ['CREDIT', 'CREDITED'], true)) {
            return [
                'final_grade' => 'CREDIT',
                'result_status' => PriorAcademicCredit::ResultCredited,
                'is_external_transfer' => false,
                'error' => null,
            ];
        }

        if ($upper === 'INC') {
            return [
                'final_grade' => 'INC',
                'result_status' => PriorAcademicCredit::ResultInc,
                'is_external_transfer' => false,
                'error' => null,
            ];
        }

        if (in_array($upper, ['DRP', 'W', 'DROPPED'], true)) {
            return [
                'final_grade' => 'DRP',
                'result_status' => PriorAcademicCredit::ResultDropped,
                'is_external_transfer' => false,
                'error' => null,
            ];
        }

        if (is_numeric($clean)) {
            $numeric = (float) $clean;
            if ($numeric < 1.00 || $numeric > 5.00) {
                return [
                    'final_grade' => '',
                    'result_status' => PriorAcademicCredit::ResultPassed,
                    'is_external_transfer' => false,
                    'error' => "Invalid grade \"{$raw}\": numeric grades must be between 1.00 and 5.00.",
                ];
            }

            $formatted = number_format($numeric, 2, '.', '');
            $status = $numeric <= 4.00
                ? PriorAcademicCredit::ResultPassed
                : PriorAcademicCredit::ResultFailed;

            return [
                'final_grade' => $formatted,
                'result_status' => $status,
                'is_external_transfer' => false,
                'error' => null,
            ];
        }

        return [
            'final_grade' => '',
            'result_status' => PriorAcademicCredit::ResultPassed,
            'is_external_transfer' => false,
            'error' => "Invalid grade value \"{$raw}\". Use 1.00–5.00, INC, DRP, CREDIT, or TC.",
        ];
    }

    /**
     * Load active PriorAcademicCredit rows indexed by `[student_id][course_spec_id][period_key]`,
     * plus un-periodized `CREDIT` placeholders indexed by `[student_id][course_spec_id]`.
     *
     * @param  list<int>  $studentIds
     * @param  list<int>  $specIds
     * @return array{
     *     by_period: array<int, array<int, array<string, PriorAcademicCredit>>>,
     *     unperiodized_placeholders: array<int, array<int, PriorAcademicCredit>>,
     *     total_active_by_student: array<int, int>,
     *     deficiencies_by_student: array<int, list<PriorAcademicCredit>>
     * }
     */
    private function loadPeriodIndexedCredits(array $studentIds, array $specIds = []): array
    {
        $byPeriod = [];
        $unperiodizedPlaceholders = [];
        $totalActiveByStudent = [];
        $deficienciesByStudent = [];

        if ($studentIds === []) {
            return [
                'by_period' => $byPeriod,
                'unperiodized_placeholders' => $unperiodizedPlaceholders,
                'total_active_by_student' => $totalActiveByStudent,
                'deficiencies_by_student' => $deficienciesByStudent,
            ];
        }

        PriorAcademicCredit::query()
            ->active()
            ->with(['term:id,type,label', 'curriculumEntry:id,year_level,term_type,term_label', 'courseSpecification.course'])
            ->whereIn('student_profile_id', $studentIds)
            ->when($specIds !== [], fn (Builder $query): Builder => $query->whereIn('course_specification_id', $specIds))
            ->orderByDesc('id')
            ->get()
            ->each(function (PriorAcademicCredit $credit) use (
                &$byPeriod,
                &$unperiodizedPlaceholders,
                &$totalActiveByStudent,
                &$deficienciesByStudent,
            ): void {
                $sid = (int) $credit->student_profile_id;
                $specId = (int) $credit->course_specification_id;
                $totalActiveByStudent[$sid] = ($totalActiveByStudent[$sid] ?? 0) + 1;

                if (! $credit->isPassing()) {
                    $deficienciesByStudent[$sid][] = $credit;
                }

                $periodKey = $this->resolveCreditPeriodKey($credit);

                if ($periodKey !== null) {
                    if (! isset($byPeriod[$sid][$specId][$periodKey])) {
                        $byPeriod[$sid][$specId][$periodKey] = $credit;
                    }

                    return;
                }

                if ($credit->result_status === PriorAcademicCredit::ResultCredited
                    && strtoupper((string) ($credit->final_grade ?? '')) === 'CREDIT'
                    && ! isset($unperiodizedPlaceholders[$sid][$specId])) {
                    $unperiodizedPlaceholders[$sid][$specId] = $credit;
                }
            });

        return [
            'by_period' => $byPeriod,
            'unperiodized_placeholders' => $unperiodizedPlaceholders,
            'total_active_by_student' => $totalActiveByStudent,
            'deficiencies_by_student' => $deficienciesByStudent,
        ];
    }

    /**
     * @param  array{
     *     by_period: array<int, array<int, array<string, PriorAcademicCredit>>>,
     *     unperiodized_placeholders: array<int, array<int, PriorAcademicCredit>>
     * }  $indexedCredits
     */
    private function matchCreditForCellExport(
        array $indexedCredits,
        int $studentId,
        int $specId,
        string $periodKey,
    ): ?PriorAcademicCredit {
        return $indexedCredits['by_period'][$studentId][$specId][$periodKey]
            ?? $indexedCredits['unperiodized_placeholders'][$studentId][$specId]
            ?? null;
    }

    private function resolveCreditPeriodKey(PriorAcademicCredit $credit): ?string
    {
        $entryYearLevel = CurriculumEntry::parseYearLevelNumber($credit->curriculumEntry?->year_level);
        $yearLevel = is_numeric($credit->year_level) && (int) $credit->year_level > 0
            ? (int) $credit->year_level
            : ($entryYearLevel > 0 ? $entryYearLevel : null);

        $termType = $this->normalizeTermTypeFromLabel($credit->term_label, $credit->term)
            ?? ($credit->curriculumEntry?->term_type ?: null);

        if ($yearLevel === null || $termType === null || $termType === '') {
            return null;
        }

        return $yearLevel.'|'.$termType;
    }

    private function normalizeTermTypeFromLabel(?string $termLabel, ?Term $term = null): ?string
    {
        if ($term instanceof Term && filled($term->type)) {
            return (string) $term->type;
        }

        $lower = strtolower(trim((string) ($termLabel ?? '')));
        if ($lower === '') {
            return null;
        }

        return match (true) {
            str_contains($lower, '1st'), str_contains($lower, 'first') => Term::TypeFirstSemester,
            str_contains($lower, '2nd'), str_contains($lower, 'second') => Term::TypeSecondSemester,
            str_contains($lower, 'sum'), str_contains($lower, 'special'), str_contains($lower, 'mid') => Term::TypeSpecialTerm,
            default => null,
        };
    }

    /**
     * @return array{
     *     summary: array{
     *         sheets_scanned: int,
     *         students_scanned: int,
     *         students_with_changes: int,
     *         matched_subject_columns: int,
     *         unmatched_subject_columns: list<string>,
     *         changes_total: int,
     *         upgrades_count: int,
     *         new_credits_count: int,
     *         unchanged_count: int,
     *         error_count: int
     *     },
     *     sheets: list<array{
     *         name: string,
     *         period_label: string,
     *         changes_count: int,
     *         upgrades_count: int,
     *         new_credits_count: int,
     *         deficiencies_count: int,
     *         tc_count: int,
     *         errors_count: int,
     *         missing_header: bool
     *     }>,
     *     changes: list<array<string, mixed>>,
     *     errors: list<array<string, mixed>>
     * }
     */
    private function emptyPreviewWithError(string $message, string $sheetName = ''): array
    {
        return [
            'summary' => [
                'sheets_scanned' => 0,
                'students_scanned' => 0,
                'students_with_changes' => 0,
                'matched_subject_columns' => 0,
                'unmatched_subject_columns' => [],
                'changes_total' => 0,
                'upgrades_count' => 0,
                'new_credits_count' => 0,
                'unchanged_count' => 0,
                'error_count' => 1,
            ],
            'sheets' => [],
            'changes' => [],
            'errors' => [[
                'sheet_name' => $sheetName,
                'source_row' => 1,
                'student_number' => '',
                'subject_code' => '',
                'raw_value' => '',
                'message' => $message,
            ]],
        ];
    }

    /**
     * @param  list<array{source_row: int, cells: list<string>}>  $metaRows
     * @return array{year_level: int, term_type: string, academic_year_label: ?string}
     */
    private function extractSheetPeriodMetadata(
        array $metaRows,
        string $sheetName,
        int $fallbackYearLevel,
        string $fallbackTermType,
    ): array {
        $resolvedYearLevel = null;
        $resolvedTermType = null;
        $academicYearLabel = null;

        foreach ($metaRows as $rowEntry) {
            $cells = $rowEntry['cells'];
            $count = count($cells);
            for ($i = 0; $i < $count; $i++) {
                $label = $this->normalizeHeaderKey($cells[$i]);
                $nextValue = trim((string) ($cells[$i + 1] ?? ''));

                if ($label === 'period key' || $label === 'period key do not edit') {
                    if ($nextValue !== '' && str_contains($nextValue, '|')) {
                        [$yr, $tt] = explode('|', $nextValue, 2);
                        if (ctype_digit(trim($yr)) && trim($tt) !== '') {
                            $resolvedYearLevel = (int) trim($yr);
                            $resolvedTermType = trim($tt);
                        }
                    }
                } elseif ($label === 'period' && ($resolvedYearLevel === null || $resolvedTermType === null)) {
                    if (preg_match('/year\s*(\d+)/i', $nextValue, $m) === 1) {
                        $resolvedYearLevel = (int) $m[1];
                    }
                    $inferredType = $this->normalizeTermTypeFromLabel($nextValue);
                    if ($inferredType !== null) {
                        $resolvedTermType = $inferredType;
                    }
                } elseif (in_array($label, ['academic year', 'ay', 'school year'], true) && $nextValue !== '') {
                    $academicYearLabel = $nextValue;
                }
            }
        }

        if ($resolvedYearLevel === null || $resolvedTermType === null) {
            if (preg_match('/y(?:ear)?\s*(\d+)\s*[-·_\s]*(1st|first|2nd|second|sum(?:mer)?|special|mid)/i', $sheetName, $matches) === 1) {
                $resolvedYearLevel ??= (int) $matches[1];
                $resolvedTermType ??= $this->normalizeTermTypeFromLabel($matches[2]);
            }
        }

        return [
            'year_level' => $resolvedYearLevel ?? $fallbackYearLevel,
            'term_type' => $resolvedTermType ?? $fallbackTermType,
            'academic_year_label' => $academicYearLabel,
        ];
    }

    /**
     * @param  list<array{year_level: int, term_type: string, term_label?: string}>  $periods
     * @return list<list<float|int|string>>
     */
    private function buildWorkbookLegendRows(
        Program $program,
        CurriculumVersion $curriculum,
        array $periods,
        ?AcademicYear $entryAcademicYear = null,
    ): array {
        $periodSummary = collect($periods)
            ->map(function (array $period) use ($entryAcademicYear): string {
                $yl = (int) $period['year_level'];
                $tt = (string) $period['term_type'];
                $ay = $this->deriveAcademicYearLabel($entryAcademicYear, $yl);
                $tab = $this->sheetNameForPeriod($yl, $tt);

                return $ay !== null ? "{$tab} ({$ay})" : $tab;
            })
            ->implode(', ');

        return [
            ['Cohort Grade Workbook — Instructions & Accepted Values', '', ''],
            ['Program', self::neutralize("{$program->code} — {$program->name}"), ''],
            ['Curriculum Version', self::neutralize("{$curriculum->version_code} ({$curriculum->batchLabel()})"), ''],
            ['Batch Entry AY', $entryAcademicYear?->label ? self::neutralize((string) $entryAcademicYear->label) : 'All / Unspecified', ''],
            ['Included Term Tabs', $periodSummary, count($periods).' tab(s)'],
            ['', '', ''],
            ['How to Use This Multi-Tab Workbook', 'Details', ''],
            ['1. One tab per Year · Term', 'Fill grades in each semester tab (Y1 1st Sem, Y1 2nd Sem, etc.) and upload the entire .xlsx workbook in one pass.', ''],
            ['2. Per-tab Academic Year', 'Cell D1 on each tab holds the Academic Year (auto-derived from Entry AY). You may edit D1 if a cohort took a term in a different AY.', ''],
            ['3. Retakes & Irregulars', 'You can add any curriculum course code column (e.g. IT 101) to a later term tab to record a retake; both attempts are preserved.', ''],
            ['4. Irregulars & Prior History', 'Irregular, Advising-Required, and zero-credit students appear at the top of each tab. "Prior History / Notes" is read-only and safely ignored on re-import.', ''],
            ['', '', ''],
            ['Accepted Cell Value', 'Meaning & Transcript Treatment', 'SIA Cumulative GWA'],
            ['1.00 to 4.00', 'Passing Servitech pre-TALA numeric grade', 'Included in SIA GWA'],
            ['5.00', 'Failing Servitech pre-TALA numeric grade', 'Included in SIA GWA'],
            ['INC', 'Incomplete (can be settled later on the Student Profile)', 'Holds GWA until settled'],
            ['DRP', 'Dropped subject', 'Excluded from SIA GWA'],
            ['CREDIT', 'Servitech prior completion without numeric grade (satisfies prerequisites)', 'Excluded from SIA GWA'],
            ['TC', 'External Transfer Credit from another institution (satisfies prerequisites; shown as TC on TOR)', 'Excluded from SIA GWA'],
            ['(Blank)', 'Leave cell unchanged — blank cells will not delete existing prior grades', 'Unchanged'],
        ];
    }

    /**
     * @param  Collection<int, CurriculumEntry>  $entries
     * @return list<list<float|int|string>>
     */
    private function buildLegendRows(
        Program $program,
        CurriculumVersion $curriculum,
        int $yearLevel,
        string $termType,
        Collection $entries,
    ): array {
        $rows = [
            ['Cohort Grade Matrix — Instructions & Accepted Values', '', ''],
            ['Program', self::neutralize("{$program->code} — {$program->name}"), ''],
            ['Curriculum Version', self::neutralize("{$curriculum->version_code} ({$curriculum->batchLabel()})"), ''],
            ['Period', "Year {$yearLevel} · ".$this->friendlyTermLabel($termType), $entries->count().' subject(s)'],
            ['', '', ''],
            ['Accepted Cell Value', 'Meaning & Transcript Treatment', 'SIA Cumulative GWA'],
            ['1.00 to 4.00', 'Passing Servitech pre-TALA numeric grade', 'Included in SIA GWA'],
            ['5.00', 'Failing Servitech pre-TALA numeric grade', 'Included in SIA GWA'],
            ['INC', 'Incomplete (can be settled later on the Student Profile)', 'Holds GWA until settled'],
            ['DRP', 'Dropped subject', 'Excluded from SIA GWA'],
            ['CREDIT', 'Servitech prior completion without numeric grade (satisfies prerequisites)', 'Excluded from SIA GWA'],
            ['TC', 'External Transfer Credit from another institution (satisfies prerequisites; shown as TC on TOR)', 'Excluded from SIA GWA'],
            ['(Blank)', 'Leave cell unchanged — blank cells will not delete existing prior grades', 'Unchanged'],
        ];

        return $rows;
    }

    /**
     * Read all non-instructional sheets from an uploaded `.xlsx` workbook or `.csv` file.
     *
     * @return list<array{name: string, rows: list<array{source_row: int, cells: list<string>}>}>
     */
    private function readGradeWorkbookSheets(string $path, ?string $extension = null): array
    {
        $reader = $this->createReader($path, $extension);
        $reader->open($path);

        try {
            $sheets = [];
            $ignoredSheetNames = ['instructions', 'instructions legend', 'legend', 'reference codes'];

            foreach ($reader->getSheetIterator() as $sheet) {
                /** @var SheetInterface $sheet */
                $rawName = trim((string) $sheet->getName());
                $normName = $this->normalizeHeaderKey($rawName);

                if ($normName !== '' && in_array($normName, $ignoredSheetNames, true)) {
                    continue;
                }

                $rows = [];
                $counter = 0;

                foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                    $counter++;
                    $cells = $this->rowToCells($row);
                    if ($this->isRowEmpty($cells)) {
                        continue;
                    }
                    $rows[] = [
                        'source_row' => is_int($rowIndex) && $rowIndex > 0 ? $rowIndex : $counter,
                        'cells' => $cells,
                    ];
                }

                if ($rows === []) {
                    continue;
                }

                $sheets[] = [
                    'name' => $rawName !== '' ? $rawName : 'Sheet 1',
                    'rows' => $rows,
                ];
            }

            return $sheets;
        } finally {
            $reader->close();
        }
    }

    private function extractCourseCodeFromHeader(string $header): string
    {
        $clean = trim($header);
        foreach ([' — ', ' – ', ' - ', '—', '–'] as $separator) {
            if (str_contains($clean, $separator)) {
                [$left] = explode($separator, $clean, 2);
                $leftTrimmed = trim($left);
                if ($leftTrimmed !== '') {
                    return $leftTrimmed;
                }
            }
        }

        return $clean;
    }

    private function normalizeHeaderKey(string $text): string
    {
        $clean = strtolower(trim($text));
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    private function termTypeOrder(string $termType): int
    {
        return match ($termType) {
            Term::TypeFirstSemester => 1,
            Term::TypeSecondSemester => 2,
            Term::TypeSpecialTerm => 3,
            default => 4,
        };
    }

    private function friendlyTermLabel(string $termType, ?string $rawLabel = null): string
    {
        return match ($termType) {
            Term::TypeFirstSemester => '1st Semester',
            Term::TypeSecondSemester => '2nd Semester',
            Term::TypeSpecialTerm => 'Summer / Special Term',
            default => filled($rawLabel) ? trim((string) $rawLabel) : 'Term',
        };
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

    /**
     * @return list<string>
     */
    private function rowToCells(Row $row): array
    {
        $numCells = $row->getNumCells();
        if ($numCells <= 0) {
            return [];
        }

        $cells = [];
        for ($col = 0; $col < $numCells; $col++) {
            $cells[] = $this->formatCellValue($row->getCellAtIndex($col));
        }

        while ($cells !== [] && trim((string) end($cells)) === '') {
            array_pop($cells);
        }

        return $cells;
    }

    private function formatCellValue(?Cell $cell): string
    {
        if (! $cell instanceof Cell || $cell instanceof Cell\EmptyCell) {
            return '';
        }

        if ($cell instanceof Cell\FormulaCell) {
            $computed = $cell->getComputedValue();
            if ($computed !== null && $computed !== '') {
                return $this->scalarToString($computed);
            }

            return trim((string) $cell->getValue());
        }

        return $this->scalarToString($cell->getValue());
    }

    private function scalarToString(null|bool|DateInterval|DateTimeInterface|float|int|string $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value instanceof DateInterval) {
            return $value->format('%H:%I:%S');
        }

        return trim((string) $value);
    }

    private function createReader(string $path, ?string $extension = null): ReaderInterface
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Spreadsheet file does not exist or is not readable: {$path}");
        }

        $resolvedExtension = strtolower(trim((string) ($extension ?: pathinfo($path, PATHINFO_EXTENSION))));

        if (! in_array($resolvedExtension, ['xlsx', 'csv'], true)) {
            $handle = @fopen($path, 'rb');
            $magic = is_resource($handle) ? (string) fread($handle, 4) : '';
            if (is_resource($handle)) {
                fclose($handle);
            }
            $resolvedExtension = str_starts_with($magic, "PK\x03\x04") ? 'xlsx' : 'csv';
        }

        return $resolvedExtension === 'xlsx' ? new XlsxReader : new CsvReader;
    }

    private static function neutralize(mixed $value): float|int|string
    {
        return CurriculumSpreadsheetExportService::neutralizeFormulaInjection($value);
    }

    /**
     * Sort Irregular / Advising-Required / zero-prior-credit students to the top of exported workbook tabs
     * and compute read-only `Prior History / Notes` summaries for Registrars.
     *
     * @param  Collection<int, StudentProfile>  $students
     * @param  array{
     *     by_period: array<int, array<int, array<string, PriorAcademicCredit>>>,
     *     unperiodized_placeholders: array<int, array<int, PriorAcademicCredit>>,
     *     total_active_by_student?: array<int, int>,
     *     deficiencies_by_student?: array<int, list<PriorAcademicCredit>>
     * }  $indexedCredits
     * @return array{
     *     students: Collection<int, StudentProfile>,
     *     meta: array<int, array{tier: int, status_display: string, prior_history_notes: string}>
     * }
     */
    private function sortAndAnnotateStudentsForWorkbook(Collection $students, array $indexedCredits): array
    {
        if ($students->isEmpty()) {
            return [
                'students' => $students,
                'meta' => [],
            ];
        }

        $studentIds = $students->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $schoolDate = today(config('app.display_timezone', 'Asia/Manila'))->toDateString();

        $advisingRequiredIds = AcademicDecision::query()
            ->whereIn('student_profile_id', $studentIds)
            ->where('state', AcademicDecision::StateActive)
            ->where('effect', AcademicDecision::EffectAdvisingRequired)
            ->whereDate('effective_from', '<=', $schoolDate)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('effective_until')
                ->orWhereDate('effective_until', '>=', $schoolDate))
            ->distinct()
            ->pluck('student_profile_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->flip()
            ->all();

        $reasonsService = $this->irregularReasons ?? app(IrregularStudentReasons::class);
        $meta = [];

        foreach ($students as $student) {
            $sid = (int) $student->id;
            $standing = trim((string) ($student->academic_standing ?: StudentProfile::StandingRegular));
            $reasons = $reasonsService->forStudent($student);
            $isAdvisingRequired = isset($advisingRequiredIds[$sid])
                || (($reasons['effect'] ?? null) === AcademicDecision::EffectAdvisingRequired);
            $isNonRegularStanding = ! in_array($standing, [
                StudentProfile::StandingRegular,
                StudentProfile::StandingCompletionCandidate,
                StudentProfile::StandingGraduationCandidate,
            ], true);
            $isIrregular = $isNonRegularStanding || ! empty($reasons['is_irregular']) || $isAdvisingRequired;

            $activeCreditCount = (int) ($indexedCredits['total_active_by_student'][$sid] ?? 0);
            $hasZeroCredits = $activeCreditCount === 0;
            $hasMissingHistory = $hasZeroCredits || ! empty($reasons['has_missing_prior_history']);

            $tier = match (true) {
                $isIrregular && $hasMissingHistory => 0,
                $isIrregular => 1,
                $hasMissingHistory => 2,
                default => 3,
            };

            $statusDisplay = $isIrregular && $standing === StudentProfile::StandingRegular
                ? 'Irregular (Advising)'
                : $standing;

            $notes = $this->formatPriorHistoryNotes(
                reasons: $reasons,
                deficiencyCredits: $indexedCredits['deficiencies_by_student'][$sid] ?? [],
                hasZeroCredits: $hasZeroCredits,
                isIrregular: $isIrregular,
            );

            $meta[$sid] = [
                'tier' => $tier,
                'status_display' => $statusDisplay,
                'prior_history_notes' => $notes,
            ];
        }

        $sorted = $students->sort(function (StudentProfile $a, StudentProfile $b) use ($meta): int {
            $aTier = $meta[(int) $a->id]['tier'] ?? 3;
            $bTier = $meta[(int) $b->id]['tier'] ?? 3;

            if ($aTier !== $bTier) {
                return $aTier <=> $bTier;
            }

            return [
                (string) $a->student_number,
                (string) $a->last_name,
                (string) $a->first_name,
            ] <=> [
                (string) $b->student_number,
                (string) $b->last_name,
                (string) $b->first_name,
            ];
        })->values();

        return [
            'students' => $sorted,
            'meta' => $meta,
        ];
    }

    /**
     * @param  array<string, mixed>  $reasons
     * @param  list<PriorAcademicCredit>  $deficiencyCredits
     */
    private function formatPriorHistoryNotes(
        array $reasons,
        array $deficiencyCredits,
        bool $hasZeroCredits,
        bool $isIrregular,
    ): string {
        $deficiencyParts = [];
        $failureOrigins = is_array($reasons['failure_origins'] ?? null) ? $reasons['failure_origins'] : [];

        foreach ($failureOrigins as $origin) {
            if (! is_array($origin)) {
                continue;
            }

            $code = trim((string) ($origin['course_code'] ?? ''));
            $result = trim((string) ($origin['result'] ?? ''));
            if ($code === '' || $result === '') {
                continue;
            }

            $shortPeriod = $this->shortPeriodForNote(
                yearLevel: isset($origin['year_level']) ? (int) $origin['year_level'] : null,
                termLabel: $origin['term_label'] ?? null,
            );

            $deficiencyParts[] = $shortPeriod !== null
                ? "{$code} ({$result} @ {$shortPeriod})"
                : "{$code} ({$result})";
        }

        if ($deficiencyParts === [] && $deficiencyCredits !== []) {
            foreach ($deficiencyCredits as $credit) {
                $code = trim((string) ($credit->courseSpecification?->course?->code ?? ''));
                if ($code === '') {
                    continue;
                }

                $result = $credit->effectiveResultCode();
                $yearLevel = is_numeric($credit->year_level) && (int) $credit->year_level > 0
                    ? (int) $credit->year_level
                    : CurriculumEntry::parseYearLevelNumber($credit->curriculumEntry?->year_level);
                $termLabel = filled($credit->term_label)
                    ? (string) $credit->term_label
                    : ($credit->term?->label ?? $credit->curriculumEntry?->term_label);
                $shortPeriod = $this->shortPeriodForNote($yearLevel > 0 ? $yearLevel : null, $termLabel);

                $deficiencyParts[] = $shortPeriod !== null
                    ? "{$code} ({$result} @ {$shortPeriod})"
                    : "{$code} ({$result})";
            }
        }

        $deficiencyParts = array_values(array_unique($deficiencyParts));
        if ($deficiencyParts !== []) {
            return 'Deficiencies: '.implode(', ', $deficiencyParts);
        }

        if ($hasZeroCredits || ! empty($reasons['has_missing_prior_history'])) {
            return 'Missing prior history';
        }

        if ($isIrregular) {
            $primaryLabel = trim((string) ($reasons['primary']['label'] ?? ''));
            $primaryCode = (string) ($reasons['primary']['code'] ?? '');
            if ($primaryLabel !== '' && $primaryCode !== IrregularStudentReasons::ReasonRegistrarDecision) {
                return "{$primaryLabel} — advising required";
            }

            return 'Advising required — no failure origin recorded';
        }

        return '';
    }

    private function shortPeriodForNote(?int $yearLevel, ?string $termLabel): ?string
    {
        $termType = $this->normalizeTermTypeFromLabel($termLabel);
        $shortTerm = match ($termType) {
            Term::TypeFirstSemester => '1st Sem',
            Term::TypeSecondSemester => '2nd Sem',
            Term::TypeSpecialTerm => 'Summer',
            default => filled($termLabel) ? trim((string) $termLabel) : null,
        };

        if ($yearLevel !== null && $yearLevel > 0 && $shortTerm !== null) {
            return "Y{$yearLevel} {$shortTerm}";
        }

        if ($yearLevel !== null && $yearLevel > 0) {
            return "Y{$yearLevel}";
        }

        return $shortTerm;
    }

    private function prepareExportPath(string $filename): string
    {
        $exportDir = storage_path('app/private/exports/'.Str::ulid());
        File::ensureDirectoryExists($exportDir);

        return $exportDir.DIRECTORY_SEPARATOR.$filename;
    }
}
