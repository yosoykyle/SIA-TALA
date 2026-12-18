@props([
    'unreadNotificationsCount' => 0,
])

<button
    type="button"
    class="tala-topbar-bell-btn"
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
    title="Notifications"
>
    <x-filament::icon icon="heroicon-o-bell" class="tala-topbar-bell-btn__icon" aria-hidden="true" />
    <span
        class="tala-topbar-bell-btn__badge tabular-nums"
        x-show="unreadCount > 0"
        @if ($unreadNotificationsCount <= 0) x-cloak @endif
        x-text="unreadCount > 99 ? '99+' : unreadCount"
    >{{ $unreadNotificationsCount > 99 ? '99+' : $unreadNotificationsCount }}</span>
</button>
