@props([
    'brand',
    'person' => null,
    'roleLabel' => 'Applicant',
    'user' => null,
    'topbarUtilities' => false,
    'showTopbarNotifications' => false,
    'unreadNotificationsCount' => 0,
    'workspaceUnreadCounts' => [],
    'profileUrl' => null,
    'historyUrl' => null,
    'availableContexts' => [],
    'currentContext' => 'applicant',
])

<header class="tala-applicant-topbar">
    <div class="tala-applicant-topbar__identity">{{ $brand }}</div>

    @include('filament.components.topbar-identity-pill', [
        'person' => $person,
        'personClass' => 'tala-applicant-topbar__person',
        'personNameClass' => 'tala-applicant-topbar__person-name',
        'roleLabel' => $roleLabel,
        'availableContexts' => $availableContexts,
        'currentContext' => $currentContext,
        'workspaceUnreadCounts' => $workspaceUnreadCounts,
    ])

    @if ($topbarUtilities)
        @include('filament.components.workspace-topbar-utilities', [
            'user' => $user,
            'unreadNotificationsCount' => $unreadNotificationsCount,
            'profileUrl' => $profileUrl,
            'tourEvent' => 'tala:start-quick-tour',
            'menuItems' => filled($historyUrl) ? [['label' => 'Receipts & activity', 'url' => $historyUrl, 'icon' => 'heroicon-o-clock']] : [],
        ])
    @endif

    <div class="tala-applicant-topbar__end">
        @if ($showTopbarNotifications)
            @include('filament.components.topbar-notifications-bell', [
                'unreadNotificationsCount' => $unreadNotificationsCount,
            ])
        @endif
        @include('filament.components.applicant-clock')
    </div>
</header>
