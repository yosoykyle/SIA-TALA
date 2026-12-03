@php
    $matrixSummary = is_array($matrixPreview['summary'] ?? null) ? $matrixPreview['summary'] : null;
    $matrixChanges = is_array($matrixPreview['changes'] ?? null) ? $matrixPreview['changes'] : [];
    $matrixErrors = is_array($matrixPreview['errors'] ?? null) ? $matrixPreview['errors'] : [];
    $changesTotal = (int) ($matrixSummary['changes_total'] ?? 0);
    $upgradesCount = (int) ($matrixSummary['upgrades_count'] ?? 0);
    $newCreditsCount = (int) ($matrixSummary['new_credits_count'] ?? 0);
    $studentsAffected = (int) ($matrixSummary['students_with_changes'] ?? 0);
    $errorCount = (int) ($matrixSummary['error_count'] ?? 0);
    $sheetsScanned = (int) ($matrixSummary['sheets_scanned'] ?? 0);
    $selectedPeriods = is_array($matrixSelectedPeriods ?? null) ? $matrixSelectedPeriods : [];
    $tabCount = count($selectedPeriods);
    $periodPresets = is_array($matrixPeriodPresets ?? null) ? $matrixPeriodPresets : [];
    $isCurriculumLocked = ! ($matrixOverrideCurriculum ?? false) && ($matrixResolvedCurriculum instanceof \App\Models\CurriculumVersion);
    $canDownloadWorkbook = ($matrixSelectedCurriculum instanceof \App\Models\CurriculumVersion) && $tabCount > 0;
    $sectionOptions = is_array($matrixSectionOptions ?? null) ? $matrixSectionOptions : [];

    $matrixSheetTab = $matrixSheetTab ?? 'all';
    $matrixSearch = $matrixSearch ?? '';
    $matrixTreatmentFilter = $matrixTreatmentFilter ?? 'all';
    $matrixPerPage = $matrixPerPage ?? 25;
    $matrixAcademicYearLabel = $matrixAcademicYearLabel ?? '';
    $matrixSourceSchool = $matrixSourceSchool ?? '';

    $matrixPreviewView = $matrixPreviewView ?? [
        'sheets' => [],
        'active_sheet_tab' => 'all',
        'chip_counts' => [
            'all' => $changesTotal,
            'upgrades' => $upgradesCount,
            'new' => $newCreditsCount,
            'deficiencies' => 0,
            'tc' => 0,
            'errors' => $errorCount,
        ],
        'changes_items' => $matrixChanges,
        'error_items' => $matrixErrors,
        'hidden_errors_count' => 0,
        'total_matching' => $changesTotal,
        'page_state' => [
            'from' => $changesTotal > 0 ? 1 : 0,
            'to' => $changesTotal,
            'total' => $changesTotal,
            'page' => 1,
            'lastPage' => 1,
        ],
        'has_active_filters' => false,
    ];

    $matrixSheets = $matrixPreviewView['sheets'] ?? [];
    $activeSheetTab = (string) ($matrixPreviewView['active_sheet_tab'] ?? 'all');
    $matrixChipCounts = $matrixPreviewView['chip_counts'] ?? [];
    $changesItems = $matrixPreviewView['changes_items'] ?? [];
    $errorItems = $matrixPreviewView['error_items'] ?? [];
    $hiddenErrorsCount = (int) ($matrixPreviewView['hidden_errors_count'] ?? 0);
    $matrixPageState = $matrixPreviewView['page_state'] ?? ['from' => 0, 'to' => 0, 'total' => 0, 'page' => 1, 'lastPage' => 1];
    $matrixHasActiveFilters = ! empty($matrixPreviewView['has_active_filters']);
    $canApplyMatrix = $matrixHasFile && $changesTotal > 0 && $matrixUploadError === null;
@endphp

