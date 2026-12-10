@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')

    <x-servitech-task-state
        class="servitech-task-state--lead"
        heading="Ready to enroll (Manual fallback)"
        description="Subjects confirmed, seats reserved, and enrollment payment cleared. Use this manual fallback to complete official enrollment and issue the COR."
        icon="heroicon-o-check-badge"
        :success="true"
    >
        <x-slot:footer>
            {{ $this->getAction('finalizeOfficialEnrollment', isMounting: false) }}
        </x-slot:footer>
    </x-servitech-task-state>

    <section class="tala-task-surface accounting-balance-bar" aria-labelledby="ready-payment-heading">
        <h2 id="ready-payment-heading" class="sr-only">Enrollment payment</h2>
        <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
            <div class="accounting-balance-bar__metric is-cleared">
                <dt>Enrollment payment</dt>
                <dd>
                    Cleared
                    <span class="accounting-kpi-sub">Requirement satisfied</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Required for enrollment</dt>
                <dd>
                    PHP {{ number_format((float) $requirement['total'], 2) }}
                    <span class="accounting-kpi-sub">
                        {{ collect([
                            (float) $requirement['payment_applied'] > 0 ? 'Payment: PHP '.number_format((float) $requirement['payment_applied'], 2) : null,
                            (float) $requirement['coverage_applied'] > 0 ? 'Coverage: PHP '.number_format((float) $requirement['coverage_applied'], 2) : null,
                        ])->filter()->implode(' · ') ?: 'Verified by Accounting' }}
                    </span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Total charges</dt>
                <dd>
                    PHP {{ number_format((float) $assessment?->total, 2) }}
                    <span class="accounting-kpi-sub">Active term assessment</span>
                </dd>
            </div>
            <div class="accounting-balance-bar__metric">
                <dt>Selected load</dt>
                <dd>
                    {{ $proposal->items->count() }} {{ \Illuminate\Support\Str::plural('subject', $proposal->items->count()) }}
                    <span class="accounting-kpi-sub">{{ (float) $proposal->items->sum('units_snapshot') }} units</span>
                </dd>
            </div>
        </dl>
    </section>

    <x-filament::section icon="heroicon-o-book-open" icon-color="primary" compact>
        <x-slot:heading>Subjects for enrollment</x-slot:heading>
        <x-slot:description>{{ $proposal->items->count() }} subjects · {{ (float) $proposal->items->sum('units_snapshot') }} units</x-slot:description>
        <x-enrollment-proposal-explanation :enrollment="$case" :proposal="$proposal" audience="registrar" />
        @include('filament.admin.enrollments.subjects', ['sourceKey' => 'ready'])
    </x-filament::section>

    <x-filament::section icon="heroicon-o-calendar-days" icon-color="primary" compact>
        <x-slot:heading>Schedule</x-slot:heading>
        @if ($schedule && $schedule['meetings'] !== [])
            <x-enrollment-schedule :presentation="$schedule" :source-key="'registrar-ready-'.$proposal->id" />
        @else
            <p class="registrar-case-meta">These subjects have no recurring meetings. Check the arranged schedule with the responsible office.</p>
        @endif
    </x-filament::section>
</div>
