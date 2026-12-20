<?php

namespace App\Actions\Enrollment;

use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\TermCohort;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class ResolveEnrollmentStudentSection
{
    /**
     * Resolve the student section (`TermCohort`) for an enrollment without overwriting
     * an explicit manual Registrar assignment.
     *
     * Priority:
     * 1. Existing `student_section_id` on the Enrollment (manual or prior auto-assignment).
     * 2. Persisted `source_snapshot.term_cohort_id` chosen by `PrepareStandardRegistration`.
     * 3. Unambiguous intersection of confirmed TermCohorts across the enrollment's linked
     *    classes (works for both Regular and single-section Irregular/Transferee loads;
     *    returns null for true multi-cohort mixed-load schedules).
     */
    public function resolveForEnrollment(Enrollment $enrollment, ?RegistrationProposalVersion $proposal = null): ?TermCohort
    {
        $enrollment->loadMissing([
            'studentSection',
            'studentProfile.entryTerm',
            'admissionApplication',
            'currentProposalVersion.curriculumVersion',
            'currentProposalVersion.items.section.cohorts',
            'courseEnrollments.section.cohorts',
        ]);

        if ($enrollment->student_section_id !== null) {
            return $enrollment->studentSection;
        }

        $proposal ??= $enrollment->currentProposalVersion;
        if ($proposal instanceof RegistrationProposalVersion) {
            $proposal->loadMissing(['curriculumVersion', 'items.section.cohorts']);
        }

        $programId = $proposal?->curriculumVersion->program_id
            ?? $enrollment->studentProfile->program_id
            ?? $enrollment->admissionApplication->program_id;

        if ($programId === null) {
            return null;
        }

        $snapshotCohortId = data_get($proposal?->source_snapshot, 'term_cohort_id');
        if (is_numeric($snapshotCohortId) && (int) $snapshotCohortId > 0) {
            $snapshotCohort = TermCohort::query()->find((int) $snapshotCohortId);
            if ($this->matchesEnrollmentScope($snapshotCohort, $enrollment, (int) $programId)) {
                return $snapshotCohort;
            }
        }

        $sections = ($proposal instanceof RegistrationProposalVersion && $proposal->items->isNotEmpty())
            ? $proposal->items->pluck('section')
            : $enrollment->courseEnrollments
                ->where('is_current', true)
                ->where('status', CourseEnrollment::StatusActive)
                ->pluck('section');

        /** @var Collection<int, Section> $uniqueSections */
        $uniqueSections = $sections
            ->filter(fn (mixed $section): bool => $section instanceof Section)
            ->unique(fn (Section $section): int => (int) $section->id)
            ->values();

        if ($uniqueSections->isEmpty()) {
            return null;
        }

        (new EloquentCollection($uniqueSections->all()))->loadMissing('cohorts');

        /** @var list<Collection<int, TermCohort>> $cohortBearingSets */
        $cohortBearingSets = [];
        foreach ($uniqueSections as $section) {
            $matching = $section->cohorts
                ->filter(fn (TermCohort $cohort): bool => $this->matchesEnrollmentScope($cohort, $enrollment, (int) $programId))
                ->values();

            if ($matching->isNotEmpty()) {
                $cohortBearingSets[] = $matching;
            }
        }

        if ($cohortBearingSets === []) {
            return null;
        }

        /** @var Collection<int, TermCohort> $cohortsById */
        $cohortsById = collect();
        foreach ($cohortBearingSets as $set) {
            foreach ($set as $cohort) {
                $cohortsById->put((int) $cohort->id, $cohort);
            }
        }

        $intersectedIds = array_map('intval', $cohortBearingSets[0]->pluck('id')->all());
        for ($i = 1, $count = count($cohortBearingSets); $i < $count; $i++) {
            $nextIds = array_map('intval', $cohortBearingSets[$i]->pluck('id')->all());
            $intersectedIds = array_values(array_intersect($intersectedIds, $nextIds));
            if ($intersectedIds === []) {
                return null;
            }
        }

        /** @var Collection<int, TermCohort> $candidates */
        $candidates = collect($intersectedIds)
            ->map(fn (int $id): ?TermCohort => $cohortsById->get($id))
            ->filter()
            ->values();

        if ($candidates->count() === 1) {
            return $candidates->sole();
        }

        $curriculumVersionId = (int) ($proposal->curriculum_version_id
            ?? $enrollment->studentProfile->curriculum_version_id);
        if ($curriculumVersionId > 0) {
            $byCurriculum = $candidates
                ->filter(fn (TermCohort $cohort): bool => (int) $cohort->curriculum_version_id === (int) $curriculumVersionId)
                ->values();
            if ($byCurriculum->isNotEmpty()) {
                $candidates = $byCurriculum;
            }
        }

        if ($candidates->count() > 1) {
            $entryAcademicYearId = $enrollment->studentProfile?->resolvedEntryAcademicYearId();
            if ($entryAcademicYearId !== null) {
                $byBatch = $candidates
                    ->filter(fn (TermCohort $cohort): bool => (int) $cohort->entry_academic_year_id === (int) $entryAcademicYearId)
                    ->values();
                if ($byBatch->isNotEmpty()) {
                    $candidates = $byBatch;
                }
            }
        }

        return $candidates->count() === 1 ? $candidates->sole() : null;
    }

    /**
     * Canonical confirmed student-section options for an enrollment (shared by
     * `ViewStudentProfile` and `ViewEnrollment`).
     *
     * @return array<int, string>
     */
    public function eligibleSectionOptions(Enrollment $enrollment): array
    {
        $enrollment->loadMissing([
            'currentProposalVersion.curriculumVersion',
            'currentProposalVersion.items.termOffering.curriculumEntry',
            'courseEnrollments.termOffering.curriculumEntry',
            'studentProfile',
        ]);

        $programId = $enrollment->currentProposalVersion?->curriculumVersion->program_id
            ?? $enrollment->studentProfile->program_id;
        $curriculumVersionId = (int) ($enrollment->currentProposalVersion->curriculum_version_id
            ?? $enrollment->studentProfile->curriculum_version_id);

        $yearLevels = $enrollment->courseEnrollments
            ->where('is_current', true)
            ->map(fn (CourseEnrollment $courseEnrollment): ?string => $courseEnrollment->termOffering?->curriculumEntry?->year_level !== null
                ? (string) $courseEnrollment->termOffering->curriculumEntry->year_level
                : null)
            ->filter()
            ->unique()
            ->values();

        if ($yearLevels->isEmpty() && $enrollment->currentProposalVersion !== null) {
            $yearLevels = $enrollment->currentProposalVersion->items
                ->map(fn ($item): ?string => $item->termOffering?->curriculumEntry?->year_level !== null
                    ? (string) $item->termOffering->curriculumEntry->year_level
                    : null)
                ->filter()
                ->unique()
                ->values();
        }

        $singleYearLevel = $yearLevels->count() === 1 && ctype_digit((string) $yearLevels->first())
            ? (int) $yearLevels->first()
            : null;

        return TermCohort::query()
            ->where('term_id', $enrollment->term_id)
            ->where('program_id', $programId)
            ->where('state', 'Confirmed')
            ->when($curriculumVersionId > 0, fn ($query) => $query->where(fn ($nested) => $nested
                ->where('curriculum_version_id', $curriculumVersionId)
                ->orWhereNull('curriculum_version_id')))
            ->when($singleYearLevel !== null && $singleYearLevel > 0, fn ($query) => $query->where(fn ($nested) => $nested
                ->where('year_level', $singleYearLevel)
                ->orWhereNull('year_level')))
            ->orderBy('reference')
            ->pluck('reference', 'id')
            ->all();
    }

    private function matchesEnrollmentScope(?TermCohort $cohort, Enrollment $enrollment, int $programId): bool
    {
        return $cohort instanceof TermCohort
            && $cohort->state === 'Confirmed'
            && (int) $cohort->term_id === (int) $enrollment->term_id
            && (int) $cohort->program_id === $programId;
    }
}
