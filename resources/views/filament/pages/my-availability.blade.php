<x-filament-panels::page>
    <div class="tala-faculty-workflow">
        @if (! $term)
            <x-servitech-empty-state
                illustrated
                heading="No active term yet"
                description="Your availability opens here once the Registrar creates and activates a term."
                icon="heroicon-o-calendar-days"
            />
        @else
            <x-record-scope-bar class="tala-faculty-term-card"
                label="Active term"
                icon="heroicon-o-calendar-days"
                :scope-title="$scopeTitle"
                :scope-meta="$scopeMeta"
            />

            @if ($registrarNotTeaching ?? false)
                <x-servitech-task-state
                    heading="Marked as not teaching this term by the Registrar"
                    description="The Registrar set your teaching load to 0 units for this term (Not teaching (Registrar)), so you will not be assigned classes. Contact the Registrar if your teaching status for this term needs to be restored."
                    icon="heroicon-o-information-circle"
                    :badge="($isTermClosed ?? false) ? 'Term closed · Read-only' : 'Read-only'"
                    badge-color="gray"
                    :note="filled($registrarNotTeachingReason ?? null) ? $registrarNotTeachingReason : null"
                    note-label="Recorded reason"
                />
            @elseif ($isTermClosed ?? false)
                <x-servitech-task-state
                    heading="This term is closed"
                    description="Availability for a closed term is read-only and can no longer be edited."
                    icon="heroicon-o-lock-closed"
                    badge="Read-only"
                    badge-color="gray"
                />
            @endif

            @if ($hasPublishedImpact)
                <x-servitech-task-state
                    attention
                    icon="heroicon-o-exclamation-triangle"
                    heading="Some current classes conflict with your updated availability"
                    description="Continue teaching these classes until the Registrar publishes an updated schedule."
                >
                    <x-filament::button tag="a" color="gray" size="sm" :href="\App\Filament\Pages\FacultySchedule::getUrl(['termId' => $term->id])">
                        View my schedule
                    </x-filament::button>
                    @if ($lateImpactMeetings !== [] || $needsGridReview)
                        <x-slot:details>
                            @if ($needsGridReview)
                                <p>
                                    <strong>School teaching hours changed:</strong>
                                    {{ $canEditAvailability
                                        ? 'Adjust the highlighted days below to match the updated school hours.'
                                        : 'Some of your recorded teaching windows fall outside the updated school hours. Contact the Registrar if your availability needs adjustment.' }}
                                </p>
                            @endif
                            @if ($lateImpactMeetings !== [])
                                <ul class="tala-faculty-affected-list mt-1">
                                    @foreach ($lateImpactMeetings as $meeting)
                                        <li class="tala-faculty-affected-row">
                                            <div class="tala-faculty-affected-row__main">
                                                <strong>{{ collect([$meeting['course_code'] ?? null, $meeting['course_title'] ?? null, $meeting['section_code'] ?? null])->filter()->implode(' · ') ?: 'Official class' }}</strong>
                                                <span class="tabular-nums">{{ $meeting['day_label'] }} · {{ $meeting['time_label'] }}</span>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </x-slot:details>
                    @endif
                </x-servitech-task-state>
            @elseif ($needsGridReview)
                <x-servitech-task-state
                    attention
                    icon="heroicon-o-exclamation-triangle"
                    heading="School teaching hours changed"
                    :description="$canEditAvailability
                        ? 'Adjust the highlighted days below to match the updated school hours.'
                        : 'Some of your recorded teaching windows fall outside the updated school hours. Contact the Registrar if your availability needs adjustment.'"
                />
            @endif

            @if (! ($canEditAvailability ?? $hasActiveCoreCalendar) && ! $currentDeclaration && ! ($registrarNotTeaching ?? false))
                <x-servitech-empty-state
                    illustrated
                    :heading="($isTermClosed ?? false) ? 'No availability recorded for this closed term' : 'Teaching calendar is not active yet'"
                    :description="($isTermClosed ?? false) ? 'This term is closed, so availability responses can no longer be submitted.' : 'Availability opens as soon as the Registrar activates the teaching calendar for this term.'"
                />
            @else
                @php
                    $hasLockedChangeRequestForm = ! $canEditAvailability && ($lockedByPublication ?? false) && ($currentDeclaration || ($registrarNotTeaching ?? false));
                    $hasAvailabilityForm = $canEditAvailability || $hasLockedChangeRequestForm;
                    $availabilityFormAction = $canEditAvailability ? 'saveAvailability' : 'submitChangeRequest';
                @endphp
                <section @class([
                    'tala-task-surface tala-availability-card',
                    'tala-availability-card--locked' => ! $canEditAvailability,
                ]) aria-labelledby="faculty-availability-status-heading">
                    @if ($hasAvailabilityForm)
                        <form wire:submit="{{ $availabilityFormAction }}" wire:key="availability-form-{{ $availabilityFormAction }}" novalidate>
                    @endif
                    <div class="tala-availability-card__body">
                        <header class="tala-availability-header">
                            <div class="tala-availability-header__main">
                                <h2 id="faculty-availability-status-heading">{{ $statusHeading }}</h2>
                                @if ($currentDeclaration)
                                    <p class="tala-availability-header__meta tabular-nums">
                                        {{ $currentDeclaration->version === 1 ? 'Sent' : 'Updated' }}
                                        {{ \App\Support\DisplayDateTime::format($currentDeclaration->declared_at) }}
                                    </p>
                                @elseif ($registrarNotTeaching ?? false)
                                    <p class="tala-availability-header__meta">
                                        Read-only while the Registrar has you marked as not teaching this term.
                                    </p>
                                @elseif ($isPastDeadline ?? false)
                                    <p class="tala-availability-header__meta tala-availability-header__meta--overdue">
                                        Your reply is overdue. Send it now so the Registrar can plan your classes.
                                    </p>
                                @else
                                    <p class="tala-availability-header__meta">
                                        Tell the Registrar when you can teach so your classes fit your week.
                                    </p>
                                @endif
                            </div>
                            @if (! $canEditAvailability && ($weeklyHoursSummary || ($lockedByPublication ?? false)))
                                <div class="tala-availability-header__metrics">
                                    @if ($lockedByPublication ?? false)
                                        <x-filament::badge color="gray" size="sm" icon="heroicon-m-lock-closed">
                                            Timetable published
                                        </x-filament::badge>
                                    @endif
                                    @if ($weeklyHoursSummary)
                                        <p class="tala-availability-hours-pill tabular-nums">{{ $weeklyHoursSummary }}</p>
                                    @endif
                                </div>
                            @endif
                        </header>

                        @if ($canEditAvailability && $groupedApprovedHours !== [])
                            <p class="tala-availability-school-hours tabular-nums">
                                <strong>School hours:</strong> {{ implode(' · ', $groupedApprovedHours) }}
                            </p>
                        @endif

                        @if (filled($currentDeclaration?->correction_reason))
                            <p class="tala-work-footnote"><strong>Your note:</strong> {{ $currentDeclaration->correction_reason }}</p>
                        @endif

                        @if ($effectiveMode === \App\Models\FacultyAvailabilityDeclaration::ModeLegacyUnavailability)
                            <div class="tala-context-inset space-y-2">
                                <h3 class="text-sm font-semibold">Recorded unavailable times</h3>
                                <p class="text-sm text-gray-500 dark:text-gray-400">
                                    Recorded under the earlier unavailable-times format.
                                </p>
                                @if ($legacyUnavailableTimes->isEmpty())
                                    <p class="text-sm">No recurring unavailable times recorded.</p>
                                @else
                                    <ul class="tala-availability-legacy-list tabular-nums">
                                        @foreach ($legacyUnavailableTimes as $interval)
                                            <li><strong>{{ $interval['day'] }}</strong> <span>{{ $interval['time'] }}</span></li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endif

                        @if ($canEditAvailability)
                            <div class="tala-availability-form">
                                <fieldset class="tala-availability-fieldset">
                                    <legend class="tala-availability-fieldset__legend">When can you teach this term?</legend>
                                    <div class="tala-choice-options fi-fo-radio tala-availability-modes">
                                        @foreach ([
                                            \App\Models\FacultyAvailabilityDeclaration::ModeAnyApproved => ['Any time during school hours', 'You can be given classes on any school day and time. Changes to school hours apply automatically.'],
                                            \App\Models\FacultyAvailabilityDeclaration::ModeWindows => ['Only on certain days', 'Pick each day you can teach. Most days take one click.'],
                                            \App\Models\FacultyAvailabilityDeclaration::ModeCannotTeach => ['Not teaching this term', 'You will not be given any classes this term.'],
                                        ] as $modeValue => [$modeLabel, $modeHint])
                                            <label class="fi-fo-radio-label">
                                                <input
                                                    type="radio"
                                                    name="availability_mode"
                                                    value="{{ $modeValue }}"
                                                    wire:model.live="availabilityMode"
                                                    class="fi-radio-input"
                                                />
                                                <span class="fi-fo-radio-label-text">
                                                    <span class="block">{{ $modeLabel }}</span>
                                                    <span class="block fi-fo-radio-label-description">{{ $modeHint }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @error('availabilityMode')
                                        <p class="tala-availability-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </fieldset>

                                @if ($availabilityMode === \App\Models\FacultyAvailabilityDeclaration::ModeWindows)
                                    <div class="tala-availability-days" role="group" aria-labelledby="faculty-availability-days-heading">
                                        <div class="tala-availability-days__header">
                                            <h3 id="faculty-availability-days-heading">Your teaching days</h3>
                                            <span class="tala-availability-days__hint">Choose Custom only for unusual hours. Breaks are never scheduled.</span>
                                        </div>

                                        <ul class="tala-availability-day-list">
                                            @foreach ($editorDayRows as $row)
                                                @php
                                                    $selectedPreset = $row['preset_options'][$row['preset']] ?? null;
                                                @endphp
                                                <li
                                                    wire:key="availability-day-{{ $row['day_of_week'] }}"
                                                    @class([
                                                        'tala-availability-day-row',
                                                        'is-enabled' => $row['is_enabled'],
                                                        'is-outside-grid' => $row['has_warning'],
                                                    ])
                                                >
                                                    <div class="tala-availability-day-row__identity">
                                                        <span class="tala-availability-day-row__name">{{ $row['day_label'] }}</span>
                                                        <span class="tala-availability-day-row__bounds tabular-nums">
                                                            @if ($row['is_enabled'] && ! $row['show_custom'] && filled($selectedPreset['hint'] ?? null))
                                                                {{ $selectedPreset['hint'] }}
                                                            @elseif (! $row['is_enabled'])
                                                                Not available
                                                            @else
                                                                {{ $row['hours_label'] }}
                                                            @endif
                                                            @if ($row['breaks_label'])
                                                                · {{ $row['breaks_label'] }}
                                                            @endif
                                                        </span>
                                                    </div>

                                                    <x-tala-navigation compact stretch :label="$row['day_label'].' availability'" class="tala-availability-day-presets">
                                                        @foreach ($row['preset_options'] as $presetKey => $presetOption)
                                                            <x-filament::tabs.item
                                                                :active="$row['preset'] === $presetKey"
                                                                wire:click="setDayPreset({{ $row['day_of_week'] }}, '{{ $presetKey }}')"
                                                                :title="$presetOption['hint']"
                                                            >
                                                                {{ $presetOption['label'] }}
                                                            </x-filament::tabs.item>
                                                        @endforeach
                                                    </x-tala-navigation>

                                                    @if ($row['show_custom'])
                                                        <div class="tala-availability-custom">
                                                            <div class="tala-availability-ranges">
                                                                @foreach ($row['ranges'] as $range)
                                                                    <div wire:key="availability-day-{{ $row['day_of_week'] }}-range-{{ $range['index'] }}" class="tala-availability-range-row">
                                                                        <label class="tala-availability-time-field">
                                                                            <span class="sr-only">{{ $row['day_label'] }} from</span>
                                                                            <select wire:model.live="dayWindows.{{ $row['day_of_week'] }}.{{ $range['index'] }}.start_time" class="fi-select-input tala-availability-select tabular-nums">
                                                                                @foreach ($range['start_options'] as $value => $label)
                                                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                                                @endforeach
                                                                            </select>
                                                                        </label>
                                                                        <span class="tala-availability-range-sep" aria-hidden="true">to</span>
                                                                        <label class="tala-availability-time-field">
                                                                            <span class="sr-only">{{ $row['day_label'] }} until</span>
                                                                            <select wire:model.live="dayWindows.{{ $row['day_of_week'] }}.{{ $range['index'] }}.end_time" class="fi-select-input tala-availability-select tabular-nums">
                                                                                @foreach ($range['end_options'] as $value => $label)
                                                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                                                @endforeach
                                                                            </select>
                                                                        </label>
                                                                        @if (count($row['ranges']) > 1 || ! $row['is_approved_day'])
                                                                            <button type="button" wire:click="removeDayRange({{ $row['day_of_week'] }}, {{ $range['index'] }})" class="tala-availability-icon-btn" aria-label="Remove this time on {{ $row['day_label'] }}">
                                                                                <x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4" aria-hidden="true" />
                                                                            </button>
                                                                        @endif
                                                                    </div>
                                                                @endforeach
                                                            </div>
                                                            @if ($row['is_approved_day'])
                                                                <button type="button" wire:click="addDayRange({{ $row['day_of_week'] }})" class="tala-availability-inline-btn">
                                                                    + Add another time
                                                                </button>
                                                            @endif
                                                        </div>
                                                    @endif

                                                    @if ($row['has_warning'])
                                                        <p class="tala-availability-day-row__warning">
                                                            <x-filament::badge color="warning" size="sm">Outside school hours</x-filament::badge>
                                                            <span>{{ $row['warning_reason'] }}</span>
                                                        </p>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>

                                        @if (! empty($breakSplitWarning))
                                            <section class="tala-warning-banner" role="status" aria-labelledby="faculty-break-split-warning-heading">
                                                <h4 id="faculty-break-split-warning-heading" class="flex items-center gap-2 text-sm font-semibold">
                                                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5" aria-hidden="true" />
                                                    <span>Some of your subjects need a longer block</span>
                                                </h4>
                                                <p class="text-sm">
                                                    After breaks, your longest block is <strong class="tabular-nums">{{ $breakSplitWarning['longest_block_label'] }}</strong>, shorter than <strong>{{ $breakSplitWarning['subjects_summary'] }}</strong>. Choose a longer time on one day, or save as-is if you don't expect to teach it.
                                                </p>
                                            </section>
                                        @endif

                                        @error('teachingWindows')
                                            <p class="tala-availability-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif

                                @if ($hasDeclaration ?? false)
                                    <div class="tala-availability-reason">
                                        <label for="faculty-correction-reason">
                                            What changed? <span class="tala-availability-required" aria-hidden="true">*</span>
                                        </label>
                                        <textarea
                                            id="faculty-correction-reason"
                                            wire:model="correctionReason"
                                            rows="2"
                                            maxlength="500"
                                            required
                                            aria-invalid="{{ $errors->has('correctionReason') ? 'true' : 'false' }}"
                                            placeholder="For example: I now teach at another school on Fridays."
                                            class="tala-availability-textarea"
                                        ></textarea>
                                        @error('correctionReason')
                                            <p class="tala-availability-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif
                            </div>
                        @elseif ($currentDeclaration || ($registrarNotTeaching ?? false))
                            @if ($currentDeclaration && $effectiveMode === \App\Models\FacultyAvailabilityDeclaration::ModeWindows && $teachingWindows->isNotEmpty())
                                <ul class="tala-availability-readonly-list tabular-nums">
                                    @foreach ($teachingWindows as $window)
                                        <li>
                                            <div class="space-y-1">
                                                <strong>{{ $window['day'] }}</strong>
                                                @if (filled($window['outside_reason'] ?? null))
                                                    <div>
                                                        <x-filament::badge color="warning" size="sm">Outside school hours</x-filament::badge>
                                                    </div>
                                                @endif
                                            </div>
                                            <span>{{ $window['time'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @elseif ($currentDeclaration && $effectiveMode === \App\Models\FacultyAvailabilityDeclaration::ModeCannotTeach)
                                <p class="tala-work-footnote">You are not teaching this term.</p>
                            @endif

                            @if ($lockedByPublication ?? false)
                                <div class="tala-availability-request" aria-labelledby="faculty-availability-request-heading">
                                    <div class="tala-availability-request__intro">
                                        <div>
                                            <h3 id="faculty-availability-request-heading">Need a change?</h3>
                                            <p>The official timetable is published, so the Registrar makes any change. Tell them what you need here.</p>
                                        </div>
                                    </div>

                                    @if ($openChangeRequest)
                                        <div class="tala-availability-request__pending" role="status">
                                            <x-filament::badge color="warning" size="sm">Waiting for the Registrar</x-filament::badge>
                                            <span>Sent {{ \App\Support\DisplayDateTime::format($openChangeRequest->requested_at) }}: “{{ $openChangeRequest->message }}”</span>
                                        </div>
                                    @elseif ($answeredChangeRequest && $answeredChangeRequest->outcome === \App\Models\FacultyAvailabilityChangeRequest::OutcomeUpdated)
                                        <div class="tala-availability-request__reply" role="status">
                                            <x-filament::badge color="success" size="sm">Change request resolved</x-filament::badge>
                                            <span>
                                                Updated by the Registrar {{ \App\Support\DisplayDateTime::format($answeredChangeRequest->closed_at) }}@if (filled($answeredChangeRequest->reply)): {{ $answeredChangeRequest->reply }}@else.@endif
                                            </span>
                                        </div>
                                    @elseif ($answeredChangeRequest && $answeredChangeRequest->outcome === \App\Models\FacultyAvailabilityChangeRequest::OutcomeDeclined)
                                        <div class="tala-availability-request__reply" role="status">
                                            <x-filament::badge color="gray" size="sm">Request declined</x-filament::badge>
                                            <span>
                                                <strong>Registrar replied {{ \App\Support\DisplayDateTime::format($answeredChangeRequest->closed_at) }}:</strong>
                                                {{ $answeredChangeRequest->reply }}
                                            </span>
                                        </div>
                                    @endif

                                    <div class="tala-availability-request__field">
                                        <label for="faculty-change-request" class="sr-only">What do you need to change?</label>
                                        <textarea
                                            id="faculty-change-request"
                                            wire:model="changeRequestMessage"
                                            rows="3"
                                            maxlength="1000"
                                            aria-invalid="{{ $errors->has('changeRequestMessage') ? 'true' : 'false' }}"
                                            placeholder="{{ $openChangeRequest ? 'Replace or clarify your request…' : 'For example: I can no longer teach on Saturdays from January.' }}"
                                            class="tala-availability-textarea"
                                        ></textarea>
                                        @error('changeRequestMessage')
                                            <p class="tala-availability-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                            @elseif (! ($isTermClosed ?? false) && ! ($registrarNotTeaching ?? false) && ! $hasActiveCoreCalendar && ! ($hasDeclaration ?? false))
                                <p class="tala-work-footnote">Availability opens when the Registrar activates this term's teaching calendar.</p>
                            @endif
                        @endif
                    </div>

                    @if ($canEditAvailability)
                        <footer class="tala-card__footer tala-availability-footer">
                            @php
                                $hoursTargetStatus = $hoursTarget['status'] ?? 'neutral';
                            @endphp
                            <p
                                @class([
                                    'tala-availability-footer__status',
                                    'tabular-nums',
                                    'is-met' => $hoursTargetStatus === 'met',
                                    'is-short' => $hoursTargetStatus === 'short',
                                    'is-neutral' => $hoursTargetStatus === 'neutral',
                                ])
                                role="status"
                                aria-live="polite"
                            >
                                @if (! empty($hoursTarget))
                                    <x-filament::icon
                                        :icon="match ($hoursTargetStatus) { 'met' => 'heroicon-m-check-circle', 'short' => 'heroicon-m-exclamation-triangle', default => 'heroicon-m-clock' }"
                                        class="tala-availability-footer__icon"
                                        aria-hidden="true"
                                    />
                                @endif
                                <span>
                                    @if ($availabilityMode === \App\Models\FacultyAvailabilityDeclaration::ModeWindows)
                                        {{ $weeklyHoursSummary ? str_replace(' (excluding breaks)', '', $weeklyHoursSummary) : 'No days chosen yet' }}@if (! empty($hoursTarget)) · {{ $hoursTarget['label'] }}@endif
                                    @elseif ($availabilityMode === \App\Models\FacultyAvailabilityDeclaration::ModeAnyApproved)
                                        All school hours · fits any class
                                    @elseif ($availabilityMode === \App\Models\FacultyAvailabilityDeclaration::ModeCannotTeach)
                                        No classes this term
                                    @else
                                        Choose one option above
                                        @if (! empty($hoursTarget)) · {{ $hoursTarget['label'] }} @endif
                                    @endif
                                </span>
                            </p>
                            <div class="tala-availability-footer__actions">
                                <x-filament::button type="button" color="gray" wire:click="cancelEdits">
                                    Cancel
                                </x-filament::button>
                                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="saveAvailability">
                                    {{ ($hasDeclaration ?? false) ? 'Save changes' : 'Send to Registrar' }}
                                </x-filament::button>
                            </div>
                        </footer>
                    @elseif ($hasLockedChangeRequestForm)
                        <footer class="tala-card__footer tala-availability-footer">
                            <p class="tala-availability-footer__status">
                                <span>{{ $openChangeRequest ? 'Sending replaces your pending request to the Registrar.' : 'The Registrar is notified as soon as you send this request.' }}</span>
                            </p>
                            <div class="tala-availability-footer__actions">
                                <x-filament::button
                                    type="submit"
                                    size="sm"
                                    :color="$openChangeRequest ? 'gray' : 'primary'"
                                    icon="heroicon-o-paper-airplane"
                                    wire:loading.attr="disabled"
                                    wire:target="submitChangeRequest"
                                >
                                    {{ $openChangeRequest ? 'Update request' : 'Send request' }}
                                </x-filament::button>
                            </div>
                        </footer>
                    @endif

                    @if ($hasAvailabilityForm)
                        </form>
                    @endif
                </section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
