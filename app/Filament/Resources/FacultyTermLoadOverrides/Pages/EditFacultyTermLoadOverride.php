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
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Alignment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditFacultyTermLoadOverride extends EditRecord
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
        return 'Edit load exception';
    }

    public function getBreadcrumb(): string
    {
        return 'Edit load exception';
    }

    public function getSubheading(): string
    {
        return 'Update the approved teaching-unit limit for this teacher.';
    }

    /** @return array<Action|ActionGroup> */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction()->label('Cancel'),
            $this->getSaveFormAction()->label('Save changes'),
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
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();
        abort_unless($record instanceof FacultyTermLoadOverride, 404);

        return [...$this->termPlanningFormData($data), 'term_id' => $record->term_id, 'default_max_units_snapshot' => $record->default_max_units_snapshot];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): FacultyTermLoadOverride {
            $locked = FacultyTermLoadOverride::query()->whereKey($record)->lockForUpdate()->firstOrFail();
            $term = Term::query()->whereKey($locked->term_id)->lockForUpdate()->firstOrFail();

            if ($term->state === Term::StateClosed) {
                throw ValidationException::withMessages(['data.term_id' => 'This Term is closed and read-only.']);
            }

            $facultyId = (int) ($data['faculty_user_id'] ?? $locked->faculty_user_id);
            $facultyName = User::query()->whereKey($facultyId)->value('name');
            $baseUnits = (float) $locked->default_max_units_snapshot;
            $overloadUnits = (float) ($data['approved_overload_units'] ?? $locked->approved_overload_units ?? 0);
            $isActive = (bool) ($data['is_active'] ?? $locked->is_active ?? true);
            $effectiveAllowed = $isActive
                ? ($baseUnits + $overloadUnits)
                : (float) ($term->default_max_units ?? 24);

            $floorError = FacultyTermLoadOverrideForm::validateLoadLimitFloor(
                $term,
                $facultyId,
                $effectiveAllowed,
                is_string($facultyName) ? $facultyName : null,
            );

            if ($floorError !== null) {
                throw ValidationException::withMessages(['data.approved_overload_units' => $floorError]);
            }

            $locked->update([
                ...$data,
                'term_id' => $locked->term_id,
                'default_max_units_snapshot' => $locked->default_max_units_snapshot,
            ]);

            ScheduleGenerationRun::markActiveCandidatesStaleForTerm((int) $term->id);

            return $locked;
        }, attempts: 3);
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()
                ->label('View details')
                ->url(fn (): string => $this->getResourceUrl('view', ['record' => $this->getRecord()])),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->termId === null ? parent::getRedirectUrl() : $this->getResourceUrl('index');
    }
}
