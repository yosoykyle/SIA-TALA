@php
    $student->loadMissing(['program', 'curriculumVersion']);
    $legalName = collect([$student->last_name, $student->first_name, $student->middle_name])->filter()->implode(', ');
    $termHeading = collect([$cog['term_label'], $cog['academic_year_label']])->filter()->implode(' · ');
    $signatoryName = $cog['signatory']['name'] ?? null;
    $signatoryTitle = $cog['signatory']['title'] ?? 'Office of the Registrar';
@endphp
<x-official-output-layout
    :title="$isOfficial ? 'CERTIFICATE OF GRADES' : 'CERTIFICATE OF GRADES (UNOFFICIAL)'"
    :subtitle="$isOfficial ? $termHeading : 'Unofficial student reference copy · '.$termHeading"
    page-orientation="portrait"
    page-margin="12mm"
    :context="$isOfficial ? 'OFFICIAL REGISTRAR COPY' : 'UNOFFICIAL'"
    :generated-at="$asOf->format('F j, Y g:i A')"
    :back-url="$backUrl"
    :back-label="$backLabel"
    :logo-src="asset('images/brand/servitech-crest.webp')"
>
    <section aria-labelledby="cog-student-identity">
        <h2 id="cog-student-identity" class="finance-heading">Student and term details</h2>
        <div class="finance-grid">
            <p><strong>Student number</strong><br>{{ $student->student_number }}</p>
            <p><strong>Legal name</strong><br>{{ $legalName }}</p>
            <p><strong>Program</strong><br>{{ $student->program?->name ?? $student->program?->code ?? 'Not recorded' }}</p>
            <p><strong>Academic year &amp; term</strong><br>{{ $termHeading }}</p>
            <p><strong>Year level standing</strong><br>{{ $cog['year_level_label'] }}</p>
            <p><strong>Section</strong><br>{{ $cog['section_label'] }}</p>
        </div>
        @if (! $isOfficial)
            <p class="official-output-notice">UNOFFICIAL — FOR STUDENT REFERENCE ONLY. This electronic grade slip carries no Registrar certification, signatory, or institutional seal.</p>
        @endif
    </section>

    <section aria-labelledby="cog-grades-table">
        <h2 id="cog-grades-table" class="finance-heading">Released subject grades</h2>
        <div class="official-output-table finance-responsive-table">
            <table>
                <caption class="tala-sr-only">Certificate of Grades for {{ $termHeading }}</caption>
                <thead>
                    <tr>
                        <th scope="col">Course Code</th>
                        <th scope="col">Subject Title</th>
                        <th scope="col">Units</th>
                        <th scope="col">Final Grade</th>
                        <th scope="col">Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($cog['rows'] as $row)
                        <tr>
                            <th scope="row" data-label="Course Code">{{ $row['course_code'] }}</th>
                            <td data-label="Subject Title">{{ $row['course_title'] }}</td>
                            <td data-label="Units">{{ (float) $row['units'] }}</td>
                            <td data-label="Final Grade"><strong>{{ $row['grade'] }}</strong></td>
                            <td data-label="Remarks">{{ $row['remarks'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section aria-labelledby="cog-summary">
        <h2 id="cog-summary" class="finance-heading">Term summary</h2>
        <div class="finance-grid">
            <p><strong>Total units enrolled</strong><br>{{ $cog['total_units'] }}</p>
            <p><strong>Total units earned</strong><br>{{ $cog['earned_units'] }}</p>
            <p>
                <strong>Term GPA</strong><br>
                @if ($cog['term_gpa'] !== null)
                    <strong>{{ $cog['term_gpa'] }}</strong>
                @elseif ($cog['has_open_inc'])
                    Pending (Open INC)
                @else
                    Not applicable
                @endif
            </p>
        </div>
        @if ($cog['has_open_inc'] && filled($cog['term_gpa_reason']))
            <p class="official-output-notice">{{ $cog['term_gpa_reason'] }}</p>
        @endif
    </section>

    @if ($isOfficial)
        <section aria-labelledby="cog-certification" style="margin-top: 2rem;">
            <h2 id="cog-certification" class="tala-sr-only">Registrar certification</h2>
            <p>Certified true and correct based on official released academic records of Servitech Institute Asia Inc.</p>
            <div style="margin-top: 2.5rem; max-width: 18rem; border-top: 1px solid #18181b; padding-top: 0.4rem;">
                <strong>{{ filled($signatoryName) ? $signatoryName : 'Office of the Registrar' }}</strong><br>
                <span>{{ $signatoryTitle }}</span>
            </div>
        </section>
    @endif
</x-official-output-layout>
