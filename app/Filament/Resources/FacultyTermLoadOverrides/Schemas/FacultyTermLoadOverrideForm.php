<?php

namespace App\Filament\Resources\FacultyTermLoadOverrides\Schemas;

use App\Actions\Scheduling\OfficialTimetableImpactGuard;
use App\Filament\Resources\FacultyTermLoadOverrides\Pages\CreateFacultyTermLoadOverride;
use App\Filament\Resources\FacultyTermLoadOverrides\Pages\EditFacultyTermLoadOverride;
use App\Models\FacultyTermLoadOverride;
use App\Models\PublishedTimetableMeeting;
use App\Models\SchedulingDemand;
use App\Models\Term;
use App\Models\User;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class FacultyTermLoadOverrideForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Approved teaching load')
                    ->description('Use the values in the approved exception.')
                    ->schema([
                        Group::make([
                            Select::make('faculty_user_id')
                                ->label('Teacher')
                                ->placeholder('Choose a teacher')
                                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('term_id', $get('term_id')))
                                ->validationMessages(['unique' => 'An exception already exists for this faculty member and Term. Edit the existing exception.'])
                                ->relationship(
                                    'faculty',
                                    'name',
                                    modifyQueryUsing: fn (Builder $query): Builder => $query
                                        ->whereHas('roles', fn (Builder $rolesQuery): Builder => $rolesQuery
                                            ->where('name', User::StaffRoleFaculty))
                                        ->orderBy('name'),
                                )
                                ->searchable()
                                ->preload()
                                ->required()
                                ->rules([
                                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                        if (blank($value)) {
                                            return;
                                        }

                                        $term = Term::query()->find((int) $value);
                                        if ($term instanceof Term && $term->state === Term::StateClosed) {
                                            $fail('This Term is closed and read-only.');
                                        }
                                    },
                                ]),
                            Select::make('term_id')
                                ->label('Term')
                                ->default(fn (CreateFacultyTermLoadOverride|EditFacultyTermLoadOverride $livewire): ?int => $livewire->termId)
                                ->disabled(fn (CreateFacultyTermLoadOverride|EditFacultyTermLoadOverride $livewire): bool => $livewire instanceof EditFacultyTermLoadOverride || $livewire->termId !== null)
                                ->dehydrated()
                                ->relationship(
                                    'term',
                                    'label',
                                    modifyQueryUsing: fn (Builder $query): Builder => $query->orderByDesc('starts_on'),
                                )
                                ->live()
                                ->searchable()
                                ->preload()
                                ->required()
                                ->rules([
                                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                        if (blank($value)) {
                                            return;
                                        }

                                        $term = Term::query()->find((int) $value);
                                        if ($term instanceof Term && $term->state === Term::StateClosed) {
                                            $fail('This Term is closed and read-only.');
                                        }
                                    },
                                ]),
                            TextEntry::make('default_max_units_snapshot')
                                ->label('Base limit (units)')
                                ->state(function (Get $get, ?FacultyTermLoadOverride $record): string {
                                    $state = $record?->default_max_units_snapshot;

                                    if ($state !== null) {
                                        return rtrim(rtrim(number_format((float) $state, 2, '.', ''), '0'), '.').' units (recorded snapshot)';
                                    }

                                    return self::termDefaultDescription(filled($get('term_id')) ? (int) $get('term_id') : null);
                                }),
                            TextInput::make('approved_overload_units')
                                ->label('Approved additional units')
                                ->numeric()
                                ->minValue(0)
                                ->step('0.25')
                                ->default(0)
                                ->live()
                                ->required(),
                            Toggle::make('is_active')
                                ->label('Active exception')
                                ->default(true)
                                ->columnSpanFull(),
                        ])
                            ->columns(2)
                            ->columnSpanFull(),
                        Section::make('Approval evidence')
                            ->contained(false)
                            ->schema([
                                TextInput::make('authority')
                                    ->label('Approval memo or reference')
                                    ->placeholder('e.g., Memo 2026-014 or Dean approval')
                                    ->helperText('Required when approving overload units above the base limit.')
                                    ->maxLength(255)
                                    ->visible(fn (Get $get): bool => (float) ($get('approved_overload_units') ?? 0) > 0)
                                    ->required(fn (Get $get): bool => (float) ($get('approved_overload_units') ?? 0) > 0)
                                    ->dehydrateStateUsing(fn (?string $state, Get $get): ?string => (float) ($get('approved_overload_units') ?? 0) > 0 && filled($state) ? trim($state) : null),
                                Textarea::make('reason')
                                    ->label('Reason')
                                    ->required()
                                    ->rows(3)
                                    ->maxLength(2000)
                                    ->columnSpanFull(),
                                SchemaView::make('filament.components.auto-attribution-strip')
                                    ->columnSpanFull(),
                            ])
                            ->columns(1)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->divided()
                    ->columnSpanFull(),
            ]);
    }

    public static function termDefaultDescription(?int $termId): string
    {
        if ($termId === null) {
            return 'Select a Term to see its default.';
        }

        $default = Term::query()->whereKey($termId)->value('default_max_units');

        if ($default === null) {
            return 'Term default: Not recorded.';
        }

        return 'Term default: '.rtrim(rtrim(number_format((float) $default, 2, '.', ''), '0'), '.').' units per teacher.';
    }

    public static function facultyHasPublishedMeetings(Term $term, int $facultyId): bool
    {
        if (OfficialTimetableImpactGuard::officialMeetingsQuery((int) $term->id)
            ->where('faculty_user_id', $facultyId)
            ->exists()) {
            return true;
        }

        return OfficialTimetableImpactGuard::legacyOfficialSectionMeetingsQuery((int) $term->id)
            ->where('faculty_user_id', $facultyId)
            ->exists();
    }

    public static function publishedAssignedLoadUnits(Term $term, int $facultyId): float
    {
        $publishedMeetings = OfficialTimetableImpactGuard::officialMeetingsQuery((int) $term->id)
            ->where('faculty_user_id', $facultyId)
            ->with([
                'classOffering.courseRevision',
                'classOffering.termOffering.curriculumEntry.courseSpecification',
                'schedulingDemand.courseComponent.courseSpecification',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification',
            ])
            ->get();

        $meetings = $publishedMeetings->isNotEmpty()
            ? $publishedMeetings
            : OfficialTimetableImpactGuard::legacyOfficialSectionMeetingsQuery((int) $term->id)
                ->where('faculty_user_id', $facultyId)
                ->with([
                    'schedulingDemand.courseComponent.courseSpecification',
                    'schedulingDemand.sectionDeliveryGroup.section.courseRevision',
                    'schedulingDemand.termOffering.curriculumEntry.courseSpecification',
                ])
                ->get();

        $countedKeys = [];
        $totalUnits = 0.0;

        foreach ($meetings as $meeting) {
            $demand = $meeting->schedulingDemand;
            $section = $meeting instanceof PublishedTimetableMeeting
                ? ($meeting->classOffering ?? $demand?->sectionDeliveryGroup?->section)
                : $demand?->sectionDeliveryGroup?->section;

            $sectionId = $meeting instanceof PublishedTimetableMeeting
                ? (int) $meeting->section_id
                : ($section?->id !== null ? (int) $section->id : null);

            $unitKey = $sectionId !== null && $sectionId > 0
                ? 'section:'.$sectionId
                : ($demand instanceof SchedulingDemand ? 'demand:'.$demand->id : 'meeting:'.$meeting->id);

            if (isset($countedKeys[$unitKey])) {
                continue;
            }
            $countedKeys[$unitKey] = true;

            $creditUnits = $section?->courseRevision?->credit_units
                ?? $demand?->courseComponent?->courseSpecification?->credit_units
                ?? $demand?->termOffering?->curriculumEntry?->courseSpecification?->credit_units
                ?? $section?->termOffering?->curriculumEntry?->courseSpecification?->credit_units
                ?? 0;

            $totalUnits += (float) $creditUnits;
        }

        return round($totalUnits, 2);
    }

    public static function validateLoadLimitFloor(
        Term $term,
        int $facultyId,
        float $effectiveAllowedUnits,
        ?string $facultyName = null,
    ): ?string {
        $publishedLoadUnits = self::publishedAssignedLoadUnits($term, $facultyId);

        if ($publishedLoadUnits <= 0.0 || ($effectiveAllowedUnits + 0.0001) >= $publishedLoadUnits) {
            return null;
        }

        $name = filled($facultyName) ? $facultyName : 'This teacher';
        $formattedPublished = rtrim(rtrim(number_format($publishedLoadUnits, 2, '.', ''), '0'), '.');
        $formattedAllowed = rtrim(rtrim(number_format($effectiveAllowedUnits, 2, '.', ''), '0'), '.');

        return "{$name} currently has {$formattedPublished} assigned units on the published official timetable. Cannot lower their allowed limit to {$formattedAllowed} units: reassign classes via Timetable → Revise official schedule first.";
    }
}
