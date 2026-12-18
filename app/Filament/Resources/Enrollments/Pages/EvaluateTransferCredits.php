<?php

namespace App\Filament\Resources\Enrollments\Pages;

use App\Actions\Enrollment\RecordRegistrationCreditEvaluation;
use App\Actions\Enrollment\RegistrationAcademicEligibilityQuery;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithTransferCreditingWorkspace;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Models\AdmissionApplication;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\RegistrationCreditEvaluation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EvaluateTransferCredits extends Page
{
    use InteractsWithRecord;
    use InteractsWithTransferCreditingWorkspace;

    protected static string $resource = EnrollmentResource::class;

    protected string $view = 'filament.admin.enrollments.transfer-crediting-workspace';

    /** @var array{submission: int, lock: int, evaluation: ?int}|null */
    #[Locked]
    public ?array $reviewedAcademicEvaluation = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAccess();

        $case = $this->enrollment()->fresh();
        $latest = RegistrationCreditEvaluation::query()
            ->where('enrollment_id', $case->id)
            ->latest('id')
            ->first();

        $this->reviewedAcademicEvaluation = [
            'submission' => (int) $case->admissionApplication->current_submission_version_id,
            'lock' => $case->lock_version,
            'evaluation' => $latest?->id,
        ];

        $curriculumId = $latest->curriculum_version_id
            ?? app(RegistrationAcademicEligibilityQuery::class)->resolveStudentCurriculum($case)->id
            ?? CurriculumVersion::query()
                ->where('program_id', $case->admissionApplication?->program_id)
                ->where('state', CurriculumVersion::StateActive)
                ->orderBy('id')
                ->value('id');

        $this->curriculumVersionId = $curriculumId !== null ? (int) $curriculumId : null;
        $this->sameCurriculum = TransferCreditingForm::sameCurriculumState($latest);
        $this->rows = TransferCreditingForm::rowsState(
            $this->curriculumVersionId,
            $latest,
            $latest?->same_curriculum === true,
        );
        $this->assessedYearLevel = $latest?->assessed_year_level !== null
            ? (string) $latest->assessed_year_level
            : null;
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        $user = auth()->user();
        $case = $this->enrollment();

        abort_unless(
            $user instanceof User
            && $user->canAuthenticate()
            && $user->hasRole(User::StaffRoleRegistrar)
            && $case->canonical_outcome === Enrollment::OutcomeInProgress
            && $case->admissionApplication?->application_path === AdmissionApplication::PathTransferee,
            403,
        );
    }

    public function enrollment(): Enrollment
    {
        $record = $this->getRecord();
        abort_unless($record instanceof Enrollment, 404);

        return $record;
    }

    public function getTitle(): string
    {
        return 'Credit transferee subjects';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Credit transferee subjects';
    }

    public function getSubheading(): string|Htmlable
    {
        return 'Compare the transferee’s TOR with the SIA curriculum and mark credited subjects. Leave all subjects unchecked for a no-credit result.';
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return $this->previewCopies() !== [] ? Width::Full : Width::SixExtraLarge;
    }

    public function getBreadcrumbs(): array
    {
        return [
            EnrollmentResource::getUrl('index') => 'Enrollments',
            EnrollmentResource::getUrl('view', ['record' => $this->enrollment()]) => 'Enrollment record',
            '' => 'Credit transferee subjects',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToEnrollment')
                ->label('Back to enrollment')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => $this->cancelUrl()),
        ];
    }

    public function learnerName(): string
    {
        return (string) ($this->enrollment()->credentialUser?->getFilamentName() ?? 'Transferee');
    }

    public function learnerSubtitle(): string
    {
        $case = $this->enrollment();

        return collect([
            $case->admissionApplication?->program?->name,
            $case->term?->label,
        ])->filter()->implode(' · ');
    }

    public function canChangeCurriculum(): bool
    {
        return true;
    }

    /** @return array<int, string> */
    public function curriculumOptions(): array
    {
        $case = $this->enrollment();
        $programId = $case->admissionApplication?->program_id;
        $preferredCurriculumId = app(RegistrationAcademicEligibilityQuery::class)->resolveStudentCurriculum($case)?->id;

        return CurriculumVersion::query()
            ->with('academicYears')
            ->where('program_id', $programId)
            ->whereIn('state', [CurriculumVersion::StateActive, CurriculumVersion::StateSuperseded])
            ->orderByDesc('id')
            ->get()
            ->sortBy(fn (CurriculumVersion $curriculum): array => [
                $curriculum->id === $preferredCurriculumId ? 0 : 1,
                $curriculum->state === CurriculumVersion::StateActive ? 0 : 1,
                -$curriculum->id,
            ])
            ->mapWithKeys(fn (CurriculumVersion $curriculum): array => [
                $curriculum->id => $curriculum->batchLabel(),
            ])
            ->all();
    }

    public function cancelUrl(): string
    {
        return EnrollmentResource::getUrl('view', ['record' => $this->enrollment()]);
    }

    public function save(): void
    {
        $this->authorizeAccess();
        $this->validateCreditingWorkspace(requireCurriculum: true);

        $review = $this->reviewedAcademicEvaluation;
        if ($review === null) {
            throw ValidationException::withMessages(['evaluation' => 'Reopen the academic evaluation.']);
        }

        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        $data = [
            'rows' => $this->rows,
            'same_curriculum' => $this->sameCurriculum,
            'assessed_year_level' => $this->assessedYearLevel,
        ];
        $lines = TransferCreditingForm::creditLines($data);

        try {
            app(RecordRegistrationCreditEvaluation::class)->execute(
                $this->enrollment(),
                $actor,
                array_keys($lines),
                trim($this->authorityReference),
                CarbonImmutable::parse($this->approvedOn),
                $review['submission'],
                (int) $this->curriculumVersionId,
                $review['lock'],
                $review['evaluation'],
                creditLines: $lines,
                sameCurriculum: TransferCreditingForm::sameCurriculum($data),
                assessedYearLevel: TransferCreditingForm::assessedYearLevel($data),
            );
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title('Crediting was not saved')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            throw $exception;
        }

        Notification::make()
            ->success()
            ->title('Academic evaluation recorded')
            ->body(count($lines) === 0 ? 'No subjects credited.' : count($lines).' subject(s) credited.')
            ->send();

        $this->redirect($this->cancelUrl());
    }

    protected function previewAdmissionApplication(): ?AdmissionApplication
    {
        return $this->enrollment()->admissionApplication;
    }
}
