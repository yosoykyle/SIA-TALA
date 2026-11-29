@props([
    'workspace',
    'brand',
    'person' => null,
    'user' => null,
    'studentNumber' => null,
    'roleLabel' => null,
    'studentTopbarUtilities' => false,
    'unreadNotificationsCount' => 0,
    'studentProfileUrl' => null,
    'accountProfileUrl' => null,
])

<header class="tala-staff-topbar" data-tala-workspace="{{ $workspace }}">
    <div class="tala-staff-topbar__identity">{{ $brand }}</div>

    @if (filled($person))
        <p class="tala-staff-topbar__person" data-tala-brand-person>
            <span class="fi-sr-only">Signed in as </span>
            <span class="tala-staff-topbar__person-name">{{ $person }}</span>
            @if (filled($studentNumber))
                <span class="tala-topbar-student-number" data-tala-student-number>
                    <span class="fi-sr-only">Student number </span>{{ $studentNumber }}
                </span>
            @elseif (filled($roleLabel))
                <span class="tala-topbar-role-badge" data-tala-topbar-role>
                    <span class="fi-sr-only">Role </span>{{ $roleLabel }}
                </span>
            @endif
        </p>
    @endif

    @if ($workspace === 'student' && $studentTopbarUtilities)
        @php
            $topbarProfileUrl = filled($accountProfileUrl) ? $accountProfileUrl : $studentProfileUrl;
            $topbarLogoutIcon = \Filament\Support\Facades\FilamentIcon::resolve(\Filament\View\PanelsIconAlias::USER_MENU_LOGOUT_BUTTON) ?? \Filament\Support\Icons\Heroicon::ArrowLeftEndOnRectangle;
        @endphp
        <div class="tala-student-topbar-utilities lg:hidden" data-tala-student-topbar-utilities>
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
                    @if (filled($topbarProfileUrl))
                        <x-filament::dropdown.list.item
                            tag="a"
                            :href="$topbarProfileUrl"
                            icon="heroicon-o-user"
                        >
                            Profile
                        </x-filament::dropdown.list.item>
                    @endif
                    <x-filament::dropdown.list.item
                        icon="heroicon-o-sparkles"
                        x-on:click="close(); $nextTick(() => window.dispatchEvent(new CustomEvent('tala:start-student-tour', { detail: { returnFocusEl: document.querySelector('[data-tala-topbar-account]') } })))"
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
    @endif

    <div class="tala-staff-topbar__end">
        @include('filament.components.applicant-clock')
        @include('filament.components.applicant-clock', ['variant' => 'compact'])
    </div>
</header>
