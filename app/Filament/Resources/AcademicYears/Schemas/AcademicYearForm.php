<?php

namespace App\Filament\Resources\AcademicYears\Schemas;

use App\Models\AcademicYear;
use App\Support\DisplayDate;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rule;

class AcademicYearForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Academic Year')
                ->description('Maintain the parent College calendar record. Terms under this record hold enrollment, billing, scheduling, and grading gates.')
                ->schema([
                    TextInput::make('label')
                        ->label('School year label')
                        ->placeholder('e.g., 2026-2027')
                        ->required()
                        ->maxLength(255)
                        ->helperText('Use the school year label, for example 2026-2027.')
                        ->rule(fn (?AcademicYear $record) => Rule::unique((new AcademicYear)->getTable(), 'label')
                            ->ignore($record?->id))
                        ->rules([
                            fn (?AcademicYear $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                if (blank($value)) {
                                    return;
                                }
                                if (($error = AcademicYear::duplicateLabelError((string) $value, $record?->id)) !== null) {
                                    $fail($error);
                                }
                            },
                        ]),
                    DatePicker::make('starts_on')
                        ->label('School Year Start')
                        ->required(),
                    DatePicker::make('ends_on')
                        ->label('School Year End')
                        ->required()
                        ->after('starts_on')
                        ->validationMessages([
                            'after' => 'School year end date must be after school year start date.',
                        ])
                        ->rules([
                            fn (Get $get, ?AcademicYear $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                $startsOn = $get('starts_on');
                                if (blank($startsOn) || blank($value)) {
                                    return;
                                }
                                if (($error = AcademicYear::overlappingDateError((string) $startsOn, (string) $value, $record?->id)) !== null) {
                                    $fail($error);
                                }
                                $isOperational = (bool) ($get('is_operational') ?? $record?->is_operational ?? true);
                                $state = (string) ($get('state') ?? $record?->state ?? AcademicYear::StateDraft);
                                $isHistoricalOrArchived = ! $isOperational
                                    || in_array($state, [AcademicYear::StateClosed, AcademicYear::StateArchived], true);

                                if ($isHistoricalOrArchived) {
                                    return;
                                }

                                $unchangedEndsOn = $record !== null
                                    && $record->ends_on !== null
                                    && DisplayDate::parseDate((string) $value)?->toDateString() === $record->ends_on->toDateString();

                                if (! $unchangedEndsOn && ($pastError = AcademicYear::pastOperationalEndDateError((string) $value, true)) !== null) {
                                    $fail($pastError);
                                }
                            },
                        ]),
                    Select::make('state')
                        ->options(AcademicYear::statusOptions())
                        ->default(AcademicYear::StateDraft)
                        ->required(),
                    Toggle::make('is_operational')
                        ->label('Show in operational Term Planning')
                        ->helperText('Turn off for historical intake-only batches used strictly to map continuing curricula.')
                        ->default(true)
                        ->live(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }
}
