<?php

namespace App\Filament\Resources\Enrollments\Pages\Concerns;

use App\Actions\Academics\YearLevelStanding;
use App\Actions\Enrollment\StoreRegistrationCreditEvaluation;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Models\AdmissionApplication;
use App\Models\CurriculumEntry;
use App\Models\StudentProfile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

trait InteractsWithTransferCreditingWorkspace
{
    public ?int $curriculumVersionId = null;

    public ?string $sameCurriculum = null;

    /** @var array<string, array<string, mixed>> */
    public array $rows = [];

    public ?string $assessedYearLevel = null;

    public string $authorityReference = '';

    public string $approvedOn = '';

    public bool $showTorPreview = true;

    public function updatedCurriculumVersionId(): void
    {
        $this->rows = TransferCreditingForm::rowsState(
            $this->curriculumVersionId,
            null,
            $this->sameCurriculum === 'same',
        );
    }

    public function updatedSameCurriculum(?string $value): void
    {
        $this->rows = TransferCreditingForm::withSameCurriculumSource(
            $this->rows,
            $this->curriculumVersionId,
            $value === 'same',
        );
    }

    public function toggleSubject(string $key): void
    {
        $row = is_array($this->rows[$key] ?? null) ? $this->rows[$key] : ['status' => TransferCreditingForm::StatusNeed];
        $nextStatus = ($row['status'] ?? TransferCreditingForm::StatusNeed) === TransferCreditingForm::StatusCredited
            ? TransferCreditingForm::StatusNeed
            : TransferCreditingForm::StatusCredited;

        $row['status'] = $nextStatus;
        $this->rows[$key] = $row;

        if ($nextStatus === TransferCreditingForm::StatusCredited && $this->sameCurriculum === 'same') {
            $this->rows = TransferCreditingForm::withSameCurriculumSource(
                $this->rows,
                $this->curriculumVersionId,
                true,
            );
        }
    }

    public function creditTerm(string $termKey): void
    {
        $term = collect($this->groupedTerms())->firstWhere('key', $termKey);
        if (! is_array($term)) {
            return;
        }

        foreach ($term['entries'] as $entry) {
            $key = $entry['key'];
            $row = is_array($this->rows[$key] ?? null) ? $this->rows[$key] : [];
            $row['status'] = TransferCreditingForm::StatusCredited;
            $this->rows[$key] = $row;
        }

        if ($this->sameCurriculum === 'same') {
            $this->rows = TransferCreditingForm::withSameCurriculumSource(
                $this->rows,
                $this->curriculumVersionId,
                true,
            );
        }
    }

    public function clearTerm(string $termKey): void
    {
        $term = collect($this->groupedTerms())->firstWhere('key', $termKey);
        if (! is_array($term)) {
            return;
        }

        foreach ($term['entries'] as $entry) {
            $key = $entry['key'];
            $row = is_array($this->rows[$key] ?? null) ? $this->rows[$key] : [];
            $row['status'] = TransferCreditingForm::StatusNeed;
            $this->rows[$key] = $row;
        }
    }

