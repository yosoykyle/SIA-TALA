@if (($scheduleAlerts ?? []) !== [])
    <section class="tala-task-surface tala-faculty-schedule-alerts overflow-hidden" aria-labelledby="faculty-schedule-updates-heading" data-tala-faculty-schedule-alerts>
        <header class="px-4 py-3 border-b border-[var(--tala-edge)] flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <h2 id="faculty-schedule-updates-heading" class="tala-overview-card-heading">
                <x-filament::icon icon="heroicon-o-bell-alert" aria-hidden="true" />
                <span>Schedule updates</span>
                <x-filament::badge color="primary" class="tabular-nums">{{ count($scheduleAlerts) }}</x-filament::badge>
            </h2>
            @if (count($scheduleAlerts) > 1)
                <x-filament::button
                    type="button"
                    color="gray"
                    size="xs"
                    wire:click="acknowledgeAllScheduleAlerts"
                >
                    Mark all read
                </x-filament::button>
            @endif
        </header>
        <ul class="list-none m-0 p-0 divide-y divide-[var(--tala-edge)]">
            @foreach ($scheduleAlerts as $alert)
                <li wire:key="faculty-schedule-alert-{{ $alert['id'] }}" class="px-4 py-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5">
                    <div class="flex-1 basis-80 min-w-0 grid gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::badge :color="$alert['color']" size="sm">{{ $alert['badge'] }}</x-filament::badge>
                            @if ($alert['time_label'] !== '')
                                <span class="text-xs text-[var(--tala-muted)] tabular-nums">{{ $alert['time_label'] }}</span>
                            @endif
                        </div>
                        <h3 class="text-sm font-semibold text-[var(--tala-text)]">{{ $alert['title'] }}</h3>
                        @if ($alert['body'] !== '')
                            <p class="text-sm text-[var(--tala-muted)]">{{ $alert['body'] }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        @if ($alert['action_url'] !== null && $alert['action_label'] !== null)
                            <x-filament::button
                                tag="a"
                                color="primary"
                                size="xs"
                                icon="heroicon-m-arrow-right"
                                icon-position="after"
                                :href="$alert['action_url']"
                            >
                                {{ $alert['action_label'] }}
                            </x-filament::button>
                        @endif
                        <x-filament::button
                            type="button"
                            color="gray"
                            size="xs"
                            wire:click="acknowledgeScheduleAlert('{{ $alert['id'] }}')"
                        >
                            Dismiss
                        </x-filament::button>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
