<x-filament-panels::page>
    <div
        class="space-y-4"
        x-data="{
            selected: @js($activeTab),
            focused: @js($activeTab),
            tabs: @js(array_keys($this->tabs)),
            focusNext(current) {
                let index = this.tabs.indexOf(current);
                let next = this.tabs[(index + 1) % this.tabs.length];
                this.focusTab(next);
            },
            focusPrev(current) {
                let index = this.tabs.indexOf(current);
                let prev = this.tabs[(index - 1 + this.tabs.length) % this.tabs.length];
                this.focusTab(prev);
            },
            focusFirst() {
                this.focusTab(this.tabs[0]);
            },
            focusLast() {
                this.focusTab(this.tabs[this.tabs.length - 1]);
            },
            focusTab(key) {
                this.focused = key;
                this.$nextTick(() => {
                    let el = document.getElementById('tab-' + key);
                    if (el) el.focus();
                });
            },
            selectTab(key) {
                this.focused = key;
                this.selected = key;
                $wire.call('setActiveTab', key);
                this.$nextTick(() => {
                    let el = document.getElementById('tab-' + key);
                    if (el) el.focus();
                });
            }
        }"
        x-init="$watch('$wire.activeTab', value => { if (value) { selected = value; focused = value; } })"
    >
        <div class="tala-work-tabs tala-work-tabs--full">
            <x-tala-navigation
                label="Governance evidence views"
                compact
                stretch
                role="tablist"
                class="tala-work-tabs__nav"
            >
                @foreach ($this->tabs as $key => $label)
                    <x-filament::tabs.item
                        :active="$activeTab === $key"
                        id="tab-{{ $key }}"
                        role="tab"
                        aria-controls="tabpanel-governance"
                        x-bind:aria-selected="selected === '{{ $key }}' ? 'true' : 'false'"
                        aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}"
                        x-bind:tabindex="focused === '{{ $key }}' ? '0' : '-1'"
                        tabindex="{{ $activeTab === $key ? '0' : '-1' }}"
                        x-bind:class="{ 'fi-active': selected === '{{ $key }}' }"
                        @click="selectTab('{{ $key }}')"
                        @keydown.enter.prevent="selectTab('{{ $key }}')"
                        @keydown.space.prevent="selectTab('{{ $key }}')"
                        @keydown.arrow-right.prevent="focusNext('{{ $key }}')"
                        @keydown.arrow-left.prevent="focusPrev('{{ $key }}')"
                        @keydown.home.prevent="focusFirst()"
                        @keydown.end.prevent="focusLast()"
                        class="min-h-11 shrink-0 whitespace-nowrap"
                    >
                        {{ $label }}
                    </x-filament::tabs.item>
                @endforeach
            </x-tala-navigation>
        </div>

        <div
            id="tabpanel-governance"
            role="tabpanel"
            :aria-labelledby="'tab-' + selected"
            aria-labelledby="tab-{{ $activeTab }}"
            tabindex="0"
            class="focus:outline-none"
        >
            @if ($activeTab === \App\Actions\SystemAdministration\GovernanceEvidenceProjection::PrivacyRetention)
                @php
                    $retention = $this->retentionOverview ?? ['metrics' => [], 'schedule' => []];
                    $metrics = $retention['metrics'];
                    $schedule = $retention['schedule'];

                    $activeStudents = (int) ($metrics['active_students'] ?? 0);
                    $alumniStudents = (int) ($metrics['alumni_students'] ?? 0);
                    $archivedStudents = (int) ($metrics['archived_students'] ?? 0);
                    $closedAdmissions = (int) ($metrics['closed_admissions'] ?? 0);
                    $prunableNotifications = (int) ($metrics['prunable_notifications'] ?? 0);
                    $privateFiles = (int) ($metrics['private_storage_files'] ?? 0);

                    $footprintItems = [
                        [
                            'label' => 'Active learners',
                            'value' => number_format($activeStudents),
                            'meta' => number_format($alumniStudents).' alumni · '.number_format($archivedStudents).' archived',
                            'icon' => 'heroicon-o-academic-cap',
                            'tone' => 'success',
                        ],
                        [
                            'label' => 'Closed admissions',
                            'value' => number_format($closedAdmissions),
                            'meta' => 'Not-admitted or withdrawn',
                            'icon' => 'heroicon-o-archive-box',
                            'tone' => 'default',
                        ],
                        [
                            'label' => 'Auto-prune queue',
                            'value' => number_format($prunableNotifications),
                            'meta' => 'Read alerts 90d+ (nightly 02:30)',
                            'icon' => 'heroicon-o-bell-slash',
                            'tone' => $prunableNotifications > 0 ? 'warning' : 'default',
                        ],
                        [
                            'label' => 'Private storage',
                            'value' => (string) ($metrics['private_storage_display'] ?? '0 B'),
                            'meta' => number_format($privateFiles).' stored '.\Illuminate\Support\Str::plural('file', $privateFiles),
                            'icon' => 'heroicon-o-server-stack',
                            'tone' => 'default',
                        ],
                    ];
                @endphp

                <div class="grid" style="gap: var(--tala-card-gap);">
                    <x-tala-metric-bar :items="$footprintItems" aria-label="SIA record and storage footprint" />

                    <section aria-labelledby="retention-schedule-heading" class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2.5 pt-1">
                            <h2
                                id="retention-schedule-heading"
                                class="text-base font-semibold"
                                style="color: var(--tala-text);"
                            >
                                SIA record retention schedule
                            </h2>
                            <div class="flex flex-wrap items-center gap-1.5" aria-label="Regulatory alignment">
                                <span class="text-xs font-medium" style="color: var(--tala-muted);">Aligned with</span>
                                <x-filament::badge color="gray" size="sm">CHED / TESDA</x-filament::badge>
                                <x-filament::badge color="gray" size="sm">RA 9470</x-filament::badge>
                                <x-filament::badge color="gray" size="sm">BIR</x-filament::badge>
                                <x-filament::badge color="gray" size="sm">RA 10173</x-filament::badge>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 lg:grid-cols-2" style="gap: var(--tala-card-gap);">
                            @foreach ($schedule as $item)
                                @php
                                    $tone = (string) ($item['tone'] ?? 'default');
                                    $badgeColor = match ($tone) {
                                        'success' => 'success',
                                        'warning' => 'warning',
                                        default => 'gray',
                                    };
                                @endphp
                                <article class="tala-task-surface flex h-full flex-col rounded-xl p-5">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="flex min-w-0 items-center gap-3">
                                            <div
                                                @class([
                                                    'flex h-9 w-9 shrink-0 items-center justify-center rounded-full border',
                                                    'border-success-200 bg-success-50 text-success-700 dark:border-success-800/60 dark:bg-success-950/60 dark:text-success-400' => $tone === 'success',
                                                    'border-warning-200 bg-warning-50 text-warning-700 dark:border-warning-800/60 dark:bg-warning-950/60 dark:text-warning-400' => $tone === 'warning',
                                                    'border-gray-200 bg-gray-100 text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300' => ! in_array($tone, ['success', 'warning'], true),
                                                ])
                                            >
                                                <x-filament::icon :icon="$item['icon']" class="h-4 w-4" />
                                            </div>
                                            <div class="min-w-0">
                                                <h3 class="text-sm font-semibold" style="color: var(--tala-text);">
                                                    {{ $item['bucket'] }}
                                                </h3>
                                                <p class="text-xs" style="color: var(--tala-muted);">
                                                    {{ $item['basis'] }}
                                                </p>
                                            </div>
                                        </div>

                                        <span
                                            @class([
                                                'shrink-0 rounded-lg border px-2.5 py-1 text-sm font-bold tabular-nums whitespace-nowrap',
                                                'border-success-200 bg-success-50 text-success-800 dark:border-success-800/60 dark:bg-success-950/60 dark:text-success-300' => $tone === 'success',
                                                'border-warning-200 bg-warning-50 text-warning-800 dark:border-warning-800/60 dark:bg-warning-950/60 dark:text-warning-300' => $tone === 'warning',
                                                'border-gray-200 bg-gray-50 text-gray-900 dark:border-white/10 dark:bg-white/5 dark:text-gray-100' => ! in_array($tone, ['success', 'warning'], true),
                                            ])
                                        >
                                            {{ $item['figure'] }}
                                        </span>
                                    </div>

                                    <p class="mt-2.5 text-sm" style="color: var(--tala-muted);">
                                        {{ $item['summary'] }}
                                    </p>

                                    <dl class="mt-4 grid flex-1 grid-cols-1 items-stretch gap-3 sm:grid-cols-2">
                                        <div class="tala-profile-inset flex h-full min-w-0 flex-col">
                                            <dt class="text-xs font-medium" style="color: var(--tala-muted);">
                                                In this system
                                            </dt>
                                            <dd class="mt-0.5 text-xs font-medium leading-relaxed" style="color: var(--tala-text);">
                                                {{ $item['in_system'] }}
                                            </dd>
                                        </div>
                                        <div class="tala-profile-inset flex h-full min-w-0 flex-col">
                                            <dt class="text-xs font-medium" style="color: var(--tala-muted);">
                                                Outside this system
                                            </dt>
                                            <dd class="mt-0.5 text-xs font-medium leading-relaxed" style="color: var(--tala-text);">
                                                {{ $item['outside_system'] }}
                                            </dd>
                                        </div>
                                    </dl>
                                </article>
                            @endforeach
                        </div>
                    </section>

                    <section class="tala-task-surface rounded-xl p-5" aria-labelledby="sia-disposal-rules-heading">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 id="sia-disposal-rules-heading" class="text-sm font-semibold" style="color: var(--tala-text);">
                                SIA disposal &amp; compliance rules
                            </h2>
                            <x-filament::badge color="gray" size="sm">Read-only policy</x-filament::badge>
                        </div>

                        <dl class="mt-4 grid grid-cols-1 items-stretch gap-3 md:grid-cols-2">
                            <div class="tala-profile-inset flex h-full min-w-0 flex-col space-y-1">
                                <dt class="text-xs font-semibold uppercase tracking-wide" style="color: var(--tala-text);">
                                    No automatic record deletion
                                </dt>
                                <dd class="text-sm leading-relaxed" style="color: var(--tala-muted);">
                                    Automatic record disposal is not enabled in SIA. Follow Servitech Institute Asia's approved privacy and records procedure; this page performs no disposal action.
                                </dd>
                            </div>

                            <div class="tala-profile-inset flex h-full min-w-0 flex-col space-y-1">
                                <dt class="text-xs font-semibold uppercase tracking-wide" style="color: var(--tala-text);">
                                    Compliance owned by SIA
                                </dt>
                                <dd class="text-sm leading-relaxed" style="color: var(--tala-muted);">
                                    External compliance status is not evaluated by SIA. Legal holds, privacy requests, retention sign-offs, and off-site backup custody remain SIA institutional responsibilities.
                                </dd>
                            </div>
                        </dl>
                    </section>
                </div>
            @else
                {{ $this->table }}
            @endif
        </div>
    </div>
</x-filament-panels::page>
