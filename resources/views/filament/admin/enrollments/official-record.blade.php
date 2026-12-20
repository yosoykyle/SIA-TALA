@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
@php
    $certificateAvailable = $case->currentCorVersion !== null;
    $isAutoFinalized = ($provenance['is_automatic'] ?? ($case->finalization_mode === \App\Models\Enrollment::FinalizationModeAutomatic));
    $enrolledDateText = $case->officially_enrolled_at
        ? ($isAutoFinalized ? 'Officially enrolled automatically on ' : 'Enrolled on ').$case->officially_enrolled_at->timezone(config('app.display_timezone'))->format('M j, Y').'.'
        : 'Enrollment date not recorded.';
    $corReference = filled($provenance['cor_reference'] ?? null) ? (string) $provenance['cor_reference'] : null;
    $loadApprovedBy = $isAutoFinalized && filled($provenance['load_approved_by'] ?? null) ? (string) $provenance['load_approved_by'] : null;
    $feeClearedBy = $isAutoFinalized && filled($provenance['fee_cleared_by'] ?? null) ? (string) $provenance['fee_cleared_by'] : null;
    $finalizedBy = ! $isAutoFinalized && filled($provenance['finalized_by'] ?? null) ? (string) $provenance['finalized_by'] : null;
@endphp
<div class="registrar-case tala-enrollment-record">
    @include('filament.admin.enrollments.record-header')
    <section class="tala-enrollment-ledger tala-task-surface" aria-labelledby="subjects-heading">
        <header class="tala-enrollment-ledger-heading tala-enrollment-ledger-heading--official">
            <div class="tala-enrollment-ledger-top">
                <div class="tala-enrollment-ledger-title">
                    <h2 id="subjects-heading">{{ $subjects->count() }} registered {{ \Illuminate\Support\Str::plural('subject', $subjects->count()) }} · {{ (float) $subjects->sum('units_snapshot') }} units</h2>
                    @if ($isAutoFinalized)
                        <x-filament::badge color="info" icon="heroicon-o-bolt">Auto-finalized</x-filament::badge>
                    @endif
                </div>
                @if ($certificateAvailable)
                    <div class="tala-enrollment-ledger-actions">
                        <x-filament::button icon="heroicon-o-document-text" tag="a" :href="route('cor.print', $case)" target="_blank" rel="noopener">View registration certificate</x-filament::button>
                        {{ ($this->getAction('prepareAdjustmentProposal', isMounting: false)->label('Add a subject')->color('primary')->outlined())(['change_type' => 'Add']) }}
                    </div>
                @endif
            </div>
            <dl class="tala-enrollment-ledger-meta" aria-label="Enrollment record details">
                <div class="tala-enrollment-ledger-meta__item tala-enrollment-ledger-meta__item--primary">
                    <dt>Enrolled</dt>
                    <dd>{{ $enrolledDateText }}</dd>
                </div>
                @if ($corReference !== null)
                    <div class="tala-enrollment-ledger-meta__item">
                        <dt>Certificate</dt>
                        <dd class="tabular-nums">{{ $corReference }}</dd>
                    </div>
                @endif
                @if ($loadApprovedBy !== null)
                    <div class="tala-enrollment-ledger-meta__item">
                        <dt>Load approved</dt>
                        <dd>{{ $loadApprovedBy }} <span>Registrar</span></dd>
                    </div>
                @endif
                @if ($feeClearedBy !== null)
                    <div class="tala-enrollment-ledger-meta__item">
                        <dt>Fee cleared</dt>
                        <dd>{{ $feeClearedBy }} <span>Accounting</span></dd>
                    </div>
                @endif
                @if ($finalizedBy !== null)
                    <div class="tala-enrollment-ledger-meta__item">
                        <dt>Finalized by</dt>
                        <dd>{{ $finalizedBy }} <span>Registrar</span></dd>
                    </div>
                @endif
            </dl>
        </header>
        @if (! $certificateAvailable)
            <div class="tala-enrollment-source-notice" role="note">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                <div><h3>Registration certificate source unavailable</h3><p>Registrar and the system administrator must review the recorded source. Earlier copies appear in History when available.</p></div>
            </div>
        @endif
        @if ($subjects->isNotEmpty())
            <div class="tala-enrollment-subjects registrar-case-current-subjects">
                <table class="registrar-subject-table" role="table">
                    <caption class="sr-only">Current official subjects</caption>
                    <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">Subject</th><th scope="col" role="columnheader">Class reference</th><th scope="col" role="columnheader">Units</th>@if ($certificateAvailable)<th scope="col" role="columnheader"><span class="sr-only">Actions</span></th>@endif</tr></thead>
                    <tbody role="rowgroup">
                        @foreach ($subjects as $subject)
                            @php($specification = $subject->termOffering?->curriculumEntry?->courseSpecification)
                            <tr wire:key="official-subject-{{ $subject->id }}" role="row">
                                <th scope="row" role="rowheader">{{ $subject->proposalItem?->course_title_snapshot ?? $specification?->title ?? 'Subject title unavailable' }}<span>{{ $subject->proposalItem?->course_code_snapshot ?? $specification?->course?->code ?? 'Code unavailable' }}</span></th>
                                <td role="cell"><span class="registrar-subject-mobile-label">Class reference</span>{{ $subject->section?->displayReference() ?? 'Class unavailable' }}</td>
                                <td role="cell"><span class="registrar-subject-mobile-label">Units</span>{{ (float) $subject->units_snapshot }}</td>
                                @if ($certificateAvailable)
                                    <td class="registrar-subject-actions" role="cell">
                                        <div class="tala-enrollment-row-actions">
                                            {{ ($this->getAction('prepareAdjustmentProposal', isMounting: false)->label('Change class')->button()->outlined()->color('primary')->icon('heroicon-o-arrows-right-left')->size('sm'))(['change_type' => 'Replace', 'current_course_enrollment_id' => $subject->id]) }}
                                            {{ ($this->getAction('dropCourse', isMounting: false)->label('Drop subject')->button()->outlined()->color('danger')->size('sm'))(['course_enrollment_id' => $subject->id]) }}
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <x-servitech-empty-state
                illustrated
                class="tala-enrollment-empty"
                heading="No active subjects"
                description="No active subjects remain in this enrollment. Review History for recorded changes."
                heading-tag="h3"
            />
        @endif
        @foreach ($subjects->filter(fn ($subject) => ($subject->proposalItem?->scheduling_treatment_snapshot ?? $subject->termOffering?->curriculumEntry?->courseSpecification?->scheduling_treatment) === \App\Models\CourseSpecification::SchedulingExternallyArranged) as $subject)
            <p class="tala-enrollment-ledger-note">{{ $subject->proposalItem?->course_code_snapshot ?? $subject->termOffering?->curriculumEntry?->courseSpecification?->course?->code }} is externally arranged and has no recurring meeting.</p>
        @endforeach
    </section>
    <section class="tala-enrollment-schedule tala-task-surface" aria-labelledby="schedule-heading">
        <header><x-filament::icon icon="heroicon-o-calendar-days" /><h2 id="schedule-heading">Schedule</h2></header>
        @if ($schedule && $schedule['meetings'] !== [])
            <x-enrollment-schedule :presentation="$schedule" :source-key="'registrar-official-'.$case->id" />
        @else
            <p class="registrar-case-meta">{{ $schedule === null ? 'No published timetable is available for this term.' : 'No recurring meetings are recorded for these subjects.' }}</p>
        @endif
    </section>
</div>
