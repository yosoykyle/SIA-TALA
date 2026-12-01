@php
    $previewName = filled($name ?? null) ? (string) $name : 'Program name preview';
    $isPlaceholderName = blank($name ?? null);
    $previewYears = is_int($durationYears ?? null) && $durationYears > 0 ? $durationYears : null;
    $previewDescription = filled($description ?? null) ? (string) $description : null;
    $previewActive = (bool) ($isActive ?? true);
@endphp

<div class="tala-program-preview" style="display: grid; gap: 0.5rem;">
    <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem;">
        <span style="font-size: 0.8125rem; font-weight: 600; color: var(--tala-text, #111827);">
            Public catalog card preview
        </span>
        <span style="font-size: 0.75rem; color: var(--tala-text-muted, #6b7280);">
            How prospective applicants see this program on the landing page
        </span>
    </div>

    <div
        aria-label="Live public program card preview"
        style="
            border: 1px solid var(--tala-border, #e5e7eb);
            border-radius: 0.75rem;
            background: var(--tala-surface, #ffffff);
            overflow: hidden;
        "
    >
        <div
            style="
                padding: 1rem 1.125rem 0.875rem;
                background: var(--tala-surface-subtle, #f4f4f5);
                border-bottom: 1px solid var(--tala-border, #e5e7eb);
                display: grid;
                gap: 0.5rem;
            "
        >
            <div style="display: flex; align-items: flex-start; justify-content: space-between; gap: 0.75rem;">
                <p
                    style="
                        margin: 0;
                        font-size: 1.0625rem;
                        line-height: 1.3;
                        font-weight: 700;
                        color: {{ $isPlaceholderName ? 'var(--tala-text-muted, #6b7280)' : 'var(--tala-text, #111827)' }};
                        text-wrap: balance;
                        overflow-wrap: break-word;
                    "
                >
                    {{ $previewName }}
                </p>

                <span
                    style="
                        flex-shrink: 0;
                        display: inline-flex;
                        align-items: center;
                        padding: 0.1875rem 0.5625rem;
                        border-radius: 9999px;
                        font-size: 0.75rem;
                        font-weight: 600;
                        line-height: 1.25;
                        border: 1px solid {{ $previewActive ? 'color-mix(in srgb, var(--tala-brand, #2f7d3b) 28%, transparent)' : 'var(--tala-border, #d4d4d8)' }};
                        background: {{ $previewActive ? 'var(--tala-brand-soft, rgba(47, 125, 59, 0.1))' : 'var(--tala-surface, #ffffff)' }};
                        color: {{ $previewActive ? 'var(--tala-brand-strong, #235f2c)' : 'var(--tala-text-muted, #6b7280)' }};
                    "
                >
                    {{ $previewActive ? 'Public when active' : 'Hidden while inactive' }}
                </span>
            </div>

            @if ($previewYears !== null)
                <p
                    class="tabular-nums"
                    style="
                        margin: 0;
                        font-size: 0.875rem;
                        line-height: 1.35;
                        font-weight: 600;
                        color: var(--tala-text-muted, #52525b);
                    "
                >
                    {{ $previewYears }} {{ \Illuminate\Support\Str::plural('year', $previewYears) }}
                </p>
            @endif
        </div>

        <div style="padding: 0.875rem 1.125rem; display: grid; gap: 0.375rem;">
            @if ($previewDescription !== null)
                <p
                    style="
                        margin: 0;
                        font-size: 0.875rem;
                        line-height: 1.5;
                        color: var(--tala-text-muted, #52525b);
                        text-wrap: pretty;
                    "
                >
                    {{ $previewDescription }}
                </p>
            @else
                <p
                    style="
                        margin: 0;
                        font-size: 0.8125rem;
                        line-height: 1.5;
                        color: var(--tala-text-muted, #71717a);
                    "
                >
                    No description added yet. Optional — add career focus or outcomes so applicants know what the program covers.
                </p>
            @endif
        </div>
    </div>
</div>
