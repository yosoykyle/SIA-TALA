<?php

namespace App\Filament\Resources\CalendarEvents\Pages;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\HasTermPlanningContext;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Alignment;
use LogicException;

class EditCalendarEvent extends EditRecord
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
            $this->getSaveFormAction()->label('Save changes'),
        ];
    }

    public function getFormActionsAlignment(): string|Alignment
    {
        return Alignment::End;
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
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

        $record = $this->getRecord();

        if (! $record instanceof CalendarEvent) {
            throw new LogicException('The scheduling block record is unavailable.');
        }

        $scope = (string) ($data['scope_type'] ?? $record->scope_type);

        return [
            ...$data,
            'event_type' => (string) ($data['event_type'] ?? $record->event_type),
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

    protected function getRedirectUrl(): ?string
    {
        return $this->termId === null ? parent::getRedirectUrl() : $this->getResourceUrl('index');
    }
}
