@props(['position'])

@php
    use Filament\Facades\Filament;
    use Filament\Support\Icons\Heroicon;
    use Filament\View\PanelsIconAlias;

    $styles = '';

    if (is_array($position)) {
        $styles = 'style="';
        foreach ($position as $key => $value) {
            $styles .= "--ad-theme-switcher-{$key}: {$value}; ";
        }
        $styles .= '"';
    }

    $hasDarkMode = Filament::hasDarkMode();
    $hasDarkModeForced = Filament::hasDarkModeForced();

    $options = [
        'light' => [
            'icon' => Heroicon::Sun,
            'alias' => PanelsIconAlias::THEME_SWITCHER_LIGHT_BUTTON,
            'label' => __('filament-panels::layout.actions.theme_switcher.light.label'),
        ],
        'dark' => [
            'icon' => Heroicon::Moon,
            'alias' => PanelsIconAlias::THEME_SWITCHER_DARK_BUTTON,
            'label' => __('filament-panels::layout.actions.theme_switcher.dark.label'),
        ],
        'system' => [
            'icon' => Heroicon::ComputerDesktop,
            'alias' => PanelsIconAlias::THEME_SWITCHER_SYSTEM_BUTTON,
            'label' => __('filament-panels::layout.actions.theme_switcher.system.label'),
        ],
    ];
@endphp

@if ($hasDarkMode && ! $hasDarkModeForced)
    <div class="fi-auth-theme-switcher-wrapper" {!! $styles !!}>
        <div
            x-data="{
                theme: null,
                themes: ['light', 'dark', 'system'],
                selectTheme(next) {
                    this.theme = next
                },
                focusTheme(next) {
                    this.selectTheme(next)
                    this.$nextTick(() => {
                        this.$root.querySelector(`[data-theme-option='${next}']`)?.focus()
                    })
                },
                moveTheme(current, step) {
                    const anchor = this.themes.includes(current) ? current : this.theme
                    const index = this.themes.indexOf(anchor)
                    const nextIndex = (index === -1 ? 0 : index + step + this.themes.length) % this.themes.length
                    this.focusTheme(this.themes[nextIndex])
                },
            }"
            x-init="
                $watch('theme', () => {
                    $dispatch('theme-changed', theme)
                })

                theme = localStorage.getItem('filament:theme:mode') || @js(filament()->getDefaultThemeMode()->value)
            "
            role="radiogroup"
            aria-label="{{ __('filament-panels::layout.actions.theme_switcher.label') }}"
            class="fi-theme-switcher"
        >
            @foreach ($options as $optionTheme => $option)
                <button
                    aria-label="{{ $option['label'] }}"
                    aria-checked="false"
                    data-theme-option="{{ $optionTheme }}"
                    role="radio"
                    tabindex="0"
                    type="button"
                    x-on:click="selectTheme(@js($optionTheme))"
                    x-on:keydown.arrow-right.prevent="moveTheme(@js($optionTheme), 1)"
                    x-on:keydown.arrow-down.prevent="moveTheme(@js($optionTheme), 1)"
                    x-on:keydown.arrow-left.prevent="moveTheme(@js($optionTheme), -1)"
                    x-on:keydown.arrow-up.prevent="moveTheme(@js($optionTheme), -1)"
                    x-on:keydown.home.prevent="focusTheme(themes[0])"
                    x-on:keydown.end.prevent="focusTheme(themes[themes.length - 1])"
                    x-tooltip="{
                        content: @js($option['label']),
                        theme: $store.theme,
                    }"
                    x-bind:aria-checked="theme === @js($optionTheme) ? 'true' : 'false'"
                    x-bind:class="{ 'fi-active': theme === @js($optionTheme) }"
                    class="fi-theme-switcher-btn"
                >
                    {{ \Filament\Support\generate_icon_html($option['icon'], alias: $option['alias']) }}
                </button>
            @endforeach
        </div>
    </div>
@endif
