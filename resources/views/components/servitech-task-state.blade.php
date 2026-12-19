@props([
    'heading',
    'description' => null,
    'scope' => null,
    'subtitle' => null,
    'headingId' => null,
    'role' => null,
    'office' => null,
    'icon' => null,
    'attention' => false,
    'blocked' => false,
    'success' => false,
    'eyebrow' => null,
    'badge' => null,
    'badgeColor' => 'gray',
    'note' => null,
    'noteLabel' => null,
])
@php
    $resolvedIcon = $icon ?? match (true) {
        $blocked => 'heroicon-o-exclamation-circle',
        $attention => 'heroicon-o-exclamation-triangle',
        $success => 'heroicon-o-check-circle',
        default => 'heroicon-o-information-circle',
    };
    $statusEyebrow = $eyebrow ?? (filled($badge) ? null : match (true) {
        $blocked => 'Action blocked',
        $attention => 'Needs attention',
        default => null,
    });
    if (filled($statusEyebrow) && filled($badge) && mb_strtolower(trim((string) $statusEyebrow)) === mb_strtolower(trim((string) $badge))) {
        $statusEyebrow = null;
    }
@endphp
<section {{ $attributes->class([
    'servitech-task-state',
    'servitech-task-state--attention' => $attention && ! $blocked,
    'servitech-task-state--blocked' => $blocked,
    'servitech-task-state--success' => $success && ! $attention && ! $blocked,
]) }} @if (filled($role)) role="{{ $role }}" @endif @if (filled($headingId)) aria-labelledby="{{ $headingId }}" @endif>
    <div class="servitech-task-state__main">
        <span class="servitech-task-state__icon" aria-hidden="true"><x-filament::icon :icon="$resolvedIcon" /></span>
        <div class="servitech-task-state__body">
            <div class="servitech-task-state__header">
                @if (filled($statusEyebrow))
                    <span class="servitech-task-state__pill">{{ $statusEyebrow }}</span>
                @endif
                <div class="servitech-task-state__heading-stack">
                    <h2 @if (filled($headingId)) id="{{ $headingId }}" @endif>{{ $heading }}</h2>
                    @if (filled($subtitle))
                        <p class="servitech-task-state__subtitle">{{ $subtitle }}</p>
                    @endif
                </div>
                @if (filled($badge))
                    <x-filament::badge :color="$badgeColor" size="sm" class="servitech-task-state__badge">{{ $badge }}</x-filament::badge>
                @endif
            </div>
            @if ($scope)<p class="servitech-task-state__scope">{{ $scope }}</p>@endif
            @if (filled($description))<p class="servitech-task-state__description">{{ $description }}</p>@endif
            @if (isset($details) && $details->isNotEmpty())<div class="servitech-task-state__details">{{ $details }}</div>@endif
            @if (filled($note))
                <div class="servitech-task-state__note">
                    @if (filled($noteLabel))<strong>{{ $noteLabel }}:</strong> @endif{{ $note }}
                </div>
            @endif
            @if ($office)<p class="servitech-task-state__office">Responsible office: <strong>{{ $office }}</strong></p>@endif
            @if ($slot->isNotEmpty())<div class="servitech-task-state__actions">{{ $slot }}</div>@endif
        </div>
    </div>
    @if (isset($footer) && $footer->isNotEmpty())
        <footer class="tala-card__footer servitech-task-state__footer">{{ $footer }}</footer>
    @endif
</section>
