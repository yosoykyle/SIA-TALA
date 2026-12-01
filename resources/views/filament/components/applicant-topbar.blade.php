@props([
    'brand',
    'person' => null,
    'roleLabel' => 'Applicant',
    'user' => null,
    'topbarUtilities' => false,
    'unreadNotificationsCount' => 0,
    'profileUrl' => null,
    'historyUrl' => null,
])

<header class="tala-applicant-topbar">
    <div class="tala-applicant-topbar__identity">{{ $brand }}</div>

    @if (filled($person))
        <p class="tala-applicant-topbar__person" data-tala-brand-person>
            <span class="fi-sr-only">Signed in as </span>
            <span class="tala-applicant-topbar__person-name">{{ $person }}</span>
            @if (filled($roleLabel))
                <span class="tala-topbar-role-badge" data-tala-topbar-role>
                    <span class="fi-sr-only">Role </span>{{ $roleLabel }}
                </span>
            @endif
        </p>
    @endif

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
