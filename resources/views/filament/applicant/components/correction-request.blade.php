@php
    $tz = config('app.display_timezone');
    $dueText = 'Resubmit by '.$activeCorrection->due_at->timezone($tz)->format('F j, Y, g:i A').'.'.($activeCorrection->isOverdue() ? ' You can still resubmit.' : '');
    $description = 'Update the marked items, then review and resubmit.'
        .($activeCorrection->changesStudentType() ? ' Requested Student type: '.\App\Models\AdmissionCycle::studentTypeLabel($activeCorrection->target_application_path).'. Your changes are submitted together at the final step.' : '');
@endphp
<x-servitech-task-state
    :heading="$activeCorrection->isOverdue() ? 'Corrections are still open' : 'Corrections requested'"
    :description="$description"
    icon="heroicon-o-exclamation-triangle"
    attention
    eyebrow=""
    badge="Action needed"
    badge-color="warning"
    note-label="Registrar's instructions"
    :note="$activeCorrection->applicant_instruction"
>
    <x-slot:details>
        <p class="student-tile-meta tabular-nums">{{ $dueText }}</p>
        @if ($correctionSteps ?? [])
            <ul class="servitech-task-state__list" aria-label="Requested corrections">
                @foreach ($correctionSteps as $scope)
                    <li><strong>{{ $scope['label'] }}:</strong> {{ implode(', ', $scope['items']) }}</li>
                @endforeach
            </ul>
        @elseif ($activeCorrection->items->isNotEmpty())
            <ul class="servitech-task-state__list" aria-label="Requested corrections">
                @foreach ($activeCorrection->items as $item)
                    <li>{{ $item->scope_type === \App\Models\ApplicationCorrectionItem::ScopeEvidence
                        ? ($item->admissionRequirement?->label ?? 'Requested copy')
                        : (\App\Models\ApplicationCorrectionItem::fieldOptions()[$item->scope_key] ?? str($item->scope_key)->headline()) }}</li>
                @endforeach
            </ul>
        @endif
    </x-slot:details>
</x-servitech-task-state>
