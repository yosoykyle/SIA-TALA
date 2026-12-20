@if ($course)
    @include('filament.admin.enrollments.subject-action-context', [
        'course' => $course,
        'eyebrow' => 'Subject to drop',
        'tone' => 'danger',
        'note' => max(0, $remaining).' other active '.(\Illuminate\Support\Str::plural('subject', max(0, $remaining))).' remain. Dropping the final active subject requires the separate full-withdrawal process.',
    ])
@endif
