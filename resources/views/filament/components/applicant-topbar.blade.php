@props([
    'brand',
    'person' => null,
    'roleLabel' => 'Applicant',
    'user' => null,
    'topbarUtilities' => false,
    'unreadNotificationsCount' => 0,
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
        @include('filament.components.applicant-clock')
    </div>
</header>