<div class="tala-import-workspace">
    {{-- Post-Commit Grade Workbook Summary --}}
    @if ($lastMatrixSummary !== null)
        <x-tala-access-alert variant="success" title="Prior grades updated">
            <p>
                Applied <strong>{{ $lastMatrixSummary['total_applied'] }}</strong> prior {{ \Illuminate\Support\Str::plural('grade', $lastMatrixSummary['total_applied']) }}
                ({{ $lastMatrixSummary['updated_cells'] }} upgraded, {{ $lastMatrixSummary['created_cells'] }} newly recorded) across
                <strong>{{ $lastMatrixSummary['students_affected'] }}</strong> {{ \Illuminate\Support\Str::plural('student', $lastMatrixSummary['students_affected']) }}.
                Completion readiness and official transcript snapshots have been refreshed automatically.
            </p>
        </x-tala-access-alert>
    @endif

    {{-- Step A: Download Pre-filled Multi-Tab Prior Grade Workbook --}}
    <section class="tala-import-card" aria-labelledby="matrix-download-heading">
        <header class="tala-import-card__header">
            <div>
                <h2 id="matrix-download-heading" tabindex="-1">Download prior grade workbook (.xlsx)</h2>
                <p class="tala-import-card__subtitle">
                    Choose a Program and Batch to auto-lock the matching curriculum, then download one unified Excel workbook with one tab per Year &middot; Term and auto-derived Academic Year headers.
                </p>
            </div>
        </header>

        <div class="tala-import-card__body">
            <div class="tala-import-scope-bar">
                {{-- 1. Program --}}
                <div class="tala-import-field">
                    <label for="matrix-program" class="tala-import-field__label">
                        1. Program <span class="tala-import-required" aria-hidden="true">*</span>
                    </label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select
                            id="matrix-program"
                            wire:model.live="matrixProgramId"
                        >
                            <option value="">Select program...</option>
                            @foreach ($programs as $programOption)
                                <option value="{{ $programOption->id }}">
                                    {{ $programOption->code }} — {{ $programOption->name }}@if (! $programOption->is_active) (Teach-out)@endif
                                </option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>

                {{-- 2. Batch (Entry Academic Year) --}}
                <div class="tala-import-field">
                    <label for="matrix-entry-ay" class="tala-import-field__label">
                        2. Batch (Entry Academic Year)
                    </label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select
                            id="matrix-entry-ay"
                            wire:model.live="matrixEntryAcademicYearId"
                        >
                            <option value="">All entry years / unmapped batch</option>
                            @foreach ($matrixAcademicYears as $ayOption)
                                <option value="{{ $ayOption['id'] }}">{{ $ayOption['label'] }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <p class="tala-import-field__help">
                        Auto-locks the assigned curriculum and derives per-tab AY labels (e.g. Year 2 = Entry AY + 1).
                    </p>
                </div>

                {{-- Auto-resolved & Locked Curriculum Pill (with quiet shifter/unmapped override) --}}
                <div class="tala-import-field tala-import-field--wide">
                    <div class="tala-import-mapping-card__head">
                        <span class="tala-import-field__label">
                            Curriculum Version <span class="tala-import-required" aria-hidden="true">*</span>
                        </span>

                        @if ($isCurriculumLocked)
                            <x-filament::button
                                type="button"
                                size="xs"
                                color="gray"
                                outlined
                                wire:click="toggleMatrixCurriculumOverride"
                            >
                                Change curriculum (shifters/unmapped)
                            </x-filament::button>
                        @elseif ($matrixResolvedCurriculum instanceof \App\Models\CurriculumVersion)
                            <x-filament::button
                                type="button"
                                size="xs"
                                color="gray"
                                outlined
                                wire:click="toggleMatrixCurriculumOverride"
                            >
                                Use batch default ({{ $matrixResolvedCurriculum->version_code }})
                            </x-filament::button>
                        @endif
                    </div>

                    @if ($isCurriculumLocked)
                        <div class="tala-import-scope-pill-strip" role="status" aria-live="polite">
                            <span class="tala-import-pill-mapped">
                                <x-filament::icon icon="heroicon-m-lock-closed" class="tala-import-pill-mapped__icon" aria-hidden="true" />
                                {{ $matrixResolvedCurriculum->version_code }} &middot; {{ \App\Models\CurriculumVersion::stateOptions()[$matrixResolvedCurriculum->state] ?? $matrixResolvedCurriculum->state }}
                            </span>
                            <span class="tala-import-preview__term-chip">
                                {{ $matrixResolvedCurriculum->batchLabel() }}
                            </span>
                        </div>
                        <p class="tala-import-field__help">
                            Auto-resolved and locked from this Program &amp; Batch assignment.
                        </p>
                    @else
                        <x-filament::input.wrapper>
                            <x-filament::input.select
                                id="matrix-curriculum"
                                wire:model.live="matrixCurriculumVersionId"
                            >
                                <option value="">Select curriculum...</option>
                                @foreach ($matrixCurricula as $cvOption)
                                    <option value="{{ $cvOption->id }}">
                                        {{ $cvOption->version_code }} — {{ $cvOption->batchLabel() }} ({{ \App\Models\CurriculumVersion::stateOptions()[$cvOption->state] ?? $cvOption->state }})
                                    </option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        @if (! ($matrixResolvedCurriculum instanceof \App\Models\CurriculumVersion))
                            <p class="tala-import-field__help">
                                No curriculum batch link found for this entry year — select a curriculum manually.
                            </p>
                        @else
                            <p class="tala-import-field__help">
                                Manual curriculum override active (for shifters or non-standard cohorts).
                            </p>
                        @endif
                    @endif
                </div>

                {{-- 3. Prior Terms Range (Quick Presets + From -> Through Period) --}}
                @if ($periodPresets !== [])
                    <div class="tala-import-field tala-import-field--wide">
                        <span class="tala-import-field__label">Quick period range</span>
                        <div class="tala-import-presets" role="group" aria-label="Quick period range presets">
                            @foreach ($periodPresets as $preset)
                                <button
                                    type="button"
                                    wire:click="applyMatrixPeriodPreset('{{ $preset['key'] }}')"
                                    aria-pressed="{{ ! empty($preset['active']) ? 'true' : 'false' }}"
                                    @class(['tala-import-chip', 'is-active' => ! empty($preset['active'])])
                                >
                                    {{ $preset['label'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="tala-import-field">
                    <label for="matrix-from-term" class="tala-import-field__label">
                        3. From Period <span class="tala-import-required" aria-hidden="true">*</span>
                    </label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select
                            id="matrix-from-term"
                            wire:model.live="matrixFromTermKey"
                        >
                            <option value="">Select start period...</option>
                            @foreach ($matrixTermOptions as $termOpt)
                                <option value="{{ $termOpt['key'] }}">
                                    {{ $termOpt['label'] }} ({{ $termOpt['subject_count'] }} {{ \Illuminate\Support\Str::plural('subject', $termOpt['subject_count']) }})
                                </option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>

                <div class="tala-import-field">
                    <label for="matrix-term" class="tala-import-field__label">
                        Through Period <span class="tala-import-required" aria-hidden="true">*</span>
                    </label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select
                            id="matrix-term"
                            wire:model.live="matrixTermKey"
                        >
                            <option value="">Select ending period...</option>
                            @foreach ($matrixTermOptions as $termOpt)
                                <option value="{{ $termOpt['key'] }}">
                                    {{ $termOpt['label'] }} ({{ $termOpt['subject_count'] }} {{ \Illuminate\Support\Str::plural('subject', $termOpt['subject_count']) }})
                                </option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <p class="tala-import-field__help">
                        Pick the same period in From &amp; Through to export a single-term workbook.
                    </p>
                </div>

                {{-- Optional Section Filter (shown ONLY when batch already has TALA Enrollment rows with sections) --}}
                @if ($sectionOptions !== [])
                    <div class="tala-import-field tala-import-field--wide">
                        <label for="matrix-student-section" class="tala-import-field__label">
                            Filter by enrolled Section (optional)
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select
                                id="matrix-student-section"
                                wire:model.live="matrixStudentSectionId"
                            >
                                <option value="">All students in batch</option>
                                @foreach ($sectionOptions as $secId => $secLabel)
                                    <option value="{{ $secId }}">{{ $secLabel }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <p class="tala-import-field__help">
                            Optional filter for batches with existing TALA enrollments. Leave as &ldquo;All students in batch&rdquo; to include irregular and unassigned students.
                        </p>
                    </div>
                @endif
            </div>

            @if ($selectedPeriods !== [])
                @php
                    $visiblePeriods = array_slice($selectedPeriods, 0, 6);
                    $hiddenPeriods = array_slice($selectedPeriods, 6);
                @endphp
                <div class="tala-import-scope-pill-strip" role="region" aria-label="Workbook sheets to include" x-data="{ showAllTabs: false }">
                    @foreach ($visiblePeriods as $periodItem)
                        <span class="tala-import-preview__term-chip">
                            {{ $periodItem['tab_name'] }}@if (filled($periodItem['derived_ay'])) &middot; {{ $periodItem['derived_ay'] }}@endif
                        </span>
                    @endforeach
                    @foreach ($hiddenPeriods as $periodItem)
                        <span class="tala-import-preview__term-chip" x-show="showAllTabs" x-cloak>
                            {{ $periodItem['tab_name'] }}@if (filled($periodItem['derived_ay'])) &middot; {{ $periodItem['derived_ay'] }}@endif
                        </span>
                    @endforeach
                    @if ($hiddenPeriods !== [])
                        <button
                            type="button"
                            class="tala-import-pill-action"
                            x-on:click="showAllTabs = !showAllTabs"
                            x-bind:aria-expanded="showAllTabs.toString()"
                            x-text="showAllTabs ? 'Show fewer' : '+{{ count($hiddenPeriods) }} more tabs'"
                        >+{{ count($hiddenPeriods) }} more tabs</button>
                    @endif
                    <span class="tala-import-pill-optional">Includes Instructions sheet</span>
                </div>
            @endif

            <div class="tala-import-template-bar">
                <div class="tala-import-template-bar__copy">
                    <strong>
                        {{ $matrixCohortCount }} {{ \Illuminate\Support\Str::plural('student', $matrixCohortCount) }} &middot;
                        {{ $tabCount }} term {{ \Illuminate\Support\Str::plural('tab', $tabCount) }} &middot;
                        {{ $matrixSubjectCount }} {{ \Illuminate\Support\Str::plural('subject', $matrixSubjectCount) }}
                    </strong>
                    <span>Pre-fills existing grades, sorts Irregular &amp; zero-credit students first, and includes an Instructions sheet.</span>
                </div>
                <div class="tala-import-template-bar__actions">
                    <x-filament::button
                        type="button"
                        size="sm"
                        color="primary"
                        icon="heroicon-o-arrow-down-tray"
                        wire:click="downloadGradeMatrix"
                        :disabled="! $canDownloadWorkbook"
                        wire:loading.attr="disabled"
                        wire:target="downloadGradeMatrix"
                    >
                        Download grade workbook (.xlsx)
                    </x-filament::button>
                </div>
            </div>
        </div>
    </section>

    {{-- Step B: Upload Completed Grade Workbook & Review Changes --}}
    <section class="tala-import-card" aria-labelledby="matrix-upload-heading">
        <header class="tala-import-card__header">
            <div>
                <h2 id="matrix-upload-heading" tabindex="-1">Upload filled grade workbook &amp; review changes</h2>
                <p class="tala-import-card__subtitle">
                    Upload your edited multi-tab workbook (.xlsx) or single-sheet file (.xlsx / .csv). All tabs are previewed and committed in one pass; blank cells never delete existing records.
                </p>
            </div>
        </header>

        <div class="tala-import-card__body">
            <div
                class="tala-import-dropzone-wrap"
                x-data="{
                    dragging: false,
                    uploading: false,
                    progress: 0,
                    handleDrop(e) {
                        this.dragging = false;
                        const files = e.dataTransfer?.files;
                        if (!files || files.length === 0) return;
                        this.$refs.matrixInput.files = files;
                        this.$refs.matrixInput.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }"
                x-on:livewire-upload-start="uploading = true; progress = 5"
                x-on:livewire-upload-progress="progress = $event.detail.progress"
                x-on:livewire-upload-finish="uploading = false; progress = 100"
                x-on:livewire-upload-error="uploading = false; progress = 0"
                x-on:livewire-upload-cancel="uploading = false; progress = 0"
            >
                <input
                    x-ref="matrixInput"
                    id="tala-grade-matrix-input"
                    type="file"
                    accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                    wire:model="matrixUploadedFile"
                    class="tala-visually-hidden"
                >

                @if (! $matrixHasFile)
                    <label
                        for="tala-grade-matrix-input"
                        x-on:dragover.prevent="dragging = true"
                        x-on:dragleave.prevent="dragging = false"
                        x-on:drop.prevent="handleDrop($event)"
                        x-bind:class="{ 'is-dragging': dragging }"
                        class="tala-import-dropzone"
                    >
                        <span class="tala-import-dropzone__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-arrow-up-tray" />
                        </span>
                        <span class="tala-import-dropzone__title">
                            Drop your filled grade workbook (.xlsx or .csv) here, or <span>browse files</span>
                        </span>
                        <span class="tala-import-dropzone__hint">
                            Accepted cell values: 1.00–5.00, INC, DRP, CREDIT, or TC (external transfer, excluded from SIA GWA).
                        </span>
                    </label>
                @else
                    <div class="tala-import-file-card">
                        <div class="tala-import-file-card__main">
                            <span class="tala-import-file-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-table-cells" />
                            </span>
                            <div class="tala-import-file-card__info">
                                <strong>{{ $matrixFilename }}</strong>
                                @if ($matrixSummary !== null)
                                    <span>
                                        {{ $sheetsScanned }} {{ \Illuminate\Support\Str::plural('sheet', $sheetsScanned) }} &middot;
                                        {{ $matrixSummary['students_scanned'] }} {{ \Illuminate\Support\Str::plural('student', $matrixSummary['students_scanned']) }} scanned &middot;
                                        {{ $matrixSummary['matched_subject_columns'] }} subject {{ \Illuminate\Support\Str::plural('column', $matrixSummary['matched_subject_columns']) }} matched
                                    </span>
                                @elseif ($matrixUploadError !== null)
                                    <span>Could not parse this file — check the error below or replace the file.</span>
                                @endif
                            </div>
                        </div>
                        <div class="tala-import-file-card__actions">
                            <label for="tala-grade-matrix-input" class="tala-import-file-replace-btn">
                                Replace file
                            </label>
                            <x-filament::button
                                type="button"
                                size="sm"
                                color="gray"
                                outlined
                                wire:click="clearMatrixUploadedFile"
                            >
                                Remove
                            </x-filament::button>
                        </div>
                    </div>
                @endif

                <div x-show="uploading" x-cloak class="tala-import-upload-progress" role="status" aria-live="polite">
                    <progress class="tala-import-upload-progress__native" max="100" x-bind:value="progress"></progress>
                    <span x-text="'Reading grade workbook... ' + progress + '%'"></span>
                </div>
            </div>

            {{-- Collapsible Optional Overrides (for CSVs or External Transfer TC cells) --}}
            <details
                class="tala-import-disclosure"
                @if (filled($matrixAcademicYearLabel) || filled($matrixSourceSchool)) open @endif
            >
                <summary class="tala-import-disclosure__summary">
                    <span>Optional overrides (Academic Year &amp; External Transfer school)</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="tala-import-disclosure__chevron" aria-hidden="true" />
                </summary>
                <div class="tala-import-disclosure__body">
                    <div class="tala-import-scope-bar">
                        <div class="tala-import-field">
                            <label for="matrix-ay-label" class="tala-import-field__label">
                                Default Academic Year override (optional)
                            </label>
                            <x-filament::input.wrapper>
                                <x-filament::input
                                    id="matrix-ay-label"
                                    type="text"
                                    wire:model.blur="matrixAcademicYearLabel"
                                    placeholder="Auto-read from each tab (e.g. AY 2024-2025)"
                                    maxlength="64"
                                />
                            </x-filament::input.wrapper>
                            <p class="tala-import-field__help">
                                Only needed for CSVs or sheets without an Academic Year header cell.
                            </p>
                        </div>

                        <div class="tala-import-field">
                            <label for="matrix-source-school" class="tala-import-field__label">
                                Default External Transfer school for TC cells (optional)
                            </label>
                            <x-filament::input.wrapper>
                                <x-filament::input
                                    id="matrix-source-school"
                                    type="text"
                                    wire:model.blur="matrixSourceSchool"
                                    placeholder="e.g. Previous College / University"
                                    maxlength="255"
                                />
                            </x-filament::input.wrapper>
                        </div>
                    </div>
                </div>
            </details>

            @if ($matrixUploadError)
                <x-tala-access-alert variant="danger" role="alert">
                    <p>{{ $matrixUploadError }}</p>
                </x-tala-access-alert>
            @endif

            @if ($matrixSummary !== null)
                {{-- Diff Metrics --}}
                <div class="tala-import-preview__metrics" role="region" aria-label="Grade workbook diff summary">
                    <div @class(['tala-import-preview__metric', 'is-ready' => $upgradesCount > 0])>
                        <span class="tala-import-preview__metric-label">Grades upgraded</span>
                        <strong class="tala-import-preview__metric-value">{{ $upgradesCount }}</strong>
                        <span class="tala-import-preview__metric-caption">Existing prior records updated</span>
                    </div>

                    <div @class(['tala-import-preview__metric', 'is-ready' => $newCreditsCount > 0])>
                        <span class="tala-import-preview__metric-label">New prior grades</span>
                        <strong class="tala-import-preview__metric-value">{{ $newCreditsCount }}</strong>
                        <span class="tala-import-preview__metric-caption">Newly recorded subject cells</span>
                    </div>

                    <div class="tala-import-preview__metric">
                        <span class="tala-import-preview__metric-label">Students affected</span>
                        <strong class="tala-import-preview__metric-value">{{ $studentsAffected }}</strong>
                        <span class="tala-import-preview__metric-caption">{{ $matrixSummary['unchanged_count'] }} cells unchanged</span>
                    </div>

                    <div @class(['tala-import-preview__metric', 'is-danger' => $errorCount > 0])>
                        <span class="tala-import-preview__metric-label">Cell &amp; row errors</span>
                        <strong class="tala-import-preview__metric-value">{{ $errorCount }}</strong>
                        <span class="tala-import-preview__metric-caption">
                            {{ $errorCount > 0 ? 'Skipped unless fixed in file' : 'All uploaded cells valid' }}
                        </span>
                    </div>
                </div>

                @if (! empty($matrixSummary['unmatched_subject_columns']))
                    <x-tala-access-alert variant="warning" title="Unrecognized subject columns">
                        <p>Ignored columns not found in this curriculum: {{ implode(', ', $matrixSummary['unmatched_subject_columns']) }}.</p>
                    </x-tala-access-alert>
                @endif

                {{-- Uploaded-Sheet Tabs + Search + Treatment Filter Chips --}}
                @if (count($matrixSheets) > 1)
                    <x-tala-navigation compact stretch label="Filter uploaded workbook sheets">
                        <x-filament::tabs.item
                            :active="$activeSheetTab === 'all'"
                            wire:click="setMatrixSheetTab('all')"
                        >
                            All tabs ({{ $changesTotal }})
                        </x-filament::tabs.item>

                        @foreach ($matrixSheets as $sheetTabMeta)
                            <x-filament::tabs.item
                                :active="$activeSheetTab === $sheetTabMeta['name']"
                                :badge="($sheetTabMeta['errors_count'] ?? 0) > 0 ? $sheetTabMeta['errors_count'] : null"
                                badge-color="danger"
                                wire:click="setMatrixSheetTab({{ \Illuminate\Support\Js::from($sheetTabMeta['name']) }})"
                            >
                                {{ $sheetTabMeta['name'] }} ({{ (int) ($sheetTabMeta['changes_count'] ?? 0) }})
                            </x-filament::tabs.item>
                        @endforeach
                    </x-tala-navigation>
                @endif

                <div class="tala-import-filter-bar" role="region" aria-label="Search and filter grade updates">
                    <div class="tala-import-filter-bar__top">
                        <div class="tala-import-filter-bar__search">
                            <label for="tala-matrix-preview-search" class="tala-import-field__label">Find student or subject</label>
                            <div class="tala-import-search-row">
                                <x-filament::input.wrapper class="tala-import-search-input">
                                    <x-filament::input
                                        id="tala-matrix-preview-search"
                                        type="search"
                                        wire:model.live.debounce.250ms="matrixSearch"
                                        placeholder="Student #, name, or subject code"
                                        aria-label="Search grade workbook changes"
                                    />
                                </x-filament::input.wrapper>
                                @if ($matrixSearch !== '')
                                    <x-filament::button
                                        type="button"
                                        size="sm"
                                        color="gray"
                                        outlined
                                        wire:click="$set('matrixSearch', '')"
                                    >
                                        Clear
                                    </x-filament::button>
                                @endif
                            </div>
                        </div>

                        <div class="tala-import-filter-bar__perpage">
                            <label for="tala-matrix-per-page" class="tala-import-field__label">Rows per page</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select
                                    id="tala-matrix-per-page"
                                    wire:model.live="matrixPerPage"
                                >
                                    <option value="25">25 per page</option>
                                    <option value="50">50 per page</option>
                                    <option value="100">100 per page</option>
                                    <option value="0">Show all ({{ (int) ($matrixPreviewView['total_matching'] ?? 0) }})</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>
                    </div>

                    @php
                        $matrixChips = [
                            ['key' => 'all', 'label' => 'All', 'count' => (int) ($matrixChipCounts['all'] ?? 0), 'danger' => false],
                            ['key' => 'upgrades', 'label' => 'Upgrades', 'count' => (int) ($matrixChipCounts['upgrades'] ?? 0), 'danger' => false],
                            ['key' => 'new', 'label' => 'New', 'count' => (int) ($matrixChipCounts['new'] ?? 0), 'danger' => false],
                            ['key' => 'deficiencies', 'label' => 'Failed / INC / DRP', 'count' => (int) ($matrixChipCounts['deficiencies'] ?? 0), 'danger' => false],
                            ['key' => 'tc', 'label' => 'TC', 'count' => (int) ($matrixChipCounts['tc'] ?? 0), 'danger' => false],
                            ['key' => 'errors', 'label' => 'Errors', 'count' => (int) ($matrixChipCounts['errors'] ?? 0), 'danger' => true],
                        ];
                    @endphp

                    <div class="tala-import-filter-chips" role="group" aria-label="Filter by grade treatment">
                        @foreach ($matrixChips as $chip)
                            <button
                                type="button"
                                wire:click="setMatrixTreatmentFilter('{{ $chip['key'] }}')"
                                aria-pressed="{{ $matrixTreatmentFilter === $chip['key'] ? 'true' : 'false' }}"
                                @class([
                                    'tala-import-chip',
                                    'is-active' => $matrixTreatmentFilter === $chip['key'],
                                    'is-danger' => $chip['danger'],
                                ])
                            >
                                <span>{{ $chip['label'] }}</span>
                                <span class="tala-import-chip__count tabular-nums">{{ $chip['count'] }}</span>
                            </button>
                        @endforeach

                        @if ($hiddenErrorsCount > 0)
                            <button
                                type="button"
                                class="tala-import-pill-action"
                                wire:click="setMatrixTreatmentFilter('errors')"
                            >
                                View {{ $hiddenErrorsCount }} {{ \Illuminate\Support\Str::plural('error', $hiddenErrorsCount) }}
                            </button>
                        @endif
                    </div>
                </div>

                {{-- Cell & Row Errors --}}
                @if ($errorItems !== [])
                    <div class="tala-import-preview__table-wrap is-full-page is-responsive-cards" tabindex="0" role="region" aria-label="Grade workbook errors">
                        <table class="tala-import-preview__table">
                            <thead>
                                <tr>
                                    <th scope="col">Tab</th>
                                    <th scope="col" class="tala-import-preview__col-row">Row</th>
                                    <th scope="col">Student</th>
                                    <th scope="col">Subject</th>
                                    <th scope="col">Cell Value</th>
                                    <th scope="col">Issue</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($errorItems as $errIndex => $errItem)
                                    <tr wire:key="matrix-err-row-{{ $errIndex }}-{{ $errItem['sheet_name'] ?? 's' }}-{{ $errItem['source_row'] ?? 0 }}" class="is-blocked">
                                        <td data-label="Tab">{{ $errItem['sheet_name'] ?: '—' }}</td>
                                        <td class="tala-import-preview__cell-row" data-label="Row">#{{ $errItem['source_row'] }}</td>
                                        <th scope="row" data-label="Student">{{ $errItem['student_number'] ?: 'Missing' }}</th>
                                        <td data-label="Subject">{{ $errItem['subject_code'] ?: '—' }}</td>
                                        <td data-label="Cell Value"><code>{{ $errItem['raw_value'] }}</code></td>
                                        <td data-label="Issue" class="tala-import-preview__reasons--error">{{ $errItem['message'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($matrixTreatmentFilter === 'errors' && ($matrixPageState['total'] ?? 0) > 0)
                        <x-record-collection-footer
                            :page-state="$matrixPageState"
                            method="setMatrixPage"
                            label="errors"
                        />
                    @endif
                @elseif ($matrixTreatmentFilter === 'errors')
                    <div class="tala-import-preview__empty tala-import-preview__empty--actions">
                        <p>
                            @if ($matrixSearch !== '')
                                No errors match &ldquo;{{ $matrixSearch }}&rdquo; in this view.
                            @else
                                No errors found in this sheet or filter.
                            @endif
                        </p>
                        @if ($matrixHasActiveFilters)
                            <x-filament::button type="button" size="sm" color="gray" outlined wire:click="resetMatrixPreviewFilters">
                                Clear filters
                            </x-filament::button>
                        @endif
                    </div>
                @endif

                {{-- Dry-Run Diff Table --}}
                @if ($matrixTreatmentFilter !== 'errors')
                    @if ($changesTotal === 0 && ! $matrixHasActiveFilters)
                        <div class="tala-import-preview__empty">
                            <p>No grade changes detected in this file compared to students' current prior academic records.</p>
                        </div>
                    @elseif ($changesItems === [])
                        <div class="tala-import-preview__empty tala-import-preview__empty--actions">
                            <p>
                                @if ($matrixSearch !== '')
                                    No grade updates match &ldquo;{{ $matrixSearch }}&rdquo; in this filter.
                                @else
                                    No grade updates match this filter.
                                @endif
                            </p>
                            @if ($matrixHasActiveFilters)
                                <x-filament::button type="button" size="sm" color="gray" outlined wire:click="resetMatrixPreviewFilters">
                                    Clear filters
                                </x-filament::button>
                            @endif
                        </div>
                    @else
                        <div class="tala-import-preview__table-wrap is-full-page is-responsive-cards" tabindex="0" role="region" aria-label="Grade workbook dry-run diff">
                            <table class="tala-import-preview__table">
                                <thead>
                                    <tr>
                                        <th scope="col">Tab / Period</th>
                                        <th scope="col" class="tala-import-preview__col-row">Row</th>
                                        <th scope="col">Student</th>
                                        <th scope="col">Subject</th>
                                        <th scope="col">Grade Change</th>
                                        <th scope="col">Treatment</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($changesItems as $changeIndex => $change)
                                        <tr wire:key="matrix-change-row-{{ $changeIndex }}-{{ $change['sheet_name'] ?? 's' }}-{{ $change['source_row'] ?? 0 }}-{{ $change['subject_code'] ?? 'c' }}">
                                            <td data-label="Tab / Period" class="tala-import-preview__cell-placement">
                                                <span class="tala-import-preview__term-chip">{{ $change['sheet_name'] ?? ($change['period_label'] ?? 'Prior') }}</span>
                                                @if (filled($change['academic_year_label'] ?? null))
                                                    <div class="tala-import-preview__hours-meta">{{ $change['academic_year_label'] }}</div>
                                                @endif
                                            </td>
                                            <td class="tala-import-preview__cell-row" data-label="Row">#{{ $change['source_row'] }}</td>
                                            <th scope="row" data-label="Student">
                                                <div class="tala-import-preview__subject-main">
                                                    <span class="tala-import-preview__code">{{ $change['student_number'] }}</span>
                                                    <span class="tala-import-preview__title">{{ $change['student_name'] }}</span>
                                                </div>
                                            </th>
                                            <td data-label="Subject">
                                                <strong>{{ $change['subject_code'] }}</strong>
                                                @if (filled($change['subject_title']))
                                                    <div class="tala-import-preview__hours-meta">{{ $change['subject_title'] }}</div>
                                                @endif
                                            </td>
                                            <td data-label="Grade Change" class="tabular-nums">
                                                @if ($change['current_grade'] !== null)
                                                    <span>{{ $change['current_grade'] }} &rarr; <strong>{{ $change['final_grade'] }}</strong></span>
                                                @else
                                                    <strong>New: {{ $change['final_grade'] }}</strong>
                                                @endif
                                            </td>
                                            <td data-label="Treatment">
                                                <div class="tala-import-preview__subject-tags">
                                                    @if (! empty($change['is_external_transfer']))
                                                        <x-filament::badge size="sm" color="warning">External transfer (TC)</x-filament::badge>
                                                    @elseif ($change['result_status'] === 'failed')
                                                        <x-filament::badge size="sm" color="danger">Failed (5.00)</x-filament::badge>
                                                    @elseif ($change['result_status'] === 'inc')
                                                        <x-filament::badge size="sm" color="warning">Incomplete (INC)</x-filament::badge>
                                                    @elseif ($change['result_status'] === 'dropped')
                                                        <x-filament::badge size="sm" color="gray">Dropped (DRP)</x-filament::badge>
                                                    @else
                                                        <x-filament::badge size="sm" color="success">
                                                            {{ $change['change_type'] === 'upgrade' ? 'Upgrade' : 'New grade' }}
                                                        </x-filament::badge>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @if (($matrixPageState['total'] ?? 0) > 0)
                            <x-record-collection-footer
                                :page-state="$matrixPageState"
                                method="setMatrixPage"
                                label="grade updates"
                            />
                        @endif
                    @endif
                @endif
            @endif

            @if ($matrixFooterMessage)
                <x-tala-access-alert variant="warning" role="alert">
                    <p>{{ $matrixFooterMessage }}</p>
                </x-tala-access-alert>
            @endif
        </div>
    </section>

    <footer class="tala-import-sticky-footer" aria-label="Grade workbook actions">
        <div class="tala-import-sticky-footer__summary">
            <span class="tala-import-sticky-footer__counts">
                @if (! $matrixHasFile)
                    <span>Upload a filled grade workbook (.xlsx or .csv) to preview and apply changes.</span>
                @elseif ($matrixUploadError !== null)
                    <span>Fix or replace the uploaded workbook before applying grade updates.</span>
                @elseif ($changesTotal > 0)
                    <strong>{{ $changesTotal }} {{ \Illuminate\Support\Str::plural('grade update', $changesTotal) }}</strong>
                    <span>&middot; {{ $upgradesCount }} {{ \Illuminate\Support\Str::plural('upgrade', $upgradesCount) }}, {{ $newCreditsCount }} new &middot; {{ $studentsAffected }} {{ \Illuminate\Support\Str::plural('student', $studentsAffected) }}</span>
                @else
                    <span>No pending grade updates detected in the uploaded workbook.</span>
                @endif
            </span>

            @if ($errorCount > 0)
                <span class="tala-import-sticky-footer__replace-badge">
                    {{ $errorCount }} {{ \Illuminate\Support\Str::plural('error', $errorCount) }} skipped
                </span>
            @endif
        </div>

        <div class="tala-import-sticky-footer__actions">
            <x-filament::button
                tag="a"
                :href="$returnUrl"
                color="gray"
                outlined
            >
                Cancel
            </x-filament::button>

            <x-filament::button
                type="button"
                color="primary"
                icon="heroicon-m-check"
                wire:click="openConfirmMatrixModal"
                :disabled="! $canApplyMatrix"
                wire:loading.attr="disabled"
                wire:target="openConfirmMatrixModal,commitGradeMatrix"
            >
                Review &amp; apply {{ $changesTotal }} {{ \Illuminate\Support\Str::plural('grade update', $changesTotal) }}
            </x-filament::button>
        </div>
    </footer>

    {{-- Grade Workbook Confirmation Modal --}}
    <x-filament::modal
        id="confirm-matrix-commit-modal"
        width="lg"
        icon="heroicon-o-table-cells"
        icon-color="primary"
        footer-actions-alignment="end"
    >
        <x-slot name="heading">
            Confirm Cohort Grade Workbook update
        </x-slot>

        <x-slot name="description">
            Upserts every changed prior grade cell across uploaded term tabs and refreshes affected students' completion readiness and official transcript snapshots.
        </x-slot>

        <div class="tala-import-confirm-list">
            <div class="tala-import-confirm-row">
                <span>Existing prior grades upgraded</span>
                <strong class="tabular-nums">{{ $upgradesCount }}</strong>
            </div>
            <div class="tala-import-confirm-row">
                <span>New prior grade cells recorded</span>
                <strong class="tabular-nums">{{ $newCreditsCount }}</strong>
            </div>
            <div class="tala-import-confirm-row">
                <span>Students affected</span>
                <strong class="tabular-nums">{{ $studentsAffected }}</strong>
            </div>
            @if ($errorCount > 0)
                <div class="tala-import-confirm-row is-warning">
                    <span>Invalid cells / rows skipped</span>
                    <strong class="tabular-nums">{{ $errorCount }}</strong>
                </div>
            @endif
        </div>

        <x-slot name="footerActions">
            <x-filament::button
                type="button"
                color="gray"
                outlined
                x-on:click="$dispatch('close-modal', { id: 'confirm-matrix-commit-modal' })"
            >
                Cancel
            </x-filament::button>

            <x-filament::button
                type="button"
                color="primary"
                icon="heroicon-m-check"
                wire:click="commitGradeMatrix"
                wire:loading.attr="disabled"
                wire:target="commitGradeMatrix"
            >
                Apply grade updates
            </x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
