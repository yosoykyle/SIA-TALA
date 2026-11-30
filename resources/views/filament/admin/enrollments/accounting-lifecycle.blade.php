@assets<link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">@endassets
<section id="student-changes" class="tala-task-surface accounting-pending-card accounting-workspace-review" aria-labelledby="pending-student-changes-heading" wire:loading.class="opacity-70">
    <header class="accounting-pending-card__header">
        <div>
            <h2 id="pending-student-changes-heading">Review student status changes</h2>
            <p class="accounting-payment-row__meta">Check the approved status change and record Accounting’s review.</p>
        </div>
        @if ($pendingReviews->total() > 0)<x-filament::badge color="warning">{{ $pendingReviews->total() }}</x-filament::badge>@endif
    </header>
    <div class="accounting-pending-card__body">
        @if (! $reviewAccountAvailable)
            <div class="accounting-source-warning" id="accounting-change-blocker" role="status">
                <h3>Term account unavailable</h3>
                <p>This student has no term account yet. Restore the term account with the Registrar before recording a review; no balance is assumed.</p>
            </div>
        @else
            <p class="accounting-payment-row__meta">Record any fee adjustment, approved coverage, or refund in this account first before completing your review.</p>
        @endif
        <div class="accounting-obligations accounting-lifecycle-list">
            @forelse ($pendingReviews as $review)
                @php $source = $review->lifecycleReviewSource; @endphp
                <div class="accounting-lifecycle-row" wire:key="pending-student-change-{{ $review->id }}">
                    <div class="accounting-lifecycle-row__main">
                        <h3>{{ $source ? (\App\Models\StudentLifecycleChange::typeOptions()[$source->type] ?? 'Applied student change') : 'Change source unavailable' }}</h3>
                        @if ($source)
                            <p class="accounting-payment-row__meta">Effective {{ \App\Actions\Finance\AccountingDisplay::date($source->effective_on) }}</p>
                        @else
                            <p id="accounting-change-source-{{ $review->id }}" class="accounting-payment-row__meta">Ask Registrar to restore or investigate this source. The review stays pending.</p>
                        @endif
                    </div>
                    <div class="accounting-action-row">
                        <x-filament::badge color="warning">Review pending</x-filament::badge>
                        @if ($source)
                            @can('view', $source)
                                <x-filament::link :href="\App\Filament\Resources\StudentLifecycleChanges\StudentLifecycleChangeResource::getUrl('index', ['change' => $source->id, 'account' => $case->id, 'queue' => 'student_changes'])">View change</x-filament::link>
                            @endcan
                        @endif
                        @if ($source && $reviewAccountAvailable)
                            @php $reviewAction = ($this->getAction('recordLifecycleReview', isMounting: false))(['review' => $review->id])->button(); @endphp
                            {{ $reviewAction }}
                        @else
                            <x-filament::button disabled color="gray" :aria-describedby="$reviewAccountAvailable ? 'accounting-change-source-'.$review->id : 'accounting-change-blocker'">Record review result</x-filament::button>
                        @endif
                    </div>
                </div>
            @empty
                <x-servitech-empty-state illustrated heading="No student status changes waiting for review" heading-tag="h3" description="Recorded reviews remain in the audit history below." />
            @endforelse
            @if ($pendingReviews->hasPages())<x-record-collection-footer :paginator="$pendingReviews" label="changes" />@endif
        </div>
        <p class="accounting-review-note">Recording a review does not change fees or payment clearance.</p>
    </div>
</section>
