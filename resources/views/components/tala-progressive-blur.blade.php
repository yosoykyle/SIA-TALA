{{-- Six masked layers that grow from clear to fully blurred. Direction and step are CSS variables. Styles: tala-foundation.css. --}}
<div {{ $attributes->class('tala-progressive-blur') }} aria-hidden="true">
    <span></span>
    <span></span>
    <span></span>
    <span></span>
    <span></span>
    <span></span>
</div>
