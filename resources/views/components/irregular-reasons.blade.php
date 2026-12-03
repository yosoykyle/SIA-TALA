@props(['review', 'audience' => 'staff'])
{{-- #99 Scope 11: named reasons behind the Irregular (Individually Advised) label. --}}
@php
    $isIrregular = (bool) ($review['is_irregular'] ?? false);
    $reasons = $review['reasons'] ?? [];
    $reasonCount = count($reasons);
    $primaryCode = $reasons[0]['code'] ?? null;
    $isDangerTone = $isIrregular && $primaryCode === 'failed';
@endphp
<div {{ $attributes->class([
    'tala-irregular-reasons',
    'tala-irregular-reasons--irregular' => $isIrregular,
    'tala-irregular-reasons--regular' => ! $isIrregular,
]) }} data-irregular-status="{{ $isIrregular ? 'irregular' : 'regular' }}">
    <div class="tala-irregular-reasons__header">
        <p @class([
            'tala-irregular-reasons__status',
            'tala-irregular-reasons__status--irregular' => $isIrregular,
            'tala-irregular-reasons__status--danger' => $isDangerTone,
            'tala-irregular-reasons__status--regular' => ! $isIrregular,
        ])>
            <x-filament::icon
                :icon="$isIrregular ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-check-circle'"
                class="tala-irregular-reasons__status-icon"
                aria-hidden="true"
            />
            <span>Status: {{ $review['status_label'] }}</span>
        </p>
        @if ($audience !== 'student' && ($review['has_high_deficiency_count'] ?? false))
            <span class="tala-irregular-reasons__count" title="Advisory only (PRD 05 §246): does not auto-block enrollment or assign probation/repeat-year.">
                {{ $review['unresolved_deficiency_count'] }} unresolved deficiencies · Review advisory
            </span>
        @endif
        @if ($reasonCount > 1)
            <span class="tala-irregular-reasons__count">{{ $reasonCount }} factors</span>
        @endif
    </div>
    @if ($reasons !== [])
        <ol class="tala-irregular-reasons__list">
            @foreach ($reasons as $index => $reason)
                @php
                    $isPrimary = $index === 0;
                    $code = $reason['code'] ?? 'other';
                @endphp
                <li @class([
                    'tala-irregular-reasons__item',
                    'tala-irregular-reasons__item--primary' => $isPrimary,
                    'tala-irregular-reasons__item--secondary' => ! $isPrimary,
                    'tala-irregular-reasons__item--'.$code,
                ])>
                    <div class="tala-irregular-reasons__item-head">
                        <span class="tala-irregular-reasons__tier">{{ $isPrimary ? 'Primary reason' : 'Secondary reason' }}</span>
                        <strong class="tala-irregular-reasons__title">{{ $reason['label'] }}</strong>
                    </div>
                    <p class="tala-irregular-reasons__details">{{ $reason['details'] }}</p>
                    @if (! empty($reason['origins']))
                        @php
                            $origins = $reason['origins'];
                            $visibleOrigins = array_slice($origins, 0, 3);
                            $hiddenOrigins = array_slice($origins, 3);
                        @endphp
                        <div class="mt-1.5" x-data="{ showAllOrigins: false }">
                            <ul class="tala-irregular-reasons__origins flex flex-wrap gap-1.5 list-none p-0 m-0">
                                @foreach ($visibleOrigins as $origin)
                                    <li class="tala-irregular-reasons__origin tala-irregular-origin-chip">
                                        <strong>{{ $origin['course_code'] }}</strong> &middot; {{ $origin['label'] }}
                                    </li>
                                @endforeach
                                @foreach ($hiddenOrigins as $origin)
                                    <li class="tala-irregular-reasons__origin tala-irregular-origin-chip" x-show="showAllOrigins" x-cloak>
                                        <strong>{{ $origin['course_code'] }}</strong> &middot; {{ $origin['label'] }}
                                    </li>
                                @endforeach
                            </ul>
                            @if ($hiddenOrigins !== [])
                                <button
                                    type="button"
                                    class="mt-1.5 text-xs font-medium underline underline-offset-2 text-[var(--tala-muted)] hover:text-[var(--tala-text)]"
                                    x-on:click="showAllOrigins = !showAllOrigins"
                                    x-bind:aria-expanded="showAllOrigins.toString()"
                                    x-text="showAllOrigins ? 'Show fewer origins' : '+{{ count($hiddenOrigins) }} more {{ \Illuminate\Support\Str::plural('subject', count($hiddenOrigins)) }}'"
                                >+{{ count($hiddenOrigins) }} more {{ \Illuminate\Support\Str::plural('subject', count($hiddenOrigins)) }}</button>
                            @endif
                        </div>
                    @endif
                </li>
            @endforeach
        </ol>
    @elseif ($review['kept_regular'] ?? false)
        <p class="tala-irregular-reasons__note">{{ $review['decision_reason'] }}</p>
    @else
        <p class="tala-irregular-reasons__note">{{ $audience === 'student' ? 'You are enrolled on your regular curriculum path.' : 'No released result, return or program shift needs an irregular review.' }}</p>
    @endif
    @if ($audience !== 'student' && ($review['has_missing_prior_history'] ?? false))
        <p class="tala-irregular-reasons__note">Prior academic history from earlier academic years has not been encoded yet.</p>
    @endif
</div>
