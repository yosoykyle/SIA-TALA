@props([
    'brand',
    'person' => null,
    'roleLabel' => 'Registrar',
    'availableContexts' => [],
    'currentContext' => \App\Models\User::StaffRoleRegistrar,
    'showTopbarNotifications' => false,
    'unreadNotificationsCount' => 0,
    'workspaceUnreadCounts' => [],
])

<header class="tala-registrar-topbar">
    <div class="tala-registrar-topbar__identity">{{ $brand }}</div>

    @include('filament.components.topbar-identity-pill', [
        'person' => $person,
        'personClass' => 'tala-registrar-topbar__person',
        'personNameClass' => 'tala-registrar-topbar__person-name',
        'roleLabel' => $roleLabel,
        'availableContexts' => $availableContexts,
        'currentContext' => $currentContext,
        'workspaceUnreadCounts' => $workspaceUnreadCounts,
    ])

    <div class="tala-registrar-topbar__end">
        @if ($showTopbarNotifications)
            @include('filament.components.topbar-notifications-bell', [
                'unreadNotificationsCount' => $unreadNotificationsCount,
            ])
        @endif
        @include('filament.components.applicant-clock')
    </div>
</header>
