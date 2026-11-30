@php
    $status = $record->publicationLabel();
    $isNotice = $record instanceof \App\Models\PublicNotice;
    $heading = filled($record->title ?? $record->question ?? null)
        ? (string) ($record->title ?? $record->question)
        : ($isNotice ? 'Untitled announcement' : 'Untitled question');
    $body = (string) ($record->message ?? $record->answer ?? '');
    $categoryLabel = ! $isNotice && filled($record->category ?? null)
        ? \App\Models\FaqEntry::categoryLabel($record->category)
        : null;
    $fromText = $record->visible_from?->timezone('Asia/Manila')->format('M j, Y, g:i A') ?? 'On publication';
    $untilText = $record->visible_until?->timezone('Asia/Manila')->format('M j, Y, g:i A') ?? 'Until unpublished';
@endphp

<div class="tala-lp-preview space-y-3">
    @if ($isNotice)
        <x-public-announcements-card :count="1" heading-tag="h3" aria-label="Landing page announcement preview">
            <x-public-announcement
                heading-tag="h4"
                :title="$heading"
                :message="$body"
                :date="$record->postedAt()"
                :link-url="$record->link_url"
                :link-label="filled($record->link_label) ? $record->link_label : 'Learn more'"
            >
                <p class="tala-public-announcement__message italic opacity-70">Announcement message preview appears here.</p>
            </x-public-announcement>
        </x-public-announcements-card>
    @else
        <div
            class="tala-lp-faq-item"
            x-data="{ open: true }"
            aria-label="Landing page FAQ preview"
        >
            <button
                type="button"
                class="tala-lp-faq-trigger"
                x-bind:class="{ 'is-open': open }"
                x-bind:aria-expanded="open.toString()"
                x-on:click="open = ! open"
            >
                <span class="tala-lp-faq-question">
                    @if ($categoryLabel)
                        <span class="tala-lp-faq-category">{{ $categoryLabel }}</span>
                    @endif
                    <span class="tala-lp-faq-heading tala-content-heading">{{ $heading }}</span>
                </span>
                <x-filament::icon
                    icon="heroicon-m-chevron-down"
                    class="tala-lp-faq-chevron h-5 w-5 shrink-0"
                    x-bind:class="{ 'is-open': open }"
                    aria-hidden="true"
                />
            </button>

            <div class="tala-lp-faq-body tala-content-message" x-show="open" x-transition.opacity.duration.150ms>
                @if (filled($body))
                    {{ $body }}
                @else
                    <span class="italic opacity-70">FAQ answer preview appears here.</span>
                @endif
            </div>
        </div>
    @endif

    <p class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-0.5 text-xs tabular-nums" style="color: var(--tala-muted);">
        <span>Status: <strong class="font-medium" style="color: var(--tala-text);">{{ $status }}</strong></span>
        <span>{{ $fromText }} to {{ $untilText }} (Asia/Manila)</span>
    </p>
</div>
