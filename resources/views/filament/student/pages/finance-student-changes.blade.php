@if (($studentChangeReviewStatus['pending'] ?? 0) > 0 || ($studentChangeReviewStatus['reviewed'] ?? 0) > 0)
    @php
        $hasPendingChangeReview = ($studentChangeReviewStatus['pending'] ?? 0) > 0;
        $changeReviewHeading = $hasPendingChangeReview
            ? 'Accounting is reviewing a student change'
            : 'Accounting review recorded';
        $changeReviewDescription = $hasPendingChangeReview
            ? 'An applied change to your school record needs an account review. Review status is separate from your recorded fees and payment clearance; contact the Registrar about the academic change.'
            : 'Accounting has recorded the account review for your applied school record changes. Review status is separate from your recorded fees and payment clearance.';
        $changeReviewScope = isset($studentChangeReviewTerm)
            ? $studentChangeReviewTerm.' · Your term account is not ready yet. Contact Accounting to prepare your fee schedule.'
            : null;
    @endphp
    <x-servitech-task-state
        class="student-finance-change-notice"
        :heading="$changeReviewHeading"
        :description="$changeReviewDescription"
        :scope="$changeReviewScope"
        office="Accounting Office"
        :attention="$hasPendingChangeReview"
        aria-labelledby="finance-student-changes-heading-{{ $studentChangeReviewId ?? 'current' }}"
    />
@endif
