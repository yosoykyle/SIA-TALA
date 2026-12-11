<?php

namespace App\Filament\Resources\CalendarEvents\Pages;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\HasTermPlanningContext;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Alignment;

class CreateCalendarEvent extends CreateRecord
{
    use HasTermPlanningContext {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = CalendarEventResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-weekly-unavailable-form'];
    }

    /** @return array<Action|ActionGroup> */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction()->label('Cancel')->color('gray'),
            ...($this->canCreateAnother() ? [$this->getCreateAnotherFormAction()->label('Save & add another')->color('gray')] : []),
            $this->getCreateFormAction()->label('Add unavailable time'),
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

        /** @var User $actor */
        $actor = auth()->user();

        $contexts = app(WorkspaceContextResolver::class);
        $isRegistrarContext = $actor->hasRole(User::StaffRoleRegistrar)
            && ! $contexts->isAcademicHeadWorkspace($actor)
            && ! $contexts->isSelected($actor, User::StaffRoleFaculty);

        if (! $isRegistrarContext && $actor->hasAnyRole([User::StaffRoleFaculty, User::StaffRoleAcademicHead])) {
            $data['event_type'] = CalendarEvent::TypeUnavailable;
            $data['scope_type'] = CalendarEvent::ScopeFaculty;
        }

        if (! $isRegistrarContext && $actor->hasRole(User::StaffRoleFaculty)) {
            $data['faculty_user_id'] = $actor->id;
            $data['state'] = CalendarEvent::StateActive;
        }

        return $this->schedulingBlockData($data, $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function schedulingBlockData(array $data, User $actor): array
    {
        $scope = (string) ($data['scope_type'] ?? CalendarEvent::ScopeFaculty);

        return [
            ...$data,
            'event_type' => (string) ($data['event_type'] ?? CalendarEvent::TypeUnavailable),
            'scope_type' => $scope,
            'room_id' => $scope === CalendarEvent::ScopeRoom ? ($data['room_id'] ?? null) : null,
            'faculty_user_id' => $scope === CalendarEvent::ScopeFaculty ? ($data['faculty_user_id'] ?? null) : null,
            'process_key' => CalendarEvent::ProcessMasterSchedule,
            'start_at' => null,
            'end_at' => null,
            'blocks_scheduling' => true,
            'state' => (string) ($data['state'] ?? CalendarEvent::StateActive),
            'authority' => $actor->name.' ('.($actor->getRoleNames()->first() ?? 'authorized staff').')',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->termId === null ? parent::getRedirectUrl() : $this->getResourceUrl('index');
    }
}
