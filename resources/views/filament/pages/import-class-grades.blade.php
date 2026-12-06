@assets
    <link rel="stylesheet" href="{{ asset('css/tala-catalog.css').'?v='.filemtime(public_path('css/tala-catalog.css')) }}">
@endassets

@php
    $readyCount = (int) ($summary['ready_count'] ?? 0);
    $newCount = (int) ($summary['new_count'] ?? 0);
    $updatedCount = (int) ($summary['updated_count'] ?? 0);
    $unchangedCount = (int) ($summary['unchanged_count'] ?? 0);
    $skippedBlankCount = (int) ($summary['skipped_blank_count'] ?? 0);
    $errorCount = (int) ($summary['error_count'] ?? 0);
    $totalRows = (int) ($summary['total_rows'] ?? 0);

    $canProceedFromStep1 = $hasFile && $dataRowCount > 0 && $uploadError === null;

    $steps = [
        [
            'number' => 1,
            'title' => '1. Upload file',
            'meta' => $hasFile
                ? ($filename ?? 'File ready').' · '.$dataRowCount.' '.\Illuminate\Support\Str::plural('row', $dataRowCount)
                : 'Choose .xlsx or .csv',
        ],
        [
            'number' => 2,
            'title' => '2. Map columns',
            'meta' => $hasFile
                ? count($headerOptions).' '.\Illuminate\Support\Str::plural('column', count($headerOptions)).' detected'
                : 'Match student & grade columns',
        ],
        [
            'number' => 3,
            'title' => '3. Review & apply',
            'meta' => $activeStep === 3 && is_array($preview)
                ? ($errorCount > 0
                    ? $readyCount.' ready · '.$errorCount.' '.\Illuminate\Support\Str::plural('error', $errorCount)
                    : $readyCount.' ready to apply')
                : 'Check changes & apply',
        ],
    ];
@endphp

