@props([
    'label',
    'state' => null,
    'tone' => 'neutral',
    'icon' => 'heroicon-o-document-text',
    'note' => null,
    'inPerson' => false,
])
{{--
    Shared document tile (#94): an icon, the document name, its current result word and an optional note,
    with an action slot (for example the shared document viewer). tone: success | warning | neutral.
    Reusable for admission copies, enrollment papers, payment receipts or TOR requests.
--}}
<li {{ $attributes->class(['tala-doc-tile', 'tala-doc-tile--'.$tone, 'tala-doc-tile--onsite' => $inPerson]) }}>
    <span class="tala-doc-tile__art" aria-hidden="true"><x-filament::icon :icon="$inPerson ? 'heroicon-o-building-office-2' : $icon" /></span>
    <div class="tala-doc-tile__text">
        <p class="tala-doc-tile__name">{{ $label }}</p>
        @if (filled($state))<p class="tala-doc-tile__state">{{ $state }}</p>@endif
        @if (filled($note))<p class="tala-doc-tile__note">{{ $note }}</p>@endif
    </div>
    @if ($slot->isNotEmpty())<div class="tala-doc-tile__action">{{ $slot }}</div>@endif
</li>
