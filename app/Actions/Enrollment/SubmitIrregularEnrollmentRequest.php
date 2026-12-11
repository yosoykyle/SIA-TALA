<?php

namespace App\Actions\Enrollment;

use App\Actions\Academics\IrregularStudentReasons;
use App\Models\Enrollment;
use App\Models\IrregularEnrollmentRequest;
use App\Models\Section;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a student's "Enroll as irregular" request for an Individually Advised case (#99 Scope 11).
 *
 * The request only proposes classes. The Registrar still prepares the official proposal from it
 * (PRD 04 §2.1), so seats are not reserved here.
 */
class SubmitIrregularEnrollmentRequest
{
    public function __construct(
        private readonly RegistrationClassChoices $classChoices,
        private readonly IrregularStudentReasons $reasons,
    ) {}

    /**
     * @param  list<int|string>  $sectionIds
     * @param  list<string>  $documents
     */
    public function execute(Enrollment $case, User $actor, array $sectionIds, ?string $remarks, array $documents = []): IrregularEnrollmentRequest
    {
        return DB::transaction(function () use ($case, $actor, $sectionIds, $remarks, $documents): IrregularEnrollmentRequest {
            /** @var Enrollment $lockedCase */
            $lockedCase = Enrollment::query()
                ->with(['studentProfile', 'term'])
                ->lockForUpdate()
                ->findOrFail($case->id);
            $student = $lockedCase->studentProfile;

            if ($student === null || (int) $lockedCase->credential_user_id !== (int) $actor->id || ! $actor->hasRole('student')) {
                throw ValidationException::withMessages(['request' => 'Only the student can submit this irregular enrollment request.']);
            }
            if ($lockedCase->canonical_outcome !== Enrollment::OutcomeInProgress || $lockedCase->selection_basis !== Enrollment::SelectionIndividuallyAdvised) {
                throw ValidationException::withMessages(['request' => 'Irregular enrollment requests are only for open Individually Advised enrollments.']);
            }
            if ($lockedCase->current_proposal_version_id !== null) {
                throw ValidationException::withMessages(['request' => 'The Registrar already prepared your subjects. Review them on this page.']);
            }

            $existing = IrregularEnrollmentRequest::query()
                ->where('enrollment_id', $lockedCase->id)
                ->lockForUpdate()
                ->first();
            if ($existing !== null && $existing->state !== IrregularEnrollmentRequest::StateReturned) {
                throw ValidationException::withMessages(['request' => 'Your irregular application is already with the Registrar. You can change it only if the Registrar returns it for correction.']);
            }

            $review = $this->reasons->forStudent($student, $lockedCase->term);
            if ($review['has_missing_prior_history'] ?? false) {
                throw ValidationException::withMessages([
                    'request' => $review['missing_prior_history_reason'] ?? 'Prior academic history from earlier academic years has not been encoded yet. Ask the Registrar to record prior subjects before irregular self-enrollment.',
                ]);
            }

            $choices = $this->classChoices->forCase($lockedCase);
            $selected = collect($sectionIds)->map(fn (mixed $id): int => (int) $id)->filter()->unique()->values();
            if ($selected->isEmpty()) {
                throw ValidationException::withMessages(['section_ids' => 'Choose at least one class.']);
            }

            /** @var Collection<int, Section> $sections */
            $sections = $choices['sections']->whereIn('id', $selected)->values();
            if ($sections->count() !== $selected->count()) {
                throw ValidationException::withMessages(['section_ids' => 'One of the chosen classes is no longer offered to you. Review your choices.']);
            }

            $options = $this->classChoices->sectionOptions($lockedCase, $selected->all(), $choices);
            $courseIds = collect();
            foreach ($sections as $section) {
                $courseId = (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0);
                $label = $section->termOffering?->course()?->code ?? $section->code;
                if ($courseIds->contains($courseId)) {
                    throw ValidationException::withMessages(['section_ids' => 'Choose only one class for '.$label.'.']);
                }
                $courseIds->push($courseId);
                if ($this->classChoices->seats($lockedCase, $section)['remaining'] <= 0) {
                    throw ValidationException::withMessages(['section_ids' => $label.' · '.$section->code.' is full. Choose another class.']);
                }
                if (str_contains((string) ($options[$section->id] ?? ''), 'unmet') || str_contains((string) ($options[$section->id] ?? ''), 'Already passed')) {
                    throw ValidationException::withMessages(['section_ids' => $label.' is locked for you: '.str((string) $options[$section->id])->afterLast(' · ').'.']);
                }
            }

            $openOfferedCourseIds = $choices['sections']
                ->filter(fn (Section $section): bool => $this->classChoices->seats($lockedCase, $section)['remaining'] > 0)
                ->map(fn (Section $section): int => (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0))
                ->filter()
                ->unique();
            $missingRetakes = $this->reasons->mandatoryRetakeCourseIds($student)
                ->filter(fn (int $courseId): bool => $openOfferedCourseIds->contains($courseId) && ! $courseIds->contains($courseId));
            if ($missingRetakes->isNotEmpty()) {
                $codes = $choices['sections']
                    ->filter(fn (Section $section): bool => $missingRetakes->contains((int) ($section->termOffering?->courseSpecification()?->course_id ?? 0)))
                    ->map(fn (Section $section): string => (string) $section->termOffering?->course()?->code)
                    ->unique()->implode(', ');
                throw ValidationException::withMessages(['section_ids' => 'You must retake '.$codes.'. Choose a class for it.']);
            }

            $evaluation = $this->classChoices->evaluateSelection($lockedCase, $selected->all(), $choices);
            if ($evaluation['clashes'] !== []) {
                $details = collect($evaluation['clashes'])->pluck('detail')->implode('; ');
                throw ValidationException::withMessages(['section_ids' => 'Schedule clash detected: '.$details.'.']);
            }
            if ($evaluation['over_unit_limit']) {
                $selectedLabel = rtrim(rtrim(number_format((float) $evaluation['selected_units'], 2), '0'), '.');
                $maxLabel = rtrim(rtrim(number_format((float) $evaluation['max_units'], 2), '0'), '.');
                throw ValidationException::withMessages(['section_ids' => 'Selected subjects ('.$selectedLabel.' units) exceed your maximum allowed load of '.$maxLabel.' units for this term.']);
            }

            $units = $sections->sum(fn (Section $section): float => (float) $section->termOffering?->courseSpecification()?->credit_units);

            return IrregularEnrollmentRequest::query()->updateOrCreate(
                ['enrollment_id' => $lockedCase->id],
                [
                    'student_profile_id' => $student->id,
                    'state' => IrregularEnrollmentRequest::StateSubmitted,
                    'reasons' => $review['reasons'],
                    'student_remarks' => filled($remarks) ? trim((string) $remarks) : null,
                    'supporting_documents' => $documents !== [] ? array_values($documents) : ($existing?->supporting_documents),
                    'section_ids' => $selected->all(),
                    'selected_units' => $units,
                    'submitted_at' => now(),
                    'returned_at' => null,
                    'returned_by' => null,
                    'return_reason' => null,
                ],
            );
        }, attempts: 3);
    }
}
