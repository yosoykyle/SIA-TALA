<?php

namespace App\Filament\Resources\CampusPhotos\Tables;

use App\Actions\PublicContent\ManageCampusPhotos;
use App\Filament\Resources\CampusPhotos\Pages\ListCampusPhotos;
use App\Models\CampusPhoto;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CampusPhotosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->extraAttributes(['class' => 'tala-photo-table'])
            ->modifyQueryUsing(fn (Builder $query, ListCampusPhotos $livewire): Builder => $query->when(
                $livewire->visibilityFilter() !== null,
                fn (Builder $photos): Builder => $photos->where('is_visible', $livewire->visibilityFilter()),
            ))
            ->contentGrid(['md' => 2, 'xl' => 3])
            ->columns([
                Stack::make([
                    ViewColumn::make('description')
                        ->view('filament.admin.public-content.campus-photo-card'),
                ]),
            ])
            ->defaultSort('sort_order')
            ->reorderable('sort_order', fn (ListCampusPhotos $livewire): bool => $livewire->visibilityFilter() === null)
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action->button()->size('sm')->label($isReordering ? 'Done arranging' : 'Arrange photos'))
            ->paginated(false)
            ->toolbarActions([self::createAction()])
            ->recordActions([
                EditAction::make()
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->button()->color('gray')->size('sm')
                    ->modalHeading('Edit campus photo')
                    ->using(fn (CampusPhoto $record, array $data): CampusPhoto => app(ManageCampusPhotos::class)->update($record, auth()->user(), $data, $data['image'] ?? null)),
                Action::make('toggleVisibility')
                    ->label(fn (?CampusPhoto $record): string => $record?->is_visible ? 'Hide' : 'Show')
                    ->icon(fn (?CampusPhoto $record): Heroicon => $record?->is_visible ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedEye)
                    ->button()->size('sm')
                    ->color(fn (?CampusPhoto $record): string => $record?->is_visible ? 'gray' : 'primary')
                    ->authorize('update')
                    ->action(function (CampusPhoto $record): void {
                        app(ManageCampusPhotos::class)->setVisibility($record, auth()->user(), ! $record->is_visible);
                        Notification::make()->title($record->is_visible ? 'Photo shown' : 'Photo hidden')->success()->send();
                    }),
                ActionGroup::make([
                    self::moveAction('moveEarlier', 'Move earlier', Heroicon::OutlinedArrowLeft, -1),
                    self::moveAction('moveLater', 'Move later', Heroicon::OutlinedArrowRight, 1),
                    DeleteAction::make()
                        ->label('Delete photo')
                        ->color('danger')
                        ->icon(Heroicon::OutlinedTrash)
                        ->modalHeading('Delete campus photo')
                        ->modalDescription('This permanently removes the photo from the landing page and sign-in. To keep it for later, hide it instead.')
                        ->using(function (CampusPhoto $record): bool {
                            app(ManageCampusPhotos::class)->delete($record, auth()->user());

                            return true;
                        }),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->iconButton()
                    ->outlined()
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('More actions'),
            ])
            ->emptyStateHeading(fn (ListCampusPhotos $livewire): string => match ($livewire->visibilityFilter()) {
                true => 'No photos are shown',
                false => 'No hidden photos',
                default => 'No campus photos yet',
            })
            ->emptyStateDescription(fn (ListCampusPhotos $livewire): string => $livewire->visibilityFilter() === false
                ? 'Photos you hide stay here, ready to show again.'
                : 'The landing page and sign-in are showing the default school photos.')
            ->emptyStateActions([self::createAction()])
            ->emptyState(view('filament.partials.collection-empty-state'));
    }

    private static function moveAction(string $name, string $label, Heroicon $icon, int $step): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->authorize('update')
            ->visible(fn (ListCampusPhotos $livewire): bool => $livewire->visibilityFilter() === null)
            ->action(fn (CampusPhoto $record) => app(ManageCampusPhotos::class)->move($record, auth()->user(), $step));
    }

    private static function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Add photo')
            ->color('primary')
            ->size('sm')
            ->createAnother(false)
            ->modalHeading('Add campus photo')
            ->modalSubmitActionLabel('Add photo')
            ->using(fn (array $data): CampusPhoto => app(ManageCampusPhotos::class)->create(auth()->user(), $data['image'] ?? null, $data));
    }
}
