<?php

namespace App\Filament\Resources\FacultyTermLoadOverrides\Pages;

use App\Filament\Resources\FacultyTermLoadOverrides\FacultyTermLoadOverrideResource;
use App\Filament\Resources\FacultyTermLoadOverrides\Schemas\FacultyTermLoadOverrideForm;
use App\Models\FacultyTermLoadOverride;
use App\Models\ScheduleGenerationRun;
use App\Models\Term;
use App\Models\User;
use App\Support\HasTermPlanningContext;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Alignment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateFacultyTermLoadOverride extends CreateRecord
{
    use HasTermPlanningContext {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = FacultyTermLoadOverrideResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-load-exception-form'];
    }

    public function getTitle(): string
    {
        return 'Add load exception';
    }

    public function getBreadcrumb(): string
    {
        return 'Add load exception';
    }

    public function getSubheading(): string
    {
        return 'Record the approved teaching-unit limit for one teacher in this Term.';
    }

    /** @return array<Action|ActionGroup> */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction()->label('Cancel')->color('gray'),
            ...($this->canCreateAnother() ? [$this->getCreateAnotherFormAction()->label('Save & add another')->color('gray')] : []),
            $this->getCreateFormAction()->label('Add load exception'),
        ];
    }

    public function getFormActionsAlignment(): string|Alignment
    {
        return Alignment::End;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = $this->termPlanningFormData($data);
        $term = Term::query()->find($data['term_id'] ?? null);

        if ($term === null || $term->default_max_units === null) {
            throw ValidationException::withMessages(['data.term_id' => 'Record this Term’s default teaching load before adding a Faculty load exception.']);
        }

        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages(['data.term_id' => 'This Term is closed and read-only.']);
        }

        return [...$data, 'default_max_units_snapshot' => $term->default_max_units];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): FacultyTermLoadOverride {
            $term = Term::query()->whereKey($data['term_id'] ?? null)->lockForUpdate()->first();

            if (! $term instanceof Term || $term->default_max_units === null) {
                throw ValidationException::withMessages(['data.term_id' => 'Record this Term’s default teaching load before adding a Faculty load exception.']);
            }

            if ($term->state === Term::StateClosed) {
                throw ValidationException::withMessages(['data.term_id' => 'This Term is closed and read-only.']);
            }

            $facultyId = (int) ($data['faculty_user_id'] ?? 0);
            $facultyName = User::query()->whereKey($facultyId)->value('name');
            $baseUnits = (float) $term->default_max_units;
            $overloadUnits = (float) ($data['approved_overload_units'] ?? 0);
            $isActive = (bool) ($data['is_active'] ?? true);
            $effectiveAllowed = $isActive ? ($baseUnits + $overloadUnits) : $baseUnits;

            $floorError = FacultyTermLoadOverrideForm::validateLoadLimitFloor(
                $term,
                $facultyId,
                $effectiveAllowed,
                is_string($facultyName) ? $facultyName : null,
            );

            if ($floorError !== null) {
                throw ValidationException::withMessages(['data.approved_overload_units' => $floorError]);
            }

            /** @var FacultyTermLoadOverride $created */
            $created = parent::handleRecordCreation([
                ...$data,
                'default_max_units_snapshot' => $term->default_max_units,
            ]);

            ScheduleGenerationRun::markActiveCandidatesStaleForTerm((int) $term->id);

            return $created;
        }, attempts: 3);
    }

    protected function getRedirectUrl(): string
    {
        return $this->termId === null ? parent::getRedirectUrl() : $this->getResourceUrl('index');
    }
}
