<?php

namespace App\Filament\Resources\StudentProfiles\Pages;

use App\Actions\Enrollment\CorrectRegistrationCreditEvaluation;
use App\Filament\Resources\Enrollments\Pages\Concerns\InteractsWithTransferCreditingWorkspace;
use App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Models\AdmissionApplication;
use App\Models\RegistrationCreditEvaluation;
use App\Models\StudentProfile;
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

class CorrectTransferCredits extends Page
{
    use InteractsWithRecord;
    use InteractsWithTransferCreditingWorkspace;

    protected static string $resource = StudentProfileResource::class;

    protected string $view = 'filament.admin.enrollments.transfer-crediting-workspace';

    #[Locked]
    public ?int $reviewedCreditEvaluationId = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAccess();

        $profile = $this->studentProfile();
        $current = RegistrationCreditEvaluation::effectiveForStudent($profile);
        $this->reviewedCreditEvaluationId = $current?->id;

        $this->curriculumVersionId = (int) ($current->curriculum_version_id ?? $profile->curriculum_version_id);
        $this->sameCurriculum = TransferCreditingForm::sameCurriculumState($current);
        $this->rows = TransferCreditingForm::rowsState(
            $this->curriculumVersionId,
            $current,
            $current?->same_curriculum === true,
        );
        $this->assessedYearLevel = $current?->assessed_year_level !== null
            ? (string) $current->assessed_year_level
            : null;
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        $user = auth()->user();

        abort_unless(
            $user instanceof User
            && $user->canAuthenticate()
            && $user->hasRole(User::StaffRoleRegistrar)
            && RegistrationCreditEvaluation::effectiveForStudent($this->studentProfile()) !== null,
            403,
        );
    }

    public function studentProfile(): StudentProfile
    {
        $record = $this->getRecord();
        abort_unless($record instanceof StudentProfile, 404);

        return $record;
    }

    public function getTitle(): string
    {
        return 'Correct transfer crediting';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Correct transfer crediting';
    }

    public function getSubheading(): string|Htmlable
    {
        return 'Record a corrected crediting. Earlier crediting stays in history; subjects passed or taken at SIA are marked.';
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return $this->previewCopies() !== [] ? Width::Full : Width::SixExtraLarge;
    }

    public function getBreadcrumbs(): array
    {
        return [
            StudentProfileResource::getUrl('index') => 'Student Profiles',
            $this->cancelUrl() => $this->learnerName(),
            '' => 'Correct transfer crediting',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToStudentProfile')
                ->label('Back to student profile')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => $this->cancelUrl()),
        ];
    }

    public function learnerName(): string
    {
        $profile = $this->studentProfile();

        return (string) ($profile->user?->getFilamentName()
            ?: collect([$profile->first_name, $profile->middle_name, $profile->last_name])->filter()->implode(' ')
            ?: 'Student');
    }

    public function learnerSubtitle(): string
    {
        $profile = $this->studentProfile();

        return collect([
            $profile->program?->name,
            $profile->student_number,
        ])->filter()->implode(' · ');
    }

    public function canChangeCurriculum(): bool
    {
        return false;
    }

    /** @return array<int, string> */
    public function curriculumOptions(): array
    {
        return [];
    }

    public function cancelUrl(): string
    {
        return StudentProfileResource::getUrl('view', [
            'record' => $this->studentProfile(),
            'recordTab' => 'academic',
        ]);
    }

    public function save(): void
    {
        $this->authorizeAccess();
        $this->validateCreditingWorkspace(requireCurriculum: false);

        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        $data = [
            'rows' => $this->rows,
            'same_curriculum' => $this->sameCurriculum,
            'assessed_year_level' => $this->assessedYearLevel,
        ];
        $lines = TransferCreditingForm::creditLines($data);

        try {
            app(CorrectRegistrationCreditEvaluation::class)->execute(
                $this->studentProfile(),
                $actor,
                $lines,
                TransferCreditingForm::sameCurriculum($data),
                trim($this->authorityReference),
                CarbonImmutable::parse($this->approvedOn),
                (int) $this->reviewedCreditEvaluationId,
                TransferCreditingForm::assessedYearLevel($data),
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
            ->title('Crediting corrected')
            ->body(count($lines) === 0 ? 'No subjects are credited now.' : count($lines).' subject(s) credited.')
            ->send();

        $this->redirect($this->cancelUrl());
    }

    protected function flagStudentProfile(): ?StudentProfile
    {
        return $this->studentProfile();
    }

    protected function previewAdmissionApplication(): ?AdmissionApplication
    {
        return RegistrationCreditEvaluation::effectiveForStudent($this->studentProfile())?->enrollment?->admissionApplication;
    }
}
