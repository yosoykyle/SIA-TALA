<aside id="enrollment-payment" class="student-enrollment-fees tala-task-surface student-card--two-tone" aria-label="Enrollment payment">
    <div class="student-card__body">
        <h2>Enrollment payment</h2>
        <p class="student-enrollment-amount tala-tabular-nums">{{ $money($paymentRequirement['balance'] ?? null) }}</p>
        <dl class="learner-money">
            <div><dt>Total term fees</dt><dd>{{ $money($assessment?->total) }}</dd></div>
            @if ((float) ($paymentRequirement['payment_applied'] ?? 0) > 0)<div><dt>Verified payment</dt><dd>{{ $money($paymentRequirement['payment_applied']) }}</dd></div>@endif
            @if ((float) ($paymentRequirement['coverage_applied'] ?? 0) > 0)<div><dt>Approved fee assistance</dt><dd>{{ $money($paymentRequirement['coverage_applied']) }}</dd></div>@endif
        </dl>
        @if (! $confirmed)<p class="student-card__meta">No payment action is needed while your classes are being prepared.</p>@endif
        @if ($assessment)
            @php
                $lineCount = $assessment->lines->count();
            @endphp
            <x-supporting-details
                data-enrollment-fee-details
                inset
                icon="heroicon-o-receipt-percent"
                summary="Fee breakdown"
                :badge="$lineCount.' '.\Illuminate\Support\Str::plural('item', $lineCount)"
            >
                <dl class="learner-money">@foreach ($assessment->lines as $line)<div wire:key="assessment-line-{{ $line->id }}"><dt>{{ $line->description_snapshot }}</dt><dd>{{ $money($line->amount) }}</dd></div>@endforeach</dl>
            </x-supporting-details>
        @endif
    </div>
    @if ($isStudent)
        <div class="student-card__footer">
            <div class="student-card__actions">
                <x-filament::button tag="a" size="sm" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>
            </div>
        </div>
    @endif
</aside>
