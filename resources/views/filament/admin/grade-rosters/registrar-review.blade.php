<div class="space-y-4">
    @if ($roster->state !== \App\Models\GradeRoster::StateReleased)
        <x-filament::section>
            <x-slot name="heading">{{ $roster->state === \App\Models\GradeRoster::StateReturned ? 'Returned grades' : ($version || $roster->state === \App\Models\GradeRoster::StateSubmitted ? 'Submitted grades' : 'Awaiting Faculty submission') }}</x-slot>
            <x-slot name="description">{{ $version ? collect([$reviewRows->count().' students', $roster->teachingAssignment?->faculty?->getFilamentName() ?? 'Faculty not recorded', $version->submitted_at ? 'Submitted '.$version->submitted_at->timezone('Asia/Manila')->format('M j, Y') : null])->filter()->implode(' · ') : ($roster->state === \App\Models\GradeRoster::StateSubmitted ? 'Submitted by Faculty and awaiting Registrar review. Refresh the class list if rows are out of sync.' : 'The designated Faculty member records and submits the complete class.') }}</x-slot>
            @if (($openReopeningRequest ?? null) instanceof \App\Models\GradeChangeRequest && auth()->user()?->hasRole(\App\Models\User::StaffRoleRegistrar))
                <div class="tala-review-feedback mb-4">
                    <x-filament::icon icon="heroicon-o-arrow-path-rounded-square" class="size-5" />
                    <div class="space-y-2">
                        <h3>Faculty requested grade reopening</h3>
                        <p>
                            <strong>{{ $openReopeningRequest->faculty?->getFilamentName() ?? 'Designated faculty' }}</strong>
                            @if ($openReopeningRequest->requested_at)
                                · {{ $openReopeningRequest->requested_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}
                            @endif
                        </p>
                        <p>{{ $openReopeningRequest->reason }}</p>
                        <div class="flex flex-wrap items-center gap-2 pt-1">
                            @if ($roster->state === \App\Models\GradeRoster::StateSubmitted)
                                <span class="text-xs text-gray-600 dark:text-gray-300">Use <strong>Return for changes</strong> below to reopen specific student rows, or decline this request.</span>
                            @else
                                <span class="text-xs text-gray-600 dark:text-gray-300">Use <strong>Reopen grade entry</strong> above to grant a late-entry window, or decline this request.</span>
                            @endif
                            {{ $getLivewire()->declineReopeningRequestAction }}
                        </div>
                    </div>
                </div>
            @endif
            @if ($roster->state === \App\Models\GradeRoster::StateReturned)
                @php($returnedCount = $version?->returnedRows->whereNull('resolved_at')->count() ?? 0)
                <div class="tala-review-feedback mb-4">
                    <x-filament::icon icon="heroicon-o-arrow-uturn-left" class="size-5" />
                    <div><h3>{{ $returnedCount }} {{ $returnedCount === 1 ? 'result needs' : 'results need' }} Faculty changes</h3><p>{{ $roster->return_reason }}</p><p>Next: {{ $roster->teachingAssignment?->faculty?->getFilamentName() ?? 'The designated Faculty member' }} corrects the marked results and resubmits the complete class.</p></div>
                </div>
            @endif
            @if ($reviewRows->isNotEmpty())
                <div class="tala-data-table-scroll overflow-x-auto" role="region" aria-label="Submitted class grades" tabindex="0">
                    <table class="tala-data-table w-full text-left text-sm">
                        <thead class="border-b border-gray-200 dark:border-gray-700">
                            <tr><th scope="col" class="px-3 pb-3">Student</th><th scope="col" class="px-3 pb-3">Result</th><th scope="col" class="px-3 pb-3">Remaining work</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($reviewRows as $entry)
                                @php($student = $entry->rosterRow?->courseEnrollment?->enrollment?->studentProfile)
                                <tr>
                                    <td class="p-3"><p class="font-semibold">{{ collect([$student?->last_name, $student?->first_name, $student?->middle_name])->filter()->implode(', ') }}</p><p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $student?->student_number }}</p>@if ($roster->state === \App\Models\GradeRoster::StateReturned && $version?->returnedRows->whereNull('resolved_at')->contains('grade_roster_row_id', $entry->grade_roster_row_id))<x-filament::badge color="warning" class="mt-2 w-fit">Changes requested</x-filament::badge>@endif</td>
                                    <td class="p-3 text-xl font-semibold tabular-nums">{{ $entry->final_result }}</td>
                                    <td class="p-3">{{ $entry->inc_completion_note ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($roster->state === \App\Models\GradeRoster::StateSubmitted && auth()->user()?->hasRole(\App\Models\User::StaffRoleRegistrar))
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <p class="max-w-md text-sm text-gray-600 dark:text-gray-300">Release makes this complete class submission visible to students. Any affected enrollment goes to the Registrar for review.</p>
                        <div class="flex flex-wrap items-center gap-3">{{ $getLivewire()->returnAction }} {{ $getLivewire()->postAndReleaseAction }}</div>
                    </div>
                @endif
            @else
                <x-servitech-empty-state
                    illustrated
                    heading-tag="h3"
                    :heading="$roster->state === \App\Models\GradeRoster::StateSubmitted ? 'No submitted student rows yet' : 'Waiting for Faculty grade submission'"
                    :description="$roster->state === \App\Models\GradeRoster::StateSubmitted ? 'No student rows are attached to this submission yet. Refresh the class list if enrolled students are missing.' : 'Once the designated Faculty member encodes and submits the class grades, every student\'s result will appear here for Registrar review.'"
                />
            @endif
            @if ($roster->return_reason && $roster->state !== \App\Models\GradeRoster::StateReturned)
                <div class="tala-review-feedback mt-4">
                    <x-filament::icon icon="heroicon-o-arrow-uturn-left" class="size-5" />
                    <div><h3>Returned for changes</h3><p>{{ $roster->return_reason }}</p></div>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($roster->state !== \App\Models\GradeRoster::StateReleased && ! auth()->user()?->hasRole(\App\Models\User::StaffRoleRegistrar))
        @include('filament.admin.grade-rosters.source-details')
    @endif
</div>
