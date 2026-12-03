<?php

namespace App\Filament\Resources\CampusPhotos\Pages;

use App\Actions\PublicContent\ManageCampusPhotos;
use App\Filament\Clusters\PublicContent;
use App\Filament\Resources\CampusPhotos\CampusPhotoResource;
use App\Models\CampusPhoto;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;

class ListCampusPhotos extends ListRecords
{
    protected static string $resource = CampusPhotoResource::class;

    protected ?string $subheading = 'One gallery for the landing page and every sign-in screen.';

    #[Url(as: 'show', history: true)]
    public string $visibility = 'all';

    public function setVisibility(string $visibility): void
    {
        $this->visibility = $visibility;
        $this->updatedVisibility();
    }

    public function updatedVisibility(): void
    {
        $this->visibility = in_array($this->visibility, ['shown', 'hidden'], true)
            ? $this->visibility
            : 'all';
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    /** Whether the list is limited to shown or hidden photos; null lists every photo. */
    public function visibilityFilter(): ?bool
    {
        return match ($this->visibility) {
            'shown' => true,
            'hidden' => false,
            default => null,
        };
    }

    /** @param array<int|string> $order */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        $current = CampusPhoto::query()->ordered()->pluck('id')->map(fn (int $id): string => (string) $id)->all();

        // Dropping a photo back where it started also ends a drag; only a real change is saved and announced.
        if (array_map('strval', array_values($order)) === $current) {
            return;
        }

        $this->getTable()->callBeforeReordering($order);
        app(ManageCampusPhotos::class)->reorder($order, auth()->user());
        $this->getTable()->callAfterReordering($order);

        Notification::make()->title('Photo order updated')->success()->send();
    }

    public function getHeader(): ?View
    {
        $shown = CampusPhoto::query()->where('is_visible', true)->count();
        $total = CampusPhoto::query()->count();

        $filter = $this->visibilityFilter();

        return view('filament.admin.public-content.summary-strip', [
            'metrics' => [
                [
                    'label' => 'All photos',
                    'value' => $total,
                    'meta' => 'Shown and hidden',
                    'icon' => 'heroicon-o-rectangle-stack',
                    'href' => CampusPhotoResource::getUrl('index'),
                    'action' => "setVisibility('all')",
                    'active' => $filter === null,
                    'tone' => 'default',
                ],
                [
                    'label' => 'Shown',
                    'value' => $shown,
                    'meta' => $shown > 0 ? 'On the landing page and sign-in' : 'Default school photos are showing',
                    'icon' => 'heroicon-o-eye',
                    'href' => CampusPhotoResource::getUrl('index', ['show' => 'shown']),
                    'action' => "setVisibility('shown')",
                    'active' => $filter === true,
                    'tone' => $shown > 0 ? 'success' : 'warning',
                ],
                [
                    'label' => 'Hidden',
                    'value' => $total - $shown,
                    'meta' => 'Saved but not public',
                    'icon' => 'heroicon-o-eye-slash',
                    'href' => CampusPhotoResource::getUrl('index', ['show' => 'hidden']),
                    'action' => "setVisibility('hidden')",
                    'active' => $filter === false,
                    'tone' => 'default',
                ],
                [
                    'label' => 'Space left',
                    'value' => max(0, CampusPhoto::MaximumPhotos - $total),
                    'meta' => $total.' of '.CampusPhoto::MaximumPhotos.' used',
                    'icon' => 'heroicon-o-photo',
                    'used' => $total,
                    'capacity' => CampusPhoto::MaximumPhotos,
                    'tone' => $total >= CampusPhoto::MaximumPhotos ? 'warning' : 'default',
                ],
            ],
        ]);
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [
            PublicContent::getUrl() => 'Public Content',
            'Campus photos',
        ];
    }
}
