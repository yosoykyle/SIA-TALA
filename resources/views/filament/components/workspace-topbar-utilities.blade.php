@props([
    'user' => null,
    'unreadNotificationsCount' => 0,
    'profileUrl' => null,
    'tourEvent' => 'tala:start-quick-tour',
    'menuItems' => [],
])

{{-- Learner top-bar utilities below 64rem (Student Hub and Applicant): calendar, notifications bell and the account menu, so phones never need the drawer for them. --}}
@php
    $topbarLogoutIcon = \Filament\Support\Facades\FilamentIcon::resolve(\Filament\View\PanelsIconAlias::USER_MENU_LOGOUT_BUTTON) ?? \Filament\Support\Icons\Heroicon::ArrowLeftEndOnRectangle;
@endphp
<div class="tala-student-topbar-utilities lg:hidden" data-tala-student-topbar-utilities>
    @include('filament.components.applicant-clock')
    <button
        type="button"
        class="tala-student-topbar-utility-btn"
        data-tala-topbar-notifications
        x-data="{
            unreadCount: {{ (int) $unreadNotificationsCount }},
            observer: null,
            unsubscribeCommit: null,
            navigatedHandler: null,
            sync() {
                const trigger = document.querySelector('.fi-sidebar-database-notifications-btn');
                if (! trigger) {
                    return;
                }
                const badge = trigger.querySelector('.fi-badge');
                this.unreadCount = badge ? (parseInt(badge.textContent.replace(/[^\d]/g, ''), 10) || 0) : 0;
            },
            observeSidebarFooter() {
                this.observer?.disconnect();
                const sidebarFooter = document.querySelector('.fi-sidebar-footer');
                if (sidebarFooter && typeof MutationObserver !== 'undefined') {
                    this.observer = new MutationObserver(() => this.sync());
                    this.observer.observe(sidebarFooter, { childList: true, subtree: true, characterData: true });
                }
            },
            open() {
                this.$dispatch('open-modal', { id: 'database-notifications' });
            },
            init() {
                this.sync();
                this.observeSidebarFooter();

                if (typeof window.Livewire !== 'undefined' && typeof window.Livewire.hook === 'function') {
                    this.unsubscribeCommit = window.Livewire.hook('commit', ({ component, succeed }) => {
                        if (! component.el?.querySelector('.fi-sidebar-database-notifications-btn, #database-notifications')) {
                            return;
                        }
                        succeed(() => {
                            this.$nextTick(() => this.sync());
                        });
                    });
                }

                this.navigatedHandler = () => {
                    this.observeSidebarFooter();
                    this.sync();
                };
                document.addEventListener('livewire:navigated', this.navigatedHandler);
            },
            destroy() {
                this.observer?.disconnect();
                this.unsubscribeCommit?.();
                if (this.navigatedHandler) {
                    document.removeEventListener('livewire:navigated', this.navigatedHandler);
                }
            }
        }"
        x-on:click="open()"
        x-bind:aria-label="unreadCount > 0 ? `Notifications (${unreadCount} unread)` : 'Notifications'"
        aria-label="{{ $unreadNotificationsCount > 0 ? 'Notifications ('.$unreadNotificationsCount.' unread)' : 'Notifications' }}"
    >
        <x-filament::icon icon="heroicon-o-bell" class="tala-student-topbar-utility-icon" aria-hidden="true" />
        <span
            class="tala-student-topbar-utility-badge"
            x-show="unreadCount > 0"
            @if ($unreadNotificationsCount <= 0) x-cloak @endif
            x-text="unreadCount > 99 ? '99+' : unreadCount"
        >{{ $unreadNotificationsCount > 99 ? '99+' : $unreadNotificationsCount }}</span>
    </button>

    <x-filament::dropdown
        placement="bottom-end"
        teleport
        class="fi-user-menu tala-student-topbar-user-menu"
    >
        <x-slot name="trigger">
            <button
                type="button"
                class="tala-student-topbar-utility-btn tala-student-topbar-account-btn"
                data-tala-topbar-account
                aria-label="Account and profile menu"
            >
                @if ($user)
                    <x-filament-panels::avatar.user :user="$user" class="tala-student-topbar-avatar" />
                @else
                    <x-filament::icon icon="heroicon-o-user-circle" class="tala-student-topbar-utility-icon" aria-hidden="true" />
                @endif
            </button>
        </x-slot>

        @if (filament()->hasDarkMode() && (! filament()->hasDarkModeForced()) && filament()->hasThemeSwitcher())
            <x-filament::dropdown.list
                x-on:theme-changed.window="
                    const switcher = $el.querySelector('.fi-theme-switcher');
                    if (switcher && window.Alpine) {
                        const data = window.Alpine.$data(switcher);
                        if (data && data.theme !== $event.detail) {
                            data.theme = $event.detail;
                        }
                    }
                "
            >
                <x-filament-panels::theme-switcher />
            </x-filament::dropdown.list>
        @endif

        <x-filament::dropdown.list>
            @if (filled($profileUrl))
                <x-filament::dropdown.list.item tag="a" :href="$profileUrl" icon="heroicon-o-user">
                    Profile
                </x-filament::dropdown.list.item>
            @endif
            @foreach ($menuItems as $menuItem)
                <x-filament::dropdown.list.item tag="a" :href="$menuItem['url']" :icon="$menuItem['icon']">
                    {{ $menuItem['label'] }}
                </x-filament::dropdown.list.item>
            @endforeach
            <x-filament::dropdown.list.item
                icon="heroicon-o-sparkles"
                x-on:click="close(); $nextTick(() => window.dispatchEvent(new CustomEvent('{{ $tourEvent }}', { detail: { returnFocusEl: document.querySelector('[data-tala-topbar-account]') } })))"
            >
                Quick tour
            </x-filament::dropdown.list.item>
            <x-filament::dropdown.list.item
                color="warning"
                :icon="$topbarLogoutIcon"
                x-on:click="close(); $nextTick(() => { document.querySelector('[data-tala-topbar-account]')?.focus({ preventScroll: true }); $dispatch('open-modal', { id: 'tala-sign-out' }); })"
            >
                {{ __('filament-panels::layout.actions.logout.label') }}
            </x-filament::dropdown.list.item>
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
