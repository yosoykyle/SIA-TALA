@if ($this->cancelRegistrationAction->isVisible())
    <x-supporting-details summary="Need to cancel this enrollment?" description="Cancelling releases your temporary seat reservations. Recorded payments and account history remain on file.">
        <div class="student-card__actions">
            {{ $this->cancelRegistrationAction }}
        </div>
    </x-supporting-details>
@endif

<x-enrollment-email-retry :action="$this->resendRegistrationEmailAction" />
