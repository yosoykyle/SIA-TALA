<?php

namespace App\Filament\Resources\FeePlans\Schemas;

use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\FeePlanCalculator;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Support\DecimalMoney;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Filament\Support\RawJs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class FeePlanForm
{
    public static function components(
        bool $includeScope = false,
        ?int $includeTermId = null,
        ?int $includeProgramId = null,
        bool $chargesLocked = false,
        ?string $lockNotice = null,
    ): array {
        $resolveProgramId = static fn (Get $get): ?int => filled($get('program_id')) ? (int) $get('program_id') : $includeProgramId;
        $resolveTermId = static fn (Get $get): ?int => filled($get('term_id')) ? (int) $get('term_id') : $includeTermId;

        return [
            View::make('filament.admin.fee-plans.styles')->columnSpanFull(),
            ...($chargesLocked && filled($lockNotice) ? [
                View::make('filament.admin.fee-plans.charge-lock-notice')
                    ->viewData(['notice' => $lockNotice])
                    ->columnSpanFull(),
            ] : []),
            ...($includeScope ? [
                Select::make('copy_from_fee_plan_id')
                    ->label('Copy from existing fee plan (optional)')
                    ->placeholder('Start blank or pick a previous fee plan to copy')
                    ->helperText('Copies tuition rate, charges, and payment schedule structure. Payment due dates are cleared so you can set dates for the new term.')
                    ->options(fn (Get $get): array => self::copyablePlanOptions($resolveProgramId($get)))
                    ->searchable()
                    ->preload()
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        if (! filled($state)) {
                            return;
                        }

                        $source = FeePlan::query()
                            ->with(['charges', 'obligations'])
                            ->find((int) $state);

                        if (! $source instanceof FeePlan) {
                            return;
                        }

                        $payload = self::copyPayloadFromPlan($source);
                        $set('tuition_rate_per_unit', $payload['tuition_rate_per_unit']);
                        $set('charges', $payload['charges']);
                        $set('obligations', $payload['obligations']);
                    })
                    ->columnSpanFull(),
                Grid::make()->gridContainer()->columns(['default' => 1, '@md' => 2])->schema([
                    Select::make('program_id')->label('Program')->options(fn (): array => self::programOptions($includeProgramId))->default($includeProgramId)->required()->searchable()->live(),
                    Select::make('term_id')->label('Term')->options(fn (): array => self::termOptions($includeTermId))->default($includeTermId)->required()->searchable()->live(),
                ])->columnSpanFull(),
            ] : []),
            Hidden::make('reviewed_content_fingerprint'),
            SchemaSection::make('Charges')
                ->description($chargesLocked
                    ? 'Locked for this ongoing term. Tuition and fee charges cannot be modified after classes start.'
                    : 'What students are billed (tuition per unit, miscellaneous, lab, and other fees).')
                ->contained(false)
                ->extraAttributes(['class' => 'accounting-finance-form-section'])
                ->schema([
                    ...($chargesLocked ? [] : [self::perUnitTuitionHelperSection()]),
                    Repeater::make('charges')->label('Charges')->hiddenLabel()->schema([
                        Hidden::make('code')->default(fn (): string => 'CHG-'.Str::uuid()),
                        Hidden::make('category'),
                        TextInput::make('label')->label('Charge name')->required()->maxLength(255)->disabled($chargesLocked),
                        Select::make('calculation_type')
                            ->label('Calculation')
                            ->options([
                                FeePlanCharge::CalculationFixed => 'Fixed amount',
                                FeePlanCharge::CalculationPerUnit => 'Per unit (PHP/unit)',
                            ])
                            ->default(FeePlanCharge::CalculationFixed)
                            ->selectablePlaceholder(false)
                            ->dehydrateStateUsing(fn (?string $state): string => filled($state) ? $state : FeePlanCharge::CalculationFixed)
                            ->native(false)
                            ->disabled($chargesLocked)
                            ->live(),
                        self::amount(
                            label: fn (Get $get): string => ($get('calculation_type') ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
                                ? 'Rate per unit (PHP)'
                                : 'Amount (PHP)',
                            readOnly: fn (Get $get): bool => $chargesLocked || self::isHelperDrivenPerUnitTuitionRow($get),
                            helperText: fn (Get $get): ?string => ! $chargesLocked && self::isHelperDrivenPerUnitTuitionRow($get)
                                ? 'Synced from the per-unit tuition rate above. Clear that rate to edit this row directly.'
                                : null,
                            disabled: $chargesLocked,
                        ),
                        Select::make('applies_to_year_levels')
                            ->label('Applies to year levels')
                            ->multiple()
                            ->placeholder('All year levels')
                            ->options(fn (Get $get): array => self::yearLevelOptions($resolveProgramId($get)))
                            ->native(false)
                            ->dehydrateStateUsing(fn (mixed $state): ?array => FeePlanCharge::normalizeYearLevels($state))
                            ->disabled($chargesLocked)
                            ->columnSpan(['default' => 1, '@sm' => 2])
                            ->live(),
                        Select::make('new_entrants_only')
                            ->label('Applies to students')
                            ->options([
                                0 => 'All students',
                                1 => 'New entrants / 1st-term intake only',
                            ])
                            ->default(0)
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->formatStateUsing(fn (mixed $state): int => (bool) $state ? 1 : 0)
                            ->dehydrateStateUsing(fn (mixed $state): bool => (bool) $state)
                            ->disabled($chargesLocked)
                            ->live(),
                    ])
                        ->afterStateHydrated(function (Repeater $component, ?array $state): void {
                            if (! is_array($state) || $state === []) {
                                return;
                            }

                            $livewire = $component->getLivewire();
                            $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
                            if (! $record instanceof FeePlan) {
                                return;
                            }

                            $record->loadMissing('charges');
                            $chargesByCode = $record->charges->keyBy('code');
                            $updated = [];
                            $changed = false;

                            foreach ($state as $key => $row) {
                                if (! is_array($row)) {
                                    $updated[$key] = $row;

                                    continue;
                                }

                                $hasScopeKeys = array_key_exists('applies_to_year_levels', $row)
                                    && array_key_exists('new_entrants_only', $row);
                                if (! $hasScopeKeys && filled($row['code'] ?? null)) {
                                    $storedCharge = $chargesByCode->get($row['code']);
                                    if ($storedCharge instanceof FeePlanCharge) {
                                        $row['applies_to_year_levels'] = $storedCharge->applies_to_year_levels ?? [];
                                        $row['new_entrants_only'] = (bool) $storedCharge->new_entrants_only;
                                        $changed = true;
                                    }
                                }

                                $updated[$key] = $row;
                            }

                            if ($changed) {
                                $component->state($updated);
                            }
                        })
                        ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? (string) $state['label'] : 'Charge')
                        ->minItems(1)
                        ->defaultItems(1)
                        ->gridContainer()
                        ->columns(['default' => 1, '@sm' => 3])
                        ->addable(! $chargesLocked)
                        ->reorderableWithButtons(fn (?array $state): bool => ! $chargesLocked && count($state ?? []) > 1)
                        ->deletable(fn (?array $state): bool => ! $chargesLocked && count($state ?? []) > 1)
                        ->reorderableWithDragAndDrop(false)
                        ->addActionLabel('Add charge')
                        ->addAction(fn (Action $action): Action => $action->icon(Heroicon::OutlinedPlus)->size('sm'))
                        ->live(onBlur: true),
                    View::make('filament.admin.fee-plans.year-level-breakdown')
                        ->viewData(fn (Get $get): array => self::yearLevelBreakdownData(
                            $resolveProgramId($get),
                            $resolveTermId($get),
                            $get('charges') ?? [],
                            $get('obligations') ?? [],
                        )),
                ])->columnSpanFull(),
            SchemaSection::make('Payment dates')
                ->description(fn (Get $get): string => self::paymentDatesDescription($resolveTermId($get), $chargesLocked))
                ->contained(false)
                ->extraAttributes(['class' => 'accounting-finance-form-section'])
                ->schema([
                    Repeater::make('obligations')->label('Payment dates')->hiddenLabel()->schema([
                        Hidden::make('code')->default(fn (): string => 'PAY-'.Str::uuid()),
                        Hidden::make('purpose'),
                        Hidden::make('required_for_enrollment'),
                        TextInput::make('label')->label('Payment name')->required()->maxLength(255)->disabled($chargesLocked),
                        Select::make('allocation_mode')
                            ->label('Allocation')
                            ->options([
                                FeePlanObligation::AllocationFixed => 'Fixed peso',
                                FeePlanObligation::AllocationPercentage => 'Percentage (%)',
                                FeePlanObligation::AllocationBalance => 'Remaining balance',
                            ])
                            ->default(function (Get $get): string {
                                $obligations = $get('../../obligations');
                                if (is_array($obligations) && $obligations !== []) {
                                    $hasBalance = collect($obligations)->contains(
                                        fn (mixed $row): bool => is_array($row) && ($row['allocation_mode'] ?? null) === FeePlanObligation::AllocationBalance,
                                    );

                                    if ($hasBalance) {
                                        return FeePlanObligation::AllocationFixed;
                                    }

                                    $hasVariable = collect($obligations)->contains(
                                        fn (mixed $row): bool => is_array($row) && in_array(
                                            $row['allocation_mode'] ?? null,
                                            [FeePlanObligation::AllocationPercentage, FeePlanObligation::AllocationBalance],
                                            true,
                                        ),
                                    );

                                    if ($hasVariable) {
                                        return FeePlanObligation::AllocationBalance;
                                    }
                                }

                                $charges = $get('../../charges');
                                $hasVariableCharges = is_array($charges) && collect($charges)->contains(
                                    fn (mixed $row): bool => is_array($row) && (
                                        ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
                                        || (bool) ($row['new_entrants_only'] ?? false)
                                        || FeePlanCharge::normalizeYearLevels($row['applies_to_year_levels'] ?? null) !== null
                                    ),
                                );

                                return $hasVariableCharges
                                    ? FeePlanObligation::AllocationBalance
                                    : FeePlanObligation::AllocationFixed;
                            })
                            ->selectablePlaceholder(false)
                            ->dehydrateStateUsing(fn (?string $state): string => filled($state) ? $state : FeePlanObligation::AllocationFixed)
                            ->native(false)
                            ->disabled($chargesLocked)
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if ($state === FeePlanObligation::AllocationBalance) {
                                    $set('amount', null);
                                    $set('percentage', null);
                                } elseif ($state === FeePlanObligation::AllocationPercentage) {
                                    $set('amount', null);
                                } else {
                                    $set('percentage', null);
                                }
                            }),
                        self::amount(
                            visible: fn (Get $get): bool => ($get('allocation_mode') ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationFixed,
                            required: fn (Get $get): bool => ($get('allocation_mode') ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationFixed,
                            disabled: $chargesLocked,
                        ),
                        self::percentageInput($chargesLocked),
                        TextInput::make('balance_display')
                            ->label('Amount')
                            ->placeholder('Remaining balance')
                            ->helperText('Automatically covers whatever balance remains after all fixed and percentage installments.')
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn (Get $get): bool => $get('allocation_mode') === FeePlanObligation::AllocationBalance),
                        DateTimePicker::make('due_at')
                            ->label('Due date and time')
                            ->required()
                            ->seconds(false)
                            ->timezone(DisplayDate::timezone())
                            ->helperText(DisplayDate::timezone())
                            ->minDate(function (Component $component): ?CarbonImmutable {
                                $livewire = $component->getLivewire();
                                $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
                                if ($record instanceof FeePlan && $record->supersedes_fee_plan_id !== null) {
                                    return null;
                                }

                                return DisplayDate::today();
                            })
                            ->rules([self::dueAtValidationRule($includeTermId)])
                            ->validationMessages([
                                'required' => 'Payment due date and time is required.',
                                'after_or_equal' => 'Payment due date and time cannot be in the past.',
                            ]),
                    ])
                        ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? (string) $state['label'] : 'Payment')
                        ->default([
                            [
                                'label' => 'Enrollment payment',
                                'purpose' => 'Enrollment',
                                'allocation_mode' => FeePlanObligation::AllocationFixed,
                                'required_for_enrollment' => true,
                            ],
                            [
                                'label' => 'Midterm',
                                'purpose' => 'TermPayment',
                                'allocation_mode' => FeePlanObligation::AllocationPercentage,
                                'percentage' => '50',
                                'required_for_enrollment' => false,
                            ],
                            [
                                'label' => 'Finals',
                                'purpose' => 'TermPayment',
                                'allocation_mode' => FeePlanObligation::AllocationBalance,
                                'required_for_enrollment' => false,
                            ],
                        ])
                        ->minItems(1)
                        ->gridContainer()
                        ->columns(['default' => 1, '@sm' => 2, '@xl' => 4])
                        ->addable(! $chargesLocked)
                        ->reorderableWithButtons(fn (?array $state): bool => ! $chargesLocked && count($state ?? []) > 1)
                        ->deletable(fn (?array $state): bool => ! $chargesLocked && count($state ?? []) > 1)
                        ->reorderableWithDragAndDrop(false)
                        ->addActionLabel('Add payment date')
                        ->addAction(fn (Action $action): Action => $action
                            ->icon(Heroicon::OutlinedPlus)
                            ->size('sm')
                            ->after(function (Repeater $component): void {
                                $state = $component->getRawState();
                                if (! is_array($state) || count($state) < 2) {
                                    return;
                                }

                                $keys = array_keys($state);
                                $lastKey = end($keys);
                                $prevKey = $keys[count($keys) - 2] ?? null;

                                if ($prevKey === null) {
                                    return;
                                }

                                $prevRow = $state[$prevKey] ?? null;
                                $newRow = $state[$lastKey] ?? null;

                                if (is_array($prevRow)
                                    && ($prevRow['allocation_mode'] ?? null) === FeePlanObligation::AllocationBalance
                                    && is_array($newRow)
                                    && ($newRow['allocation_mode'] ?? null) !== FeePlanObligation::AllocationBalance) {
                                    $reordered = [];
                                    foreach ($state as $key => $row) {
                                        if ($key === $prevKey) {
                                            $reordered[$lastKey] = $newRow;
                                            $reordered[$prevKey] = $prevRow;

                                            continue;
                                        }
                                        if ($key === $lastKey) {
                                            continue;
                                        }
                                        $reordered[$key] = $row;
                                    }
                                    $component->rawState($reordered);
                                }
                            }))
                        ->live(onBlur: true),
                ])->columnSpanFull(),
            View::make('filament.admin.fee-plans.form-totals')
                ->viewData(fn (Get $get): array => self::totals(
                    $get('charges') ?? [],
                    $get('obligations') ?? [],
                    $resolveProgramId($get),
                    $resolveTermId($get),
                ))
                ->columnSpanFull(),
        ];
    }

    /** @return array<int, string> */
    public static function programOptions(?int $includeProgramId = null): array
    {
        return Program::query()
            ->where(function (Builder $query) use ($includeProgramId): void {
                $query->where('is_active', true)
                    ->orWhereHas('studentProfiles', fn (Builder $profiles): Builder => $profiles
                        ->active()
                        ->where('lifecycle_status', StudentProfile::LifecycleActive));

                if ($includeProgramId !== null) {
                    $query->orWhere('id', $includeProgramId);
                }
            })
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Program $program): array => [
                $program->getKey() => $program->is_active
                    ? $program->name.' · '.$program->code
                    : $program->name.' · '.$program->code.' (Teach-out)',
            ])
            ->all();
    }

    /** @return array<int, string> */
    public static function termOptions(?int $includeTermId = null): array
    {
        return Term::query()
            ->with('academicYear')
            ->when($includeTermId !== null, fn (Builder $query): Builder => $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$includeTermId]))
            ->orderByDesc('starts_on')
            ->get()
            ->mapWithKeys(fn (Term $term): array => [
                $term->getKey() => collect([$term->academicYear?->label, $term->label])->filter()->implode(' · '),
            ])
            ->all();
    }

    /** @return array<int, string> */
    public static function copyablePlanOptions(?int $preferredProgramId = null): array
    {
        return FeePlan::query()
            ->with(['program', 'term.academicYear'])
            ->whereIn('state', [FeePlan::StatePublished, FeePlan::StateDraft])
            ->when(
                $preferredProgramId !== null,
                fn (Builder $query): Builder => $query->orderByRaw('CASE WHEN program_id = ? THEN 0 ELSE 1 END', [$preferredProgramId]),
            )
            ->orderByRaw('CASE WHEN state = ? THEN 0 ELSE 1 END', [FeePlan::StatePublished])
            ->orderByDesc('published_at')
            ->orderByDesc('updated_at')
            ->limit(60)
            ->get()
            ->mapWithKeys(function (FeePlan $plan): array {
                $program = $plan->program;
                $programCode = $program instanceof Program
                    ? (filled($program->code) ? $program->code : $program->name)
                    : 'Program';
                $termLabel = collect([$plan->term?->academicYear?->label, $plan->term?->label])->filter()->implode(' · ');
                $stateLabel = $plan->state === FeePlan::StatePublished ? 'Published' : 'Draft';

                return [
                    $plan->getKey() => "{$programCode} — {$termLabel} (v{$plan->version} · {$stateLabel})",
                ];
            })
            ->all();
    }

    /**
     * Build a clean form payload cloned from an existing FeePlan with fresh codes and cleared due dates.
     *
     * @return array{
     *     tuition_rate_per_unit: ?string,
     *     charges: array<string, array<string, mixed>>,
     *     obligations: array<string, array<string, mixed>>
     * }
     */
    public static function copyPayloadFromPlan(FeePlan $source): array
    {
        $source->loadMissing(['charges', 'obligations']);

        $tuitionRate = null;
        $charges = [];
        foreach ($source->charges as $charge) {
            $isPerUnit = ($charge->calculation_type ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit;
            if ($isPerUnit && $tuitionRate === null && self::isTuitionChargeRow($charge->code, $charge->label)) {
                $tuitionRate = number_format((float) $charge->amount, 2, '.', '');
            }

            $charges[(string) Str::uuid()] = [
                'code' => 'CHG-'.Str::uuid(),
                'category' => $charge->category,
                'label' => $charge->label,
                'calculation_type' => $charge->calculation_type ?? FeePlanCharge::CalculationFixed,
                'applies_to_year_levels' => $charge->applies_to_year_levels ?? [],
                'new_entrants_only' => $charge->new_entrants_only ? 1 : 0,
                'amount' => number_format((float) $charge->amount, 2, '.', ''),
            ];
        }

        $obligations = [];
        foreach ($source->obligations->values() as $index => $obligation) {
            $mode = $obligation->allocation_mode ?? FeePlanObligation::AllocationFixed;

            $obligations[(string) Str::uuid()] = [
                'code' => 'PAY-'.Str::uuid(),
                'label' => $obligation->label,
                'purpose' => $obligation->purpose ?: ($index === 0 ? 'Enrollment' : 'TermPayment'),
                'allocation_mode' => $mode,
                'amount' => $mode === FeePlanObligation::AllocationFixed ? number_format((float) $obligation->amount, 2, '.', '') : null,
                'percentage' => $mode === FeePlanObligation::AllocationPercentage && $obligation->percentage !== null
                    ? rtrim(rtrim(number_format((float) $obligation->percentage, 2, '.', ''), '0'), '.')
                    : null,
                'due_at' => null,
                'required_for_enrollment' => $index === 0,
            ];
        }

        return [
            'tuition_rate_per_unit' => $tuitionRate,
            'charges' => $charges,
            'obligations' => $obligations,
        ];
    }

    private static function amount(
        string|Closure $label = 'Amount',
        ?Closure $readOnly = null,
        ?Closure $helperText = null,
        ?Closure $visible = null,
        bool|Closure $required = true,
        bool $disabled = false,
    ): TextInput {
        $input = TextInput::make('amount')
            ->label($label)
            ->mask(RawJs::make('$money($input)'))
            ->stripCharacters(',')
            ->numeric()
            ->minValue(0)
            ->step('0.01')
            ->rules(['decimal:0,2'])
            ->validationMessages([
                'decimal' => 'Enter an amount with up to 2 decimal places.',
                'min' => 'Amount must be 0.00 or higher.',
                'numeric' => 'Enter a valid numeric amount.',
            ])
            ->prefix('PHP')
            ->extraInputAttributes(['inputmode' => 'decimal'])
            ->disabled($disabled)
            ->required($required);

        if ($readOnly !== null) {
            $input->readOnly($readOnly);
        }

        if ($helperText !== null) {
            $input->helperText($helperText);
        }

        if ($visible !== null) {
            $input->visible($visible);
        }

        return $input;
    }

    private static function percentageInput(bool $disabled = false): TextInput
    {
        return TextInput::make('percentage')
            ->label('Percentage (%)')
            ->helperText('Percentage of the balance remaining after fixed installments.')
            ->numeric()
            ->minValue(0.01)
            ->maxValue(100)
            ->step('0.01')
            ->rules(['decimal:0,2', 'gt:0', 'lte:100'])
            ->validationMessages([
                'decimal' => 'Percentage must have up to 2 decimal places.',
                'gt' => 'Percentage must be greater than 0.',
                'lte' => 'Percentage cannot exceed 100%.',
                'min' => 'Percentage must be greater than 0.',
                'max' => 'Percentage cannot exceed 100%.',
                'numeric' => 'Enter a valid percentage.',
            ])
            ->suffix('%')
            ->extraInputAttributes(['inputmode' => 'decimal'])
            ->disabled($disabled)
            ->visible(fn (Get $get): bool => $get('allocation_mode') === FeePlanObligation::AllocationPercentage)
            ->required(fn (Get $get): bool => $get('allocation_mode') === FeePlanObligation::AllocationPercentage);
    }

    /** @return array{charges:list<array<string,mixed>>,obligations:list<array<string,mixed>>} */
    public static function rows(array $data): array
    {
        $charges = collect($data['charges'])->values()->map(function (array $row): array {
            $calculationType = ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
                ? FeePlanCharge::CalculationPerUnit
                : FeePlanCharge::CalculationFixed;

            return [
                ...$row,
                'code' => filled($row['code'] ?? null) ? $row['code'] : 'CHG-'.Str::uuid(),
                'calculation_type' => $calculationType,
                'applies_to_year_levels' => FeePlanCharge::normalizeYearLevels($row['applies_to_year_levels'] ?? null),
                'new_entrants_only' => (bool) ($row['new_entrants_only'] ?? false),
                'amount' => self::normalizeMoneyInput($row['amount'] ?? ''),
            ];
        })->all();

        $obligations = collect($data['obligations'])->values()->map(function (array $row, int $index): array {
            $mode = in_array($row['allocation_mode'] ?? null, [
                FeePlanObligation::AllocationFixed,
                FeePlanObligation::AllocationPercentage,
                FeePlanObligation::AllocationBalance,
            ], true) ? $row['allocation_mode'] : FeePlanObligation::AllocationFixed;

            $amount = $mode === FeePlanObligation::AllocationFixed
                ? self::normalizeMoneyInput($row['amount'] ?? '')
                : '0.00';

            $percentage = $mode === FeePlanObligation::AllocationPercentage && filled($row['percentage'] ?? null)
                ? number_format((float) self::normalizeMoneyInput($row['percentage']), 2, '.', '')
                : null;

            return [
                ...$row,
                'code' => filled($row['code'] ?? null) ? $row['code'] : 'PAY-'.Str::uuid(),
                'allocation_mode' => $mode,
                'percentage' => $percentage,
                'amount' => $amount,
                'purpose' => filled($row['purpose'] ?? null) ? $row['purpose'] : ($index === 0 ? 'Enrollment' : 'TermPayment'),
                'required_for_enrollment' => $index === 0,
            ];
        })->all();

        return compact('charges', 'obligations');
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $charges
     * @param  array<array-key, array<string, mixed>>  $obligations
     * @return array<string, mixed>
     */
    public static function totals(array $charges, array $obligations, ?int $programId = null, ?int $termId = null): array
    {
        $money = app(DecimalMoney::class);
        $hasPerUnit = collect($charges)->contains(fn (array $row): bool => ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit);
        $hasScopedCharges = collect($charges)->contains(
            fn (array $row): bool => (bool) ($row['new_entrants_only'] ?? false)
                || FeePlanCharge::normalizeYearLevels($row['applies_to_year_levels'] ?? null) !== null,
        );
        $usesVariableSchedule = collect($obligations)->contains(fn (array $row): bool => in_array($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed, [
            FeePlanObligation::AllocationPercentage,
            FeePlanObligation::AllocationBalance,
        ], true));

        $sumRows = static function (array $rows) use ($money): ?int {
            if ($rows === [] || collect($rows)->contains(fn (array $row): bool => ! preg_match('/^\d+(\.\d{1,2})?$/', self::normalizeMoneyInput($row['amount'] ?? '')))) {
                return null;
            }

            return collect($rows)->sum(fn (array $row): int => $money->toCents(self::normalizeMoneyInput($row['amount'] ?? '')));
        };

        if (! $hasPerUnit && ! $hasScopedCharges && ! $usesVariableSchedule) {
            return [
                'isVariable' => false,
                'hasPerUnit' => false,
                'hasScopedCharges' => false,
                'usesVariableSchedule' => false,
                'chargeTotal' => $sumRows($charges),
                'paymentTotal' => $sumRows($obligations),
                'fixedChargesCents' => null,
                'perUnitRateCents' => null,
                'breakdowns' => [],
                'scheduleReady' => null,
                'scheduleMessage' => null,
            ];
        }

        $fixedRows = collect($charges)->filter(fn (array $row): bool => ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationFixed)->values()->all();
        $perUnitRows = collect($charges)->filter(fn (array $row): bool => ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit)->values()->all();

        $fixedChargesCents = $fixedRows === [] ? 0 : $sumRows($fixedRows);
        $perUnitRateCents = $perUnitRows === [] ? 0 : $sumRows($perUnitRows);

        $balanceCount = 0;
        $percentageBasisPoints = 0;
        $invalidPercentage = false;
        $invalidFixed = false;
        $obligationsList = array_values($obligations);

        foreach ($obligationsList as $row) {
            $mode = $row['allocation_mode'] ?? FeePlanObligation::AllocationFixed;
            if ($mode === FeePlanObligation::AllocationBalance) {
                $balanceCount++;
            } elseif ($mode === FeePlanObligation::AllocationPercentage) {
                $pct = self::normalizeMoneyInput($row['percentage'] ?? '');
                if (! preg_match('/^\d+(\.\d{1,2})?$/', $pct) || (float) $pct <= 0 || (float) $pct > 100) {
                    $invalidPercentage = true;
                } else {
                    $percentageBasisPoints += (int) round(((float) $pct) * 100);
                }
            } else {
                $amt = self::normalizeMoneyInput($row['amount'] ?? '');
                if (! preg_match('/^\d+(\.\d{1,2})?$/', $amt)) {
                    $invalidFixed = true;
                }
            }
        }

        $scheduleReady = false;
        $scheduleMessage = '';
        if ($obligationsList === []) {
            $scheduleMessage = 'Add at least one payment date.';
        } elseif (($hasPerUnit || $hasScopedCharges) && ! $usesVariableSchedule) {
            $scheduleMessage = $hasPerUnit
                ? 'Totals vary by enrolled units. Add a Remaining balance payment (or Percentage payments totaling 100%).'
                : 'Totals vary by year level or entrant status. Add a Remaining balance payment (or Percentage payments totaling 100%).';
        } elseif ($invalidFixed || $invalidPercentage) {
            $scheduleMessage = 'Enter valid amounts and percentages (0.01% to 100%) for each payment.';
        } elseif ($balanceCount > 0 && $percentageBasisPoints >= 10000) {
            $scheduleMessage = 'Percentage payments must total less than 100% when a Remaining balance payment is included.';
        } elseif ($balanceCount === 0 && $percentageBasisPoints !== 10000) {
            $scheduleMessage = 'Percentage payments must total 100% (currently '.number_format($percentageBasisPoints / 100, 2).'%) or include a Remaining balance payment.';
        } else {
            $scheduleReady = true;
            $scheduleMessage = match (true) {
                $hasPerUnit => 'Payment schedule ready. Amounts are computed from each student’s actual enrolled units.',
                $hasScopedCharges => 'Payment schedule ready. Scoped charges adjust automatically per student cohort.',
                default => 'Payment schedule ready.',
            };
        }

        $breakdowns = ($programId !== null && $termId !== null && $fixedChargesCents !== null && $perUnitRateCents !== null)
            ? app(FeePlanCalculator::class)->yearLevelBreakdowns($programId, $termId, $charges, $obligations)
            : [];

        return [
            'isVariable' => true,
            'hasPerUnit' => $hasPerUnit,
            'hasScopedCharges' => $hasScopedCharges,
            'usesVariableSchedule' => $usesVariableSchedule,
            'chargeTotal' => ($hasPerUnit || $hasScopedCharges) ? null : $fixedChargesCents,
            'paymentTotal' => null,
            'fixedChargesCents' => $fixedChargesCents,
            'perUnitRateCents' => $perUnitRateCents,
            'breakdowns' => $breakdowns,
            'scheduleReady' => $scheduleReady,
            'scheduleMessage' => $scheduleMessage,
        ];
    }

    public static function perUnitTuitionHelperSection(): SchemaSection
    {
        return SchemaSection::make('Tuition fee (per unit)')
            ->description('Optional helper — enter a rate per unit to sync a per-unit Tuition Fee row below. Actual student tuition will be multiplied by each student’s enrolled units.')
            ->contained(false)
            ->extraAttributes(['class' => 'accounting-tuition-calculator'])
            ->schema([
                TextInput::make('tuition_rate_per_unit')
                    ->label('Rate per unit (PHP)')
                    ->mask(RawJs::make('$money($input)'))
                    ->stripCharacters(',')
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->prefix('PHP')
                    ->extraInputAttributes(['inputmode' => 'decimal'])
                    ->dehydrated(false)
                    ->live(debounce: 300)
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::syncPerUnitTuitionCharge($get, $set)),
                Text::make(fn (Get $get): string => self::perUnitTuitionHelperSummary($get('tuition_rate_per_unit')))
                    ->color('neutral')
                    ->columnSpanFull(),
            ]);
    }

    public static function perUnitTuitionHelperSummary(mixed $rate): string
    {
        $normalizedRate = self::normalizeMoneyInput($rate ?? '');
        if ($normalizedRate === '' || ! is_numeric($normalizedRate) || (float) $normalizedRate < 0) {
            return 'Enter a rate per unit (e.g., 100.00) to add a per-unit Tuition Fee charge, or add fixed charges directly below.';
        }

        return 'Per-unit tuition rate: '.AccountingDisplay::money((float) $normalizedRate).' / unit · Tuition Fee (per unit)';
    }

    /** @return array<string, mixed> */
    public static function yearLevelBreakdownData(?int $programId, ?int $termId, array $charges, array $obligations): array
    {
        $hasPerUnit = collect($charges)->contains(
            fn (array $row): bool => ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
        );
        $hasScopedCharges = collect($charges)->contains(
            fn (array $row): bool => (bool) ($row['new_entrants_only'] ?? false)
                || FeePlanCharge::normalizeYearLevels($row['applies_to_year_levels'] ?? null) !== null,
        );

        if ($programId === null || $termId === null) {
            return [
                'hasScope' => false,
                'hasPerUnit' => $hasPerUnit,
                'hasScopedCharges' => $hasScopedCharges,
                'breakdowns' => [],
            ];
        }

        $hasInvalidCharge = collect($charges)->contains(
            fn (array $row): bool => ! preg_match('/^\d+(\.\d{1,2})?$/', self::normalizeMoneyInput($row['amount'] ?? ''))
        );

        if ($charges === [] || $hasInvalidCharge) {
            return [
                'hasScope' => true,
                'hasPerUnit' => $hasPerUnit,
                'hasScopedCharges' => $hasScopedCharges,
                'breakdowns' => [],
            ];
        }

        return [
            'hasScope' => true,
            'hasPerUnit' => $hasPerUnit,
            'hasScopedCharges' => $hasScopedCharges,
            'breakdowns' => app(FeePlanCalculator::class)->yearLevelBreakdowns($programId, $termId, $charges, $obligations),
        ];
    }

    /** @return array<int, string> */
    public static function yearLevelOptions(?int $programId): array
    {
        $durationYears = 4;
        if ($programId !== null) {
            $program = Program::query()->select(['id', 'duration_years'])->find($programId);
            if ($program instanceof Program && (int) $program->duration_years >= 1) {
                $durationYears = max(1, min(8, (int) $program->duration_years));
            }
        }

        $options = [];
        for ($year = 1; $year <= $durationYears; $year++) {
            $options[$year] = match ($year) {
                1 => '1st Year',
                2 => '2nd Year',
                3 => '3rd Year',
                default => "{$year}th Year",
            };
        }

        return $options;
    }

    public static function tuitionCalculatorSection(
        bool $includeCode = false,
        string $unitsEditableHint = 'Pre-filled with the student’s enrolled units; adjust if needed.',
    ): SchemaSection {
        return SchemaSection::make('Tuition fee calculator')
            ->description($unitsEditableHint)
            ->contained(false)
            ->extraAttributes(['class' => 'accounting-tuition-calculator'])
            ->schema([
                Grid::make()->gridContainer()->columns(['default' => 1, '@sm' => 2])->schema([
                    TextInput::make('tuition_rate_per_unit')
                        ->label('Rate per unit (PHP)')
                        ->mask(RawJs::make('$money($input)'))
                        ->stripCharacters(',')
                        ->numeric()
                        ->minValue(0)
                        ->step('0.01')
                        ->prefix('PHP')
                        ->extraInputAttributes(['inputmode' => 'decimal'])
                        ->dehydrated(false)
                        ->live(debounce: 300)
                        ->afterStateUpdated(fn (Get $get, Set $set) => self::syncTuitionCharge($get, $set, $includeCode)),
                    TextInput::make('tuition_units')
                        ->label('Units')
                        ->numeric()
                        ->minValue(0)
                        ->step('0.01')
                        ->rules(['numeric', 'min:0'])
                        ->validationMessages([
                            'numeric' => 'Units must be a non-negative number (e.g., 18 or 1.5).',
                            'min' => 'Units must be a non-negative number (e.g., 18 or 1.5).',
                        ])
                        ->extraInputAttributes(['inputmode' => 'decimal'])
                        ->dehydrated(false)
                        ->live(debounce: 300)
                        ->afterStateUpdated(fn (Get $get, Set $set) => self::syncTuitionCharge($get, $set, $includeCode)),
                ]),
                Text::make(fn (Get $get): string => self::tuitionCalculatorSummary($get('tuition_rate_per_unit'), $get('tuition_units')))
                    ->color(fn (Get $get): string => filled($get('tuition_units')) && self::parseUnits($get('tuition_units')) === null ? 'danger' : 'neutral')
                    ->columnSpanFull(),
            ]);
    }

    public static function tuitionCalculatorSummary(mixed $rate, mixed $units): string
    {
        if (filled($units) && self::parseUnits($units) === null) {
            return 'Units must be a non-negative number (e.g., 18 or 1.5).';
        }

        $calculated = self::calculateTuitionLine($rate, $units);
        if ($calculated === null) {
            return 'Enter a rate per unit and units to calculate tuition.';
        }

        return 'Computed tuition: '.AccountingDisplay::money($calculated['amount']).' · '.$calculated['label'];
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $charges
     * @return array<array-key, array<string, mixed>>|null
     */
    public static function applyTuitionToCharges(array $charges, mixed $rate, mixed $units, bool $includeCode = true): ?array
    {
        $calculated = self::calculateTuitionLine($rate, $units);
        if ($calculated === null) {
            return null;
        }

        $existingKey = null;
        foreach ($charges as $key => $row) {
            if (self::isTuitionChargeRow($row['code'] ?? null, $row['label'] ?? null)) {
                $existingKey = $key;
                break;
            }
        }

        if ($existingKey === null && count($charges) === 1) {
            $onlyKey = array_key_first($charges);
            $onlyRow = $charges[$onlyKey] ?? [];
            if (blank($onlyRow['label'] ?? null) && blank($onlyRow['amount'] ?? null)) {
                $existingKey = $onlyKey;
            }
        }

        $targetKey = $existingKey ?? (string) Str::uuid();
        $existingRow = is_array($charges[$targetKey] ?? null) ? $charges[$targetKey] : [];

        $charges[$targetKey] = [
            ...$existingRow,
            ...($includeCode ? ['code' => filled($existingRow['code'] ?? null) ? $existingRow['code'] : 'TUITION'] : []),
            'label' => $calculated['label'],
            'amount' => $calculated['amount'],
        ];

        return $charges;
    }

    public static function formatUnitCount(float $units): string
    {
        $formatted = number_format($units, 2, '.', '');

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }

    private static function paymentDatesDescription(?int $termId, bool $chargesLocked = false): string
    {
        $base = $chargesLocked
            ? 'Payment amounts and structure are locked for this ongoing term. You may update due dates below.'
            : 'When students pay their total bill in installments (add individual fees like miscellaneous or lab fees in Charges above). The first payment is required for enrollment.';

        if ($termId === null) {
            return $base;
        }

        $term = Term::query()->select(['id', 'starts_on', 'ends_on'])->find($termId);
        if (! $term instanceof Term || $term->starts_on === null || $term->ends_on === null) {
            return $base;
        }

        return $base.' Term dates: '.AccountingDisplay::date($term->starts_on).' – '.AccountingDisplay::date($term->ends_on).'.';
    }

    private static function syncPerUnitTuitionCharge(Get $get, Set $set): void
    {
        $normalizedRate = self::normalizeMoneyInput($get('tuition_rate_per_unit') ?? '');
        if ($normalizedRate === '' || ! is_numeric($normalizedRate) || (float) $normalizedRate < 0) {
            return;
        }

        $charges = $get('charges') ?? [];
        $existingKey = null;
        foreach ($charges as $key => $row) {
            if (self::isTuitionChargeRow($row['code'] ?? null, $row['label'] ?? null)) {
                $existingKey = $key;
                break;
            }
        }

        if ($existingKey === null && count($charges) === 1) {
            $onlyKey = array_key_first($charges);
            $onlyRow = $charges[$onlyKey] ?? [];
            if (blank($onlyRow['label'] ?? null) && blank($onlyRow['amount'] ?? null)) {
                $existingKey = $onlyKey;
            }
        }

        $targetKey = $existingKey ?? (string) Str::uuid();
        $existingRow = is_array($charges[$targetKey] ?? null) ? $charges[$targetKey] : [];

        $charges[$targetKey] = [
            ...$existingRow,
            'code' => filled($existingRow['code'] ?? null) ? $existingRow['code'] : 'TUITION',
            'label' => self::cleanTuitionBaseLabel($existingRow['label'] ?? null),
            'calculation_type' => FeePlanCharge::CalculationPerUnit,
            'amount' => number_format((float) $normalizedRate, 2, '.', ''),
        ];

        $set('charges', $charges);
    }

    private static function cleanTuitionBaseLabel(mixed $label): string
    {
        $trimmed = trim((string) ($label ?? ''));
        if ($trimmed === '') {
            return 'Tuition Fee';
        }

        $cleaned = preg_replace('/\s*\([^)]*units?\s*@\s*PHP\s*[^)]*\)$/i', '', $trimmed);

        return filled($cleaned) ? trim((string) $cleaned) : 'Tuition Fee';
    }

    private static function syncTuitionCharge(Get $get, Set $set, bool $includeCode): void
    {
        $applied = self::applyTuitionToCharges(
            $get('charges') ?? [],
            $get('tuition_rate_per_unit'),
            $get('tuition_units'),
            $includeCode,
        );

        if ($applied !== null) {
            $set('charges', $applied);

            return;
        }

        $charges = $get('charges') ?? [];
        if (! is_array($charges) || $charges === []) {
            return;
        }

        $computedKey = null;
        foreach ($charges as $key => $row) {
            if (is_array($row) && self::isComputedTuitionLabel($row['label'] ?? null)) {
                $computedKey = $key;
                break;
            }
        }

        if ($computedKey === null) {
            return;
        }

        if (count($charges) === 1) {
            $existingRow = is_array($charges[$computedKey] ?? null) ? $charges[$computedKey] : [];
            $charges[$computedKey] = [
                ...$existingRow,
                ...($includeCode ? ['code' => ($existingRow['code'] ?? null) === 'TUITION' ? '' : ($existingRow['code'] ?? '')] : []),
                'label' => '',
                'amount' => null,
            ];
            $set('charges', $charges);

            return;
        }

        unset($charges[$computedKey]);
        $set('charges', $charges);
    }

    private static function isComputedTuitionLabel(mixed $label): bool
    {
        if (! is_string($label)) {
            return false;
        }

        return preg_match('/^Tuition Fee \(.+ @ PHP .+\/unit\)$/i', trim($label)) === 1;
    }

    private static function isHelperDrivenPerUnitTuitionRow(Get $get): bool
    {
        $rate = self::normalizeMoneyInput($get('../../tuition_rate_per_unit') ?? '');
        if ($rate === '' || ! is_numeric($rate) || (float) $rate < 0) {
            return false;
        }

        return ($get('calculation_type') ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
            && self::isTuitionChargeRow($get('code'), $get('label'));
    }

    private static function isTuitionChargeRow(mixed $code, mixed $label): bool
    {
        $normalizedCode = strtoupper(trim((string) ($code ?? '')));
        $normalizedLabel = strtolower(trim((string) ($label ?? '')));

        return $normalizedCode === 'TUITION' || str_starts_with($normalizedLabel, 'tuition');
    }

    private static function normalizeMoneyInput(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return str_replace(',', '', trim((string) $value));
    }

    private static function parseUnits(mixed $units): ?float
    {
        if (is_int($units) || is_float($units)) {
            $value = (float) $units;

            return is_finite($value) && $value >= 0 ? $value : null;
        }

        if (! is_string($units)) {
            return null;
        }

        $trimmed = trim($units);
        if (preg_match('/^\d+(\.\d{1,4})?$/', $trimmed) !== 1) {
            return null;
        }

        return (float) $trimmed;
    }

    /** @return array{label:string,amount:string}|null */
    private static function calculateTuitionLine(mixed $rate, mixed $units): ?array
    {
        $normalizedRate = self::normalizeMoneyInput($rate ?? '');
        $unitCount = self::parseUnits($units);
        if (! is_numeric($normalizedRate) || $unitCount === null) {
            return null;
        }

        $rateValue = (float) $normalizedRate;
        if ($rateValue < 0) {
            return null;
        }

        $total = round($rateValue * $unitCount, 2);
        $unitsLabel = self::formatUnitCount($unitCount);
        $unitWord = $unitsLabel === '1' ? 'unit' : 'units';
        $rateLabel = number_format($rateValue, 2, '.', ',');

        return [
            'label' => "Tuition Fee ({$unitsLabel} {$unitWord} @ PHP {$rateLabel}/unit)",
            'amount' => number_format($total, 2, '.', ''),
        ];
    }

    private static function dueAtValidationRule(?int $includeTermId): Closure
    {
        return function (Component $component, Get $get) use ($includeTermId): Closure {
            return function (string $attribute, mixed $value, Closure $fail) use ($component, $get, $includeTermId): void {
                if (blank($value)) {
                    return;
                }

                $chosen = DisplayDate::parseDisplayDateTime((string) $value);
                if ($chosen === null) {
                    return;
                }

                $today = DisplayDate::today();
                $livewire = $component->getLivewire();
                $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
                $isSuccessor = $record instanceof FeePlan && $record->supersedes_fee_plan_id !== null;

                $exemptPastRow = false;
                if ($isSuccessor) {
                    $code = is_scalar($get('code')) ? trim((string) $get('code')) : '';
                    if ($code !== '') {
                        $record->loadMissing(['obligations', 'supersedes.obligations']);
                        $existing = $record->obligations->firstWhere('code', $code)
                            ?? $record->supersedes?->obligations->firstWhere('code', $code);
                        if ($existing instanceof FeePlanObligation && $existing->due_at !== null) {
                            $existingUtc = CarbonImmutable::instance($existing->due_at)->utc();
                            if ($existingUtc->lt($today->utc())
                                && $chosen->utc()->format('Y-m-d H:i') === $existingUtc->format('Y-m-d H:i')) {
                                $exemptPastRow = true;
                            }
                        }
                    }
                }

                if (! $exemptPastRow && $chosen->lt($today)) {
                    $fail('Payment due date and time cannot be in the past (before '.$today->format('M j, Y').').');

                    return;
                }

                $termIdRaw = $get('../../term_id');
                $termId = filled($termIdRaw) ? (int) $termIdRaw : $includeTermId;
                if ($termId !== null) {
                    $term = Term::query()->find($termId);
                    if ($term instanceof Term) {
                        $window = CreateFeePlanDraft::termDateWindow($term);
                        if ($window['start'] !== null && $chosen->lt($window['start']->startOfDay())) {
                            $fail('Payment due date cannot fall before the parent term/academic year window ('.$window['start']->format('M j, Y').').');

                            return;
                        }
                        if ($window['end'] !== null && $chosen->gt($window['end']->endOfDay())) {
                            $fail('Payment due date cannot extend past the parent term/academic year window ('.$window['end']->format('M j, Y').').');
                        }
                    }
                }
            };
        };
    }
}
