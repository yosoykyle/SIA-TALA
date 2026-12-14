@props([
    'heading',
    'description',
    'scope' => null,
    'office' => null,
    'icon' => 'heroicon-o-information-circle',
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
]) }}>
    <div class="servitech-task-state__main">
        <span class="servitech-task-state__icon"><x-filament::icon :icon="$icon" aria-hidden="true" /></span>
        <div class="servitech-task-state__body">
            <div class="servitech-task-state__header">
                @if (filled($statusEyebrow))
                    <span class="servitech-task-state__pill">{{ $statusEyebrow }}</span>
                @endif
                <h2>{{ $heading }}</h2>
                @if (filled($badge))
                    <x-filament::badge :color="$badgeColor" size="sm" class="servitech-task-state__badge">{{ $badge }}</x-filament::badge>
                @endif
            </div>
            @if ($scope)<p class="servitech-task-state__scope">{{ $scope }}</p>@endif
            <p>{{ $description }}</p>
            @if (filled($note))
                <div class="servitech-task-state__note">
                    @if (filled($noteLabel))<strong>{{ $noteLabel }}:</strong> @endif{{ $note }}
                </div>
            @endif
            @if ($office)<p class="servitech-task-state__office">Responsible office: <strong>{{ $office }}</strong></p>@endif
            @if (isset($details) && $details->isNotEmpty())<div class="servitech-task-state__details">{{ $details }}</div>@endif
            @if ($slot->isNotEmpty())<div class="servitech-task-state__actions">{{ $slot }}</div>@endif
        </div>
    </div>
    @if (isset($footer) && $footer->isNotEmpty())
        <footer class="tala-card__footer servitech-task-state__footer">{{ $footer }}</footer>
    @endif
</section>
