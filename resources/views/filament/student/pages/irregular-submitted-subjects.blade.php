@php
    $formatUnits = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    $totalUnits = $irregularRequest?->selected_units !== null
        ? (float) $irregularRequest->selected_units
        : collect($submittedSections)->sum('units');
    $unitsLabel = $formatUnits($totalUnits);
    $subjectCount = count($submittedSections);
    $submittedAtLabel = $irregularRequest?->submitted_at?->timezone(config('app.display_timezone'))->format('M j, Y · g:i A');
@endphp
<section id="enrollment-subjects" class="student-enrollment-subjects tala-task-surface student-card--two-tone" aria-labelledby="submitted-subjects-heading">
    <div class="student-card__body">
        <div class="student-registration-subjects-heading">
            <div class="student-subjects-header-row">
                <h2 class="student-record-heading" id="submitted-subjects-heading">Your submitted subjects ({{ $unitsLabel }} units)</h2>
                <p class="student-subjects-summary tala-tabular-nums">{{ $subjectCount }} {{ $subjectCount === 1 ? 'subject' : 'subjects' }} · {{ $unitsLabel }} units</p>
            </div>
            <p class="student-registration-purpose">
                @if ($submittedAtLabel)
                    Submitted {{ $submittedAtLabel }}.
                @endif
                The Registrar is reviewing your requested classes, checking seat availability, and preparing your official load and fee assessment. You will be able to confirm your subjects here once the Registrar finishes preparing them.
            </p>
            @if (filled($irregularRequest?->student_remarks))
                <p class="student-card__meta"><strong>Your remarks:</strong> {{ $irregularRequest->student_remarks }}</p>
            @endif
        </div>
    </div>
    @if ($submittedSections !== [])
        <div class="student-card__table-flush tala-data-table-scroll student-academic-table-wrap">
            <table class="tala-data-table student-academic-table">
                <thead>
                    <tr>
                        <th scope="col">Subject</th>
                        <th scope="col">Section &amp; schedule</th>
                        <th scope="col">Units</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($submittedSections as $item)
                        <tr wire:key="submitted-irregular-subject-{{ $item['id'] }}">
                            <th scope="row">
                                {{ $item['title'] }}
                                <span class="student-academic-secondary">{{ $item['code'] }}</span>
                            </th>
                            <td>
                                <span>Sec. {{ $item['section_code'] }}</span>
                                @if (filled($item['description']))
                                    <span class="student-academic-secondary">{{ $item['description'] }}</span>
                                @endif
                            </td>
                            <td class="student-academic-number tala-tabular-nums">{{ $formatUnits((float) $item['units']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
