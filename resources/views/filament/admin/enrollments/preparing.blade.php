@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')
    @if ($case->admissionApplication?->application_path === \App\Models\AdmissionApplication::PathTransferee && $evaluation === null)
        <section class="registrar-evaluation-card tala-task-surface" aria-labelledby="evaluation-heading">
            <div class="registrar-evaluation-card__main">
                <div class="registrar-evaluation-card__lead">
                    <span class="registrar-evaluation-card__icon" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-academic-cap" />
                    </span>
                    <div class="registrar-evaluation-card__copy">
                        <span class="registrar-evaluation-card__eyebrow">Step 1 of 2</span>
                        <h2 id="evaluation-heading">Record transfer credit evaluation</h2>
                        <p>Use the school’s approved result before selecting subjects. Record a no-credit result when applicable.</p>
                    </div>
                </div>
                <div class="registrar-evaluation-card__cta">
                    {{ $this->getAction('recordAcademicEvaluation', isMounting: false) }}
                </div>
            </div>
            <div class="registrar-evaluation-card__next">
                <x-filament::icon icon="heroicon-o-lock-closed" class="registrar-evaluation-card__next-icon" aria-hidden="true" />
                <div class="registrar-evaluation-card__next-copy">
                    <h3 class="registrar-evaluation-card__next-title">Next: choose subjects</h3>
                    <p class="registrar-evaluation-card__next-desc">Subject selection becomes available after the evaluation is recorded.</p>
                </div>
            </div>
        </section>
    @else
    @php
        $irregularRequest = \App\Models\IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->first();
        $irregularReview ??= $case->studentProfile !== null
            ? app(\App\Actions\Academics\IrregularStudentReasons::class)->forStudent($case->studentProfile, $case->term)
            : null;
    @endphp
    @if ($irregularRequest !== null)
        <section class="registrar-irregular-request tala-task-surface" aria-labelledby="irregular-request-heading">
            <h2 id="irregular-request-heading">Irregular application · {{ \App\Models\IrregularEnrollmentRequest::stateLabels()[$irregularRequest->state] ?? $irregularRequest->state }}</h2>
            <p class="registrar-case-meta">Submitted {{ $irregularRequest->submitted_at?->timezone(config('app.display_timezone'))->format('M j, Y g:i A') }} · {{ count($irregularRequest->sectionIds()) }} {{ str('class')->plural(count($irregularRequest->sectionIds())) }} · {{ rtrim(rtrim((string) $irregularRequest->selected_units, '0'), '.') }} units</p>
            <x-irregular-reasons :review="['is_irregular' => true, 'kept_regular' => false, 'decision_reason' => null, 'status_label' => 'Irregular'.(($irregularRequest->reasons[0]['label'] ?? null) ? ' – '.$irregularRequest->reasons[0]['label'] : ''), 'reasons' => $irregularRequest->reasons ?? []]" />
            @if (filled($irregularRequest->student_remarks))<p><strong>Student remarks:</strong> {{ $irregularRequest->student_remarks }}</p>@endif
            @if (($irregularRequest->supporting_documents ?? []) !== [])<p><strong>Supporting documents:</strong> {{ count($irregularRequest->supporting_documents) }} attached</p>{{ $this->getAction('downloadIrregularDocuments', isMounting: false) }}@endif
            @if ($irregularRequest->state === \App\Models\IrregularEnrollmentRequest::StateReturned)<p><strong>Returned:</strong> {{ $irregularRequest->return_reason }}</p>@endif
            @if ($irregularRequest->state === \App\Models\IrregularEnrollmentRequest::StateSubmitted)
                <p>The requested classes are shown below. <strong>Approve subjects</strong> accepts the application; <strong>Adjust</strong> lets you change it first.</p>
                <div class="registrar-case-task-actions">{{ $this->getAction('returnIrregularRequest', isMounting: false) }}</div>
            @endif
        </section>
    @elseif (($irregularReview['is_irregular'] ?? false) === true)
        <section class="registrar-irregular-request tala-task-surface" aria-labelledby="irregular-status-heading">
            <h2 id="irregular-status-heading">Irregular status</h2>
            <x-irregular-reasons :review="$irregularReview" />
        </section>
    @endif
    @php $regularBlocker = $this->regularPreparationBlocker(); @endphp
    @if ($regularBlocker !== null)
        @include('filament.admin.enrollments.auto-preparation')
    @elseif (($suggestion = $this->advisedSuggestion()) !== null)
        @php
            $formatUnits = fn (?float $units): string => $units === null ? '' : rtrim(rtrim(number_format($units, 2, '.', ''), '0'), '.');
            $fromRequest = $suggestion['source'] === \App\Actions\Enrollment\AdvisedSubjectSuggestion::SourceRequest;
            $hasPicks = $suggestion['picked'] !== [];
            $classDetails = app(\App\Actions\Enrollment\RegistrationClassChoices::class)->sectionDescriptions($case);
        @endphp
        <section class="registrar-suggested-card tala-task-surface" aria-labelledby="suggested-subjects-heading">
            <div class="registrar-suggested-card__head">
                <span class="registrar-suggested-card__icon {{ $hasPicks ? '' : 'is-warning' }}" aria-hidden="true">
                    <x-filament::icon :icon="$hasPicks ? 'heroicon-o-clipboard-document-check' : 'heroicon-o-exclamation-triangle'" />
                </span>
                <div class="registrar-suggested-card__copy">
                    <h2 id="suggested-subjects-heading">{{ $fromRequest ? 'Requested subjects' : ($hasPicks ? 'Suggested subjects' : 'No subjects could be suggested') }}</h2>
                    <p>{{ $fromRequest
                        ? 'The classes the student asked for in their irregular application.'
                        : ($hasPicks
                            ? 'Remaining subjects this student can take now: not credited or passed, prerequisites met, offered this term, no schedule clash and within the normal load. Lower years come first.'
                            : 'None of the remaining subjects can be taken as offered. The reasons are listed below; choose subjects to advise an alternative.') }}</p>
                </div>
            </div>
            @if ($hasPicks)
                <div class="tala-metric-bar tala-metric-bar--flush">
                    <dl class="tala-metric-bar__grid tala-metric-bar__grid--divided {{ $suggestion['position_label'] ? 'tala-metric-bar__grid--3' : 'registrar-suggested-metrics--2' }}">
                        <div class="tala-metric-bar__cell">
                            <dt class="tala-metric-bar__label">Subjects</dt>
                            <dd class="tala-metric-bar__value">{{ count($suggestion['picked']) }}</dd>
                        </div>
                        <div class="tala-metric-bar__cell">
                            <dt class="tala-metric-bar__label">Units</dt>
                            <dd class="tala-metric-bar__value">
                                {{ $formatUnits($suggestion['selected_units']) }}@if ($suggestion['normal_units'] !== null)<span class="registrar-suggested-metric-sub"> of {{ $formatUnits($suggestion['normal_units']) }}</span>@endif
                            </dd>
                        </div>
                        @if ($suggestion['position_label'])
                            <div class="tala-metric-bar__cell">
                                <dt class="tala-metric-bar__label">Normal load from</dt>
                                <dd class="tala-metric-bar__value registrar-suggested-metric-label">{{ $suggestion['position_label'] }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>
                <div class="registrar-suggested-card__body">
                    <div class="tala-data-table-scroll registrar-suggested-table-wrap" role="region" aria-label="Suggested subjects and classes" tabindex="0">
                        <table class="tala-data-table registrar-suggested-table">
                            <caption class="sr-only">Suggested subjects and classes</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Subject</th>
                                    <th scope="col">Class</th>
                                    <th scope="col">Schedule &amp; location</th>
                                    <th scope="col" class="is-end">Seats</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($suggestion['picked'] as $row)
                                    @php
                                        $detail = (string) ($classDetails[$row['section_id']] ?? '');
                                        $segments = array_values(array_filter(array_map('trim', explode(' · ', $detail))));
                                        // Format from sectionDescriptions(): "{units} units · {schedule} · {location} · {seats} left"
                                        $seatsText = count($segments) >= 2 ? array_pop($segments) : null;
                                        if (isset($segments[0]) && str_ends_with(strtolower($segments[0]), 'units')) {
                                            array_shift($segments);
                                        }
                                        $scheduleText = $segments[0] ?? 'Externally arranged';
                                        $locationText = count($segments) > 1 ? implode(' · ', array_slice($segments, 1)) : null;
                                        $unitCount = $formatUnits($row['units']);
                                    @endphp
                                    <tr>
                                        <th scope="row">
                                            <div class="registrar-suggested-subject-cell">
                                                <span class="registrar-suggested-subject-code">{{ $row['code'] }}</span>
                                                <span class="registrar-suggested-subject-units tala-tabular-nums">{{ $unitCount }} {{ (float) $row['units'] === 1.0 ? 'unit' : 'units' }}</span>
                                            </div>
                                            <p class="registrar-suggested-subject-title">{{ $row['title'] }}</p>
                                        </th>
                                        <td class="registrar-suggested-class-cell">{{ $row['class'] }}</td>
                                        <td>
                                            <div class="registrar-suggested-schedule-cell">
                                                <span>{{ $scheduleText }}</span>
                                                @if (filled($locationText))
                                                    <span class="registrar-suggested-location {{ strtolower($locationText) === 'online' ? 'is-online' : '' }}">{{ $locationText }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="is-end registrar-suggested-seats-cell tala-tabular-nums">{{ $seatsText ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
            @if ($suggestion['left_out'] !== [])
                <div class="registrar-suggested-card__left-out">
                    <x-supporting-details
                        inset
                        icon="heroicon-o-funnel"
                        summary="Not included"
                        :badge="count($suggestion['left_out']).' '.\Illuminate\Support\Str::plural('subject', count($suggestion['left_out']))"
                        :open="! $hasPicks"
                    >
                        <div class="registrar-suggested-reasons">
                            @foreach (collect($suggestion['left_out'])->groupBy('reason') as $reason => $rows)
                                <section class="registrar-suggested-reason-block" aria-label="{{ $reason }}">
                                    <div class="registrar-suggested-reason-head">
                                        <h3>{{ $reason }}</h3>
                                        <span class="tala-tabular-nums">{{ $rows->count() }}</span>
                                    </div>
                                    <ul class="registrar-suggested-chips">
                                        @foreach ($rows as $row)
                                            <li class="registrar-suggested-chip"><strong>{{ $row['code'] }}</strong> {{ $row['title'] }}</li>
                                        @endforeach
                                    </ul>
                                </section>
                            @endforeach
                        </div>
                    </x-supporting-details>
                </div>
            @endif
            <div class="registrar-suggested-card__footer">
                <p class="registrar-suggested-card__note">{{ $hasPicks ? 'Nothing is reserved until you approve. Accounting then records the assessment, and the subjects go to the student automatically.' : 'No subjects selected yet.' }}</p>
                <div class="registrar-suggested-card__actions">
                    {{ $this->getAction('prepareProposal', isMounting: false) }}
                    {{ $this->getAction('approveSuggestedSubjects', isMounting: false) }}
                </div>
            </div>
        </section>
    @else
    <section class="registrar-case-preparation tala-task-surface" aria-labelledby="preparation-heading">
        <div><h2 id="preparation-heading">Prepare subjects</h2><p>{{ $case->selection_basis === \App\Models\Enrollment::SelectionIndividuallyAdvised ? 'This enrollment needs an individually advised subject selection.' : 'Prepare the complete curriculum subjects and classes for this enrollment.' }}</p></div>
        {{ $this->getAction('prepareProposal', isMounting: false) }}
    </section>
    <p class="registrar-case-meta">No subjects selected. Saving a selection prepares a draft for review.</p>
    @endif
    @endif
</div>
