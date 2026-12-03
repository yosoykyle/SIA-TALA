{{-- Quiet collapsed secondary disclosure for offered courses the student has already passed/credited. --}}
@php
    $count = count($passedCourses);
@endphp
<x-supporting-details
    inset
    icon="heroicon-o-check-circle"
    :summary="'Already passed ('.$count.')'"
    description="Passed or credited subjects are excluded from the subject picker."
    class="tala-irregular-passed-disclosure"
>
    <ul class="tala-irregular-passed-list">
        @foreach ($passedCourses as $course)
            <li>
                <strong>{{ $course['code'] }}</strong>
                <span>{{ $course['title'] }}</span>
            </li>
        @endforeach
    </ul>
    @if (filled($studyPlanUrl))
        <p class="tala-irregular-passed-link">
            <a {!! \Filament\Support\generate_href_html($studyPlanUrl) !!}>View full curriculum progress in Grades &gt; Study plan</a>
        </p>
    @endif
</x-supporting-details>
