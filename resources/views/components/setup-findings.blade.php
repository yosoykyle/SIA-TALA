@props([
    'findings' => [],
    'label' => 'Setup findings and next steps',
    'actionLabel' => 'To fix',
])

@if ($findings !== [])
    <ol {{ $attributes->class(['tala-setup-findings']) }} aria-label="{{ $label }}" role="list">
        @foreach ($findings as $finding)
            <li class="tala-setup-finding">
                <div class="tala-setup-finding__body">
                    <x-filament::icon icon="heroicon-m-exclamation-triangle" class="tala-setup-finding__icon" aria-hidden="true" />
                    <div class="tala-setup-finding__copy">
                        <div class="tala-setup-finding__head">
                            <p class="tala-setup-finding__reason"><span class="sr-only">Problem: </span>{{ $finding['reason'] }}</p>
                            @if (filled($finding['owner'] ?? null))
                                <span class="tala-setup-finding__owner">Owner: {{ $finding['owner'] }}</span>
                            @endif
                        </div>
                        @if (filled($finding['next_action'] ?? null))
                            <p class="tala-setup-finding__action">
                                <span class="tala-setup-finding__label">{{ $actionLabel }}</span>
                                {{ $finding['next_action'] }}
                            </p>
                        @endif
                    </div>
                </div>
                @if ($finding['fix'] ?? null)
                    <div class="tala-setup-finding__aside">
                        <x-filament::button tag="a" size="sm" color="primary" :href="$finding['fix']['url']" icon="heroicon-m-arrow-right" icon-position="after" class="tala-setup-finding__fix">
                            {{ $finding['fix']['label'] }}
                        </x-filament::button>
                    </div>
                @endif
            </li>
        @endforeach
    </ol>
@endif
