<?php

namespace App\Filament\Resources\Rooms\Pages;

use App\Actions\Scheduling\GenerateSchedulingDemand;
use App\Filament\Pages\SchoolResources;
use App\Filament\Resources\Rooms\RoomResource;
use App\Models\ScheduleGenerationRun;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\User;
use App\Support\HasTermPlanningContext;
use App\Support\RoomEquipment;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Alignment;
use Livewire\Attributes\Url;

class EditRoom extends EditRecord
{
    use HasTermPlanningContext {
        getCancelFormAction as protected contextualCancelFormAction;
        getPageClasses as protected getTermPlanningPageClasses;
    }

    #[Url]
    public bool $returnToResources = false;

    protected ?bool $hasDatabaseTransactions = true;

    private bool $previousIsActive = true;

    private int $previousCapacity = 0;

    private string $previousRoomType = '';

    /** @var list<string> */
    private array $previousFeatureKeys = [];

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-room-form'];
    }

    public function getSubheading(): string
    {
        return SchoolResources::activeDraftTimetableExists()
            ? 'Room records apply across Terms. Changing this will mark active draft timetables outdated.'
            : 'Room records apply across Terms.';
    }

    protected function beforeSave(): void
    {
        $this->previousIsActive = (bool) $this->record->is_active;
        $this->previousCapacity = (int) $this->record->capacity;
        $this->previousRoomType = (string) $this->record->room_type;
        $this->previousFeatureKeys = $this->normalizedFeatureKeys();

        SchoolResources::validateRoomEdit($this->record, $this->data, $this->form);
    }

    protected function afterSave(): void
    {
        if (! ($this->previousIsActive || (bool) $this->record->is_active)) {
            return;
        }

        $featuresChanged = $this->normalizedFeatureKeys() !== $this->previousFeatureKeys;

        if (! $this->record->wasChanged('is_active')
            && ! $this->record->wasChanged('capacity')
            && ! $this->record->wasChanged('room_type')
            && ! $featuresChanged) {
            return;
        }

        $activeTerms = Term::query()
            ->where('state', '!=', Term::StateClosed)
            ->where(function ($query): void {
                $query->where('state', Term::StateActive)
                    ->orWhereHas('calendarPackages', fn ($pkg) => $pkg->where('state', TermCalendarPackage::StateActive));
            })
            ->orderBy('starts_on')
            ->get();

        $actor = auth()->user();
        $demandGenerator = app(GenerateSchedulingDemand::class);

        foreach ($activeTerms as $targetTerm) {
            if ($actor instanceof User
                && $targetTerm->calendarPackages()->where('state', TermCalendarPackage::StateActive)->exists()) {
                $demandGenerator->forTerm($actor, $targetTerm);
            }

            ScheduleGenerationRun::query()
                ->where('term_id', $targetTerm->id)
                ->whereIn('status', [
                    ScheduleGenerationRun::StatusQueued,
                    ScheduleGenerationRun::StatusDispatching,
                    ScheduleGenerationRun::StatusUnderReview,
                ])
                ->where(function ($query): void {
                    $query->whereNull('candidate_state')
                        ->orWhereNotIn('candidate_state', ['Superseded', 'Rejected']);
                })
                ->update(['candidate_state' => 'Stale', 'updated_at' => now()]);
        }
    }

    /** @return list<string> */
    private function normalizedFeatureKeys(): array
    {
        return $this->record->features()
            ->pluck('feature_key')
            ->map(static fn (mixed $key): ?string => RoomEquipment::normalizeKey((string) $key))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    protected function getCancelFormAction(): Action
    {
        return $this->returnToResources ? Action::make('cancel')->label('Cancel')->color('gray')->url($this->termPlanningReturnUrl()) : $this->contextualCancelFormAction();
    }

    protected static string $resource = RoomResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()
                ->label('View details')
                ->url(fn (): string => $this->getResourceUrl('view', ['record' => $this->getRecord(), 'returnToResources' => $this->returnToResources])),
        ];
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

    protected function getRedirectUrl(): ?string
    {
        return $this->returnToResources ? $this->termPlanningReturnUrl() : ($this->termId === null ? parent::getRedirectUrl() : $this->getResourceUrl('index'));
    }
}
