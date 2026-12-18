<x-filament-panels::page>
    @php
        $copies = $this->previewCopies();
        $hasTor = $copies !== [];
        $terms = $this->groupedTerms();
        $summary = $this->standingSummary();
        $yearOptions = $this->yearLevelOptions();
        $siaGrades = $this->siaPassingGradeOptions();
        $differentGrades = $this->differentCurriculumGradeOptions();
        $isSame = $this->sameCurriculum === 'same';
        $firstTermKey = $terms[0]['key'] ?? 'all';
        $learnerName = $this->learnerName();
        $parts = preg_split('/\s+/', trim($learnerName)) ?: [];
        $initials = strtoupper(collect($parts)->filter()->take(2)->map(fn (string $part): string => mb_substr($part, 0, 1))->implode('')) ?: 'TR';
        $manilaToday = $this->manilaToday();
    @endphp

    <form wire:submit="save" class="tala-crediting-page" novalidate>
        <div class="tala-crediting-layout {{ $hasTor && $this->showTorPreview ? 'is-split' : '' }}">
            @if ($hasTor && $this->showTorPreview)
                <div class="tala-crediting-layout__tor">
                    @include('filament.admin.enrollments.crediting-tor-preview', ['copies' => $copies])
                </div>
            @endif

            <div class="tala-crediting-layout__main">
                @include('filament.admin.enrollments.crediting-identity-card', [
                    'learnerName' => $learnerName,
                    'learnerInitials' => $initials,
                    'subtitle' => $this->learnerSubtitle(),
                    'hasTorPreview' => $hasTor,
                    'showTorPreview' => $this->showTorPreview,
                    'summary' => $summary,
                ])

                @if (! $hasTor)
                    @include('filament.admin.enrollments.crediting-tor-preview', ['copies' => []])
                @endif

                @if ($errors->any())
                    <x-tala-access-alert variant="danger" title="Check the highlighted fields before saving">
                        <p>{{ $errors->first() }}</p>
                    </x-tala-access-alert>
                @endif

                <section class="tala-crediting-card tala-task-surface" aria-labelledby="crediting-setup-heading">
                    <h2 id="crediting-setup-heading" class="sr-only">Curriculum setup</h2>

                    @if ($this->canChangeCurriculum())
                        <div class="tala-crediting-field">
                            <label for="crediting-curriculum-version" class="tala-crediting-label">
                                SIA curriculum <span class="tala-crediting-required" aria-hidden="true">*</span>
                            </label>
                            <select
                                id="crediting-curriculum-version"
                                wire:model.live="curriculumVersionId"
                                class="tala-crediting-select"
                            >
                                @foreach ($this->curriculumOptions() as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('curriculumVersionId')
                                <p class="tala-crediting-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <fieldset class="tala-crediting-fieldset">
                        <legend class="tala-crediting-label">
                            Is the previous school’s curriculum the same as SIA’s? <span class="tala-crediting-required" aria-hidden="true">*</span>
                        </legend>
                        <div class="fi-fo-radio tala-choice-options tala-choice-options--cards tala-choice-options--wide">
                            <label class="fi-fo-radio-label">
                                <input
                                    type="radio"
                                    name="sameCurriculum"
                                    value="same"
                                    wire:model.live="sameCurriculum"
                                    class="fi-radio-input"
                                />
                                <div class="fi-fo-radio-label-text">
                                    <p>Same curriculum</p>
                                    <p class="fi-fo-radio-label-description">Another SIA branch or identical SIA curriculum. Subject code, title, and units auto-fill.</p>
                                </div>
                            </label>
                            <label class="fi-fo-radio-label">
                                <input
                                    type="radio"
                                    name="sameCurriculum"
                                    value="different"
                                    wire:model.live="sameCurriculum"
                                    class="fi-radio-input"
                                />
                                <div class="fi-fo-radio-label-text">
                                    <p>Different curriculum</p>
                                    <p class="fi-fo-radio-label-description">Another college or university. Record the previous school’s code, title, units, and TOR grade.</p>
                                </div>
                            </label>
                        </div>
                        @error('sameCurriculum')
                            <p class="tala-crediting-error">{{ $message }}</p>
                        @enderror
                    </fieldset>
                </section>

                @if (filled($this->sameCurriculum))
                    <section
                        class="tala-crediting-subjects tala-task-surface"
                        aria-labelledby="crediting-subjects-heading"
                        x-data="{
                            activeTerm: @js($firstTermKey),
                            search: '',
                            creditedOnly: false,
                            matchesSearch(code, title) {
                                const q = this.search.trim().toLowerCase();
                                if (!q) return true;
                                return code.toLowerCase().includes(q) || title.toLowerCase().includes(q);
                            }
                        }"
                        x-effect="if ({{ $summary['credited_count'] }} === 0) creditedOnly = false"
                    >
                        <div class="tala-crediting-subjects__top">
                            <h2 id="crediting-subjects-heading" class="tala-crediting-subjects__heading">Curriculum subjects</h2>
                            <p class="tala-crediting-subjects__sub">Check each subject credited from the TOR. Unchecked subjects remain to be taken at SIA.</p>
                        </div>

                        @if ($terms === [])
                            <p class="tala-crediting-empty">Choose a curriculum to list its subjects.</p>
                        @else
                            <div class="tala-crediting-tabs" role="tablist" aria-label="Curriculum terms">
                                @foreach ($terms as $term)
                                    <button
                                        type="button"
                                        role="tab"
                                        class="tala-crediting-tab"
                                        x-bind:class="{ 'is-active': activeTerm === @js($term['key']) }"
                                        x-bind:aria-selected="activeTerm === @js($term['key'])"
                                        x-on:click="activeTerm = @js($term['key'])"
                                    >
                                        <span>{{ $term['short_label'] }}</span>
                                        <span class="tala-crediting-tab__count tala-tabular-nums {{ $term['credited_count'] > 0 ? 'has-credited' : '' }}">
                                            {{ $term['credited_count'] }}/{{ $term['total_count'] }}
                                        </span>
                                    </button>
                                @endforeach
                                @if (count($terms) > 1)
                                    <button
                                        type="button"
                                        role="tab"
                                        class="tala-crediting-tab"
                                        x-bind:class="{ 'is-active': activeTerm === 'all' }"
                                        x-bind:aria-selected="activeTerm === 'all'"
                                        x-on:click="activeTerm = 'all'"
                                    >
                                        <span>All terms</span>
                                        <span class="tala-crediting-tab__count tala-tabular-nums {{ $summary['credited_count'] > 0 ? 'has-credited' : '' }}">
                                            {{ $summary['credited_count'] }}/{{ $summary['total_count'] }}
                                        </span>
                                    </button>
                                @endif
                            </div>

                            <div class="tala-crediting-filterbar">
                                <div class="tala-crediting-search">
                                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="tala-crediting-search__icon" aria-hidden="true" />
                                    <input
                                        type="search"
                                        x-model="search"
                                        placeholder="Filter subjects by code or title…"
                                        aria-label="Filter subjects by code or title"
                                        class="tala-crediting-search__input"
                                    />
                                </div>
                                @if ($summary['credited_count'] > 0)
                                    <button
                                        type="button"
                                        class="tala-crediting-filter-pill"
                                        x-bind:class="{ 'is-active': creditedOnly }"
                                        x-bind:aria-pressed="creditedOnly"
                                        x-on:click="creditedOnly = !creditedOnly"
                                    >
                                        <span>Credited only</span>
                                        <span class="tala-crediting-filter-pill__count tala-tabular-nums">{{ $summary['credited_count'] }}</span>
                                    </button>
                                @endif
                            </div>

                            <div class="tala-crediting-panels">
                                @foreach ($terms as $term)
                                    @php
                                        $allCredited = $term['credited_count'] >= $term['total_count'] && $term['total_count'] > 0;
                                        $hasCredited = $term['credited_count'] > 0;
                                    @endphp
                                    <div
                                        wire:key="crediting-term-{{ $term['key'] }}"
                                        class="tala-crediting-term-panel"
                                        x-show="activeTerm === 'all' || activeTerm === @js($term['key'])"
                                        x-cloak
                                    >
                                        <div class="tala-crediting-term-bar">
                                            <div class="tala-crediting-term-bar__meta">
                                                <h3 class="tala-crediting-term-bar__title">{{ $term['label'] }}</h3>
                                                <p class="tala-crediting-term-bar__counts tala-tabular-nums">
                                                    {{ $term['credited_count'] }} of {{ $term['total_count'] }} credited · {{ number_format($term['credited_units'], 1, '.', '') }} / {{ number_format($term['total_units'], 1, '.', '') }} units
                                                </p>
                                            </div>
                                            <div class="tala-crediting-term-bar__actions">
                                                @if (! $allCredited)
                                                    <x-filament::button
                                                        type="button"
                                                        size="xs"
                                                        color="gray"
                                                        outlined
                                                        wire:click="creditTerm('{{ $term['key'] }}')"
                                                    >
                                                        Credit all
                                                    </x-filament::button>
                                                @endif
                                                @if ($hasCredited)
                                                    <x-filament::button
                                                        type="button"
                                                        size="xs"
                                                        color="gray"
                                                        outlined
                                                        wire:click="clearTerm('{{ $term['key'] }}')"
                                                    >
                                                        Clear
                                                    </x-filament::button>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="tala-crediting-tray">
                                            @foreach ($term['entries'] as $entry)
                                                @php
                                                    $rowKey = $entry['key'];
                                                    $row = $this->rows[$rowKey] ?? [];
                                                    $isCredited = ($row['status'] ?? 'need') === \App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm::StatusCredited;
                                                    $selectedGrade = (string) ($row['tor_grade'] ?? '');
                                                    $isCustomGrade = $selectedGrade === \App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm::GradeOther;
                                                @endphp
                                                <div
                                                    wire:key="crediting-row-{{ $rowKey }}"
                                                    class="tala-crediting-item {{ $isCredited ? 'is-credited' : '' }}"
                                                    x-show="matchesSearch(@js($entry['code']), @js($entry['title'])) && (!creditedOnly || @js($isCredited))"
                                                >
                                                    <div class="tala-crediting-item__head">
                                                        <label class="tala-crediting-item__check">
                                                            <input
                                                                type="checkbox"
                                                                class="fi-checkbox-input tala-crediting-checkbox"
                                                                @checked($isCredited)
                                                                wire:click="toggleSubject('{{ $rowKey }}')"
                                                            />
                                                            <span class="tala-crediting-item__info">
                                                                <span class="tala-crediting-item__code">{{ $entry['code'] }}</span>
                                                                <span class="tala-crediting-item__title">{{ $entry['title'] }}</span>
                                                                <span class="tala-crediting-row__units tala-tabular-nums">
                                                                    {{ $entry['units_float'] }} {{ $entry['units_float'] === 1.0 ? 'unit' : 'units' }}
                                                                </span>
                                                                @if (filled($entry['flag']))
                                                                    <span class="tala-crediting-row__flag">{{ $entry['flag'] }}</span>
                                                                @endif
                                                            </span>
                                                        </label>
                                                        @if ($isCredited)
                                                            <x-filament::badge color="success" size="sm">Credited</x-filament::badge>
                                                        @endif
                                                    </div>

                                                    @if ($isCredited)
                                                        <div class="tala-crediting-source">
                                                            @if ($isSame)
                                                                <div class="tala-crediting-source__grid tala-crediting-source__grid--same">
                                                                    <div class="tala-crediting-field">
                                                                        <label for="tor-grade-{{ $rowKey }}" class="tala-crediting-label">
                                                                            TOR grade <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                        </label>
                                                                        <select
                                                                            id="tor-grade-{{ $rowKey }}"
                                                                            wire:model.live="rows.{{ $rowKey }}.tor_grade"
                                                                            class="tala-crediting-select"
                                                                        >
                                                                            <option value="">Select grade</option>
                                                                            @foreach ($siaGrades as $gradeValue => $gradeLabel)
                                                                                <option value="{{ $gradeValue }}">{{ $gradeLabel }}</option>
                                                                            @endforeach
                                                                            @if ($isCustomGrade || ($selectedGrade !== '' && ! array_key_exists($selectedGrade, $siaGrades)))
                                                                                <option value="{{ \App\Filament\Resources\Enrollments\Schemas\TransferCreditingForm::GradeOther }}">Other (custom)</option>
                                                                            @endif
                                                                        </select>
                                                                        @error("rows.{$rowKey}.tor_grade")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>

                                                                    @if ($isCustomGrade)
                                                                        <div class="tala-crediting-field">
                                                                            <label for="tor-grade-custom-{{ $rowKey }}" class="tala-crediting-label">
                                                                                Grade as printed <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                            </label>
                                                                            <input
                                                                                id="tor-grade-custom-{{ $rowKey }}"
                                                                                type="text"
                                                                                wire:model.blur="rows.{{ $rowKey }}.tor_grade_custom"
                                                                                placeholder="e.g., 92, 88%, 1.2"
                                                                                maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::TorGradeMaxLength }}"
                                                                                class="tala-crediting-input"
                                                                            />
                                                                            @error("rows.{$rowKey}.tor_grade_custom")
                                                                                <p class="tala-crediting-error">{{ $message }}</p>
                                                                            @enderror
                                                                        </div>
                                                                    @endif

                                                                    <div class="tala-crediting-field">
                                                                        <label for="remarks-{{ $rowKey }}" class="tala-crediting-label">Remarks (optional)</label>
                                                                        <input
                                                                            id="remarks-{{ $rowKey }}"
                                                                            type="text"
                                                                            wire:model.blur="rows.{{ $rowKey }}.remarks"
                                                                            placeholder="Optional note on equivalency or approval"
                                                                            maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::RemarksMaxLength }}"
                                                                            class="tala-crediting-input"
                                                                        />
                                                                        @error("rows.{$rowKey}.remarks")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>
                                                                </div>
                                                            @else
                                                                <div class="tala-crediting-source__grid tala-crediting-source__grid--diff-top {{ $isCustomGrade ? 'has-custom' : '' }}">
                                                                    <div class="tala-crediting-field">
                                                                        <label for="source-code-{{ $rowKey }}" class="tala-crediting-label">
                                                                            TOR code <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                        </label>
                                                                        <input
                                                                            id="source-code-{{ $rowKey }}"
                                                                            type="text"
                                                                            wire:model.blur="rows.{{ $rowKey }}.source_course_code"
                                                                            placeholder="{{ $entry['code'] }}"
                                                                            maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::SourceCodeMaxLength }}"
                                                                            class="tala-crediting-input"
                                                                        />
                                                                        @error("rows.{$rowKey}.source_course_code")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>

                                                                    <div class="tala-crediting-field">
                                                                        <label for="source-units-{{ $rowKey }}" class="tala-crediting-label">TOR units</label>
                                                                        <input
                                                                            id="source-units-{{ $rowKey }}"
                                                                            type="number"
                                                                            step="0.5"
                                                                            min="0"
                                                                            max="30"
                                                                            wire:model.blur="rows.{{ $rowKey }}.source_units"
                                                                            placeholder="{{ $entry['units'] }}"
                                                                            class="tala-crediting-input"
                                                                        />
                                                                        @error("rows.{$rowKey}.source_units")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>

                                                                    <div class="tala-crediting-field">
                                                                        <label for="tor-grade-{{ $rowKey }}" class="tala-crediting-label">
                                                                            TOR grade <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                        </label>
                                                                        <select
                                                                            id="tor-grade-{{ $rowKey }}"
                                                                            wire:model.live="rows.{{ $rowKey }}.tor_grade"
                                                                            class="tala-crediting-select"
                                                                        >
                                                                            <option value="">Select grade</option>
                                                                            @foreach ($differentGrades as $groupLabel => $groupOptions)
                                                                                <optgroup label="{{ $groupLabel }}">
                                                                                    @foreach ($groupOptions as $gradeValue => $gradeLabel)
                                                                                        <option value="{{ $gradeValue }}">{{ $gradeLabel }}</option>
                                                                                    @endforeach
                                                                                </optgroup>
                                                                            @endforeach
                                                                        </select>
                                                                        @error("rows.{$rowKey}.tor_grade")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>

                                                                    @if ($isCustomGrade)
                                                                        <div class="tala-crediting-field">
                                                                            <label for="tor-grade-custom-{{ $rowKey }}" class="tala-crediting-label">
                                                                                Grade as printed <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                            </label>
                                                                            <input
                                                                                id="tor-grade-custom-{{ $rowKey }}"
                                                                                type="text"
                                                                                wire:model.blur="rows.{{ $rowKey }}.tor_grade_custom"
                                                                                placeholder="e.g., 92, 88%, 1.2"
                                                                                maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::TorGradeMaxLength }}"
                                                                                class="tala-crediting-input"
                                                                            />
                                                                            @error("rows.{$rowKey}.tor_grade_custom")
                                                                                <p class="tala-crediting-error">{{ $message }}</p>
                                                                            @enderror
                                                                        </div>
                                                                    @endif
                                                                </div>

                                                                <div class="tala-crediting-source__grid tala-crediting-source__grid--diff-bottom">
                                                                    <div class="tala-crediting-field">
                                                                        <label for="source-title-{{ $rowKey }}" class="tala-crediting-label">
                                                                            TOR course title <span class="tala-crediting-required" aria-hidden="true">*</span>
                                                                        </label>
                                                                        <input
                                                                            id="source-title-{{ $rowKey }}"
                                                                            type="text"
                                                                            wire:model.blur="rows.{{ $rowKey }}.source_course_title"
                                                                            placeholder="{{ $entry['title'] }}"
                                                                            maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::SourceTitleMaxLength }}"
                                                                            class="tala-crediting-input"
                                                                        />
                                                                        @error("rows.{$rowKey}.source_course_title")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>

                                                                    <div class="tala-crediting-field">
                                                                        <label for="remarks-{{ $rowKey }}" class="tala-crediting-label">Remarks (optional)</label>
                                                                        <input
                                                                            id="remarks-{{ $rowKey }}"
                                                                            type="text"
                                                                            wire:model.blur="rows.{{ $rowKey }}.remarks"
                                                                            placeholder="Optional note on equivalency or approval"
                                                                            maxlength="{{ \App\Actions\Enrollment\StoreRegistrationCreditEvaluation::RemarksMaxLength }}"
                                                                            class="tala-crediting-input"
                                                                        />
                                                                        @error("rows.{$rowKey}.remarks")
                                                                            <p class="tala-crediting-error">{{ $message }}</p>
                                                                        @enderror
                                                                    </div>
                                                                </div>
                                                            @endif
                                                        </div>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif

                <section class="tala-crediting-card tala-task-surface" aria-labelledby="crediting-approval-heading">
                    <div class="tala-crediting-card__head">
                        <h2 id="crediting-approval-heading">Year-level standing &amp; external approval</h2>
                    </div>

                    <div class="tala-crediting-field">
                        <label for="crediting-year-standing" class="tala-crediting-label">Year-level standing override (optional)</label>
                        <select
                            id="crediting-year-standing"
                            wire:model.live="assessedYearLevel"
                            class="tala-crediting-select"
                        >
                            <option value="">Auto (computed from credited units)</option>
                            @foreach ($yearOptions as $yearNum => $yearLabel)
                                <option value="{{ $yearNum }}">{{ $yearLabel }}</option>
                            @endforeach
                        </select>
                        <p class="tala-crediting-helper">
                            Computed standing from credited units (75% per-year rule): <strong>{{ $summary['computed_label'] }}</strong>. Leave blank to use automatic calculation, or choose a year level to override.
                        </p>
                        @error('assessedYearLevel')
                            <p class="tala-crediting-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="tala-crediting-approval-grid">
                        <div class="tala-crediting-field">
                            <label for="crediting-authority-ref" class="tala-crediting-label">
                                External approval memo or reference <span class="tala-crediting-required" aria-hidden="true">*</span>
                            </label>
                            <input
                                id="crediting-authority-ref"
                                type="text"
                                wire:model.blur="authorityReference"
                                placeholder="e.g., Memo 2026-014 or approving office"
                                maxlength="255"
                                class="tala-crediting-input"
                            />
                            @error('authorityReference')
                                <p class="tala-crediting-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="tala-crediting-field">
                            <label for="crediting-approved-on" class="tala-crediting-label">
                                External approval date <span class="tala-crediting-required" aria-hidden="true">*</span>
                            </label>
                            <input
                                id="crediting-approved-on"
                                type="date"
                                wire:model.blur="approvedOn"
                                max="{{ $manilaToday }}"
                                class="tala-crediting-input"
                            />
                            <p class="tala-crediting-helper">Date on the signed external evaluation or memo (Philippine Time), not system entry date.</p>
                            @error('approvedOn')
                                <p class="tala-crediting-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <p class="tala-crediting-helper">Earlier crediting stays in history. Leave all subjects unchecked for a no-credit result.</p>
                </section>
            </div>
        </div>

        <div class="tala-crediting-footer">
            <div class="tala-crediting-footer__summary tala-tabular-nums">
                <strong>{{ $summary['credited_count'] }} of {{ $summary['total_count'] }} credited</strong>
                <span>· {{ number_format($summary['credited_units'], 1, '.', '') }} units</span>
                <span>· Standing: <strong>{{ $summary['effective_label'] }}</strong></span>
            </div>
            <div class="tala-crediting-footer__actions">
                <x-filament::button tag="a" :href="$this->cancelUrl()" color="gray" outlined>
                    Cancel
                </x-filament::button>
                <x-filament::button type="submit" color="primary" icon="heroicon-o-check" wire:loading.attr="disabled" wire:target="save">
                    Save crediting
                </x-filament::button>
            </div>
        </div>
    </form>

    @if ($hasTor)
        <div wire:ignore wire:key="crediting-tor-zoom-modals">
            @foreach ($copies as $copy)
                <x-document-viewer
                    :id="'crediting-zoom-'.$copy['id']"
                    :view-url="$copy['view_url']"
                    :download-url="$copy['download_url']"
                    :title="$copy['label']"
                    download-label="Download document"
                    privacy-note="Private to authorized school staff. If your browser cannot display the file, download it below."
                    loading-message="Loading document…"
                    :preview-aria-label="$copy['label'].' enlarged preview'"
                    width="6xl"
                    :show-trigger="false"
                    :inline="false"
                />
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
