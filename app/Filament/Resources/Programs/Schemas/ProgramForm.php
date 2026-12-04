<?php

namespace App\Filament\Resources\Programs\Schemas;

use App\Filament\Resources\Programs\Tables\ProgramsTable;
use App\Models\CurriculumEntry;
use App\Models\Program;
use App\Support\ProgramNameFormatter;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ProgramForm
{
    public static function configure(Schema $schema, bool $includeActiveToggle = true): Schema
    {
        return $schema->components(self::components($includeActiveToggle));
    }

    /**
     * @return list<Component>
     */
    public static function components(bool $includeActiveToggle = true): array
    {
        $fields = [
            TextInput::make('code')
                ->label('Program code')
                ->placeholder('e.g., DIT or BSIT')
                ->helperText('Internal code (letters, numbers, hyphens, or underscores). Hidden on the public site.')
                ->required()
                ->maxLength(64)
                ->regex('/^[A-Za-z0-9_-]+$/')
                ->validationMessages([
                    'regex' => 'Use only letters, numbers, hyphens, or underscores (no spaces).',
                ])
                ->mutateStateForValidationUsing(fn (?string $state): ?string => $state === null ? null : ProgramNameFormatter::normalizeCode($state))
                ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : ProgramNameFormatter::normalizeCode($state))
                ->unique(table: Program::class, column: 'code', ignoreRecord: true)
                ->extraInputAttributes([
                    'autocapitalize' => 'characters',
                    'spellcheck' => 'false',
                ])
                ->columnSpan(['default' => 1, 'sm' => 1]),
            TextInput::make('name')
                ->label('Program name')
                ->placeholder('e.g., Diploma in Information Technology')
                ->helperText('Official title shown on the public website, applications, COR, and TOR. All-lowercase or all-caps entries auto-format when you leave the field.')
                ->required()
                ->maxLength(255)
                ->mutateStateForValidationUsing(fn (?string $state): ?string => $state === null ? null : ProgramNameFormatter::normalizeWhitespace($state))
                ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : ProgramNameFormatter::normalizeWhitespace($state))
                ->rules([
                    fn (?Program $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! is_string($value)) {
                            return;
                        }

                        $candidateKey = ProgramNameFormatter::canonicalKey($value);

                        if ($candidateKey === '') {
                            return;
                        }

                        $conflict = Program::query()
                            ->when($record instanceof Program, fn ($query) => $query->whereKeyNot($record->id))
                            ->get(['id', 'code', 'name'])
                            ->first(fn (Program $existing): bool => ProgramNameFormatter::canonicalKey($existing->name) === $candidateKey);

                        if ($conflict instanceof Program) {
                            $fail("A program with this name already exists ({$conflict->code}).");
                        }
                    },
                ])
                ->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, Set $set): void {
                    if ($state === null) {
                        return;
                    }

                    $normalized = ProgramNameFormatter::normalizeWhitespace($state);

                    if ($normalized !== '' && ProgramNameFormatter::looksUnformatted($normalized)) {
                        $set('name', ProgramNameFormatter::formatAcademicTitle($normalized));

                        return;
                    }

                    if ($normalized !== $state) {
                        $set('name', $normalized);
                    }
                })
                ->suffixAction(
                    Action::make('formatProgramTitle')
                        ->label('Format title')
                        ->icon(Heroicon::OutlinedSparkles)
                        ->tooltip('Apply formal title casing')
                        ->action(function (Get $get, Set $set): void {
                            $current = (string) ($get('name') ?? '');

                            if (trim($current) === '') {
                                return;
                            }

                            $set('name', ProgramNameFormatter::formatAcademicTitle($current));
                        }),
                )
                ->columnSpan(['default' => 1, 'sm' => 3]),
            TextInput::make('duration_years')
                ->label('Program length (years)')
                ->integer()
                ->default(4)
                ->minValue(1)
                ->maxValue(8)
                ->step(1)
                ->required()
                ->live(onBlur: true)
                ->rules([
                    fn (?Program $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! $record instanceof Program || ! is_numeric($value)) {
                            return;
                        }

                        $maxPlacedYear = (int) CurriculumEntry::query()
                            ->whereHas('curriculumVersion', fn ($query) => $query->where('program_id', $record->id))
                            ->max('year_level');

                        if ($maxPlacedYear > (int) $value) {
                            $fail("Year {$maxPlacedYear} still has subjects placed in this program's curricula. Move or remove them before shortening the program.");
                        }
                    },
                ])
                ->columnSpan(['default' => 1, 'sm' => 2])
                ->helperText('Standard program length (1 to 8 years; sets study plan year levels and public card duration).'),
        ];

        if ($includeActiveToggle) {
            $fields[] = Toggle::make('is_active')
                ->label('Active program')
                ->inline(false)
                ->default(true)
                ->required()
                ->live()
                ->rules([
                    fn (?Program $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! $record instanceof Program || (bool) $value) {
                            return;
                        }

                        $fresh = $record->fresh();
                        if (! $fresh instanceof Program || ! $fresh->is_active) {
                            return;
                        }

                        $blockReason = ProgramsTable::deactivationBlockReason($fresh);
                        if ($blockReason !== null) {
                            $fail($blockReason);
                        }
                    },
                ])
                ->columnSpan(['default' => 1, 'sm' => 2]);
        }

        $fields[] = Textarea::make('description')
            ->label('Program description')
            ->placeholder('e.g., Prepares students for software development, networking, and IT systems administration.')
            ->helperText('Briefly describe career outcomes or study focus for prospective applicants (up to 500 characters). Avoid repeating the program title or length.')
            ->maxLength(500)
            ->rows(3)
            ->live(onBlur: true)
            ->dehydrateStateUsing(function (?string $state): ?string {
                $normalized = ProgramNameFormatter::normalizeWhitespace($state);

                return $normalized !== '' ? $normalized : null;
            })
            ->columnSpanFull();

        $fields[] = View::make('filament.resources.programs.components.program-card-preview')
            ->viewData(fn (Get $get): array => [
                'name' => ProgramNameFormatter::normalizeWhitespace((string) ($get('name') ?? '')),
                'durationYears' => is_numeric($get('duration_years')) ? (int) $get('duration_years') : null,
                'description' => ProgramNameFormatter::normalizeWhitespace((string) ($get('description') ?? '')),
                'isActive' => $includeActiveToggle ? (bool) ($get('is_active') ?? true) : true,
            ])
            ->columnSpanFull();

        return [
            Grid::make(['default' => 1, 'sm' => 4])
                ->schema($fields)
                ->columnSpanFull(),
        ];
    }
}
