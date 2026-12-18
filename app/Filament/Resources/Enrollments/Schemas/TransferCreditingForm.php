<?php

namespace App\Filament\Resources\Enrollments\Schemas;

use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Academics\YearLevelStanding;
use App\Actions\Enrollment\StoreRegistrationCreditEvaluation;
use App\Models\AdmissionApplication;
use App\Models\CourseEnrollment;
use App\Models\CurriculumEntry;
use App\Models\DocumentEvidence;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentProfile;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Illuminate\Support\Collection;

/**
 * The Registrar's transfer crediting table: the SIA curriculum grouped by year and term, with
 * Credited / Need to take per subject and the TOR source line for credited rows.
 * Shared by first-enrollment crediting and later corrections on the Student record.
 */
class TransferCreditingForm
{
    public const StatusNeed = 'need';

    public const StatusCredited = 'credited';

    public const GradeOther = '__other__';

    /**
     * SIA passing grade options (1.00–4.00, excluding failing 5.00 and INC).
     *
     * @return array<string, string>
     */
    public static function siaPassingGradeOptions(): array
    {
        return [
            '1.00' => '1.00',
            '1.25' => '1.25',
            '1.50' => '1.50',
            '1.75' => '1.75',
            '2.00' => '2.00',
            '2.25' => '2.25',
            '2.50' => '2.50',
            '2.75' => '2.75',
            '3.00' => '3.00',
            '4.00' => '4.00',
        ];
    }

    /**
     * Common Philippine HEI passing grade presets for non-SIA previous schools, plus an "Other" escape hatch.
     *
     * @return array<string, array<string, string>>
     */
    public static function differentCurriculumGradeOptions(): array
    {
        return [
            '1.00–4.00 Scale (SIA / UP / SUC)' => self::siaPassingGradeOptions(),
            '4.0 Scale (DLSU / FEU)' => [
                '4.0' => '4.0',
                '3.5' => '3.5',
                '3.0' => '3.0',
                '2.5' => '2.5',
                '2.0' => '2.0',
                '1.5' => '1.5',
                '1.0' => '1.0',
            ],
            'Letter / Competency' => [
                'A' => 'A',
                'A-' => 'A-',
                'B+' => 'B+',
                'B' => 'B',
                'B-' => 'B-',
                'C+' => 'C+',
                'C' => 'C',
                'D' => 'D',
                'P' => 'P (Passed)',
                'Passed' => 'Passed',
                'S' => 'S (Satisfactory)',
                'Competent' => 'Competent',
            ],
            'Other' => [
                self::GradeOther => 'Other (custom)',
            ],
        ];
    }

    public static function isKnownPresetGrade(?string $grade, bool $sameCurriculum): bool
    {
        if ($grade === null || trim($grade) === '') {
            return true;
        }

        if ($sameCurriculum) {
            return array_key_exists($grade, self::siaPassingGradeOptions());
        }

        foreach (self::differentCurriculumGradeOptions() as $group) {
            if (array_key_exists($grade, $group) && $grade !== self::GradeOther) {
                return true;
            }
        }

        return false;
    }

