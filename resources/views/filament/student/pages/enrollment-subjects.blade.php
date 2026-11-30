@php
    $subjectsHeading = $subjectsHeading ?? 'Proposed subjects';
    $showsSubjectDetail = $isStudent ?? false;
    $isEmbedded = (bool) ($embed ?? false);
@endphp
<section id="enrollment-subjects" @class(['student-enrollment-subjects', 'tala-task-surface student-card--two-tone' => ! $isEmbedded]) aria-labelledby="proposed-subjects-heading">
    <div @class(['student-card__body' => ! $isEmbedded])>
        <div class="student-registration-subjects-heading">
            <div class="student-subjects-header-row">
                <h2 @class(['student-record-heading' => ! $isEmbedded]) id="proposed-subjects-heading">{{ $subjectsHeading }}</h2>
                @if (($showSummary ?? true) || ! $showsSubjectDetail)
                    <p class="student-subjects-summary tala-tabular-nums">{{ $proposal->items->count() }} {{ $proposal->items->count() === 1 ? 'subject' : 'subjects' }} · {{ (float) $proposal->items->sum('units_snapshot') }} units</p>
                @endif
            </div>
            @if ($preparing)<p class="student-registration-purpose">Subjects may change before your enrollment is ready to confirm.</p>@endif
        </div>
        {{-- #110 item 7 (owner decision Nov 27, 2026): Applicants keep the enrollment steps here; the subject breakdown appears in the Student account after enrollment. --}}
        @if (! $showsSubjectDetail)
            <p class="student-card__meta">Your subject and class list will appear in your Student account after you are officially enrolled.</p>
        @elseif (isset($enrollment) && $enrollment)
            <x-enrollment-proposal-explanation :enrollment="$enrollment" :proposal="$proposal" audience="student" />
        @endif
        @if ($showsSubjectDetail && $proposal->items->isEmpty())
            <p class="student-card__meta">Your subjects are not available yet. Check again after the Registrar updates your enrollment.</p>
        @endif
    </div>
    @if ($showsSubjectDetail && $proposal->items->isNotEmpty())
        <div @class(['student-card__table-flush' => ! $isEmbedded, 'tala-data-table-scroll student-academic-table-wrap'])>
            <table class="tala-data-table student-academic-table">
                <thead><tr><th scope="col">Subject</th><th scope="col">Section / Modality</th><th scope="col">Units</th></tr></thead>
                <tbody>
                    @foreach ($proposal->items as $item)
                        @php
                            $modalityCode = $item->section?->delivery_mode
                                ?: $item->termOffering?->modality
                                ?: collect($item->meeting_snapshot ?? [])->pluck('modality')->filter()->first();
                            $modalityLabel = match (strtoupper(str_replace([' ', '-'], '_', trim((string) $modalityCode)))) {
                                'FACE_TO_FACE' => 'Face-to-face',
                                'ONLINE' => 'Online',
                                'HYBRID' => 'Hybrid',
                                '' => null,
                                default => str((string) $modalityCode)->replace('_', ' ')->headline()->toString(),
                            };
                            $sectionCode = $item->section?->code;
                        @endphp
                        <tr wire:key="proposed-subject-{{ $item->id }}">
                            <th scope="row">
                                {{ $item->course_title_snapshot }}
                                <span class="student-academic-secondary">
                                    {{ $item->course_code_snapshot }}
                                    @if ($item->scheduling_treatment_snapshot === \App\Models\CourseSpecification::SchedulingExternallyArranged)
                                        · Externally arranged; no recurring meeting
                                    @endif
                                </span>
                            </th>
                            <td>
                                @if ($modalityLabel)
                                    <span>{{ $modalityLabel }}</span>
                                @endif
                                @if (filled($sectionCode))
                                    <span @class(['student-academic-secondary' => $modalityLabel !== null])>Sec. {{ $sectionCode }}</span>
                                @elseif ($modalityLabel === null)
                                    Not arranged
                                @endif
                            </td>
                            <td class="student-academic-number tala-tabular-nums">{{ (float) $item->units_snapshot }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
