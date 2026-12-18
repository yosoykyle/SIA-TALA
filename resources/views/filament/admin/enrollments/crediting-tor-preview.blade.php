{{-- #99 / #94: Sticky TOR preview beside the crediting workspace with unified header bar and click-to-zoom modal viewer. --}}
@props(['copies' => []])
@if ($copies === [])
    <div class="tala-crediting-preview-notice" role="note" aria-label="Transferee documents">
        <x-filament::icon icon="heroicon-o-document-magnifying-glass" class="size-4 shrink-0 text-[var(--tala-muted)]" />
        <p class="m-0">No digital TOR attached — compare against the paper copy received by the Registrar.</p>
    </div>
@else
    {{-- wire:ignore: the preview never depends on the form, and re-rendering its Alpine tabs/PDF viewer broke the viewer state. --}}
    <aside class="tala-crediting-preview" aria-label="Transferee documents" wire:ignore wire:key="crediting-tor-preview">
        <div
            x-data="{
                active: 0,
                copies: @js(array_map(fn (array $copy): array => ['id' => $copy['id'], 'download_url' => $copy['download_url'], 'label' => $copy['label']], $copies)),
                openZoom(id) {
                    $dispatch('open-modal', { id: 'crediting-zoom-' + id });
                }
            }"
            class="tala-crediting-preview__body"
        >
            <div class="tala-crediting-preview__bar">
                @if (count($copies) > 1)
                    <div class="tala-crediting-preview__tabs" role="tablist" aria-label="Choose a document">
                        @foreach ($copies as $index => $copy)
                            <button
                                type="button"
                                role="tab"
                                class="tala-crediting-preview__tab"
                                x-on:click="active = {{ $index }}"
                                x-bind:aria-selected="active === {{ $index }}"
                                x-bind:class="{ 'is-active': active === {{ $index }} }"
                            >{{ $copy['label'] }}</button>
                        @endforeach
                    </div>
                @else
                    <p class="tala-crediting-preview__title">{{ $copies[0]['label'] }}</p>
                @endif

                <div class="tala-crediting-preview__actions">
                    <button
                        type="button"
                        class="tala-crediting-preview__icon-btn"
                        title="Zoom document"
                        aria-label="Zoom document"
                        x-on:click="openZoom(copies[active].id)"
                    >
                        <x-filament::icon icon="heroicon-o-arrows-pointing-out" class="size-4" aria-hidden="true" />
                    </button>
                    <a
                        class="tala-crediting-preview__icon-btn"
                        title="Download document"
                        aria-label="Download document"
                        x-bind:href="copies[active].download_url"
                    >
                        <x-filament::icon icon="heroicon-o-arrow-down-tray" class="size-4" aria-hidden="true" />
                    </a>
                </div>
            </div>

            @foreach ($copies as $index => $copy)
                <template x-if="active === {{ $index }}">
                    <div class="tala-crediting-preview__doc">
                        <div
                            class="tala-crediting-preview__zoom-trigger"
                            role="button"
                            tabindex="0"
                            aria-label="Zoom {{ $copy['label'] }}"
                            x-on:click="openZoom({{ $copy['id'] }})"
                            x-on:keydown.enter.prevent="openZoom({{ $copy['id'] }})"
                            x-on:keydown.space.prevent="openZoom({{ $copy['id'] }})"
                        >
                            <span class="tala-crediting-preview__zoom-cue" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-magnifying-glass-plus" class="size-3.5" />
                                <span>Click to zoom</span>
                            </span>
                            <x-document-viewer
                                :id="'crediting-preview-'.$copy['id']"
                                :view-url="$copy['view_url']"
                                :download-url="$copy['download_url']"
                                :title="$copy['label']"
                                :inline="true"
                                :show-inline-download="false"
                                privacy-note=""
                                loading-message="Loading document…"
                                :preview-aria-label="$copy['label'].' preview'"
                            />
                        </div>
                        <p class="student-proof-privacy">Private to authorized school staff. Click the preview to zoom, or download above.</p>
                    </div>
                </template>
            @endforeach
        </div>
    </aside>
@endif
