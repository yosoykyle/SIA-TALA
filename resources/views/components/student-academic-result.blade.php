@props(['result', 'showDetails' => true])

@if ($result['result'] === 'INC' && ! $showDetails)
    <x-filament::badge color="warning" id="course-result-{{ $result['course_enrollment']->id }}">INC</x-filament::badge>
@else
    <span id="course-result-{{ $result['course_enrollment']->id }}">{{ $result['result'] ?? 'Not released' }}</span>
@endif
@if ($result['result'] === 'INC' && $showDetails)
    <span class="student-academic-secondary">{{ ($result['inc_state'] ?? null) === \App\Actions\Grades\IncDeadlineService::StateCompletionOverdue ? 'Completion overdue' : 'Completion pending' }}@if ($result['inc_deadline'] ?? null) · Until {{ $result['inc_deadline']->format('M j, Y') }}@endif</span>
    <x-supporting-details summary="INC details and next step" inset>
        <x-student-inc-guidance :$result />
    </x-supporting-details>
@endif
@if (in_array($result['course_enrollment']->status, [\App\Models\CourseEnrollment::StatusDropped, \App\Models\CourseEnrollment::StatusWithdrawn], true))
    <span class="student-academic-secondary">{{ \App\Actions\Academics\GradeOutcomePresenter::courseEnrollmentStatusLabel($result['course_enrollment']->status) }}</span>
@elseif (! $result['course_enrollment']->is_current)
    <span class="student-academic-secondary">Earlier registration</span>
@endif
@if ($eventLabel = \App\Actions\Academics\GradeOutcomePresenter::gradeOutcomeEventLabel($result['event']?->event_type))
    <span class="student-academic-secondary">{{ $eventLabel }}</span>
@endif
