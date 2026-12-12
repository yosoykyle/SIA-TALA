@php
    $user = auth()->user();
    $userName = null;
    $userEmail = null;
    $userInitials = null;
    $userPhotoUrl = null;
    $userIdentifier = null;
    $userIdentifierLabel = null;

    if ($user instanceof \App\Models\User) {
        $user->loadMissing(['staffAccessProfile', 'studentProfile', 'currentAdmissionApplication']);
        $userName = \App\Filament\Resources\Users\Tables\UsersTable::displayName($user);
        $userEmail = (string) $user->email;
        $userInitials = \App\Filament\Resources\Users\Tables\UsersTable::initials($user);
        $userPhotoUrl = $user->getFilamentAvatarUrl();

        if ($user->isStaffCapable() && filled($user->staffAccessProfile?->staff_identifier)) {
            $userIdentifier = (string) $user->staffAccessProfile->staff_identifier;
            $userIdentifierLabel = 'Staff ID';
        } elseif ($user->hasRole('student') && filled($user->studentProfile?->student_number)) {
            $userIdentifier = (string) $user->studentProfile->student_number;
            $userIdentifierLabel = 'Student number';
        } elseif (filled($user->currentAdmissionApplication?->application_reference)) {
            $userIdentifier = (string) $user->currentAdmissionApplication->application_reference;
            $userIdentifierLabel = 'Application reference';
        }
    }

    $roleDescriptions = [
        \App\Models\User::StaffRoleSystemSuperAdmin => 'Manage user accounts, public content, system health, and audit logs.',
        \App\Models\User::StaffRoleRegistrar => 'Review admissions, manage enrollments, curricula, terms, and student records.',
        \App\Models\User::StaffRoleAccounting => 'Configure fee plans, verify payments, and manage student accounts.',
        \App\Models\User::StaffRoleFaculty => 'View teaching schedules, set availability, and submit class grades.',
        \App\Models\User::StaffRoleAcademicHead => 'Inspect term readiness, curricula, timetables, and student progress.',
        'student' => 'Check enrollment, class schedule, grades, and tuition account.',
        'applicant' => 'Complete your admission application and track review updates.',
    ];

    $roleIcons = [
        \App\Models\User::StaffRoleSystemSuperAdmin => 'heroicon-o-shield-check',
        \App\Models\User::StaffRoleRegistrar => 'heroicon-o-clipboard-document-list',
        \App\Models\User::StaffRoleAccounting => 'heroicon-o-banknotes',
        \App\Models\User::StaffRoleFaculty => 'heroicon-o-academic-cap',
        \App\Models\User::StaffRoleAcademicHead => 'heroicon-o-chart-bar',
        'student' => 'heroicon-o-user',
    ];
@endphp

<div class="tala-workspace-chooser">
    <a class="tala-skip-link" href="#tala-main-content">Skip to main content</a>
    @auth
        @include('filament.components.sign-out-confirmation', ['logoutUrl' => route('auth.sign-out')])
    @endauth

    @if ($userName !== null && $userEmail !== null)
        <x-record-identity
            :name="$userName"
            :program="$userEmail"
            :number="$userIdentifier"
            :number-label="$userIdentifierLabel"
            :show-number-label="filled($userIdentifierLabel)"
            :initials="$userInitials"
            role="group"
            aria-label="Signed-in account"
            class="tala-record-identity--access tala-workspace-account"
        >
            <x-slot:avatar>
                <div class="student-profile-avatar" aria-hidden="true">
                    @if ($userPhotoUrl)
                        <img
                            src="{{ $userPhotoUrl }}"
                            alt=""
                            width="56"
                            height="56"
                            decoding="async"
                            onerror="this.hidden = true; if (this.nextElementSibling) { this.nextElementSibling.hidden = false; }"
                        >
                        <span hidden>{{ $userInitials }}</span>
                    @else
                        {{ $userInitials }}
                    @endif
                </div>
            </x-slot:avatar>
            <x-slot:actions>
                <x-filament::button
                    type="button"
                    color="gray"
                    outlined
                    size="sm"
                    icon="heroicon-o-arrow-right-on-rectangle"
                    x-data
                    x-on:click="$dispatch('open-modal', { id: 'tala-sign-out' })"
                    aria-haspopup="dialog"
                >
                    Sign out
                </x-filament::button>
            </x-slot:actions>
        </x-record-identity>
    @endif

    @error('context')
        <x-tala-access-alert variant="danger" class="mt-4" role="alert">
            <p id="workspace-choice-error">{{ $message }} Review the current choices or ask a System Administrator to check your access.</p>
        </x-tala-access-alert>
    @enderror

    @if (! empty($contexts))
        <ul
            @class(['tala-workspace-grid', 'tala-workspace-grid--scrollable' => count($contexts) > 2])
            aria-label="Available workspaces"
            @if (count($contexts) > 2) tabindex="0" @endif
            @error('context') aria-describedby="workspace-choice-error" @enderror
        >
            @foreach ($contexts as $key => $context)
                <li>
                    <form method="POST" action="{{ route('workspace-chooser.select') }}">
                        @csrf
                        <x-filament::button
                            type="submit"
                            color="gray"
                            outlined
                            name="context"
                            :value="$key"
                            class="tala-workspace-choice"
                            :aria-labelledby="'workspace-title-'.$key"
                            :aria-describedby="'workspace-desc-'.$key"
                        >
                            <span class="tala-workspace-choice__icon" aria-hidden="true">
                                <x-filament::icon :icon="$roleIcons[$key] ?? 'heroicon-o-identification'" />
                            </span>
                            <span class="tala-workspace-choice__body">
                                <span class="tala-workspace-choice__title" id="workspace-title-{{ $key }}">{{ $context['label'] }}</span>
                                <span class="tala-workspace-choice__desc" id="workspace-desc-{{ $key }}">{{ $roleDescriptions[$key] ?? 'Open this authorized workspace.' }}</span>
                            </span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="tala-workspace-choice__arrow" aria-hidden="true" />
                        </x-filament::button>
                    </form>
                </li>
            @endforeach
        </ul>
        @if (count($contexts) > 2)
            <p class="tala-workspace-scroll-hint">Scroll to see all {{ count($contexts) }} workspaces.</p>
        @endif
    @else
        <div class="tala-workspace-empty-panel mt-6" role="status">
            <h2 class="text-base font-semibold">No workspace is currently authorized</h2>
            <p class="mt-2 text-sm leading-relaxed">Your current account records provide no active workspace assignment. Ask a System Administrator to review your account access. System Administration manages account roles and workspace access; this selection screen cannot grant access permissions.</p>
            <p class="mt-3 text-sm tala-access-muted">To request access, contact System Administration or use school support below. You may also sign out and switch accounts.</p>
        </div>
    @endif

</div>
