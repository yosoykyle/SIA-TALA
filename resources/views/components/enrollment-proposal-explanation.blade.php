@props([
    'enrollment',
    'proposal' => null,
    'audience' => \App\Actions\Enrollment\EnrollmentProposalExplanationProjection::AudienceStudent,
    'compact' => false,
])
@php
    $explanation = app(\App\Actions\Enrollment\EnrollmentProposalExplanationProjection::class)
        ->forEnrollment($enrollment, $proposal, $audience);
@endphp
<x-supporting-details
    inset
    icon="heroicon-o-information-circle"
    :summary="$explanation['heading']"
    :badge="$explanation['basis_label']"
    :badge-color="$explanation['selection_basis'] === \App\Models\Enrollment::SelectionIndividuallyAdvised ? 'warning' : 'gray'"
    {{ $attributes->class(['tala-proposal-explanation']) }}
>
    <div class="space-y-2 text-sm text-[var(--tala-muted)]">
        <p class="m-0">{{ $explanation['summary'] }}</p>
        @if ($explanation['curriculum_label'] || $explanation['unit_load_label'] || $explanation['transfer_credit_summary'] || $explanation['academic_note'])
            <dl class="m-0 grid gap-1.5 text-xs leading-relaxed">
                @if ($explanation['curriculum_label'])
                    <div class="flex flex-wrap gap-x-2">
                        <dt class="font-semibold text-[var(--tala-text)]">Curriculum:</dt>
                        <dd class="m-0">
                            {{ $explanation['curriculum_label'] }}@if ($explanation['curriculum_note']) · {{ $explanation['curriculum_note'] }}@endif
                        </dd>
                    </div>
                @endif
                @if ($explanation['unit_load_label'])
                    <div class="flex flex-wrap gap-x-2">
                        <dt class="font-semibold text-[var(--tala-text)]">Curriculum position &amp; load:</dt>
                        <dd class="m-0">
                            {{ $explanation['unit_load_label'] }}@if ($explanation['overload_note']) · {{ $explanation['overload_note'] }}@endif
                        </dd>
                    </div>
                @endif
                @if ($explanation['transfer_credit_summary'])
                    <div class="flex flex-wrap gap-x-2">
                        <dt class="font-semibold text-[var(--tala-text)]">Transfer credit evaluation:</dt>
                        <dd class="m-0">
                            {{ $explanation['transfer_credit_summary'] }}@if ($explanation['transfer_credit_authority']) · Ref: {{ $explanation['transfer_credit_authority'] }}@endif
                        </dd>
                    </div>
                @endif
                @if ($explanation['academic_note'])
                    <div class="flex flex-wrap gap-x-2">
                        <dt class="font-semibold text-[var(--tala-text)]">Academic basis:</dt>
                        <dd class="m-0">
                            {{ $explanation['academic_note'] }}@if ($audience === \App\Actions\Enrollment\EnrollmentProposalExplanationProjection::AudienceRegistrar && $explanation['academic_source']) ({{ $explanation['academic_source'] }})@endif
                        </dd>
                    </div>
                @endif
            </dl>
        @endif
        @if ($explanation['evaluation_url'] && $explanation['evaluation_label'])
            <div class="pt-1">
                <x-filament::link :href="$explanation['evaluation_url']" :icon="$audience === \App\Actions\Enrollment\EnrollmentProposalExplanationProjection::AudienceRegistrar ? 'heroicon-o-academic-cap' : 'heroicon-o-map'">
                    {{ $explanation['evaluation_label'] }}
                </x-filament::link>
            </div>
        @endif
    </div>
</x-supporting-details>
