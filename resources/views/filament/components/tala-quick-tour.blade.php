@props([
    'role' => 'student',
    'title' => null,
    'inviteId' => null,
])

@php
    $tourUserId = auth()->id();
    $resolvedRole = (string) $role;
    $resolvedId = $inviteId ?? ($resolvedRole === 'student' ? 'tala-student-tour-invite' : "tala-{$resolvedRole}-tour-invite");
    $defaultTitles = [
        'student' => 'New to Student Hub? Take a short guided look at your workspace landmarks.',
        'applicant' => 'New to the Applicant Portal? Take a short guided look at your application workspace.',
        'faculty' => 'New to the Faculty Workspace? Take a short guided look at your teaching landmarks.',
        'registrar' => 'New to the Registrar Workspace? Take a short guided look at admissions, enrollment, and academic setup.',
        'accounting' => 'New to the Accounting Workspace? Take a short guided look at student accounts, fee plans, and payment channels.',
        'academic-head' => 'New to the Academic Head Workspace? Take a short guided look at your academic oversight landmarks.',
        'system-super-admin' => 'New to System Administration? Take a short guided look at access, public content, health, and audit landmarks.',
    ];
    $resolvedTitle = $title ?? ($defaultTitles[$resolvedRole] ?? 'Take a short guided look at your workspace landmarks.');
@endphp

@if ($tourUserId !== null)
    <aside
        id="{{ $resolvedId }}"
        class="tala-quick-tour-invite"
        data-tala-quick-tour
        data-tour-user-id="{{ $tourUserId }}"
        data-tour-role="{{ $resolvedRole }}"
        data-tour-version="1"
        aria-labelledby="{{ $resolvedId }}-title"
        hidden
    >
        <div class="tala-quick-tour-invite__copy">
            <span class="tala-quick-tour-invite__badge">Quick tour</span>
            <p id="{{ $resolvedId }}-title" class="tala-quick-tour-invite__title">
                {{ $resolvedTitle }}
            </p>
        </div>
        <div class="tala-quick-tour-invite__actions">
            <x-filament::button
                size="sm"
                color="primary"
                class="tala-quick-tour-invite__start"
                data-tour-start
            >
                Take a quick tour
            </x-filament::button>
            <x-filament::button
                size="sm"
                color="gray"
                outlined
                class="tala-quick-tour-invite__dismiss"
                data-tour-dismiss
                aria-label="Dismiss quick tour invitation"
            >
                Dismiss
            </x-filament::button>
        </div>
    </aside>
@endif
