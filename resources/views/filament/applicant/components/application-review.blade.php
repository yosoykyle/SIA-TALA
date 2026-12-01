{{--
    Review step (#94): the shared Student Overview cards, borderless hairline facts, pills and document tiles,
    one card per wizard step, each with an Edit link that jumps back to the step that collects it.
--}}
@php
    $editLabel = fn (string $title): string => 'Edit '.\Illuminate\Support\Str::lower($title);
    $wideLabels = ['Full name', 'Email', 'Current address', 'School', 'School address'];
@endphp

<div class="learner-enrollment student-home student-overview-grid tala-review">
    <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-review-choice">
        <div class="student-card__body">
            <div class="student-overview-card__head">
                <div class="student-overview-card__title-group">
                    <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-academic-cap" /></span>
                    <div>
                        <p class="student-tile-meta">You are applying for</p>
                        <h3 id="tala-review-choice">{{ $choice['program'] }}</h3>
                    </div>
                </div>
                @if ($choice['canEdit'] ?? true)
                    <x-filament::link tag="button" type="button" size="sm" icon="heroicon-m-pencil-square" x-on:click="$dispatch('tala-wizard-go', { index: {{ $choice['step'] }} })" :aria-label="$editLabel('Program and Student type')">Edit</x-filament::link>
                @endif
            </div>
            <div class="student-overview-hero__pills">
                <span class="student-overview-pill student-overview-pill--brand"><x-filament::icon :icon="$choice['studentTypeIcon']" aria-hidden="true" /><span>{{ $choice['studentType'] }}</span></span>
                @if (filled($choice['term']))
                    <span class="student-overview-pill"><x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" /><span>{{ $choice['term'] }}</span></span>
                @endif
            </div>
        </div>
    </section>

    <div class="student-overview-bento-row">
        @foreach ($sections as $index => $section)
            <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="tala-review-section-{{ $index }}">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon :icon="$section['icon']" /></span>
                            <h3 id="tala-review-section-{{ $index }}">{{ $section['title'] }}</h3>
                        </div>
                        @if ($section['canEdit'] ?? true)
                            <x-filament::link tag="button" type="button" size="sm" icon="heroicon-m-pencil-square" x-on:click="$dispatch('tala-wizard-go', { index: {{ $section['step'] }} })" :aria-label="$editLabel($section['title'])">Edit</x-filament::link>
                        @endif
                    </div>
                    <dl class="tala-review__facts">
                        @foreach ($section['facts'] as $label => $value)
                            <div @class(['tala-review__fact--wide' => in_array($label, $wideLabels, true)])>
                                <dt>{{ $label }}</dt>
                                <dd @class(['tala-review__missing' => blank($value)])>{{ filled($value) ? $value : 'Not entered' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </section>
        @endforeach
    </div>

    <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-review-copies">
        <div class="student-card__body">
            <div class="student-overview-card__head">
                <div class="student-overview-card__title-group">
                    <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-paper-clip" /></span>
                    <h3 id="tala-review-copies">Review copies</h3>
                </div>
                @if ($canEditCopies ?? true)
                    <x-filament::link tag="button" type="button" size="sm" icon="heroicon-m-pencil-square" x-on:click="$dispatch('tala-wizard-go', { index: 3 })" :aria-label="$editLabel('Review copies')">Edit</x-filament::link>
                @endif
            </div>
            @if ($copies === [])
                <p class="student-tile-meta">{{ $copiesNote }}</p>
            @else
                <ul class="tala-doc-tiles tala-doc-tiles--grid">
                    @foreach ($copies as $copy)
                        <x-document-tile :label="$copy['label']" :state="$copy['state']" :tone="$copy['tone']" :icon="$copy['icon']" />
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</div>
