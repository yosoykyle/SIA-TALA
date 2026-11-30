@if ($this->cancelRegistrationAction->isVisible())
    <section class="student-enrollment-cancel-card tala-task-surface student-card--two-tone" aria-labelledby="cancel-enrollment-heading">
        <div class="student-card__body">
            <h2 id="cancel-enrollment-heading">Need to cancel this enrollment?</h2>
            <p class="student-card__meta">Cancelling releases your temporary seat reservations. Recorded payments and account history remain on file.</p>
        </div>
        <div class="student-card__footer">
            <div class="student-card__actions">
                {{ $this->cancelRegistrationAction }}
            </div>
        </div>
    </section>
@endif

<x-enrollment-email-retry :action="$this->resendRegistrationEmailAction" />
