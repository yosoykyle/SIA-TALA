@php
    $programId = $case->currentProposalVersion?->curriculumVersion?->program_id ?? $case->studentProfile?->program_id ?? $case->admissionApplication?->program_id;
    $feePlanFilters = array_filter([
        'term' => $case->term_id ? ['value' => $case->term_id] : null,
        'program' => $programId ? ['value' => $programId] : null,
    ]);
    $feePlanUrl = \App\Filament\Resources\FeePlans\FeePlanResource::getUrl('index', $feePlanFilters !== [] ? ['filters' => $feePlanFilters] : []);
@endphp
<section class="tala-task-surface accounting-pending-card" aria-labelledby="assessment-needed-heading">
    <header class="accounting-pending-card__header">
        <div>
            <h2 id="assessment-needed-heading">Choose assessment source</h2>
            <p class="accounting-payment-row__meta">Review the student's enrolled subjects below, then apply the standard fee plan or enter custom charges.</p>
        </div>
    </header>
    <div class="accounting-unassessed-sources">
        <div class="accounting-assessment-sources__grid">
            @if ($plan)
                @php
                    $calculator = app(\App\Actions\Finance\FeePlanCalculator::class);
                    $money = app(\App\Support\DecimalMoney::class);
                    $proposalUnits = (float) $proposal->items->sum('units_snapshot');
                    $yearLevel = $calculator->resolveEnrollmentYearLevel($case);
                    $isNewEntrant = $calculator->isNewEntrantForEnrollment($case);
                    $hasScopedCharges = $calculator->hasScopedCharges($plan->charges);
                    $applicableCharges = $calculator->filterChargesForCohort($plan->charges, $yearLevel, $isNewEntrant);
                    $materializedCharges = $calculator->materializeChargesForUnits($applicableCharges, $proposalUnits);
                    $studentTotalCents = collect($materializedCharges)->sum(fn (array $row): int => $money->toCents($row['amount']));
                    $perUnitRateCents = $calculator->perUnitRateTotalCents($applicableCharges);
                    $fixedCents = $calculator->fixedChargesTotalCents($applicableCharges);
                    $planHasPerUnit = $perUnitRateCents > 0 || $plan->hasPerUnitCharges();

                    if ($perUnitRateCents > 0) {
                        $unitsFormatted = $calculator->formatUnitCount($proposalUnits);
                        $unitsLabel = $unitsFormatted.' '.($unitsFormatted === '1' ? 'unit' : 'units');
                        $rateDetail = \App\Actions\Finance\AccountingDisplay::cents($perUnitRateCents).'/unit'
                            .($fixedCents > 0 ? ' + '.\App\Actions\Finance\AccountingDisplay::cents($fixedCents).' fixed' : '');
                        $planSummary = \App\Actions\Finance\AccountingDisplay::cents($studentTotalCents)." for {$unitsLabel} ({$rateDetail})";
                    } elseif ($hasScopedCharges) {
                        $cohortParts = array_filter([
                            $yearLevel !== null ? \App\Actions\Academics\YearLevelStanding::label($yearLevel) : null,
                            $isNewEntrant ? 'New entrant' : 'Continuing',
                        ]);
                        $cohortSuffix = $cohortParts !== [] ? ' ('.implode(' · ', $cohortParts).')' : '';
                        $planSummary = \App\Actions\Finance\AccountingDisplay::cents($studentTotalCents)." total{$cohortSuffix}";
                    } else {
                        $planSummary = \App\Actions\Finance\AccountingDisplay::cents($studentTotalCents).' total';
                    }
                @endphp
                <article class="accounting-assessment-source-card">
                    <div class="accounting-assessment-source-card__body">
                        <h3>Standard fee plan</h3>
                        <p class="accounting-assessment-source-card__summary">{{ $planSummary }}{{ $plan->published_at ? ' · Updated '.\App\Actions\Finance\AccountingDisplay::date($plan->published_at) : '' }}</p>
                        <p>{{ $planHasPerUnit ? 'Uses the approved per-unit tuition rate and fixed fees based on this student’s enrolled units.' : 'Use the approved program fees and payment dates for regular full-load enrollments.' }}</p>
                    </div>
                    <div class="tala-workspace-feature__action">
                        {{ $this->getAction('createAssessment', isMounting: false) }}
                    </div>
                </article>
            @else
                <article class="accounting-assessment-source-card">
                    <div class="accounting-assessment-source-card__body">
                        <h3>No standard fee plan yet</h3>
                        <p>Set up and publish a fee plan for this program and term first, or use a custom assessment for an approved exception.</p>
                    </div>
                    <div class="tala-workspace-feature__action">
                        <x-filament::button tag="a" color="gray" icon="heroicon-o-document-currency-dollar" :href="$feePlanUrl">Open Fee Plans</x-filament::button>
                    </div>
                </article>
            @endif
            @if ($this->getAction('recordIndividualAssessment', isMounting: false)->isVisible())
                <article class="accounting-assessment-source-card">
                    <div class="accounting-assessment-source-card__body">
                        <h3>Custom assessment</h3>
                        <p>Enter approved custom charges or payment dates for reduced load, overload, or special terms.</p>
                    </div>
                    <div class="tala-workspace-feature__action">
                        {{ $this->getAction('recordIndividualAssessment', isMounting: false) }}
                    </div>
                </article>
            @endif
        </div>
    </div>
</section>