    public function toggleTorPreview(): void
    {
        $this->showTorPreview = ! $this->showTorPreview;
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     short_label: string,
     *     year_rank: int,
     *     credited_count: int,
     *     total_count: int,
     *     credited_units: float,
     *     total_units: float,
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
    public function groupedTerms(): array
    {
        return collect(TransferCreditingForm::groupedTerms($this->curriculumVersionId, $this->flagStudentProfile()))
            ->map(function (array $term): array {
                $creditedCount = 0;
                $creditedUnits = 0.0;
                $totalUnits = 0.0;

                foreach ($term['entries'] as $entry) {
                    $totalUnits += $entry['units_float'];
                    if (($this->rows[$entry['key']]['status'] ?? null) === TransferCreditingForm::StatusCredited) {
                        $creditedCount++;
                        $creditedUnits += $entry['units_float'];
                    }
                }

                return [
                    ...$term,
                    'credited_count' => $creditedCount,
                    'total_count' => count($term['entries']),
                    'credited_units' => $creditedUnits,
                    'total_units' => $totalUnits,
                ];
            })
            ->values()
            ->all();
    }

    /**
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
    public function standingSummary(): array
    {
        return TransferCreditingForm::standingSummary(
            $this->curriculumVersionId,
            $this->rows,
            $this->assessedYearLevel,
        );
    }

    /** @return array<int, string> */
    public function yearLevelOptions(): array
    {
        $maxYear = 4;
        if ($this->curriculumVersionId !== null) {
            $detected = (int) CurriculumEntry::query()
                ->where('curriculum_version_id', $this->curriculumVersionId)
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
    }

    /** @return list<array{id: int, label: string, view_url: string, download_url: string}> */
    public function previewCopies(): array
    {
        return TransferCreditingForm::previewCopies($this->previewAdmissionApplication());
    }

    /** @return array<string, string> */
    public function siaPassingGradeOptions(): array
    {
        return TransferCreditingForm::siaPassingGradeOptions();
    }

    /** @return array<string, array<string, string>> */
    public function differentCurriculumGradeOptions(): array
    {
        return TransferCreditingForm::differentCurriculumGradeOptions();
    }

    public function manilaToday(): string
    {
        return now((string) config('app.display_timezone', 'Asia/Manila'))->toDateString();
    }

    /**
     * @throws ValidationException
     */
    protected function validateCreditingWorkspace(bool $requireCurriculum): void
    {
        $this->resetErrorBag();

        $rules = [
            'sameCurriculum' => ['required', 'in:same,different'],
            'assessedYearLevel' => ['nullable', 'integer', 'min:1'],
            'authorityReference' => ['required', 'string', 'max:255'],
            'approvedOn' => ['required', 'date', 'before_or_equal:'.$this->manilaToday()],
        ];

        if ($requireCurriculum) {
            $rules['curriculumVersionId'] = ['required', 'integer'];
        }

        $messages = [
            'sameCurriculum.required' => 'Choose whether the previous school’s curriculum is the same as SIA’s.',
            'authorityReference.required' => 'Enter the external approval memo or reference.',
            'approvedOn.required' => 'Enter the external approval date.',
            'approvedOn.before_or_equal' => 'External approval date cannot be in the future (Philippine Time).',
        ];

        $isSame = $this->sameCurriculum === 'same';

        foreach ($this->rows as $key => $row) {
            if (($row['status'] ?? null) !== TransferCreditingForm::StatusCredited) {
                continue;
            }

            $rules["rows.{$key}.tor_grade"] = ['required', 'string', 'max:'.StoreRegistrationCreditEvaluation::TorGradeMaxLength];
            $messages["rows.{$key}.tor_grade.required"] = 'Select a TOR grade.';

            if (($row['tor_grade'] ?? null) === TransferCreditingForm::GradeOther) {
                $rules["rows.{$key}.tor_grade_custom"] = ['required', 'string', 'max:'.StoreRegistrationCreditEvaluation::TorGradeMaxLength];
                $messages["rows.{$key}.tor_grade_custom.required"] = 'Enter the grade as printed on the TOR.';
            }

            if (! $isSame) {
                $rules["rows.{$key}.source_course_code"] = ['required', 'string', 'max:'.StoreRegistrationCreditEvaluation::SourceCodeMaxLength];
                $rules["rows.{$key}.source_course_title"] = ['required', 'string', 'max:'.StoreRegistrationCreditEvaluation::SourceTitleMaxLength];
                $rules["rows.{$key}.source_units"] = ['nullable', 'numeric', 'min:0', 'max:30'];
                $messages["rows.{$key}.source_course_code.required"] = 'Enter the TOR course code.';
                $messages["rows.{$key}.source_course_title.required"] = 'Enter the TOR course title.';
                $messages["rows.{$key}.source_units.numeric"] = 'TOR units must be a number.';
            }

            $rules["rows.{$key}.remarks"] = ['nullable', 'string', 'max:'.StoreRegistrationCreditEvaluation::RemarksMaxLength];
        }

        $validator = Validator::make([
            'curriculumVersionId' => $this->curriculumVersionId,
            'sameCurriculum' => $this->sameCurriculum,
            'assessedYearLevel' => filled($this->assessedYearLevel) ? $this->assessedYearLevel : null,
            'authorityReference' => trim($this->authorityReference),
            'approvedOn' => $this->approvedOn,
            'rows' => $this->rows,
        ], $rules, $messages);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    protected function flagStudentProfile(): ?StudentProfile
    {
        return null;
    }

    abstract protected function previewAdmissionApplication(): ?AdmissionApplication;
}
