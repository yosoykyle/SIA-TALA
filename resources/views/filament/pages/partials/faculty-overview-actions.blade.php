{{-- Faculty Overview quick actions. During grading season the grades card leads. --}}
<nav @class(['tala-faculty-overview-actions', 'is-grading-phase' => $isGradingPhase]) aria-label="Quick actions">
@if ($isGradingPhase)
    <x-workspace-card
        compact
        :href="$gradesCard['url']"
        icon="heroicon-o-academic-cap"
        label="Class list & grades"
        :description="$gradesCard['description']"
        :note="$gradesCard['note']"
        :count="$gradesCard['actionableCount'] > 0 ? $gradesCard['actionableCount'] : null"
    />
    <x-workspace-card
        compact
        :href="$availabilityCard['url']"
        icon="heroicon-o-clock"
        label="My availability"
        :description="$availabilityCard['statusLabel']"
        :note="$availabilityCard['note']"
    />
@else
    <x-workspace-card
        compact
        :href="$availabilityCard['url']"
        icon="heroicon-o-clock"
        label="My availability"
        :description="$availabilityCard['statusLabel']"
        :note="$availabilityCard['note']"
    />
    <x-workspace-card
        compact
        :href="$gradesCard['url']"
        icon="heroicon-o-academic-cap"
        label="Class list & grades"
        :description="$gradesCard['description']"
        :note="$gradesCard['note']"
        :count="$gradesCard['actionableCount'] > 0 ? $gradesCard['actionableCount'] : null"
    />
@endif
</nav>
