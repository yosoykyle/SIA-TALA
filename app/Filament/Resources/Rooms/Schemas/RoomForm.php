<?php

namespace App\Filament\Resources\Rooms\Schemas;

use App\Filament\Resources\Rooms\Pages\CreateRoom;
use App\Filament\Resources\Rooms\Pages\EditRoom;
use App\Models\Room;
use App\Support\RoomEquipment;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;

class RoomForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->heading(fn ($livewire): ?string => ($livewire instanceof CreateRoom || $livewire instanceof EditRoom) ? 'Room details' : null)
                ->contained(fn ($livewire): bool => $livewire instanceof CreateRoom || $livewire instanceof EditRoom)
                ->schema([
                    Group::make([
                        TextInput::make('code')
                            ->label('Room code')
                            ->placeholder('e.g., RM-201 or COMPLAB-1')
                            ->helperText('Automatically formatted in uppercase.')
                            ->extraInputAttributes([
                                'autocorrect' => 'off',
                                'autocapitalize' => 'characters',
                                'spellcheck' => 'false',
                            ])
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->validationMessages(['unique' => 'This room code already exists. Edit the existing room.'])
                            ->mutateStateForValidationUsing(fn (?string $state): ?string => $state === null ? null : strtoupper(trim($state)))
                            ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : strtoupper(trim($state))),
                        TextInput::make('name')
                            ->label('Room name')
                            ->placeholder('e.g., Lecture Room 201')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('building')
                            ->label('Building (optional)')
                            ->placeholder('e.g., Main Building')
                            ->maxLength(255),
                        Select::make('room_type')
                            ->label('Room type')
                            ->options(fn (?Room $record): array => Room::formTypeOptions($record))
                            ->helperText('Classes requiring a room type only match rooms of that type.')
                            ->required(),
                        TextInput::make('capacity')
                            ->label('Capacity')
                            ->placeholder('e.g., 40')
                            ->required()
                            ->integer()
                            ->inputMode('numeric')
                            ->minValue(1)
                            ->maxValue(999)
                            ->suffix('seats')
                            ->helperText('Maximum students; checked against class size.'),
                        Toggle::make('is_active')
                            ->label('Active room')
                            ->default(true)
                            ->inline(false)
                            ->helperText('Inactive rooms are excluded from new scheduling assignments.'),
                    ])->columns(['default' => 1, 'md' => 2]),
                    Group::make([
                        CheckboxList::make('features')
                            ->label('Equipment (optional)')
                            ->options(fn (?Room $record): array => RoomEquipment::optionsFor($record))
                            ->columns(['default' => 1, 'md' => 2])
                            ->gridDirection(GridDirection::Row)
                            ->extraAttributes(['class' => 'tala-card-picker'])
                            ->helperText('Select equipment available in this room. Seat capacity is managed separately above.')
                            ->default([])
                            ->loadStateFromRelationshipsUsing(function (CheckboxList $component, ?Room $record): void {
                                if (! $record instanceof Room || ! $record->exists) {
                                    return;
                                }

                                $component->state(
                                    $record->features()
                                        ->pluck('feature_key')
                                        ->map(fn (mixed $key): ?string => RoomEquipment::normalizeKey((string) $key))
                                        ->filter()
                                        ->unique()
                                        ->values()
                                        ->all(),
                                );
                            })
                            ->saveRelationshipsUsing(function (Room $record, mixed $state, Get $get): void {
                                $keys = RoomEquipment::mergeFeatureKeys($state, $get('custom_equipment'));
                                RoomEquipment::syncRoomFeatures($record, $keys);
                            })
                            ->columnSpanFull(),
                        TextInput::make('custom_equipment')
                            ->label('Other equipment (optional)')
                            ->placeholder('e.g., Lecture microphone, Smart TV')
                            ->helperText('Optional. Separate multiple items with commas; use the same name on subject requirements.')
                            ->maxLength(255)
                            ->default(null)
                            ->loadStateFromRelationshipsUsing(function (TextInput $component): void {
                                $component->state(null);
                            })
                            ->columnSpanFull(),
                    ])->columns(1),
                    Textarea::make('notes')
                        ->label('Notes (optional)')
                        ->placeholder('Optional notes about room layout, seating, or access.')
                        ->rows(3)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->divided()
                ->columnSpanFull(),
        ]);
    }
}
