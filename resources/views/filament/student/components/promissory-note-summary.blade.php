@php
    $studentNumber = $summary['student_number'] ?? 'Not assigned';
    $studentName = $summary['student_name'] ?? 'Student';
    $yearAndProgram = $summary['year_and_program'] ?? 'Not assigned';
    $priorTermLabel = $summary['prior_term_label'] ?? 'Prior Term';
    $exactBalance = $summary['exact_balance'] ?? 'PHP 0.00';
@endphp
<div class="rounded-xl border border-[var(--tala-edge)] bg-[var(--tala-surface-sunken)] p-4">
    <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
        <div>
            <dt class="text-xs font-medium text-[var(--tala-muted)]">Student ID</dt>
            <dd class="mt-0.5 text-sm font-semibold text-[var(--tala-text)] tala-tabular-nums">{{ $studentNumber }}</dd>
        </div>
        <div>
            <dt class="text-xs font-medium text-[var(--tala-muted)]">Student name</dt>
            <dd class="mt-0.5 text-sm font-semibold text-[var(--tala-text)]">{{ $studentName }}</dd>
        </div>
        <div>
            <dt class="text-xs font-medium text-[var(--tala-muted)]">Year and program</dt>
            <dd class="mt-0.5 text-sm font-semibold text-[var(--tala-text)]">{{ $yearAndProgram }}</dd>
        </div>
        <div>
            <dt class="text-xs font-medium text-[var(--tala-muted)]">Prior unpaid balance ({{ $priorTermLabel }})</dt>
            <dd class="mt-0.5 text-sm font-bold text-[var(--tala-status-danger-fg)] tala-tabular-nums">{{ $exactBalance }}</dd>
        </div>
    </dl>
</div>
