@assets
    <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
@endassets
@php
    $student = $case->studentProfile;
    $name = \App\Actions\Finance\AccountingDisplay::learnerName($case);
    $initials = \App\Actions\Finance\AccountingDisplay::learnerInitials($case);
@endphp
@include('filament.admin.enrollments.accounting-selected-record')
