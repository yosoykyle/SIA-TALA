@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
@php
    $student = $case->studentProfile;
    $name = \App\Actions\Finance\AccountingDisplay::learnerName($case);
    $initials = \App\Actions\Finance\AccountingDisplay::learnerInitials($case);
@endphp
@include('filament.admin.enrollments.accounting-selected-record')
