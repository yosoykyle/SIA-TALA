@props([
    'brand',
    'person' => null,
    'roleLabel' => 'Registrar',
    'availableContexts' => [],
    'currentContext' => \App\Models\User::StaffRoleRegistrar,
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
    ])

    <div class="tala-registrar-topbar__end">
        @include('filament.components.applicant-clock')
    </div>
</header>
