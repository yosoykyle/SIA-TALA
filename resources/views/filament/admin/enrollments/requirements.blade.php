@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php($paidAndBlocked = ($requirement['state'] ?? null) === 'Cleared')
<div class="registrar-case tala-student-profile">
    @include('filament.admin.enrollments.record-header')
    <section class="registrar-requirements tala-task-surface" aria-labelledby="requirements-heading">
        @if ($paidAndBlocked)
            <div class="mb-3">
                <x-filament::badge color="warning" icon="heroicon-o-exclamation-triangle">Paid · Auto-enrollment blocked</x-filament::badge>
            </div>
        @endif
        <div class="registrar-requirements-heading">
            <x-filament::icon icon="heroicon-o-exclamation-circle" />
            <div>
                <h2 id="requirements-heading">{{ $paidAndBlocked ? 'Resolve blocker to complete official enrollment' : 'Review enrollment requirements' }}</h2>
                <p>{{ $paidAndBlocked ? 'Enrollment payment is cleared (no repayment needed), but automatic enrollment could not finish. Resolve each item below, then use the manual fallback to finalize enrollment.' : 'Complete these checks before continuing with the selected subjects.' }}</p>
            </div>
        </div>
        <ul class="registrar-requirement-list">
            @foreach ($requirements as $requirement)
                <li>
                    <div><h3>{{ $requirement['title'] }}</h3><p>{{ $requirement['description'] }}</p></div>
                    @if ($requirement['url'])
                        <x-filament::button tag="a" :href="$requirement['url']" :color="$loop->first ? 'primary' : 'gray'">Review admissions</x-filament::button>
                    @elseif ($requirement['action'])
                        {{ $this->getAction($requirement['action'], isMounting: false)->color($loop->first ? 'primary' : 'gray') }}
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
    @if ($proposal !== null)
        <section class="registrar-requirement-subjects tala-task-surface" aria-labelledby="selected-subjects-heading">
            <div class="registrar-requirement-subjects-heading"><h2 id="selected-subjects-heading">Selected subjects</h2><p>{{ $proposal->items->count() }} subjects · {{ (float) $proposal->items->sum('units_snapshot') }} units</p></div>
            <x-enrollment-proposal-explanation :enrollment="$case" :proposal="$proposal" audience="registrar" />
            @include('filament.admin.enrollments.subjects', ['sourceKey' => 'requirements'])
            @if ($schedule && $schedule['meetings'] !== [])
                <x-supporting-details summary="Proposed schedule" icon="heroicon-o-calendar-days">
                    <x-enrollment-schedule :presentation="$schedule" :source-key="'requirements-'.$proposal->id" />
                </x-supporting-details>
            @endif
        </section>
    @else
        <x-enrollment-proposal-explanation :enrollment="$case" :proposal="null" audience="registrar" />
    @endif
</div>
