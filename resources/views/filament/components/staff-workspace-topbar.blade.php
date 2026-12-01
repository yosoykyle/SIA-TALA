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
        @include('filament.components.workspace-topbar-utilities', [
            'user' => $user,
            'unreadNotificationsCount' => $unreadNotificationsCount,
            'profileUrl' => filled($accountProfileUrl) ? $accountProfileUrl : $studentProfileUrl,
            'tourEvent' => 'tala:start-student-tour',
        ])
    @endif

    <div class="tala-staff-topbar__end">
        @include('filament.components.applicant-clock')
    </div>
</header>
