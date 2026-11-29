<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
    @endassets
    @php
        $identity = $this->profileIdentity();
        $hasPhoto = filled($this->getUser()->avatar_path);
        $isStudentPanel = ($identity['isStudentPanel'] ?? false) === true;
    @endphp
    <div class="student-information student-profile-page tala-account-profile">
        @if ($isStudentPanel && filled($identity['studentProfileUrl'] ?? null))
            <x-tala-navigation label="Profile sections" stretch class="student-workspace-nav">
                <x-filament::tabs.item
                    tag="a"
                    :href="$identity['studentProfileUrl']"
                    :active="false"
                    icon="heroicon-o-identification"
                >
                    Student profile
                </x-filament::tabs.item>
                <x-filament::tabs.item
                    tag="a"
                    :href="$identity['accountProfileUrl']"
                    :active="true"
                    icon="heroicon-o-shield-check"
                >
                    Account &amp; security
                </x-filament::tabs.item>
            </x-tala-navigation>
        @endif

        <x-record-identity
            :name="$identity['name']"
            :number="$identity['identifier']"
            :number-label="$identity['identifierLabel']"
            :show-number-label="filled($identity['identifierLabel'])"
            :program="$identity['email']"
            :initials="$identity['initials']"
            :photo-url="$identity['photoUrl']"
            role="group"
            aria-label="Account profile"
        >
            <x-slot:status>
                @foreach ($identity['roleBadges'] as $badge)
                    <x-filament::badge :color="$badge['color']" :icon="$badge['icon']">
                        {{ $badge['label'] }}
                    </x-filament::badge>
                @endforeach
            </x-slot:status>
            <x-slot:actions>
                {{ $this->changePhotoAction }}
                @if ($hasPhoto)
                    {{ $this->removePhotoAction }}
                @endif
                @if (! $isStudentPanel && $identity['studentProfileUrl'])
                    <x-filament::button tag="a" :href="$identity['studentProfileUrl']" color="gray" icon="heroicon-o-identification">
                        Student details
                    </x-filament::button>
                @endif
                @if ($identity['switchWorkspaceUrl'])
                    <x-filament::button tag="a" :href="$identity['switchWorkspaceUrl']" color="gray" icon="heroicon-o-arrows-right-left">
                        Switch workspace
                    </x-filament::button>
                @endif
            </x-slot:actions>
        </x-record-identity>

        {{ $this->content }}
    </div>
</x-filament-panels::page>
