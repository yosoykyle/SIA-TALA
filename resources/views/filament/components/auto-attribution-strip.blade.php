@php
    $resolvedActor = filled($actorName ?? null)
        ? trim((string) $actorName)
        : (auth()->user()?->name ?? 'Current account');
    $resolvedLabel = filled($actionLabel ?? null)
        ? trim((string) $actionLabel)
        : 'Recorded automatically by';
    $resolvedTime = filled($timestamp ?? null)
        ? trim((string) $timestamp)
        : \App\Support\DisplayDateTime::format(now(), 'M j, Y · g:i A').' PHT';
    $isCompact = (bool) ($compact ?? false);
@endphp

@if ($isCompact)
    <div
        class="tala-auto-attribution tala-modal-attribution"
        role="note"
        aria-label="Automatic recording attribution"
        style="display:flex;align-items:center;gap:0.5rem;font-size:0.8125rem;line-height:1.4;color:var(--tala-muted, #52525c);user-select:none;"
    >
        <x-filament::icon
            icon="heroicon-o-shield-check"
            class="h-4 w-4 shrink-0"
            style="color:var(--tala-brand-foreground, #1f5f2c);inline-size:1rem;block-size:1rem;flex:none;"
            aria-hidden="true"
        />
        <span>
            {{ $resolvedLabel }}:
            <strong style="font-weight:600;color:var(--tala-text, #18181b);">{{ $resolvedActor }}</strong>
            <span aria-hidden="true"> &middot; </span>
            <span style="font-variant-numeric:tabular-nums;">{{ $resolvedTime }}</span>
        </span>
    </div>
@else
    <div
        class="tala-auto-attribution"
        role="note"
        aria-label="Automatic recording attribution"
        style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.5rem 1rem;padding:0.625rem 0.875rem;border:1px solid var(--tala-edge, rgb(9 9 11 / 12%));border-radius:var(--tala-control-radius, 0.5rem);background:var(--tala-surface-sunken, #f4f4f5);color:var(--tala-muted, #52525c);font-size:0.8125rem;line-height:1.45;"
    >
        <span style="display:inline-flex;align-items:center;gap:0.5rem;min-inline-size:0;">
            <x-filament::icon
                icon="heroicon-o-user-circle"
                class="h-4 w-4 shrink-0"
                style="color:var(--tala-brand-foreground, #1f5f2c);inline-size:1rem;block-size:1rem;flex:none;"
                aria-hidden="true"
            />
            <span>
                {{ $resolvedLabel }}:
                <strong style="font-weight:600;color:var(--tala-text, #18181b);">{{ $resolvedActor }}</strong>
            </span>
        </span>
        <span style="display:inline-flex;align-items:center;gap:0.375rem;font-variant-numeric:tabular-nums;">
            <x-filament::icon
                icon="heroicon-o-clock"
                class="h-4 w-4 shrink-0"
                style="color:var(--tala-muted, #52525c);inline-size:1rem;block-size:1rem;flex:none;"
                aria-hidden="true"
            />
            <span>
                Date &amp; time:
                <strong style="font-weight:500;color:var(--tala-text, #18181b);">{{ $resolvedTime }}</strong>
            </span>
        </span>
    </div>
@endif
