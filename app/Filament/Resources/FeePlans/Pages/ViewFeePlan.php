<?php

namespace App\Filament\Resources\FeePlans\Pages;

use App\Actions\Finance\AccountingDisplay;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\CreateSuccessorFeePlan;
use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\UpdateFeePlanDraft;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\FeePlans\FeePlanResource;
use App\Filament\Resources\FeePlans\Schemas\FeePlanForm;
use App\Models\Assessment;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\Term;
use App\Models\User;
use App\Support\SafeUserNotification;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ViewFeePlan extends ViewRecord
{
    protected static string $resource = FeePlanResource::class;

    private bool $draftReadinessResolved = false;

    private ?string $draftReadinessCache = null;

    public function draftReadiness(): ?string
    {
        $record = $this->getRecord();

        if ($record->state !== FeePlan::StateDraft) {
            return null;
        }

        if (! $this->draftReadinessResolved) {
            $this->draftReadinessResolved = true;
            $this->draftReadinessCache = app(PublishFeePlan::class)->readiness($record);
        }

        return $this->draftReadinessCache;
    }

    public function getTitle(): string
    {
        return $this->getRecord()->program?->name ?? 'Fee plan';
    }

    public function getSubheading(): ?string
    {
        $plan = $this->getRecord();
        $status = AccountingDisplay::feePlanStatusLabel($plan->state);
        $termLabel = collect([$plan->term?->academicYear?->label, $plan->term?->label])->filter()->implode(' · ');
        $date = match ($plan->state) {
            FeePlan::StatePublished => $plan->published_at,
            FeePlan::StateDraft => $plan->updated_at ?? $plan->created_at,
            default => $plan->published_at ?? $plan->updated_at,
        };
        $datePrefix = match ($plan->state) {
            FeePlan::StatePublished => 'Updated ',
            FeePlan::StateDraft => 'Saved ',
            default => 'Published ',
        };
        $dateLabel = $date !== null ? $datePrefix.AccountingDisplay::dateTime($date, 'M j, Y') : null;

        return collect([
            $termLabel !== '' ? $termLabel : null,
            $status,
            $dateLabel,
        ])->filter()->implode(' · ');
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [
            EnrollmentResource::getUrl('index') => 'Overview',
            FeePlanResource::getUrl('index') => 'Fee plans',
            $this->getTitle(),
        ];
    }

    private function reviewedPlanData(): array
    {
        return DB::transaction(function (): array {
            $plan = FeePlan::query()->with(['program', 'term.academicYear', 'charges', 'obligations'])->whereKey($this->getRecord()->id)->lockForUpdate()->firstOrFail();
            $calculator = app(FeePlanCalculator::class);
            $hasPerUnit = $plan->hasPerUnitCharges();
            $usesVariableSchedule = $plan->usesVariableSchedule();
            $fixedTotalCents = $calculator->fixedChargesTotalCents($plan->charges);
            $perUnitRateCents = $calculator->perUnitRateTotalCents($plan->charges);
            $breakdowns = $calculator->yearLevelBreakdowns($plan->program_id, $plan->term_id, $plan->charges, $plan->obligations);

            $tuitionPerUnitCharge = $plan->charges->first(
                fn (FeePlanCharge $charge): bool => $charge->isPerUnit()
                    && (strtoupper(trim((string) $charge->code)) === 'TUITION' || str_starts_with(strtolower(trim((string) $charge->label)), 'tuition'))
            );

            $requiresZeroAuthority = app(PublishFeePlan::class)->requiresZeroEnrollmentAuthority($plan);

            return [
                'reviewed_content_fingerprint' => $plan->contentFingerprint(),
                'tuition_rate_per_unit' => $tuitionPerUnitCharge !== null ? (string) $tuitionPerUnitCharge->amount : null,
                'charges' => $plan->charges->map(fn (FeePlanCharge $charge): array => [
                    ...$charge->only(['code', 'label', 'category', 'amount']),
                    'calculation_type' => $charge->calculation_type ?? FeePlanCharge::CalculationFixed,
                    'applies_to_year_levels' => $charge->applies_to_year_levels ?? [],
                    'new_entrants_only' => (bool) $charge->new_entrants_only,
                ])->all(),
                'obligations' => $plan->obligations->map(fn (FeePlanObligation $obligation): array => [
                    ...$obligation->only(['code', 'label', 'purpose', 'amount', 'due_at', 'required_for_enrollment']),
                    'allocation_mode' => $obligation->allocation_mode ?? FeePlanObligation::AllocationFixed,
                    'percentage' => $obligation->percentage,
                ])->all(),
                'reviewed_plan' => [
                    'program' => $plan->program?->name,
                    'term' => collect([$plan->term?->academicYear?->label, $plan->term?->label])->filter()->implode(' · '),
                    'version' => $plan->version,
                    'authority_reference' => $plan->authority_reference,
                    'total' => $plan->charges->sum('amount'),
                    'has_per_unit' => $hasPerUnit,
                    'has_scoped_charges' => $calculator->hasScopedCharges($plan->charges),
                    'uses_variable_schedule' => $usesVariableSchedule,
                    'fixed_total_cents' => $fixedTotalCents,
                    'per_unit_rate_cents' => $perUnitRateCents,
                    'year_level_breakdowns' => $breakdowns,
                    'enrollment_payment' => $plan->obligations->where('required_for_enrollment', true)->sum('amount'),
                    'requires_zero_enrollment_authority' => $requiresZeroAuthority,
                    'payment_count' => $plan->obligations->count(),
                    'charges' => $plan->charges->map(fn (FeePlanCharge $charge): array => [
                        'label' => $charge->label,
                        'amount' => $charge->amount,
                        'calculation_type' => $charge->calculation_type ?? FeePlanCharge::CalculationFixed,
                        'applies_to_year_levels' => $charge->applies_to_year_levels,
                        'new_entrants_only' => (bool) $charge->new_entrants_only,
                        'scope_summary' => $charge->scopeSummary(),
                    ])->all(),
                    'payments' => $plan->obligations->map(fn (FeePlanObligation $payment): array => [
                        'label' => $payment->label,
                        'amount' => $payment->amount,
                        'allocation_mode' => $payment->allocation_mode ?? FeePlanObligation::AllocationFixed,
                        'percentage' => $payment->percentage,
                        'due_at' => $payment->due_at?->toIso8601String(),
                        'required_for_enrollment' => $payment->required_for_enrollment,
                    ])->all(),
                    'predecessor_version' => $plan->supersedes?->version,
                    'published_at' => $plan->published_at?->toIso8601String(),
                    'retained_accounts' => $plan->supersedes_fee_plan_id === null ? 0 : Assessment::query()->where('fee_plan_id', $plan->supersedes_fee_plan_id)->distinct()->count('term_account_id'),
                    'charges_locked' => $plan->isChargeEditingLocked(),
                    'charge_lock_notice' => $plan->chargeLockNotice(),
                ],
            ];
        });
    }

    public function getRecord(): FeePlan
    {
        $record = parent::getRecord();
        abort_unless($record instanceof FeePlan, 404);

        return $record->loadMissing(['program', 'term.academicYear', 'charges', 'obligations', 'supersedes', 'publisher']);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('editDraft')
                ->label(fn (): string => $this->getRecord()->isChargeEditingLocked() ? 'Adjust payment dates' : 'Edit draft')->icon(Heroicon::PencilSquare)->color('gray')
                ->visible(fn (): bool => $this->getRecord()->state === FeePlan::StateDraft || collect($this->mountedActions ?? [])->contains('name', 'editDraft'))
                ->modalHeading(fn (): string => $this->getRecord()->isChargeEditingLocked() ? 'Adjust payment dates' : 'Edit draft')
                ->modalDescription(fn (): string => $this->getRecord()->isChargeEditingLocked()
                    ? 'Tuition and fees are locked for this ongoing term. Only payment due dates may be updated before publishing.'
                    : 'Changes stay in this draft until it is approved and published.')->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
                ->modalWidth(Width::FiveExtraLarge)->stickyModalHeader()->stickyModalFooter()->modalFooterActionsAlignment(Alignment::End)->modalSubmitActionLabel('Save draft')
                ->fillForm(fn (): array => $this->reviewedPlanData())
                ->schema(fn (): array => [
                    Hidden::make('reviewed_plan'),
                    SchemaView::make('filament.admin.fee-plans.edit-context')->viewData(fn (Get $get): array => ['reviewed' => $get('reviewed_plan')]),
                    ...FeePlanForm::components(
                        includeTermId: $this->getRecord()->term_id,
                        includeProgramId: $this->getRecord()->program_id,
                        chargesLocked: $this->getRecord()->isChargeEditingLocked(),
                        lockNotice: $this->getRecord()->chargeLockNotice(),
                    ),
                ])
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    $record = $this->getRecord();

                    if ($record->isChargeEditingLocked()) {
                        $publishedBaseline = FeePlan::publishedPlanForScope((int) $record->program_id, (int) $record->term_id);
                        if ($publishedBaseline instanceof FeePlan) {
                            $submittedObligations = array_values(is_array($data['obligations'] ?? null) ? $data['obligations'] : []);
                            $data['charges'] = $publishedBaseline->charges->values()->map(fn (FeePlanCharge $charge): array => [
                                'code' => $charge->code,
                                'category' => $charge->category,
                                'label' => $charge->label,
                                'calculation_type' => $charge->calculation_type ?? FeePlanCharge::CalculationFixed,
                                'applies_to_year_levels' => $charge->applies_to_year_levels ?? [],
                                'new_entrants_only' => (bool) $charge->new_entrants_only,
                                'amount' => (string) $charge->amount,
                            ])->all();
                            $lockedObligations = [];
                            foreach ($publishedBaseline->obligations->values() as $index => $obligation) {
                                $submitted = $submittedObligations[$index] ?? [];
                                $fallbackDue = filled($obligation->due_at) ? (string) $obligation->due_at : null;

                                $lockedObligations[] = [
                                    'code' => $obligation->code,
                                    'label' => $obligation->label,
                                    'purpose' => $obligation->purpose,
                                    'allocation_mode' => $obligation->allocation_mode ?? FeePlanObligation::AllocationFixed,
                                    'amount' => (string) $obligation->amount,
                                    'percentage' => $obligation->percentage,
                                    'due_at' => $submitted['due_at'] ?? $fallbackDue,
                                    'required_for_enrollment' => (bool) $obligation->required_for_enrollment,
                                ];
                            }
                            $data['obligations'] = $lockedObligations;
                        }
                    }

                    $rows = FeePlanForm::rows($data);
                    app(UpdateFeePlanDraft::class)->execute($record, $rows['charges'], $rows['obligations'], $actor, expectedContentFingerprint: (string) $data['reviewed_content_fingerprint']);
                    $this->draftReadinessResolved = false;
                    $this->draftReadinessCache = null;
                    Notification::make()->title('Fee plan draft saved')->success()->send();
                    $this->redirectToFeePlan($record);
                }),
            Action::make('publish')
                ->label('Publish plan')->icon(Heroicon::Check)
                ->visible(fn (): bool => $this->getRecord()->state === FeePlan::StateDraft || collect($this->mountedActions ?? [])->contains('name', 'publish'))
                ->disabled(fn (): bool => ! collect($this->mountedActions ?? [])->contains('name', 'publish') && $this->draftReadiness() !== null)
                ->modalHeading('Publish current draft')->modalDescription(null)->modalIcon(null)
                ->modalWidth(Width::FourExtraLarge)->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])->stickyModalHeader()->stickyModalFooter()->modalFooterActionsAlignment(Alignment::End)->modalSubmitActionLabel('Publish plan')
                ->fillForm(fn (): array => $this->reviewedPlanData())
                ->schema([
                    Hidden::make('reviewed_content_fingerprint')->required(),
                    Hidden::make('reviewed_plan'),
                    SchemaView::make('filament.admin.fee-plans.publish-confirmation')->viewData(fn (Get $get): array => ['reviewed' => $get('reviewed_plan')]),
                    SchemaSection::make('Approval details')
                        ->description('TALA automatically records who published this plan and when.')
                        ->contained(false)
                        ->extraAttributes(['class' => 'accounting-finance-form-section'])
                        ->schema([
                            SchemaView::make('filament.components.auto-attribution-strip')
                                ->viewData(['actionLabel' => 'Published automatically by'])
                                ->columnSpanFull(),
                            TextInput::make('no_payment_required_authority_reference')
                                ->label('Approval memo or reference for zero enrollment payment')
                                ->placeholder('e.g., Memo 2026-014 or approving office')
                                ->helperText('Required when the enrollment payment is PHP 0.00.')
                                ->visible(fn (Get $get): bool => (bool) ($get('reviewed_plan.requires_zero_enrollment_authority') ?? false))
                                ->required(fn (Get $get): bool => (bool) ($get('reviewed_plan.requires_zero_enrollment_authority') ?? false))
                                ->maxLength(255)
                                ->columnSpanFull(),
                        ])
                        ->columnSpanFull(),
                ])
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    try {
                        app(PublishFeePlan::class)->execute($this->getRecord(), $actor, null, null, $data['no_payment_required_authority_reference'] ?? null, expectedContentFingerprint: (string) $data['reviewed_content_fingerprint']);
                    } catch (ValidationException $exception) {
                        SafeUserNotification::sendValidationError(
                            title: 'Plan was not published',
                            body: (string) collect($exception->errors())->flatten()->first(),
                            exception: $exception,
                        );
                        throw $exception;
                    }
                    Notification::make()->title('Fee plan published')->body('This plan now auto-fills standard student assessments for the term.')->success()->send();
                    $this->redirectToFeePlan($this->getRecord());
                }),
            Action::make('createSuccessor')
                ->label(fn (): string => $this->getRecord()->isChargeEditingLocked() ? 'Adjust payment dates' : 'Edit plan')->icon(Heroicon::PencilSquare)
                ->visible(fn (): bool => $this->getRecord()->state === FeePlan::StatePublished || collect($this->mountedActions ?? [])->contains('name', 'createSuccessor'))
                ->modalHeading(fn (): string => $this->getRecord()->isChargeEditingLocked() ? 'Adjust payment dates for ongoing term' : 'Prepare an updated plan')->modalDescription(null)->modalIcon(null)
                ->modalWidth(Width::FourExtraLarge)->stickyModalHeader()->stickyModalFooter()->modalFooterActionsAlignment(Alignment::End)
                ->modalSubmitActionLabel(fn (): string => $this->getRecord()->isChargeEditingLocked() ? 'Prepare date adjustment draft' : 'Create draft')
                ->fillForm(fn (): array => $this->reviewedPlanData())
                ->schema([
                    Hidden::make('reviewed_content_fingerprint')->required(),
                    Hidden::make('reviewed_plan'),
                    SchemaView::make('filament.admin.fee-plans.successor-confirmation')->viewData(fn (Get $get): array => ['reviewed' => $get('reviewed_plan')]),
                ])
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    $locked = $this->getRecord()->isChargeEditingLocked();
                    try {
                        $successor = app(CreateSuccessorFeePlan::class)->execute($this->getRecord(), $actor, expectedContentFingerprint: (string) $data['reviewed_content_fingerprint']);
                    } catch (ValidationException $exception) {
                        SafeUserNotification::sendValidationError(
                            title: 'Draft was not created',
                            body: (string) collect($exception->errors())->flatten()->first(),
                            exception: $exception,
                        );
                        throw $exception;
                    }
                    Notification::make()
                        ->title($locked ? 'Payment date adjustment draft created' : 'Updated fee plan draft created')
                        ->body($locked
                            ? 'Update the payment due dates below, then publish to apply the revised schedule.'
                            : 'Edit charges or schedule, then publish to replace the current version.')
                        ->success()
                        ->send();
                    $this->redirectToFeePlan($successor);
                }),
            Action::make('duplicateToTerm')
                ->label('Duplicate to another term')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->visible(fn (): bool => in_array($this->getRecord()->state, [FeePlan::StatePublished, FeePlan::StateDraft], true) || collect($this->mountedActions ?? [])->contains('name', 'duplicateToTerm'))
                ->modalHeading('Duplicate fee plan to another term')
                ->modalDescription('Copies charges and payment schedule structure. Set fresh payment due dates for the target term before saving.')
                ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
                ->modalWidth(Width::FiveExtraLarge)
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->modalFooterActionsAlignment(Alignment::End)
                ->modalSubmitActionLabel('Save draft')
                ->fillForm(function (): array {
                    $record = $this->getRecord();
                    $payload = FeePlanForm::copyPayloadFromPlan($record);

                    return [
                        'program_id' => $record->program_id,
                        'term_id' => null,
                        ...$payload,
                    ];
                })
                ->schema(fn (): array => FeePlanForm::components(includeScope: true, includeProgramId: $this->getRecord()->program_id))
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    $rows = FeePlanForm::rows($data);
                    $draft = app(CreateFeePlanDraft::class)->execute(
                        Program::query()->findOrFail((int) $data['program_id']),
                        Term::query()->findOrFail((int) $data['term_id']),
                        $rows['charges'],
                        $actor,
                        $rows['obligations'],
                    );
                    Notification::make()
                        ->title('Fee plan draft duplicated')
                        ->body('Review the new draft and publish it when ready.')
                        ->success()
                        ->send();
                    $this->redirectToFeePlan($draft);
                }),
        ];
    }

    private function redirectToFeePlan(FeePlan $feePlan): void
    {
        $url = FeePlanResource::getUrl('view', ['record' => $feePlan]);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }
}
