@props(['brand', 'person' => null, 'roleLabel' => 'Registrar'])

<header class="tala-registrar-topbar">
    <div class="tala-registrar-topbar__identity">{{ $brand }}</div>

    @if (filled($person))
        <p class="tala-registrar-topbar__person" data-tala-brand-person>
            <span class="fi-sr-only">Signed in as </span>
            <span class="tala-registrar-topbar__person-name">{{ $person }}</span>
            @if (filled($roleLabel))
                <span class="tala-topbar-role-badge" data-tala-topbar-role>
                    <span class="fi-sr-only">Role </span>{{ $roleLabel }}
                </span>
            @endif
        </p>
    @endif

    <div class="tala-registrar-topbar__end">
        @include('filament.components.applicant-clock')
        @include('filament.components.applicant-clock', ['variant' => 'compact'])
    </div>
</header>
