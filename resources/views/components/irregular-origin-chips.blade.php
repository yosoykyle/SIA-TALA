@props([
    'origins' => [],
    'limit' => 3,
])
@php
    $originList = is_array($origins) ? array_values($origins) : [];
    $visibleOrigins = array_slice($originList, 0, $limit);
    $hiddenOrigins = array_slice($originList, $limit);
@endphp
@if ($originList !== [])
    <div class="mt-1" x-data="{ showAllOrigins: false }">
        <ul class="flex flex-wrap gap-1.5 list-none p-0 m-0">
            @foreach ($visibleOrigins as $origin)
                <li class="tala-irregular-origin-chip">
                    <strong>{{ $origin['course_code'] }}</strong>&nbsp;&middot;&nbsp;{{ $origin['label'] }}
                </li>
            @endforeach
            @foreach ($hiddenOrigins as $origin)
                <li class="tala-irregular-origin-chip" x-show="showAllOrigins" x-cloak>
                    <strong>{{ $origin['course_code'] }}</strong>&nbsp;&middot;&nbsp;{{ $origin['label'] }}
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
