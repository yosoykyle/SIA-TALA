<x-filament-panels::page :class="$this->viewTab === 'inc-corrections' ? 'tala-inc-page' : ''">
    @if ($this->viewTab === 'overview')
        <div class="tala-workspace-launcher">
            <p class="tala-workspace-launcher__scope">Across all terms</p>
            @php($classGradesPriority = $overviewCounts['submitted'] > 0 || $overviewCounts['incomplete'] === 0)
            @php($incPriority = ! $classGradesPriority && $overviewCounts['incomplete'] > 0)
            <nav class="tala-workspace-launcher__main" aria-label="Grade work">
                <x-workspace-card :featured="$classGradesPriority" :action-color="$classGradesPriority ? 'primary' : 'gray'" :href="$overviewCounts['submitted'] > 0 ? $this::getUrl(['viewTab' => 'grade-review', 'filters' => ['state' => ['value' => \App\Models\GradeRoster::StateSubmitted]]]) : $this::getUrl(['viewTab' => 'grade-review'])" icon="heroicon-o-document-check" label="Class grades"
                    :figure="$overviewCounts['submitted']" :figure-label="\Illuminate\Support\Str::plural('class roster', $overviewCounts['submitted']).' awaiting review'"
                    description="Review, return, or release submitted class rosters." action="Review class grades">
                    @if ($overviewCounts['submitted'] === 0)<p class="tala-workspace-card__note">No class submissions waiting.</p>@endif
                </x-workspace-card>
                <x-workspace-card :featured="$incPriority" :action-color="$incPriority ? 'primary' : 'gray'" :href="$this::getUrl(['viewTab' => 'inc-corrections'])" icon="heroicon-o-arrow-path-rounded-square" :label="'INC & Corrections'"
                    :figure="$overviewCounts['incomplete']" :figure-label="'incomplete course '.\Illuminate\Support\Str::plural('result', $overviewCounts['incomplete'])"
                    description="Review and release INC completions and grade corrections." note="INC means incomplete." action="Open results" />
                <x-workspace-card :action-color="'gray'" :href="$this::getUrl(['viewTab' => 'academic-progress'])" icon="heroicon-o-identification" label="Student records"
                    description="Onboard continuing students, review released grades, averages, and academic progress." note="Import cohorts, manage prior records, or find a student." action="Open student records" />
            </nav>
            <section class="tala-workspace-launcher__supporting" aria-labelledby="other-records-title">
                <h2 id="other-records-title">Other records</h2>
                <nav class="tala-task-surface tala-workspace-launcher__other" aria-label="Other records">
                    <x-workspace-card compact :href="$this::getUrl(['viewTab' => 'lifecycle'])" icon="heroicon-o-arrow-path" label="Lifecycle" description="Leave, transfers and student status." />
                    <x-workspace-card compact :href="$this::getUrl(['viewTab' => 'completion-tor'])" icon="heroicon-o-document-text" :label="'Completion & TOR'" description="Graduation records and transcript requests." />
                </nav>
            </section>
        </div>
    @elseif (in_array($this->viewTab, ['grade-review', 'inc-corrections', 'academic-progress'], true))
        @if ($this->viewTab === 'academic-progress' && ($irregularCount = $this->irregularReviewCount()) > 0 && ($this->tableFilters['standing_queue']['value'] ?? null) !== 'needs_irregular_review')
            <x-tala-access-alert
                tone="warning"
                :heading="$irregularCount.' '.\Illuminate\Support\Str::plural('student', $irregularCount).' waiting for Irregular review'"
                icon="heroicon-o-exclamation-triangle"
            >
                <p>Review flagged Irregular standing records to confirm prior subjects or failure origins.</p>
                <div class="mt-2">
                    <x-filament::button size="sm" color="gray" outlined wire:click="filterIrregularReview" wire:loading.attr="disabled" wire:target="filterIrregularReview">
                        Show students needing review
                    </x-filament::button>
                </div>
            </x-tala-access-alert>
        @endif
        {{ $this->table }}
    @endif
</x-filament-panels::page>