    /**
     * Live crediting & standing summary shared by the top identity card and standing section.
     *
     * @param  array<string, mixed>  $rows
     * @return array{
     *     credited_count: int,
     *     total_count: int,
     *     credited_units: float,
     *     total_units: float,
     *     computed_year: int,
     *     computed_label: string,
     *     effective_label: string,
     *     is_overridden: bool
     * }
     */
    public static function standingSummary(?int $curriculumVersionId, array $rows, mixed $override = null): array
    {
        if ($curriculumVersionId === null) {
            return [
                'credited_count' => 0,
                'total_count' => 0,
                'credited_units' => 0.0,
                'total_units' => 0.0,
                'computed_year' => 1,
                'computed_label' => YearLevelStanding::label(1),
                'effective_label' => YearLevelStanding::label(1),
                'is_overridden' => false,
            ];
        }

        $entries = CurriculumEntry::query()
            ->with('courseSpecification')
            ->where('curriculum_version_id', $curriculumVersionId)
            ->get();

        $creditedEntryIds = collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row) && ($row['status'] ?? null) === self::StatusCredited)
            ->keys()
            ->map(fn (string $key): int => (int) substr($key, 1))
            ->all();

        $creditedEntries = $entries->whereIn('id', $creditedEntryIds);
        $creditedCourseIds = $creditedEntries
            ->pluck('courseSpecification.course_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $computedYear = StudentYearLevelResolver::resolveYearFromEntries($entries, $creditedCourseIds);
        $overrideYear = is_numeric($override) && (int) $override > 0 ? (int) $override : null;
        $effectiveYear = $overrideYear !== null && $overrideYear >= $computedYear ? $overrideYear : $computedYear;
        $isOverridden = $overrideYear !== null && $overrideYear >= $computedYear;

        return [
            'credited_count' => $creditedEntries->count(),
            'total_count' => $entries->count(),
            'credited_units' => (float) $creditedEntries->sum(fn (CurriculumEntry $entry): float => (float) ($entry->courseSpecification->credit_units ?? 0)),
            'total_units' => (float) $entries->sum(fn (CurriculumEntry $entry): float => (float) ($entry->courseSpecification->credit_units ?? 0)),
            'computed_year' => $computedYear,
            'computed_label' => YearLevelStanding::label($computedYear),
            'effective_label' => YearLevelStanding::label($effectiveYear),
            'is_overridden' => $isOverridden,
        ];
    }

    /**
     * Reactive <x-record-identity> card header for the Transfer Crediting modal.
     *
     * @param  Closure(Get): ?int  $curriculumVersionId
     */
    public static function identityCard(string $learnerName, string $subtitle, Closure $curriculumVersionId): SchemaView
    {
        $parts = preg_split('/\s+/', trim($learnerName)) ?: [];
        $initials = strtoupper(collect($parts)->filter()->take(2)->map(fn (string $part): string => mb_substr($part, 0, 1))->implode('')) ?: 'TR';

        return SchemaView::make('filament.admin.enrollments.crediting-identity-card')
            ->viewData(fn (Get $get): array => [
                'learnerName' => $learnerName,
                'learnerInitials' => $initials,
                'subtitle' => $subtitle,
                'summary' => self::standingSummary(
                    $curriculumVersionId($get),
                    (array) $get('rows'),
                    $get('assessed_year_level'),
                ),
            ]);
    }

    /**
     * Layout for the framed crediting modal: when digital TOR copies exist, shows a sticky 5/12 TOR viewer
     * beside a 7/12 crediting workspace; when no digital copy is uploaded, shows a compact 1-line notice
     * and gives the crediting workspace 100% of the modal width.
     *
     * @param  list<mixed>  $components
     * @return list<mixed>
     */
    public static function withTorPreview(array $components, ?AdmissionApplication $application): array
    {
        $copies = self::previewCopies($application);

        if ($copies === []) {
            return [
                ...$components,
                SchemaView::make('filament.admin.enrollments.crediting-tor-preview')
                    ->viewData(['copies' => []]),
            ];
        }

        return [
            Grid::make(['default' => 1, 'lg' => 12])
                ->extraAttributes(['class' => 'tala-crediting-split'])
                ->schema([
                    SchemaView::make('filament.admin.enrollments.crediting-tor-preview')
                        ->viewData(['copies' => $copies])
                        ->columnSpan(['default' => 1, 'lg' => 5]),
                    Group::make($components)->columnSpan(['default' => 1, 'lg' => 7]),
                ]),
        ];
    }

    /**
     * Current submitted copies, TOR first (requirement code TOR, or a label naming the transcript).
     *
     * @return list<array{id: int, label: string, view_url: string, download_url: string}>
     */
    public static function previewCopies(?AdmissionApplication $application): array
    {
        if (! $application instanceof AdmissionApplication) {
            return [];
        }

        return $application->evidenceVersions()->with('admissionRequirement')->get()
            ->groupBy('admission_requirement_id')
            ->map(fn (Collection $versions): DocumentEvidence => $versions->sortByDesc('id')->first())
            ->sortBy(function (DocumentEvidence $evidence): int {
                $requirement = $evidence->admissionRequirement;
                $isTranscript = strtoupper((string) $requirement?->code) === 'TOR' || str_contains(strtolower((string) $requirement?->label), 'transcript');

                return $isTranscript ? 0 : 1;
            })
            ->map(fn (DocumentEvidence $evidence): array => [
                'id' => (int) $evidence->id,
                'label' => (string) ($evidence->admissionRequirement?->label ?? 'Submitted copy'),
                'view_url' => route('admissions.evidence.view', ['evidence' => $evidence->id]),
                'download_url' => route('admissions.evidence.download', ['evidence' => $evidence->id]),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Closure(Get): ?int  $curriculumVersionId
     * @return list<mixed>
     */
    public static function components(Closure $curriculumVersionId, ?StudentProfile $flagStudent = null): array
    {
        return [
            Radio::make('same_curriculum')
                ->label('Is the previous school’s curriculum the same as SIA’s?')
                ->options([
                    'same' => 'Same curriculum',
                    'different' => 'Different curriculum',
                ])
                ->descriptions([
                    'same' => 'Another SIA branch or identical SIA curriculum. Subject code, title, and units auto-fill.',
                    'different' => 'Another college or university. Record the previous school’s code, title, units, and TOR grade.',
                ])
                ->extraAttributes(['class' => 'tala-choice-options tala-choice-options--cards tala-choice-options--wide'])
                ->live()
                // Same curriculum: fill every subject's TOR code, title and units with SIA's own (#99).
                ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => $set('rows', self::withSameCurriculumSource(
                    (array) $get('rows'),
                    $curriculumVersionId($get),
                    $state === 'same',
                )))
                ->required(),
            Group::make()
                ->visibleJs(<<<'JS'
                    !! $get('same_curriculum')
                    JS)
                ->schema(fn (Get $get): array => self::termSections($curriculumVersionId($get), $flagStudent)),
            Section::make('Year-level standing & external approval')
                ->compact()
                ->schema([
                    Select::make('assessed_year_level')
                        ->label('Year-level standing override (optional)')
                        ->placeholder('Auto (computed from credited units)')
                        ->native(true)
                        ->live()
                        ->helperText(function (Get $get) use ($curriculumVersionId): string {
                            $versionId = $curriculumVersionId($get);
                            if ($versionId === null) {
                                return 'Leave blank to compute year standing automatically from credited curriculum units.';
                            }

                            $summary = self::standingSummary($versionId, (array) $get('rows'));

                            return 'Computed standing from credited units (75% per-year rule): '.$summary['computed_label'].'. Leave blank to use automatic calculation, or choose a year level to override.';
                        })
                        ->options(function (Get $get) use ($curriculumVersionId): array {
                            $versionId = $curriculumVersionId($get);
                            $maxYear = 4;
                            if ($versionId !== null) {
                                $detected = (int) CurriculumEntry::query()
                                    ->where('curriculum_version_id', $versionId)
                                    ->pluck('year_level')
                                    ->map(fn (mixed $value): int => CurriculumEntry::parseYearLevelNumber($value))
                                    ->max();
                                if ($detected > 0) {
                                    $maxYear = $detected;
                                }
                            }

                            $options = [];
                            for ($year = 1; $year <= $maxYear; $year++) {
                                $options[$year] = YearLevelStanding::label($year);
                            }

                            return $options;
                        })
                        ->nullable(),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('authority_reference')->label('External approval memo or reference')
                            ->placeholder('e.g., Memo 2026-014 or approving office')->required()->maxLength(255),
                        DatePicker::make('approved_on')
                            ->label('External approval date')
                            ->helperText('Date on the signed external evaluation or memo (Philippine Time), not system entry date.')
                            ->required()
                            ->maxDate(fn (): string => now((string) config('app.display_timezone', 'Asia/Manila'))->toDateString())
                            ->validationMessages([
                                'required' => 'Enter the external approval date.',
                                'before_or_equal' => 'External approval date cannot be in the future (Philippine Time).',
                            ]),
                    ]),
                    Text::make('Earlier crediting stays in history.'),
                ]),
        ];
    }

    /**
     * Form state for every subject of the curriculum, pre-filled from an earlier crediting on it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function rowsState(?int $curriculumVersionId, ?RegistrationCreditEvaluation $from = null, bool $sameCurriculum = false): array
    {
        if ($curriculumVersionId === null) {
            return [];
        }
        if ($sameCurriculum) {
            return self::withSameCurriculumSource(self::rowsState($curriculumVersionId, $from), $curriculumVersionId, true);
        }
        $lines = $from !== null && (int) $from->curriculum_version_id === $curriculumVersionId
            ? $from->creditLines()->get()->keyBy('curriculum_entry_id') : collect();
        $creditedIds = $from !== null && (int) $from->curriculum_version_id === $curriculumVersionId
            ? array_map(fn ($id): int => (int) $id, $from->credited_curriculum_entry_ids) : [];
        $savedSameCurriculum = $from?->same_curriculum === true;

        return CurriculumEntry::query()->where('curriculum_version_id', $curriculumVersionId)->pluck('id')
            ->mapWithKeys(function (int $id) use ($lines, $creditedIds, $savedSameCurriculum): array {
                $line = $lines->get($id);
                $savedGrade = $line?->tor_grade;
                $isPreset = self::isKnownPresetGrade($savedGrade, $savedSameCurriculum);

                return ['e'.$id => [
                    'status' => in_array($id, $creditedIds, true) ? self::StatusCredited : self::StatusNeed,
                    'tor_grade' => $savedGrade !== null && ! $isPreset ? self::GradeOther : $savedGrade,
                    'tor_grade_custom' => $savedGrade !== null && ! $isPreset ? $savedGrade : null,
                    'source_course_code' => $line?->source_course_code,
                    'source_course_title' => $line?->source_course_title,
                    'source_units' => $line?->source_units,
                    'remarks' => $line?->remarks,
                ]];
            })->all();
    }

    /**
     * Same curriculum: blank TOR code, title and units take the SIA subject's own values.
     * Different curriculum: values still equal to SIA's are cleared, so the other school's names are entered.
     * Values the Registrar typed are kept either way.
     *
     * @param  array<string, mixed>  $rows
     * @return array<string, mixed>
     */
    public static function withSameCurriculumSource(array $rows, ?int $curriculumVersionId, bool $same): array
    {
        if ($curriculumVersionId === null) {
            return $rows;
        }

        $subjects = CurriculumEntry::query()->with('courseSpecification.course')
            ->where('curriculum_version_id', $curriculumVersionId)->get()
            ->mapWithKeys(fn (CurriculumEntry $entry): array => ['e'.$entry->id => [
                'source_course_code' => (string) $entry->courseSpecification?->course?->code,
                'source_course_title' => (string) $entry->courseSpecification?->title,
                'source_units' => number_format((float) $entry->courseSpecification?->credit_units, 2, '.', ''),
            ]]);

        foreach ($subjects as $key => $sia) {
            $row = is_array($rows[$key] ?? null) ? $rows[$key] : ['status' => self::StatusNeed];
            foreach ($sia as $field => $value) {
                $current = $row[$field] ?? null;
                if ($same && blank($current)) {
                    $row[$field] = $value;
                } elseif (! $same && filled($current) && (string) $current === $value) {
                    $row[$field] = null;
                }
            }
            $rows[$key] = $row;
        }

        return $rows;
    }

    /**
     * Credit lines keyed by credited curriculum entry ID, ready for the record or correction action.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public static function creditLines(array $data): array
    {
        return collect($data['rows'] ?? [])
            ->filter(fn (mixed $row): bool => is_array($row) && ($row['status'] ?? null) === self::StatusCredited)
            ->mapWithKeys(function (array $row, string $key): array {
                $selectedGrade = $row['tor_grade'] ?? null;
                $torGrade = $selectedGrade === self::GradeOther
                    ? ($row['tor_grade_custom'] ?? null)
                    : $selectedGrade;

                return [(int) substr($key, 1) => [
                    'source_course_code' => $row['source_course_code'] ?? null,
                    'source_course_title' => $row['source_course_title'] ?? null,
                    'source_units' => $row['source_units'] ?? null,
                    'tor_grade' => $torGrade,
                    'remarks' => $row['remarks'] ?? null,
                ]];
            })->all();
    }

    /** @param array<string, mixed> $data */
    public static function sameCurriculum(array $data): ?bool
    {
        return match ($data['same_curriculum'] ?? null) {
            'same' => true,
            'different' => false,
            default => null,
        };
    }

    public static function sameCurriculumState(?RegistrationCreditEvaluation $from): ?string
    {
        return match ($from?->same_curriculum) {
            true => 'same',
            false => 'different',
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    public static function assessedYearLevel(array $data): ?int
    {
        $raw = $data['assessed_year_level'] ?? null;

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /**
     * Ordered curriculum terms with subject metadata for the dedicated transfer crediting workspace.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     short_label: string,
     *     year_rank: int,
     *     entries: list<array{
     *         key: string,
     *         id: int,
     *         code: string,
     *         title: string,
     *         units: string,
     *         units_float: float,
     *         flag: ?string
     *     }>
     * }>
     */
    public static function groupedTerms(?int $curriculumVersionId, ?StudentProfile $flagStudent = null): array
    {
        if ($curriculumVersionId === null) {
            return [];
        }

        $flags = self::studentFlags($flagStudent);
        $termIndex = 0;

        return CurriculumEntry::query()->with('courseSpecification.course')
            ->where('curriculum_version_id', $curriculumVersionId)->get()
            ->sortBy([
                fn (CurriculumEntry $a, CurriculumEntry $b): int => self::yearRank($a->year_level) <=> self::yearRank($b->year_level),
                fn (CurriculumEntry $a, CurriculumEntry $b): int => self::termRank($a->term_label) <=> self::termRank($b->term_label),
                fn (CurriculumEntry $a, CurriculumEntry $b): int => [(int) $a->sequence, $a->id] <=> [(int) $b->sequence, $b->id],
            ])
            ->groupBy(fn (CurriculumEntry $entry): string => collect([
                is_numeric($entry->year_level) ? 'Year '.$entry->year_level : $entry->year_level,
                $entry->term_label,
            ])->filter()->implode(' · '))
            ->map(function (Collection $entries, string $term) use ($flags, &$termIndex): array {
                $termIndex++;
                $first = $entries->first();

                return [
                    'key' => 'term_'.$termIndex,
                    'label' => $term,
                    'short_label' => self::shortTermLabel($first?->year_level, $first?->term_label, $term),
                    'year_rank' => self::yearRank($first?->year_level),
                    'entries' => $entries->map(function (CurriculumEntry $entry) use ($flags): array {
                        $specification = $entry->courseSpecification;
                        $unitsFloat = (float) ($specification->credit_units ?? 0);

                        return [
                            'key' => 'e'.$entry->id,
                            'id' => (int) $entry->id,
                            'code' => (string) ($specification->course->code ?? ''),
                            'title' => (string) ($specification->title ?? ''),
                            'units' => number_format($unitsFloat, 2, '.', ''),
                            'units_float' => $unitsFloat,
                            'flag' => $flags[$entry->course_specification_id] ?? null,
                        ];
                    })->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    private static function shortTermLabel(?string $yearLevel, ?string $termLabel, string $fallback): string
    {
        $yearRank = self::yearRank($yearLevel);
        $yearShort = match ($yearRank) {
            1 => '1st Yr',
            2 => '2nd Yr',
            3 => '3rd Yr',
            4 => '4th Yr',
            5 => '5th Yr',
            default => trim((string) $yearLevel),
        };

        $termLower = strtolower(trim((string) $termLabel));
        $termShort = match (true) {
            str_contains($termLower, 'first') || str_contains($termLower, '1st') => '1st Sem',
            str_contains($termLower, 'second') || str_contains($termLower, '2nd') => '2nd Sem',
            str_contains($termLower, 'summer') => 'Summer',
            str_contains($termLower, 'mid') => 'Midyear',
            str_contains($termLower, 'special') => 'Special',
            default => trim((string) $termLabel),
        };

        $combined = collect([$yearShort, $termShort])->filter()->implode(' · ');

        return $combined !== '' ? $combined : $fallback;
    }

    /** @return list<Section|Text> */
    private static function termSections(?int $curriculumVersionId, ?StudentProfile $flagStudent = null): array
    {
        if ($curriculumVersionId === null) {
            return [Text::make('Choose the curriculum to list its subjects.')];
        }
        $flags = self::studentFlags($flagStudent);
        $termIndex = 0;

        return CurriculumEntry::query()->with('courseSpecification.course')
            ->where('curriculum_version_id', $curriculumVersionId)->get()
            ->sortBy([
                fn (CurriculumEntry $a, CurriculumEntry $b): int => self::yearRank($a->year_level) <=> self::yearRank($b->year_level),
                fn (CurriculumEntry $a, CurriculumEntry $b): int => self::termRank($a->term_label) <=> self::termRank($b->term_label),
                fn (CurriculumEntry $a, CurriculumEntry $b): int => [(int) $a->sequence, $a->id] <=> [(int) $b->sequence, $b->id],
            ])
            ->groupBy(fn (CurriculumEntry $entry): string => collect([
                is_numeric($entry->year_level) ? 'Year '.$entry->year_level : $entry->year_level,
                $entry->term_label,
            ])->filter()->implode(' · '))
            ->map(function (Collection $entries, string $term) use ($flags, $curriculumVersionId, &$termIndex): Section {
                $termIndex++;
                $entryKeys = $entries->map(fn (CurriculumEntry $entry): string => 'e'.$entry->id)->all();
                $entryUnits = $entries->mapWithKeys(fn (CurriculumEntry $entry): array => [
                    'e'.$entry->id => (float) ($entry->courseSpecification->credit_units ?? 0),
                ])->all();
                $totalTermSubjects = count($entryKeys);
                $totalTermUnits = array_sum($entryUnits);
                $yearRank = self::yearRank($entries->first()?->year_level);

                return Section::make($term)
                    ->compact()
                    ->collapsible()
                    ->extraAttributes(['class' => 'tala-crediting-term'])
                    ->collapsed(function (Get $get) use ($yearRank, $entryKeys): bool {
                        if ($yearRank <= 1) {
                            return false;
                        }

                        $rows = (array) $get('rows');
                        foreach ($entryKeys as $key) {
                            if (($rows[$key]['status'] ?? null) === self::StatusCredited) {
                                return false;
                            }
                        }

                        return true;
                    })
                    ->description(function (Get $get) use ($entryKeys, $entryUnits, $totalTermSubjects, $totalTermUnits): string {
                        $rows = (array) $get('rows');
                        $creditedCount = 0;
                        $creditedUnits = 0.0;

                        foreach ($entryKeys as $key) {
                            if (($rows[$key]['status'] ?? null) === self::StatusCredited) {
                                $creditedCount++;
                                $creditedUnits += $entryUnits[$key] ?? 0.0;
                            }
                        }

                        return sprintf(
                            '%d of %d credited · %s / %s units',
                            $creditedCount,
                            $totalTermSubjects,
                            number_format($creditedUnits, 1, '.', ''),
                            number_format($totalTermUnits, 1, '.', ''),
                        );
                    })
                    ->headerActions([
                        Action::make('creditTerm_'.$termIndex)
                            ->label('Credit all')
                            ->size('xs')
                            ->color('gray')
                            ->outlined()
                            ->action(function (Get $get, Set $set) use ($entryKeys, $curriculumVersionId): void {
                                $rows = (array) $get('rows');
                                foreach ($entryKeys as $key) {
                                    $row = is_array($rows[$key] ?? null) ? $rows[$key] : [];
                                    $row['status'] = self::StatusCredited;
                                    $rows[$key] = $row;
                                }
                                if ($get('same_curriculum') === 'same') {
                                    $rows = self::withSameCurriculumSource($rows, $curriculumVersionId, true);
                                }
                                $set('rows', $rows);
                            }),
                        Action::make('clearTerm_'.$termIndex)
                            ->label('Clear')
                            ->size('xs')
                            ->color('gray')
                            ->link()
                            ->action(function (Get $get, Set $set) use ($entryKeys): void {
                                $rows = (array) $get('rows');
                                foreach ($entryKeys as $key) {
                                    $row = is_array($rows[$key] ?? null) ? $rows[$key] : [];
                                    $row['status'] = self::StatusNeed;
                                    $rows[$key] = $row;
                                }
                                $set('rows', $rows);
                            }),
                    ])
                    ->schema([Group::make()->statePath('rows')->schema(
                        $entries->map(fn (CurriculumEntry $entry): Group => self::row($entry, $flags[$entry->course_specification_id] ?? null))->values()->all(),
                    )]);
            })
            ->values()->all();
    }

    /** Year level as a number: "1", "1st Year" and "First Year" all rank 1; unknown labels go last. */
    private static function yearRank(?string $yearLevel): int
    {
        $label = strtolower(trim((string) $yearLevel));
        if (preg_match('/\d+/', $label, $match) === 1) {
            return (int) $match[0];
        }

        foreach (['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5] as $word => $rank) {
            if (str_contains($label, $word)) {
                return $rank;
            }
        }

        return 99;
    }

    /** Curriculum term order: first semester, second semester, then summer or special terms. */
    private static function termRank(?string $termLabel): int
    {
        $label = strtolower(trim((string) $termLabel));

        return match (true) {
            str_contains($label, 'first') || str_contains($label, '1st') => 1,
            str_contains($label, 'second') || str_contains($label, '2nd') => 2,
            str_contains($label, 'summer') || str_contains($label, 'special') || str_contains($label, 'mid') => 3,
            default => 9,
        };
    }

    private static function row(CurriculumEntry $entry, ?string $flag): Group
    {
        $specification = $entry->courseSpecification;
        $code = $specification->course->code;
        $units = number_format((float) $specification->credit_units, 2, '.', '');
        $isCredited = fn (Get $get): bool => $get('status') === self::StatusCredited;
        $isSameCurriculum = fn (Get $get): bool => $get('../../same_curriculum') === 'same';
        $needsSource = fn (Get $get): bool => $isCredited($get) && ! $isSameCurriculum($get);

        return Group::make()
            ->statePath('e'.$entry->id)
            ->extraAttributes(fn (Get $get): array => [
                'class' => 'tala-crediting-row'.($get('status') === self::StatusCredited ? ' is-credited' : ''),
            ])
            ->schema([
                Grid::make(['default' => 1, 'sm' => 12])
                    ->extraAttributes(['class' => 'tala-crediting-row__head'])
                    ->schema([
                        SchemaView::make('filament.admin.enrollments.crediting-subject-header')
                            ->viewData([
                                'code' => $code,
                                'title' => $specification->title,
                                'units' => $units,
                                'flag' => $flag,
                            ])
                            ->columnSpan(['sm' => 6]),
                        ToggleButtons::make('status')
                            ->hiddenLabel()
                            ->inline()
                            ->grouped()
                            ->live()
                            ->options([
                                self::StatusCredited => 'Credited',
                                self::StatusNeed => 'Need to take',
                            ])
                            ->default(self::StatusNeed)
                            ->extraAttributes(['class' => 'tala-crediting-row__toggle'])
                            ->columnSpan(['sm' => 6]),
                    ]),
                Grid::make(['default' => 1, 'sm' => 6])
                    ->extraAttributes(['class' => 'tala-crediting-source'])
                    ->visibleJs(<<<'JS'
                        $get('status') === 'credited'
                        JS)
                    ->schema([
                        Select::make('tor_grade')
                            ->label('TOR grade')
                            ->placeholder('Select grade')
                            ->native(true)
                            ->live()
                            ->options(function (Get $get) use ($isSameCurriculum): array {
                                if ($isSameCurriculum($get)) {
                                    $options = self::siaPassingGradeOptions();
                                    $current = $get('tor_grade');
                                    if ($current === self::GradeOther || (is_string($current) && $current !== '' && ! array_key_exists($current, $options))) {
                                        $options[self::GradeOther] = 'Other (custom)';
                                    }

                                    return $options;
                                }

                                return self::differentCurriculumGradeOptions();
                            })
                            ->required($isCredited)
                            ->columnSpan(['sm' => 2]),
                        TextInput::make('tor_grade_custom')
                            ->label('Grade as printed')
                            ->placeholder('e.g., 92, 88%, 1.2')
                            ->visibleJs(<<<'JS'
                                $get('status') === 'credited' && $get('tor_grade') === '__other__'
                                JS)
                            ->required(fn (Get $get): bool => $isCredited($get) && $get('tor_grade') === self::GradeOther)
                            ->maxLength(StoreRegistrationCreditEvaluation::TorGradeMaxLength)
                            ->columnSpan(['sm' => 2]),
                        TextInput::make('source_course_code')
                            ->label('TOR code')
                            ->placeholder($code)
                            ->hidden($isSameCurriculum)
                            ->dehydrated()
                            ->required($needsSource)
                            ->maxLength(StoreRegistrationCreditEvaluation::SourceCodeMaxLength)
                            ->columnSpan(['sm' => 2]),
                        TextInput::make('source_units')
                            ->label('TOR units')
                            ->placeholder($units)
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(30)
                            ->hidden($isSameCurriculum)
                            ->dehydrated()
                            ->columnSpan(['sm' => 2]),
                        TextInput::make('source_course_title')
                            ->label('TOR course title')
                            ->placeholder($specification->title)
                            ->hidden($isSameCurriculum)
                            ->dehydrated()
                            ->required($needsSource)
                            ->maxLength(StoreRegistrationCreditEvaluation::SourceTitleMaxLength)
                            ->columnSpanFull(),
                        TextInput::make('remarks')
                            ->label('Remarks (optional)')
                            ->placeholder('Optional note on equivalency or approval')
                            ->maxLength(StoreRegistrationCreditEvaluation::RemarksMaxLength)
                            ->columnSpan(fn (Get $get): array => $isSameCurriculum($get) ? ['sm' => 4] : ['sm' => 6]),
                        Text::make('SIA subject code, title, and units are recorded automatically.')
                            ->visible($isSameCurriculum)
                            ->extraAttributes(['class' => 'tala-crediting-source__note'])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Correction cues for subjects the Student already passed or is taking at SIA.
     *
     * @return array<int, string> keyed by course specification ID
     */
    private static function studentFlags(?StudentProfile $student): array
    {
        if ($student === null) {
            return [];
        }

        return app(OfficialCourseResultProjection::class)->forStudent($student)
            ->filter(fn (array $attempt): bool => $attempt['course_specification'] !== null)
            ->groupBy(fn (array $attempt): int => (int) $attempt['course_specification']->id)
            ->map(fn (Collection $attempts): ?string => match (true) {
                $attempts->contains(fn (array $attempt): bool => $attempt['course_enrollment'] instanceof CourseEnrollment
                    && is_numeric($attempt['result']) && (float) $attempt['result'] <= 4.00) => 'Passed at SIA',
                $attempts->contains(fn (array $attempt): bool => $attempt['event'] === null
                    && $attempt['course_enrollment'] instanceof CourseEnrollment
                    && $attempt['course_enrollment']->is_current
                    && $attempt['course_enrollment']->status === CourseEnrollment::StatusActive) => 'Taking now at SIA',
                default => null,
            })
            ->filter()->all();
    }
}