<x-filament-panels::page>
    <div
        class="tala-import-workspace"
        x-data
        x-on:import-step-changed.window="$nextTick(() => {
            const target = document.getElementById($event.detail?.targetId ?? '');
            if (target) { target.focus(); }
        })"
    >
        {{-- 3-Step Horizontal Stepper --}}
        <nav class="tala-import-stepper" aria-label="Grade import steps">
            @foreach ($steps as $stepItem)
                @php
                    $num = $stepItem['number'];
                    $isActive = $activeStep === $num;
                    $isCompleted = $num < $activeStep;
                    $isClickable = $num === 1 || ($hasFile && $dataRowCount > 0 && $num <= $maxUnlockedStep);
                @endphp
                <button
                    type="button"
                    wire:click="goToStep({{ $num }})"
                    @if (! $isClickable) disabled @endif
                    @if ($isActive) aria-current="step" @endif
                    @class([
                        'tala-import-step',
                        'is-active' => $isActive,
                        'is-completed' => $isCompleted,
                    ])
                >
                    <span class="tala-import-step__top">
                        <strong class="tala-import-step__title">{{ $stepItem['title'] }}</strong>
                        @if ($isCompleted)
                            <span class="tala-import-step__done" aria-hidden="true">
                                <x-filament::icon icon="heroicon-m-check-circle" />
                            </span>
                        @endif
                    </span>
                    <span class="tala-import-step__meta">{{ $stepItem['meta'] }}</span>
                </button>
            @endforeach
        </nav>

        {{-- STEP 1: UPLOAD FILE (WITH OPTIONAL TEMPLATE DOWNLOAD) --}}
        @if ($activeStep === 1)
            <section class="tala-import-card" aria-labelledby="class-grade-import-step-1-heading">
                <header class="tala-import-card__header">
                    <div>
                        <h2 id="class-grade-import-step-1-heading" tabindex="-1">Upload grade spreadsheet</h2>
                        <p class="tala-import-card__subtitle">
                            Upload any Excel (.xlsx) or CSV (.csv) grade sheet—your own class record or TALA&rsquo;s pre-filled template—then verify column mappings before saving to your draft.
                        </p>
                    </div>
                </header>

                <div class="tala-import-card__body">
                    @if ($changesRequested)
                        <x-tala-access-alert variant="warning" title="Returned class — only returned students can be updated">
                            <p>
                                This class has {{ $returnedCount }} returned {{ \Illuminate\Support\Str::plural('student', $returnedCount) }} open for revision.
                                Any changes to unreturned students in your spreadsheet will be flagged during review.
                            </p>
                        </x-tala-access-alert>
                    @endif

                    {{-- Accessible Native Livewire Dropzone + Progress --}}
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
                                this.$refs.fileInput.files = files;
                                this.$refs.fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        }"
                        x-on:livewire-upload-start="uploading = true; progress = 5"
                        x-on:livewire-upload-progress="progress = $event.detail.progress"
                        x-on:livewire-upload-finish="uploading = false; progress = 100"
                        x-on:livewire-upload-error="uploading = false; progress = 0"
                        x-on:livewire-upload-cancel="uploading = false; progress = 0"
                    >
                        <input
                            x-ref="fileInput"
                            id="tala-grade-import-file-input"
                            type="file"
                            accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                            wire:model="uploadedFile"
                            class="tala-visually-hidden"
                        >

                        @if (! $hasFile)
                            <label
                                for="tala-grade-import-file-input"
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
                                    Drop your grade spreadsheet (.xlsx or .csv) here, or <span>browse files</span>
                                </span>
                                <span class="tala-import-dropzone__hint">
                                    Works with TALA&rsquo;s grade sheet template or your own Excel/CSV gradebook (up to 10 MB). Legacy .xls files must be saved as .xlsx or .csv first.
                                </span>
                            </label>
                        @else
                            <div class="tala-import-file-card">
                                <div class="tala-import-file-card__main">
                                    <span class="tala-import-file-card__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-table-cells" />
                                    </span>
                                    <div class="tala-import-file-card__info">
                                        <strong>{{ $filename }}</strong>
                                        <span>
                                            @if (count($sheets) > 1)
                                                {{ count($sheets) }} worksheets found ·
                                            @endif
                                            {{ $sheetName ?? 'Sheet 1' }} · {{ $dataRowCount }} {{ \Illuminate\Support\Str::plural('row', $dataRowCount) }} detected (headers on Row {{ $headerRowNumber }})
                                        </span>
                                    </div>
                                </div>
                                <div class="tala-import-file-card__actions">
                                    <label for="tala-grade-import-file-input" class="tala-import-file-replace-btn">
                                        Replace file
                                    </label>
                                    <x-filament::button
                                        type="button"
                                        size="sm"
                                        color="gray"
                                        outlined
                                        wire:click="clearUploadedFile"
                                    >
                                        Remove
                                    </x-filament::button>
                                </div>
                            </div>
                        @endif

                        <div x-show="uploading" x-cloak class="tala-import-upload-progress" role="status" aria-live="polite">
                            <progress class="tala-import-upload-progress__native" max="100" x-bind:value="progress"></progress>
                            <span x-text="'Reading spreadsheet… ' + progress + '%'"></span>
                        </div>
                    </div>

                    {{-- Multi-sheet Selector --}}
                    @if ($hasFile && count($sheets) > 1)
                        <div class="tala-import-worksheet-box">
                            <div class="tala-import-field">
                                <label for="tala-grade-import-sheet-select" class="tala-import-field__label">
                                    Worksheet tab
                                </label>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select
                                        id="tala-grade-import-sheet-select"
                                        wire:model.live="sheetIndex"
                                    >
                                        @foreach ($sheets as $sheet)
                                            <option value="{{ $sheet['index'] }}">
                                                {{ $sheet['name'] }} ({{ $sheet['row_count'] }} {{ \Illuminate\Support\Str::plural('row', $sheet['row_count']) }})@if (! empty($sheet['is_guide_sheet'])) — Reference guide @endif
                                            </option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                                <p class="tala-import-field__help">
                                    Multiple tabs were found in this workbook. Reference tabs like &ldquo;Valid Grades&rdquo; are skipped automatically.
                                </p>
                            </div>
                        </div>
                    @endif

                    @if ($uploadError)
                        <x-tala-access-alert variant="danger" role="alert">
                            <p>{{ $uploadError }}</p>
                        </x-tala-access-alert>
                    @endif

                    {{-- Optional Pre-filled Template Card --}}
                    <div class="tala-import-template-bar">
                        <div class="tala-import-template-bar__copy">
                            <strong>Want a pre-filled grade sheet? (Optional)</strong>
                            <span>Includes your current official students, saved draft grades, and valid Servitech grade codes.</span>
                        </div>
                        @if ($roster)
                            <div class="tala-import-template-bar__actions">
                                <x-filament::button
                                    tag="a"
                                    size="sm"
                                    color="gray"
                                    outlined
                                    icon="heroicon-o-arrow-down-tray"
                                    :href="route('grade-rosters.grade-sheet', $roster)"
                                >
                                    Download pre-filled grade sheet (.xlsx)
                                </x-filament::button>
                            </div>
                        @endif
                    </div>
                </div>

                <footer class="tala-import-card__footer">
                    <x-filament::button
                        tag="a"
                        :href="$returnUrl"
                        color="gray"
                        outlined
                    >
                        Cancel
                    </x-filament::button>

                    <div class="tala-import-card__footer-group">
                        @if (! $hasFile)
                            <span class="tala-import-field__help">Upload a grade spreadsheet to proceed.</span>
                        @endif

                        <x-filament::button
                            type="button"
                            color="primary"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                            wire:click="goToStep(2)"
                            :disabled="! $canProceedFromStep1"
                            wire:loading.attr="disabled"
                            wire:target="goToStep"
                        >
                            Continue to map columns
                        </x-filament::button>
                    </div>
                </footer>
            </section>
        @endif

        {{-- STEP 2: MAP COLUMNS (AUTO-DETECTED, EDITABLE WITH SAMPLE VALUES) --}}
        @if ($activeStep === 2)
            @php
                $studentColVal = (string) ($columnMap[\App\Actions\Grades\GradeRosterSpreadsheetService::FieldStudentNumber] ?? 'ignore');
                $nameColVal = (string) ($columnMap[\App\Actions\Grades\GradeRosterSpreadsheetService::FieldStudentName] ?? 'ignore');
                $studentColMapped = $studentColVal !== '' && $studentColVal !== 'ignore';
                $nameColMapped = $nameColVal !== '' && $nameColVal !== 'ignore';

                $fieldSpecs = [
                    [
                        'key' => \App\Actions\Grades\GradeRosterSpreadsheetService::FieldFinalResult,
                        'label' => 'Final Result',
                        'required' => true,
                        'group' => 'core',
                        'pill_mapped' => 'Mapped',
                        'pill_unmapped' => 'Required',
                        'help' => 'Valid Servitech grades: 1.00–3.00 (0.25 steps), 4.00, 5.00, or INC.',
                    ],
                    [
                        'key' => \App\Actions\Grades\GradeRosterSpreadsheetService::FieldStudentNumber,
                        'label' => 'Student Number',
                        'required' => ! $nameColMapped,
                        'group' => 'core',
                        'pill_mapped' => 'Mapped',
                        'pill_unmapped' => $nameColMapped ? 'Matching by Name' : 'Map # or Name',
                        'help' => 'Recommended primary student match. Leave ignored if your spreadsheet only lists Student Name.',
                    ],
                    [
                        'key' => \App\Actions\Grades\GradeRosterSpreadsheetService::FieldStudentName,
                        'label' => 'Student Name (fallback match)',
                        'required' => ! $studentColMapped,
                        'group' => 'core',
                        'pill_mapped' => $studentColMapped ? 'Mapped (fallback)' : 'Mapped (primary)',
                        'pill_unmapped' => $studentColMapped ? 'Optional' : 'Map # or Name',
                        'help' => 'Used to match students by normalized name when Student Number is unavailable. Ambiguous names are flagged.',
                    ],
                    [
                        'key' => \App\Actions\Grades\GradeRosterSpreadsheetService::FieldIncNote,
                        'label' => 'INC Completion Note',
                        'required' => false,
                        'group' => 'optional',
                        'pill_mapped' => 'Mapped',
                        'pill_unmapped' => 'Optional',
                        'help' => 'Required on rows graded INC (unless an INC note is already saved in your draft).',
                    ],
                ];

                $coreItems = array_values(array_filter($fieldSpecs, static fn (array $item): bool => $item['group'] === 'core'));
                $optionalItems = array_values(array_filter($fieldSpecs, static fn (array $item): bool => $item['group'] === 'optional'));
            @endphp

            <section class="tala-import-card" aria-labelledby="class-grade-import-step-2-heading">
                <header class="tala-import-card__header">
                    <div>
                        <h2 id="class-grade-import-step-2-heading" tabindex="-1">Map spreadsheet columns</h2>
                        <p class="tala-import-card__subtitle">
                            Confirm how columns from <strong>{{ $sheetName ?? $filename }}</strong> (headers on Row {{ $headerRowNumber }}) map to class grade fields. Sample values from your first rows appear below each selector.
                        </p>
                    </div>
                    @if ($autoMatchedRequired)
                        <x-filament::badge color="success" size="sm" icon="heroicon-m-check-circle">
                            Auto-matched
                        </x-filament::badge>
                    @endif
                </header>

                <div class="tala-import-card__body">
                    @if ($mappingErrors !== [])
                        <x-tala-access-alert variant="danger" title="Check column mappings" role="alert">
                            <p>{{ implode(' ', array_unique($mappingErrors)) }}</p>
                        </x-tala-access-alert>
                    @endif

                    @if (count($candidateHeaderRows) > 1 || count($sheets) > 1)
                        <div class="tala-import-scope-bar">
                            @if (count($sheets) > 1)
                                <div class="tala-import-field">
                                    <label for="tala-grade-step2-sheet" class="tala-import-field__label">Worksheet tab</label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select
                                            id="tala-grade-step2-sheet"
                                            wire:model.live="sheetIndex"
                                        >
                                            @foreach ($sheets as $sheet)
                                                <option value="{{ $sheet['index'] }}">
                                                    {{ $sheet['name'] }} ({{ $sheet['row_count'] }} {{ \Illuminate\Support\Str::plural('row', $sheet['row_count']) }})
                                                </option>
                                            @endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                </div>
                            @endif

                            @if (count($candidateHeaderRows) > 1)
                                <div class="tala-import-field">
                                    <label for="tala-grade-header-row" class="tala-import-field__label">Header row</label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select
                                            id="tala-grade-header-row"
                                            wire:model.live="headerRowOverride"
                                        >
                                            @foreach ($candidateHeaderRows as $candidateRow)
                                                <option value="{{ $candidateRow['source_row'] }}" @selected((int) $headerRowNumber === (int) $candidateRow['source_row'])>
                                                    {{ $candidateRow['label'] }}
                                                </option>
                                            @endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                    <p class="tala-import-field__help">
                                        Title rows above the table are skipped automatically. Adjust if your column headers start on another row.
                                    </p>
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="tala-import-mapping-groups">
                        <div style="display: grid; gap: 0.75rem;">
                            <div class="tala-import-mapping-group__head">
                                <h3>Grade &amp; student identification</h3>
                                <span class="tala-import-mapping-group__count tabular-nums">
                                    {{ \App\Actions\Grades\GradeRosterSpreadsheetService::hasRequiredColumnsMapped($columnMap) ? 'Ready to preview' : 'Select required columns' }}
                                </span>
                            </div>

                            <div class="tala-import-mapping-grid">
                                @foreach ($coreItems as $item)
                                    @php
                                        $fieldKey = $item['key'];
                                        $selectedVal = (string) ($columnMap[$fieldKey] ?? 'ignore');
                                        $isMapped = $selectedVal !== '' && $selectedVal !== 'ignore';
                                        $selectedSamples = $isMapped && ctype_digit($selectedVal) ? ($samplesByCol[(int) $selectedVal] ?? []) : [];
                                        $err = $mappingErrors[$fieldKey] ?? null;
                                        $errId = 'grade-col-err-'.$fieldKey;
                                        $helpId = 'grade-col-help-'.$fieldKey;
                                    @endphp
                                    <div @class([
                                        'tala-import-mapping-card',
                                        'is-mapped' => $isMapped && $err === null,
                                        'has-error' => $err !== null,
                                    ])>
                                        <div class="tala-import-mapping-card__head">
                                            <label for="col-map-{{ $fieldKey }}" class="tala-import-field__label">
                                                {{ $item['label'] }}
                                                @if ($item['required'])
                                                    <span class="tala-import-required" aria-hidden="true">*</span>
                                                @endif
                                            </label>
                                            @if ($err !== null)
                                                <span class="tala-import-pill-missing">Action needed</span>
                                            @elseif ($isMapped)
                                                <span class="tala-import-pill-mapped">
                                                    <x-filament::icon icon="heroicon-m-check" class="tala-import-pill-mapped__icon" aria-hidden="true" />
                                                    {{ $item['pill_mapped'] }}
                                                </span>
                                            @elseif ($item['required'])
                                                <span class="tala-import-pill-missing">{{ $item['pill_unmapped'] }}</span>
                                            @else
                                                <span class="tala-import-pill-optional">{{ $item['pill_unmapped'] }}</span>
                                            @endif
                                        </div>

                                        <x-filament::input.wrapper :valid="$err === null" class="tala-import-mapping-select">
                                            <x-filament::input.select
                                                id="col-map-{{ $fieldKey }}"
                                                wire:model.live="columnMap.{{ $fieldKey }}"
                                                aria-invalid="{{ $err !== null ? 'true' : 'false' }}"
                                                aria-describedby="{{ $err !== null ? $errId : $helpId }}"
                                            >
                                                <option value="ignore">Ignore / Not in file</option>
                                                @foreach ($headerOptions as $colIdx => $colLabel)
                                                    <option value="{{ (string) $colIdx }}">{{ $colLabel }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>

                                        @if ($selectedSamples !== [])
                                            <div class="tala-import-exception-list" aria-label="Sample values from {{ $item['label'] }}">
                                                @foreach ($selectedSamples as $sampleValue)
                                                    <span class="tala-import-preview__term-chip">{{ $sampleValue }}</span>
                                                @endforeach
                                            </div>
                                        @endif

                                        @if ($err !== null)
                                            <p id="{{ $errId }}" class="tala-import-field__error">{{ $err }}</p>
                                        @else
                                            <p id="{{ $helpId }}" class="tala-import-field__help">{{ $item['help'] }}</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div style="display: grid; gap: 0.75rem; padding-block-start: 1rem; border-block-start: 1px solid var(--tala-edge);">
                            <div class="tala-import-mapping-group__head">
                                <h3>Optional remarks</h3>
                                <span class="tala-import-mapping-group__count tabular-nums">
                                    {{ ($columnMap[\App\Actions\Grades\GradeRosterSpreadsheetService::FieldIncNote] ?? 'ignore') !== 'ignore' ? '1 of 1 mapped' : 'Optional' }}
                                </span>
                            </div>

                            <div class="tala-import-mapping-grid">
                                @foreach ($optionalItems as $item)
                                    @php
                                        $fieldKey = $item['key'];
                                        $selectedVal = (string) ($columnMap[$fieldKey] ?? 'ignore');
                                        $isMapped = $selectedVal !== '' && $selectedVal !== 'ignore';
                                        $selectedSamples = $isMapped && ctype_digit($selectedVal) ? ($samplesByCol[(int) $selectedVal] ?? []) : [];
                                        $err = $mappingErrors[$fieldKey] ?? null;
                                        $errId = 'grade-col-err-'.$fieldKey;
                                        $helpId = 'grade-col-help-'.$fieldKey;
                                    @endphp
                                    <div @class([
                                        'tala-import-mapping-card',
                                        'is-mapped' => $isMapped && $err === null,
                                        'has-error' => $err !== null,
                                    ])>
                                        <div class="tala-import-mapping-card__head">
                                            <label for="col-map-{{ $fieldKey }}" class="tala-import-field__label">
                                                {{ $item['label'] }}
                                            </label>
                                            @if ($err !== null)
                                                <span class="tala-import-pill-missing">Conflict</span>
                                            @elseif ($isMapped)
                                                <span class="tala-import-pill-mapped">
                                                    <x-filament::icon icon="heroicon-m-check" class="tala-import-pill-mapped__icon" aria-hidden="true" />
                                                    Mapped
                                                </span>
                                            @else
                                                <span class="tala-import-pill-optional">Optional</span>
                                            @endif
                                        </div>

                                        <x-filament::input.wrapper :valid="$err === null" class="tala-import-mapping-select">
                                            <x-filament::input.select
                                                id="col-map-{{ $fieldKey }}"
                                                wire:model.live="columnMap.{{ $fieldKey }}"
                                                aria-invalid="{{ $err !== null ? 'true' : 'false' }}"
                                                aria-describedby="{{ $err !== null ? $errId : $helpId }}"
                                            >
                                                <option value="ignore">Ignore / Not in file</option>
                                                @foreach ($headerOptions as $colIdx => $colLabel)
                                                    <option value="{{ (string) $colIdx }}">{{ $colLabel }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>

                                        @if ($selectedSamples !== [])
                                            <div class="tala-import-exception-list" aria-label="Sample values from {{ $item['label'] }}">
                                                @foreach ($selectedSamples as $sampleValue)
                                                    <span class="tala-import-preview__term-chip">{{ $sampleValue }}</span>
                                                @endforeach
                                            </div>
                                        @endif

                                        @if ($err !== null)
                                            <p id="{{ $errId }}" class="tala-import-field__error">{{ $err }}</p>
                                        @else
                                            <p id="{{ $helpId }}" class="tala-import-field__help">{{ $item['help'] }}</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

                <footer class="tala-import-card__footer">
                    <div class="tala-import-card__footer-group">
                        <x-filament::button
                            type="button"
                            color="gray"
                            icon="heroicon-m-arrow-left"
                            wire:click="goToStep(1)"
                        >
                            Back to upload
                        </x-filament::button>
                        <x-filament::button
                            tag="a"
                            :href="$returnUrl"
                            color="gray"
                            outlined
                        >
                            Cancel
                        </x-filament::button>
                    </div>

                    <x-filament::button
                        type="button"
                        color="primary"
                        icon="heroicon-m-arrow-right"
                        icon-position="after"
                        wire:click="goToStep(3)"
                        wire:loading.attr="disabled"
                        wire:target="goToStep"
                    >
                        Review &amp; preview grades
                    </x-filament::button>
                </footer>
            </section>
        @endif

        {{-- STEP 3: REVIEW & APPLY TO DRAFT --}}
        @if ($activeStep === 3 && is_array($preview))
            @php
                $allPreviewRows = $preview['rows'] ?? [];
                $filteredPreviewRows = match ($reviewTab) {
                    'errors' => array_values(array_filter($allPreviewRows, static fn (array $r): bool => ($r['status'] ?? '') === 'error')),
                    'ready' => array_values(array_filter($allPreviewRows, static fn (array $r): bool => ($r['status'] ?? '') === 'ready')),
                    'unchanged' => array_values(array_filter($allPreviewRows, static fn (array $r): bool => ($r['status'] ?? '') === 'unchanged')),
                    'blank_skipped' => array_values(array_filter($allPreviewRows, static fn (array $r): bool => ($r['status'] ?? '') === 'blank_skipped')),
                    default => $allPreviewRows,
                };
            @endphp

            @if ($importLockBlocked && filled($importLockNotice))
                <x-servitech-task-state
                    role="alert"
                    heading="Class changed while this import was open"
                    :description="$importLockNotice"
                    icon="heroicon-o-exclamation-triangle"
                    :attention="true"
                    eyebrow=""
                    badge="Refresh needed"
                    badge-color="warning"
                >
                    <x-slot:footer>
                        <x-filament::button
                            type="button"
                            color="primary"
                            icon="heroicon-m-arrow-path"
                            wire:click="refreshClassAndRecheck"
                            wire:loading.attr="disabled"
                            wire:target="refreshClassAndRecheck"
                        >
                            Refresh class &amp; re-check
                        </x-filament::button>

                        <x-filament::button
                            tag="a"
                            :href="$returnUrl"
                            color="gray"
                            outlined
                        >
                            Back to class
                        </x-filament::button>
                    </x-slot:footer>
                </x-servitech-task-state>
            @endif

            <section class="tala-import-card" aria-labelledby="class-grade-import-step-3-heading">
                <header class="tala-import-card__header">
                    <div>
                        <h2 id="class-grade-import-step-3-heading" tabindex="-1">Review &amp; apply to draft</h2>
                        <p class="tala-import-card__subtitle">
                            Reviewing <strong>{{ $sheetName ?? $filename }}</strong> for <strong>{{ $classCrumb }}</strong>. Grades are saved to your draft only—you still submit when ready.
                        </p>
                    </div>

                    <div class="tala-import-template-bar__actions">
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            outlined
                            icon="heroicon-o-adjustments-horizontal"
                            wire:click="goToStep(2)"
                        >
                            Adjust column mapping
                        </x-filament::button>
                    </div>
                </header>

                <div class="tala-import-card__body">
                    <div class="tala-import-preview">
                        {{-- 4 Summary Tiles --}}
                        <div class="tala-import-preview__metrics" role="region" aria-label="Grade import summary">
                            <div @class(['tala-import-preview__metric', 'is-ready' => $readyCount > 0])>
                                <span class="tala-import-preview__metric-label">Ready to apply</span>
                                <strong class="tala-import-preview__metric-value">{{ $readyCount }}</strong>
                                <span class="tala-import-preview__metric-caption">
                                    {{ $newCount }} new · {{ $updatedCount }} updated
                                </span>
                            </div>

                            <div class="tala-import-preview__metric">
                                <span class="tala-import-preview__metric-label">Unchanged</span>
                                <strong class="tala-import-preview__metric-value">{{ $unchangedCount }}</strong>
                                <span class="tala-import-preview__metric-caption">Matches current saved draft</span>
                            </div>

                            <div class="tala-import-preview__metric">
                                <span class="tala-import-preview__metric-label">Blank skipped</span>
                                <strong class="tala-import-preview__metric-value">{{ $skippedBlankCount }}</strong>
                                <span class="tala-import-preview__metric-caption">Blank cells keep draft value</span>
                            </div>

                            <div @class(['tala-import-preview__metric', 'is-danger' => $errorCount > 0])>
                                <span class="tala-import-preview__metric-label">Errors</span>
                                <strong class="tala-import-preview__metric-value">{{ $errorCount }}</strong>
                                <span class="tala-import-preview__metric-caption">
                                    {{ $errorCount > 0 ? 'Fix file or mapping to apply' : 'All rows valid' }}
                                </span>
                            </div>
                        </div>

                        @if ($errorCount > 0)
                            <x-tala-access-alert variant="danger" title="Fix spreadsheet issues before applying" role="alert">
                                <p>
                                    {{ $errorCount }} {{ \Illuminate\Support\Str::plural('row', $errorCount) }} failed validation.
                                    Valid Servitech grades are <strong>1.00–3.00</strong> (0.25 steps), <strong>4.00</strong>, <strong>5.00</strong>, or <strong>INC</strong> (with an INC completion note).
                                    Fix the highlighted rows in your file and upload again, or adjust your column mapping.
                                </p>
                            </x-tala-access-alert>
                        @endif

                        @if ($allPreviewRows !== [])
                            <x-tala-navigation compact stretch label="Filter imported grade rows">
                                @if ($errorCount > 0)
                                    <x-filament::tabs.item
                                        :active="$reviewTab === 'errors'"
                                        :badge="$errorCount"
                                        badge-color="danger"
                                        icon="heroicon-m-exclamation-triangle"
                                        wire:click="setReviewTab('errors')"
                                    >
                                        Errors ({{ $errorCount }})
                                    </x-filament::tabs.item>
                                @endif

                                <x-filament::tabs.item
                                    :active="$reviewTab === 'ready'"
                                    icon="heroicon-m-check-circle"
                                    wire:click="setReviewTab('ready')"
                                >
                                    Ready to apply ({{ $readyCount }})
                                </x-filament::tabs.item>

                                @if ($unchangedCount > 0)
                                    <x-filament::tabs.item
                                        :active="$reviewTab === 'unchanged'"
                                        wire:click="setReviewTab('unchanged')"
                                    >
                                        Unchanged ({{ $unchangedCount }})
                                    </x-filament::tabs.item>
                                @endif

                                @if ($skippedBlankCount > 0)
                                    <x-filament::tabs.item
                                        :active="$reviewTab === 'blank_skipped'"
                                        wire:click="setReviewTab('blank_skipped')"
                                    >
                                        Blank skipped ({{ $skippedBlankCount }})
                                    </x-filament::tabs.item>
                                @endif

                                <x-filament::tabs.item
                                    :active="$reviewTab === 'all'"
                                    wire:click="setReviewTab('all')"
                                >
                                    All rows ({{ count($allPreviewRows) }})
                                </x-filament::tabs.item>
                            </x-tala-navigation>
                        @endif

                        @if ($filteredPreviewRows === [])
                            <div class="tala-import-preview__empty">
                                <p>
                                    @if ($totalRows === 0)
                                        No student rows were found below Row {{ $headerRowNumber }}.
                                    @elseif ($reviewTab === 'ready')
                                        No grade changes are ready to apply in this spreadsheet compared with your current draft.
                                    @else
                                        No rows match this filter.
                                    @endif
                                </p>
                            </div>
                        @else
                            <div class="tala-import-preview__table-wrap is-full-page is-responsive-cards" tabindex="0" role="region" aria-label="Grade import row preview">
                                <table class="tala-import-preview__table">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="tala-import-preview__col-row">Row</th>
                                            <th scope="col">Student</th>
                                            <th scope="col">Current</th>
                                            <th scope="col">New result</th>
                                            <th scope="col">INC completion note</th>
                                            <th scope="col">Status &amp; details</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($filteredPreviewRows as $rowIdx => $row)
                                            @php
                                                $status = (string) ($row['status'] ?? 'ready');
                                                $badgeColor = match ($status) {
                                                    'ready' => 'success',
                                                    'error' => 'danger',
                                                    default => 'gray',
                                                };
                                                $statusLabel = match ($status) {
                                                    'ready' => 'Ready to apply',
                                                    'error' => 'Error',
                                                    'unchanged' => 'Unchanged',
                                                    'blank_skipped' => 'Blank skipped',
                                                    default => $status,
                                                };
                                            @endphp
                                            <tr
                                                wire:key="grade-preview-row-{{ $row['line'] }}-{{ $rowIdx }}"
                                                @class([
                                                    'is-blocked' => $status === 'error',
                                                    'is-skipped' => in_array($status, ['unchanged', 'blank_skipped'], true),
                                                ])
                                            >
                                                <td class="tala-import-preview__cell-row" data-label="Row">#{{ $row['line'] }}</td>
                                                <th scope="row" data-label="Student">
                                                    <div class="tala-import-preview__subject-main">
                                                        <span class="tala-import-preview__title">
                                                            {{ filled($row['legal_name'] ?? null) ? $row['legal_name'] : 'Unmatched row' }}
                                                        </span>
                                                        @if (filled($row['student_number'] ?? null))
                                                            <span class="tala-import-preview__code tabular-nums">{{ $row['student_number'] }}</span>
                                                        @endif
                                                    </div>
                                                    @if (($row['matched_by'] ?? '') === 'student_name')
                                                        <div class="tala-import-preview__hours-meta">Matched by student name</div>
                                                    @endif
                                                </th>
                                                <td class="tabular-nums" data-label="Current">
                                                    {{ $row['current_result'] ?? '—' }}
                                                </td>
                                                <td class="tabular-nums" data-label="New result">
                                                    @if (filled($row['new_result'] ?? null))
                                                        <x-filament::badge :color="$row['new_result'] === 'INC' ? 'warning' : ($row['new_result'] === '5.00' ? 'danger' : 'success')" size="sm">
                                                            {{ $row['new_result'] }}
                                                        </x-filament::badge>
                                                    @elseif (filled($row['raw_grade'] ?? null))
                                                        <code>{{ $row['raw_grade'] }}</code>
                                                    @else
                                                        <span class="tala-import-preview__prereq-none">—</span>
                                                    @endif
                                                </td>
                                                <td data-label="INC completion note">
                                                    {{ filled($row['new_inc_note'] ?? null) ? $row['new_inc_note'] : '—' }}
                                                </td>
                                                <td class="tala-import-preview__cell-status" data-label="Status &amp; details">
                                                    <div class="tala-import-preview__status-stack">
                                                        <div class="tala-import-preview__status-badges">
                                                            <x-filament::badge size="sm" :color="$badgeColor" class="tala-import-status-badge">
                                                                {{ $statusLabel }}
                                                            </x-filament::badge>
                                                        </div>
                                                        @if ($status === 'error')
                                                            <p class="tala-import-field__error">{{ $row['message'] }}</p>
                                                        @else
                                                            <p class="tala-import-preview__calm-note">{{ $row['message'] }}</p>
                                                        @endif
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </section>

            {{-- Sticky Bottom Action Bar --}}
            <footer class="tala-import-sticky-footer" aria-label="Grade import actions">
                <div class="tala-import-sticky-footer__summary">
                    <span class="tala-import-sticky-footer__counts">
                        <strong>{{ $readyCount }} {{ \Illuminate\Support\Str::plural('grade', $readyCount) }} ready to apply</strong>
                        @if ($unchangedCount > 0)
                            <span>· {{ $unchangedCount }} unchanged</span>
                        @endif
                        @if ($skippedBlankCount > 0)
                            <span>· {{ $skippedBlankCount }} blank skipped</span>
                        @endif
                    </span>

                    @if ($importLockBlocked)
                        <span class="tala-import-sticky-footer__replace-badge">
                            Refresh class &amp; re-check before applying
                        </span>
                    @elseif ($errorCount > 0)
                        <span class="tala-import-sticky-footer__replace-badge">
                            {{ $errorCount }} {{ \Illuminate\Support\Str::plural('error', $errorCount) }} must be resolved
                        </span>
                    @endif
                </div>

                <div class="tala-import-sticky-footer__actions">
                    <x-filament::button
                        type="button"
                        color="gray"
                        icon="heroicon-m-arrow-left"
                        wire:click="goToStep(2)"
                    >
                        Back to columns
                    </x-filament::button>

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
                        wire:click="commitImport"
                        wire:loading.attr="disabled"
                        wire:target="commitImport"
                        :disabled="$importLockBlocked || $errorCount > 0 || $readyCount === 0"
                    >
                        Apply to draft
                    </x-filament::button>
                </div>
            </footer>
        @endif
    </div>
</x-filament-panels::page>
