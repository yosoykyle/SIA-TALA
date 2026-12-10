@if ($findings !== [])
    <div class="space-y-3" aria-label="Setup findings and next steps">
        @foreach ($findings as $finding)
            <x-tala-access-alert variant="warning" :title="$finding['reason']">
                @if (filled($finding['owner'] ?? null))
                    <p><strong>Owner:</strong> {{ $finding['owner'] }}</p>
                @endif
                @if (filled($finding['next_action'] ?? null))
                    <p><strong>To fix:</strong> {{ $finding['next_action'] }}</p>
                @endif
                @if ($finding['fix'] ?? null)
                    <div class="mt-2">
                        <x-filament::button tag="a" size="sm" color="primary" :href="$finding['fix']['url']" icon="heroicon-m-arrow-right" icon-position="after">
                            {{ $finding['fix']['label'] }}
                        </x-filament::button>
                    </div>
                @endif
            </x-tala-access-alert>
        @endforeach
    </div>
@endif
