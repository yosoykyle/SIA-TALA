@props([
    'workspace',
    'brand',
    'person' => null,
    'user' => null,
    'studentNumber' => null,
    'roleLabel' => null,
    'studentTopbarUtilities' => false,
    'showTopbarNotifications' => false,
    'unreadNotificationsCount' => 0,
    'workspaceUnreadCounts' => [],
    'studentProfileUrl' => null,
    'accountProfileUrl' => null,
    'availableContexts' => [],
    'currentContext' => null,
])

@php
    $resolvedCurrentContext = $currentContext ?? ($workspace === 'system-admin'
        ? \App\Models\User::StaffRoleSystemSuperAdmin
        : $workspace);
@endphp

<header class="tala-staff-topbar" data-tala-workspace="{{ $workspace }}">
    <div class="tala-staff-topbar__identity">{{ $brand }}</div>

    @include('filament.components.topbar-identity-pill', [
        'person' => $person,
        'personClass' => 'tala-staff-topbar__person',
        'personNameClass' => 'tala-staff-topbar__person-name',
        'studentNumber' => $studentNumber,
        'roleLabel' => $roleLabel,
        'availableContexts' => $availableContexts,
        'currentContext' => $resolvedCurrentContext,
        'workspaceUnreadCounts' => $workspaceUnreadCounts,
    ])

    @if ($workspace === 'student' && $studentTopbarUtilities)
        @include('filament.components.workspace-topbar-utilities', [
            'user' => $user,
            'unreadNotificationsCount' => $unreadNotificationsCount,
            'profileUrl' => filled($accountProfileUrl) ? $accountProfileUrl : $studentProfileUrl,
            'tourEvent' => 'tala:start-student-tour',
        ])
    @endif

    <div class="tala-staff-topbar__end">
        @if ($showTopbarNotifications)
            @include('filament.components.topbar-notifications-bell', [
                'unreadNotificationsCount' => $unreadNotificationsCount,
            ])
        @endif
        @include('filament.components.applicant-clock')
    </div>
</header>
