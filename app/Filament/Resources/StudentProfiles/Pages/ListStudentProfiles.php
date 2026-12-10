<?php

namespace App\Filament\Resources\StudentProfiles\Pages;

use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\StudentProfiles\StudentOnboardingActions;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

class ListStudentProfiles extends ListRecords
{
    use HasAcademicOversightReturn;

    protected static string $resource = StudentProfileResource::class;

    #[Url]
    public string $viewTab = 'academic-progress';

    public function usesAcademicOversightTable(): bool
    {
        return $this->isAcademicHeadReader();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->usesAcademicOversightTable() ? 'Student Academic Records' : parent::getTitle();
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        if ($this->isAcademicHeadReader()) {
            return [
                ...$this->academicOversightBreadcrumb(),
                $this->getTitle(),
            ];
        }

        if ($this->viewTab === 'academic-progress') {
            return [
                GradesAndCompletion::getUrl(['viewTab' => 'academic-progress']) => 'Students Record',
                'Student Profiles',
            ];
        }

        return [
            EnrollmentResource::getUrl('index') => 'Students & Enrollment',
            'Student Profiles',
        ];
    }

    protected function getHeaderActions(): array
    {
        if ($this->isAcademicHeadReader()) {
            return [$this->returnToOversightAction()];
        }

        if ($this->isRegistrarActor()) {
            return StudentOnboardingActions::make(
                isVisible: fn (): bool => $this->isRegistrarActor(),
            );
        }

        return $this->isAcademicHeadReader()
            ? [$this->returnToOversightAction()]
            : [];
    }
}
