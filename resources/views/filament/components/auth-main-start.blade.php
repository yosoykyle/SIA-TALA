@if ($usesAuthDesigner)
    @php
        $currentPanelId = \Filament\Facades\Filament::getCurrentOrDefaultPanel()?->getId();
        $preferredAuthImage = match ($currentPanelId) {
            'student' => 'student.webp',
            'applicant' => 'applicant.webp',
            default => 'admin.webp',
        };
        $authSlides = \App\Support\CampusGallery::slides($preferredAuthImage);
        $authSlideUrls = array_column($authSlides, 'url');
    @endphp
    <main id="tala-main-content" class="tala-auth-main" tabindex="-1">
        <div class="tala-auth-school">
            <a href="{{ url('/') }}" class="tala-auth-school__link" aria-label="Servitech Institute Asia home">
                <x-tala-panel-brand crest="outlined" />
            </a>
        </div>
        @if ($authSlideUrls !== [])
            <div
                class="tala-auth-slideshow"
                data-auth-slideshow
                data-slides='@json($authSlideUrls)'
                aria-hidden="true"
            ></div>
        @endif
        <x-tala-ambient-backdrop variant="auth" />
        <x-tala-context-entry-notice />
        @if (filled($statusNotice = session('status')))
            <x-tala-access-alert variant="info" class="mb-4" role="status">
                <p>{{ $statusNotice }}</p>
            </x-tala-access-alert>
        @endif
@else
    @if ($isMandatoryMfaSetup ?? false)
        <x-tala-ambient-backdrop />
    @endif
    @include('filament.components.content-anchor')
@endif
