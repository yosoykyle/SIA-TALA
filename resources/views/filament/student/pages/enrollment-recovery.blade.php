@php
    $expiredReservation = $proposal?->items->contains(fn ($item): bool => $item->reservation?->deadline?->isPast() ?? false) ?? false;
@endphp
<div class="student-registration learner-status-page">
    <section id="enrollment-status-card" class="student-enrollment-status-card tala-task-surface student-card--two-tone" aria-labelledby="recovery-heading" role="status">
        <div class="student-card__body">
            <div class="student-card__header">
                <h2 id="recovery-heading">The Registrar needs to review your classes</h2>
                <x-filament::badge color="warning" size="sm">Not official yet</x-filament::badge>
            </div>
            <p class="student-card__meta">{{ $expiredReservation ? 'This enrollment is not official yet. Your temporary seat reservation expired.' : 'This enrollment is not official yet. The Registrar needs to confirm an available class placement.' }}</p>
            <h3 class="student-card__subheading">What happens next</h3>
            <p>Contact the Registrar to review available classes. Former seats are not guaranteed. If your subjects change, you will review and confirm them again.</p>
        </div>
        <div class="student-card__footer">
            <div class="student-card__actions">
                <x-filament::button wire:click="$refresh" color="gray" outlined icon="heroicon-o-arrow-path">Refresh enrollment</x-filament::button>
                @if ($isStudent)<x-filament::button tag="a" size="sm" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>@endif
            </div>
        </div>
    </section>
    <x-supporting-details
        prominent
        icon="heroicon-o-shield-check"
        summary="Your records stay on file"
    >
        <p class="student-card__meta">Subjects were confirmed for the earlier proposal. Recorded payments and coverage remain on your account.</p>
        <p class="student-card__meta">The Registrar checks current placement before official enrollment. No Certificate of Registration has been issued.</p>
    </x-supporting-details>
    @if ($proposal && $proposal->items->isNotEmpty())
        @php
            $recoveryItemCount = $proposal->items->count();
        @endphp
        <x-supporting-details
            prominent
            icon="heroicon-o-book-open"
            summary="Previously proposed subjects and schedule"
            :badge="$recoveryItemCount.' '.\Illuminate\Support\Str::plural('subject', $recoveryItemCount)"
        >
            <p class="student-card__meta">This earlier proposal is shown for reference; it does not reserve a current seat.</p>
            @include('filament.student.pages.enrollment-subjects', ['preparing' => false, 'embed' => true])
            @if ($isStudent && $schedulePresentation && $schedulePresentation['meetings'] !== [])
                <x-enrollment-schedule :presentation="$schedulePresentation" :source-key="'proposal-'.$proposal->id" />
            @endif
        </x-supporting-details>
    @endif
    <x-enrollment-email-retry :action="$this->resendRegistrationEmailAction" />
</div>
