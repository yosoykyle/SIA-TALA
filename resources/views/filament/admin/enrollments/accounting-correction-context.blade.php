@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
<div class="accounting-correction-context">
    @if (filled($identity))
        <p @class(['accounting-correction-identity', 'tala-context-inset' => ! filled($unavailable) && ! filled($lead) && $facts === []])>{{ $identity }}</p>
    @endif
    @if (filled($unavailable))
        <x-tala-access-alert variant="warning" class="accounting-correction-unavailable">
            <p>{{ $unavailable }}</p>
        </x-tala-access-alert>
    @else
        @if (filled($lead))<p class="tala-context-inset accounting-correction-lead">{{ $lead }}</p>@endif
        @if ($facts !== [])
            <dl class="tala-context-inset accounting-correction-facts">
                @foreach ($facts as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        @endif
        @if (! empty($subjects ?? []))
            <div class="tala-data-table-scroll">
                <table class="tala-data-table accounting-correction-subjects" aria-label="Selected subjects">
                    <thead>
                        <tr>
                            <th scope="col">Code</th>
                            <th scope="col">Subject</th>
                            <th scope="col">Section</th>
                            <th scope="col" class="tala-data-table-number">Units</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($subjects as $subject)
                            <tr>
                                <th scope="row">{{ $subject['code'] }}</th>
                                <td>{{ $subject['title'] }}</td>
                                <td>{{ $subject['section'] !== '' ? $subject['section'] : 'Not assigned' }}</td>
                                <td class="tala-data-table-number">{{ \App\Filament\Resources\FeePlans\Schemas\FeePlanForm::formatUnitCount((float) $subject['units']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
