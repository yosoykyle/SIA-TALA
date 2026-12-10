@if ($showPlan)
    <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="overview-plan-heading">
        <div class="student-card__body">
            <div class="student-overview-card__head">
                <div class="student-overview-card__title-group">
                    <span class="student-overview-card__icon" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-map" />
                    </span>
                    <h2 id="overview-plan-heading">{{ $formatUnits((float) $academicSnapshot['completed_units']) }} of {{ $formatUnits((float) $academicSnapshot['total_units']) }} units completed</h2>
                </div>
                <x-filament::badge :color="$badgeColor ?? 'success'" size="sm">{{ $planPercent }}%</x-filament::badge>
            </div>
            <div
                class="student-tile-bar"
                role="progressbar"
                aria-label="Curriculum units completed"
                aria-valuenow="{{ $planPercent }}"
                aria-valuemin="0"
                aria-valuemax="100"
            >
                <span style="inline-size: {{ $planPercent }}%"></span>
            </div>
            <dl class="student-overview-facts-strip" aria-label="Study plan progress">
                <div>
                    <dt>Completed</dt>
                    <dd>{{ $planDoneCount }} {{ $planDoneCount === 1 ? 'subject' : 'subjects' }}</dd>
                </div>
                <div>
                    <dt>Not yet enrolled</dt>
                    <dd>{{ $planLaterCount }} {{ $planLaterCount === 1 ? 'subject' : 'subjects' }}</dd>
                </div>
            </dl>
            @if ($planSupplementaryMeta !== '')
                <p class="student-tile-meta">{{ $planSupplementaryMeta }}</p>
            @endif
        </div>
        <div class="student-card__footer tala-card__footer">
            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(['view' => 'plan'], panel: 'student')">View study plan</x-filament::button>
        </div>
    </section>
@endif
