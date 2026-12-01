<?php

namespace App\Filament\Resources\AcademicCalendarWindows\Schemas;

use App\Models\CalendarEvent;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;

class AcademicCalendarWindowForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Academic calendar window')
                ->description('Official term process date windows. These use absolute start and end dates and do not become recurring weekly scheduling blocks.')
                ->schema([
                    Select::make('term_id')
                        ->label('Term')
                        ->relationship('term', 'label')
                        ->searchable()
                        ->preload()
                        ->required()
                        ->validationMessages([
                            'required' => 'Select a term for this calendar window.',
                        ]),
                    Select::make('process_key')
                        ->label('Process')
                        ->options(CalendarEvent::academicCalendarWindowProcessOptions())
                        ->searchable()
                        ->native(false)
                        ->required()
                        ->validationMessages([
                            'required' => 'Select which academic process this window covers.',
                        ]),
                    DateTimePicker::make('start_at')
                        ->label('Opens at')
                        ->seconds(false)
                        ->required()
                        ->validationMessages([
                            'required' => 'Enter when this window opens.',
                        ]),
                    DateTimePicker::make('end_at')
                        ->label('Closes at')
                        ->seconds(false)
                        ->after('start_at')
                        ->required()
                        ->validationMessages([
                            'required' => 'Enter when this window closes.',
                            'after' => 'Closing date and time must be after the opening date and time.',
                        ]),
                    Select::make('state')
                        ->label('Status')
                        ->options(CalendarEvent::stateOptions())
                        ->default(CalendarEvent::StateActive)
                        ->required()
                        ->validationMessages([
                            'required' => 'Select a window status.',
                        ]),
                    TextInput::make('authority')
                        ->label('Approval note or memo (optional)')
                        ->placeholder('e.g., Memo 2026-014 or approving office')
                        ->helperText('Optional. Leave blank to record your account name automatically.')
                        ->maxLength(255)
                        ->dehydrateStateUsing(function (?string $state): string {
                            if (filled($state)) {
                                return trim($state);
                            }

                            $actor = auth()->user();

                            return $actor !== null
                                ? $actor->name.' ('.($actor->getRoleNames()->first() ?? 'authorized staff').')'
                                : 'Recorded automatically';
                        }),
                    SchemaView::make('filament.components.auto-attribution-strip')
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }
}
