@php
    $courseCode = trim((string) ($meeting['courseCode'] ?? ''));
    $classLabel = trim((string) ($meeting['class'] ?? ''));
    $hasClassLabel = $classLabel !== '' && $classLabel !== 'Class unavailable';
    $subtitle = match (true) {
        $hasClassLabel && $courseCode !== '' && str_starts_with($classLabel, $courseCode) => $classLabel,
        default => collect([$courseCode !== '' ? $courseCode : null, $hasClassLabel ? $classLabel : null])->filter()->implode(' · '),
    };
    $showStatus = filled($meeting['status'] ?? null) && $meeting['status'] !== 'Published';
    $activeSub = is_array($meeting['activeSubstitution'] ?? null) ? $meeting['activeSubstitution'] : null;
    $subRole = $activeSub !== null ? (string) ($activeSub['role'] ?? 'leaving') : null;
    $isSubViewer = $subRole === 'substitute';
    $subName = $activeSub !== null ? trim((string) ($activeSub['substitute_name'] ?? 'Substitute')) : '';
    $origName = $activeSub !== null ? trim((string) ($activeSub['original_name'] ?? '')) : '';
    $subDateRange = $activeSub !== null ? trim((string) ($activeSub['date_range'] ?? '')) : '';
    $subReason = $activeSub !== null ? trim((string) ($activeSub['reason'] ?? '')) : '';
    $subIsActiveToday = (bool) ($activeSub['is_active_today'] ?? false);
@endphp
<div class="tala-meeting-inspector">
    <div class="tala-meeting-header">
        <h3>{{ $meeting['courseTitle'] ?: $meeting['courseCode'] }}</h3>
        @if ($subtitle !== '')
            <p class="tala-meeting-subtitle">{{ $subtitle }}</p>
        @endif
    </div>
    @if ($activeSub !== null)
        <div class="tala-meeting-substitution-callout" role="status">
            <div class="tala-meeting-substitution-callout__head">
                <span class="tala-timetable-sub-badge {{ $isSubViewer ? 'is-covering' : 'is-covered' }}">
                    {{ $isSubViewer ? 'Substituting' : 'Covered by sub' }}
                </span>
                <span class="tala-meeting-substitution-callout__dates tabular-nums">
                    {{ $subDateRange }}{{ $subDateRange !== '' ? ' · ' : '' }}{{ $subIsActiveToday ? 'Active now' : 'Scheduled' }}
                </span>
            </div>
            <p class="tala-meeting-substitution-callout__summary">
                @if ($isSubViewer)
                    Substituting for <strong>{{ $origName !== '' ? $origName : 'assigned teacher' }}</strong>
                @else
                    Sub: <strong>{{ $subName }}</strong>
                @endif
            </p>
            @if ($subReason !== '')
                <p class="tala-meeting-substitution-callout__reason">Reason: {{ $subReason }}</p>
            @endif
        </div>
    @endif
    <div class="tala-meeting-when">
        <x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" />
        <div>
            <p>{{ $meeting['dayLabel'] }}</p>
            <strong>{{ $meeting['time'] }}</strong>
            <span>{{ $meeting['duration'] }} duration</span>
        </div>
    </div>
    <dl class="tala-meeting-essentials">
        <div>
            <x-filament::icon icon="heroicon-o-map-pin" aria-hidden="true" />
            <div><dt>Location</dt><dd>{{ $meeting['room'] }}</dd></div>
        </div>
        @if ($showFaculty ?? false)
            <div>
                <x-filament::icon icon="heroicon-o-user" aria-hidden="true" />
                <div><dt>Teacher</dt><dd>{{ $meeting['faculty'] }}</dd></div>
            </div>
        @endif
        @if ($activeSub !== null && $isSubViewer && $origName !== '')
            <div>
                <x-filament::icon icon="heroicon-o-user" aria-hidden="true" />
                <div><dt>Original teacher</dt><dd>{{ $origName }}</dd></div>
            </div>
        @elseif ($activeSub !== null && ! $isSubViewer && $subName !== '')
            <div>
                <x-filament::icon icon="heroicon-o-user-plus" aria-hidden="true" />
                <div><dt>Temporary substitute</dt><dd>{{ $subName }}{{ $subDateRange !== '' ? ' ('.$subDateRange.')' : '' }}</dd></div>
            </div>
        @endif
    </dl>
    <div class="tala-meeting-delivery">
        <x-filament::icon icon="heroicon-o-academic-cap" aria-hidden="true" />
        <div>
            <p>{{ $meeting['component'] }} · {{ $meeting['modality'] }}</p>
            @if ($showStatus)
                <span>{{ $meeting['status'] }}</span>
            @endif
        </div>
    </div>
    @if ($meeting['offGrid'])
        <p class="tala-meeting-notice">
            <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
            This meeting is outside the recorded teaching grid.
        </p>
    @endif
</div>
