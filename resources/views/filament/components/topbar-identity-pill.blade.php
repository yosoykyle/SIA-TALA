@props([
    'person' => null,
    'personClass' => 'tala-staff-topbar__person',
    'personNameClass' => 'tala-staff-topbar__person-name',
    'studentNumber' => null,
    'roleLabel' => null,
    'availableContexts' => [],
    'currentContext' => null,
    'workspaceUnreadCounts' => [],
])

@php
    $contexts = is_array($availableContexts) ? $availableContexts : [];
    $canSwitch = count($contexts) >= 2;
    $unreadByWorkspace = is_array($workspaceUnreadCounts) ? $workspaceUnreadCounts : [];
    $otherWorkspaceUnreadTotal = 0;

    foreach ($contexts as $ctxKey => $ctxMeta) {
        if ($ctxKey !== $currentContext) {
            $otherWorkspaceUnreadTotal += (int) ($unreadByWorkspace[$ctxKey] ?? 0);
        }
    }

    $roleIcons = [
        \App\Models\User::StaffRoleSystemSuperAdmin => 'heroicon-o-shield-check',
        \App\Models\User::StaffRoleRegistrar => 'heroicon-o-clipboard-document-list',
        \App\Models\User::StaffRoleAccounting => 'heroicon-o-banknotes',
        \App\Models\User::StaffRoleFaculty => 'heroicon-o-academic-cap',
        \App\Models\User::StaffRoleAcademicHead => 'heroicon-o-chart-bar',
        'student' => 'heroicon-o-user',
        'applicant' => 'heroicon-o-identification',
    ];

    $activeContextLabel = is_string($currentContext) && isset($contexts[$currentContext]['label'])
        ? $contexts[$currentContext]['label']
        : $roleLabel;

    $reelLabels = array_values(array_unique(array_filter(
        array_map(static fn (array $ctx): string => (string) ($ctx['label'] ?? ''), $contexts),
        static fn (string $label): bool => $label !== '',
    )));

    $triggerAriaLabel = trim(implode(' — ', array_filter([
        filled($person) ? 'Signed in as '.$person : null,
        filled($studentNumber) ? 'Student number '.$studentNumber : (filled($activeContextLabel) ? 'Role '.$activeContextLabel : null),
        $otherWorkspaceUnreadTotal > 0 ? $otherWorkspaceUnreadTotal.' unread in other workspaces' : null,
        'Switch workspace',
    ], filled(...))));
@endphp

@if (filled($person))
    @if (! $canSwitch)
        <p class="{{ $personClass }}" data-tala-brand-person>
            <span class="fi-sr-only">Signed in as </span>
            <span class="{{ $personNameClass }}">{{ $person }}</span>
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
    @else
        <x-filament::dropdown
            placement="bottom-start"
            shift
            teleport
            width="xs"
            class="tala-topbar-switcher"
        >
            <x-slot:trigger>
                <button
                    type="button"
                    class="{{ $personClass }} tala-topbar-switcher__trigger"
                    data-tala-brand-person
                    data-tala-workspace-switcher-trigger
                    aria-haspopup="menu"
                    aria-label="{{ $triggerAriaLabel }}"
                >
                    <span class="fi-sr-only">Signed in as </span>
                    <span class="{{ $personNameClass }}">{{ $person }}</span>
                    @if (filled($studentNumber))
                        <span class="tala-topbar-student-number" data-tala-student-number>
                            <span class="fi-sr-only">Student number </span>{{ $studentNumber }}
                        </span>
                    @elseif (filled($roleLabel))
                        <span class="tala-topbar-role-badge" data-tala-topbar-role>
                            <span class="fi-sr-only">Role </span>{{ $roleLabel }}
                        </span>
                    @endif
                    @if ($otherWorkspaceUnreadTotal > 0)
                        <span
                            class="tala-topbar-switcher__other-dot"
                            data-tala-other-workspace-unread="{{ $otherWorkspaceUnreadTotal }}"
                            title="{{ $otherWorkspaceUnreadTotal }} unread in other workspaces"
                            aria-hidden="true"
                        ></span>
                    @endif
                    <x-filament::icon
                        icon="heroicon-m-chevron-down"
                        class="tala-topbar-switcher__chevron"
                        aria-hidden="true"
                    />
                </button>
            </x-slot:trigger>

            <div
                class="tala-topbar-switcher__menu"
                x-on:keydown.home.prevent="const items = Array.from($el.querySelectorAll('[role=menuitem]')); items[0]?.focus()"
                x-on:keydown.end.prevent="const items = Array.from($el.querySelectorAll('[role=menuitem]')); items[items.length - 1]?.focus()"
            >
                <p class="tala-topbar-switcher__heading">Switch workspace</p>
                <div class="fi-dropdown-list tala-topbar-switcher__list" role="group" aria-label="Authorized workspaces">
                    @foreach ($contexts as $contextKey => $context)
                        @php($isCurrent = $currentContext === $contextKey)
                        @php($icon = $roleIcons[$contextKey] ?? 'heroicon-o-identification')
                        @if ($isCurrent)
                            <button
                                type="button"
                                role="menuitem"
                                tabindex="-1"
                                class="fi-dropdown-list-item tala-topbar-switcher__item is-current"
                                aria-current="true"
                                aria-disabled="true"
                                disabled
                            >
                                <x-filament::icon
                                    :icon="$icon"
                                    class="tala-topbar-switcher__item-icon"
                                    aria-hidden="true"
                                />
                                <span class="fi-dropdown-list-item-label tala-topbar-switcher__item-label">
                                    {{ $context['label'] }}
                                </span>
                                <span class="tala-topbar-switcher__current-badge">
                                    <x-filament::icon
                                        icon="heroicon-m-check"
                                        class="tala-topbar-switcher__check-icon"
                                        aria-hidden="true"
                                    />
                                    <span>Current</span>
                                </span>
                            </button>
                        @else
                            <form
                                method="POST"
                                action="{{ route('workspace-chooser.select') }}"
                                class="tala-topbar-switcher__form"
                                data-tala-workspace-switch-form
                                data-person-name="{{ $person }}"
                                data-from-context="{{ $currentContext ?? '' }}"
                                data-from-label="{{ $activeContextLabel ?? '' }}"
                                data-target-context="{{ $contextKey }}"
                                data-target-label="{{ $context['label'] }}"
                                data-reel-labels="{{ json_encode($reelLabels) }}"
                            >
                                @csrf
                                <input type="hidden" name="context" value="{{ $contextKey }}">
                                <button
                                    type="submit"
                                    role="menuitem"
                                    tabindex="-1"
                                    class="fi-dropdown-list-item tala-topbar-switcher__item"
                                >
                                    <x-filament::icon
                                        :icon="$icon"
                                        class="tala-topbar-switcher__item-icon"
                                        aria-hidden="true"
                                    />
                                    <span class="fi-dropdown-list-item-label tala-topbar-switcher__item-label">
                                        {{ $context['label'] }}
                                    </span>
                                    @php($ctxUnread = (int) ($unreadByWorkspace[$contextKey] ?? 0))
                                    @if ($ctxUnread > 0)
                                        <span
                                            class="tala-topbar-switcher__unread-badge tabular-nums"
                                            data-tala-workspace-unread-badge="{{ $contextKey }}"
                                        >
                                            {{ $ctxUnread > 99 ? '99+' : $ctxUnread }}
                                        </span>
                                    @endif
                                </button>
                            </form>
                        @endif
                    @endforeach
                </div>
            </div>
        </x-filament::dropdown>
    @endif
@endif
