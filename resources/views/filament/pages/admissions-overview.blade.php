<x-filament-panels::page>
    @php
        $reviewCount = $queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::NeedsReview] ?? 0;
        $clearanceCount = $queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::RegistrarClearance] ?? 0;
        $primaryAdmissionsQueue = match (true) {
            $reviewCount > 0 => 'review',
            $clearanceCount > 0 => 'clearance',
            default => null,
        };
    @endphp
    <div class="tala-workspace-launcher">
        <p class="tala-workspace-launcher__scope">Across all terms</p>
        <section class="tala-task-surface p-4" aria-labelledby="student-type-title">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="student-type-title" class="text-sm font-semibold">Student type</h2>
                <p class="text-xs text-[var(--tala-muted)]">{{ $studentTypeLabel ? 'Counts and queue links show '.\Illuminate\Support\Str::lower($studentTypeLabel).' only.' : 'Active cases. Closed applications are not counted.' }}</p>
            </div>
            <x-tala-navigation label="Filter Admissions by student type" stretch>
                @foreach ($studentTypeTabs as $tab)
                    @continue(! $tab['available'])
                    @php($isSelected = $this->type === $tab['type'])
                    <x-filament::tabs.item
                        wire:key="student-type-{{ $tab['type'] ?? 'all' }}"
                        :active="$isSelected"
                        :icon="$tab['icon'] ?? null"
                        :badge="(string) $tab['cases']['total']"
                        badge-color="gray"
                        wire:click="selectStudentType(@js($tab['type']))"
                    >
                        {{ $tab['label'] }}
                    </x-filament::tabs.item>
                @endforeach
            </x-tala-navigation>
        </section>
        <nav class="tala-workspace-launcher__main tala-workspace-launcher__main--two-up" aria-label="Admissions work">
            <x-workspace-card
                :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::NeedsReview)"
                label="Needs review"
                :figure="$reviewCount"
                :figure-label="\Illuminate\Support\Str::plural('application', $reviewCount).' awaiting review'"
                action="Review applications"
                :action-color="$primaryAdmissionsQueue === 'review' ? 'primary' : 'gray'"
            >
                @if ($reviewCount === 0)<p class="tala-workspace-card__note">No applications waiting.</p>@endif
            </x-workspace-card>
            <x-workspace-card
                :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::RegistrarClearance)"
                label="Registrar clearance"
                :figure="$clearanceCount"
                :figure-label="\Illuminate\Support\Str::plural('application', $clearanceCount).' ready to be cleared'"
                action="Clear applications"
                :action-color="$primaryAdmissionsQueue === 'clearance' ? 'primary' : 'gray'"
            >
                @if ($clearanceCount === 0)<p class="tala-workspace-card__note">No applications waiting on clearance.</p>@endif
            </x-workspace-card>
        </nav>
        <section class="tala-workspace-launcher__supporting" aria-labelledby="other-admissions-title">
            <h2 id="other-admissions-title">Other queues</h2>
            <nav class="tala-task-surface tala-workspace-launcher__other tala-workspace-launcher__other--plain-list" aria-label="Other Admissions queues">
                <x-workspace-card compact :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::WaitingForApplicant)" icon="heroicon-o-clock" label="Waiting for applicant" description="Corrections sent back; the applicant acts next." :count="$queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::WaitingForApplicant]" />
                <x-workspace-card compact :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::ReadyForEnrollment)" icon="heroicon-o-check-circle" label="Ready for enrollment" description="Cleared applicants tracking toward official enrollment." :count="$queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::ReadyForEnrollment]" />
                <x-workspace-card compact :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::Expired)" icon="heroicon-o-exclamation-triangle" label="Expired applications" description="Missed a paper or payment deadline; re-admit with a new deadline." :count="$queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::Expired]" />
                <x-workspace-card compact :href="$this->queueUrl(\App\Queries\Admissions\AdmissionQueueCounts::Closed)" icon="heroicon-o-archive-box" label="Closed applications" description="Withdrawn, rejected, or closed when the admission period ended." :count="$queueCounts[\App\Queries\Admissions\AdmissionQueueCounts::Closed]" />
            </nav>
        </section>
    </div>
</x-filament-panels::page>
