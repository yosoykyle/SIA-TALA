<x-filament-panels::page :wire:init="$torConfirmation ? 'confirmReviewedTor' : null">
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
    @endassets
    <x-filament-actions::modals />
    @if ($completionView === 'graduation')
        @if ($graduationStudentId !== null && ($selectedStudent = $this->selectedGraduationStudent()))
            <div class="tala-student-profile" wire:key="grad-detail-{{ $selectedStudent->id }}">
                <div>
                    <x-filament::button color="gray" outlined size="sm" icon="heroicon-o-arrow-left" wire:click="closeGraduationStudent">
                        Back to Graduation
                    </x-filament::button>
                </div>
                @include('filament.pages.partials.graduation-review', ['detail' => $this->graduationDetail()])
            </div>
        @else
            <div wire:key="graduation-table-view">
                {{ $this->table }}
            </div>
        @endif
    @else
        @if ($torRequestId !== null && ($selected = $this->selectedTorRequest()))
            @php
                $detail = $this->torDetail();
                $student = $selected->studentProfile;
                $signatory = $this->torSignatory;
                $statusLabel = $this->torRequestStatus($selected);
                $statusColor = match ($statusLabel) {
                    \App\Models\TranscriptRequest::StateIssued, 'Issued' => 'success',
                    'Payment hold' => 'danger',
                    'Review sources', 'Set TOR signatory' => 'warning',
                    default => 'gray',
                };
                $studentRecordUrl = \App\Filament\Resources\StudentProfiles\StudentProfileResource::canView($student)
                    ? \App\Filament\Resources\StudentProfiles\StudentProfileResource::getUrl('view', ['record' => $student])
                    : null;
                $needsSignatory = ! $detail['current'] && blank($signatory['name']) && blank($selected->signatory_name);
                $taskHeading = match (true) {
                    (bool) $detail['current'] => 'Official TOR issued',
                    $detail['restrictions']->isNotEmpty() => 'Accounting payment hold active',
                    $needsSignatory => 'Set the name printed on the TOR',
                    filled($detail['blocker']) => 'Resolve this before document review',
                    default => 'Ready for TOR review',
                };
                $taskDescription = match (true) {
                    (bool) $detail['current'] => 'This version is retained unchanged. The school handles physical signing, sealing and delivery.',
                    $detail['restrictions']->isNotEmpty() => $detail['restrictions']->pluck('reason')->implode('; '),
                    $needsSignatory => 'Save the school-confirmed name and title once for future TORs.',
                    filled($detail['blocker']) => (string) $detail['blocker'],
                    default => 'Check the released academic record and printed certification before confirming issuance.',
                };
            @endphp
            <div id="tor-detail-inspector" wire:key="tor-detail-{{ $selected->id }}" class="tala-student-profile">
                <div>
                    <x-filament::button color="gray" outlined size="sm" icon="heroicon-o-arrow-left" wire:click="closeTorRequest">
                        Back to TOR requests
                    </x-filament::button>
                </div>

                <x-record-identity
                    :name="$student->last_name.', '.$student->first_name"
                    :number="$student->student_number"
                    :program="$student->program?->name"
                    :photo-url="$student->adminPhotoUrl()"
                    :initials="mb_substr($student->first_name, 0, 1).mb_substr($student->last_name, 0, 1)"
                    heading-level="h1"
                >
                    <x-slot:status>
                        <x-filament::badge :color="$statusColor">{{ $statusLabel }}</x-filament::badge>
                    </x-slot:status>

                    <x-slot:aside>
                        <dl class="tala-identity-facts" aria-label="Request summary">
                            <div>
                                <dt>Request</dt>
                                <dd>{{ $selected->external_request_reference }}</dd>
                            </div>
                            <div>
                                <dt>Received · Due</dt>
                                <dd>{{ $selected->requested_on->format('M j, Y') }} · {{ $selected->due_on->format('M j, Y') }}</dd>
                            </div>
                        </dl>
                    </x-slot:aside>

                    @if ($studentRecordUrl)
                        <x-slot:actions>
                            <x-filament::button tag="a" :href="$studentRecordUrl" color="gray" outlined size="sm" icon="heroicon-o-identification">
                                Open student record
                            </x-filament::button>
                        </x-slot:actions>
                    @endif
                </x-record-identity>

                <x-servitech-task-state
                    class="servitech-task-state--lead"
                    :heading="$taskHeading"
                    :description="$taskDescription"
                    :badge="$statusLabel"
                    :badge-color="$statusColor"
                    :icon="$detail['current'] ? 'heroicon-o-document-check' : ($detail['restrictions']->isNotEmpty() ? 'heroicon-o-lock-closed' : 'heroicon-o-exclamation-triangle')"
                    :success="(bool) $detail['current']"
                    :blocked="$detail['restrictions']->isNotEmpty()"
                    :attention="! $detail['current'] && $detail['restrictions']->isEmpty()"
                >
                    <x-slot:details>
                        @if ($detail['current'])
                            <x-workflow-handoff current-owner="Registrar" current-area="Official TOR issued" current-task="Open the retained document. The school handles physical signing, sealing and delivery." />
                        @elseif ($detail['restrictions']->isNotEmpty())
                            <x-workflow-handoff current-owner="Accounting" current-area="Lift payment hold" current-task="Review and resolve the TOR payment hold in Accounting." next-owner="Registrar" next-area="Review TOR" next-task="Review the transcript after Accounting lifts the hold." />
                        @else
                            <x-workflow-handoff
                                current-owner="Registrar"
                                :current-area="$detail['blocker'] ? ($needsSignatory ? 'Set TOR signatory' : 'Resolve the missing source') : 'Review TOR'"
                                :current-task="$detail['blocker'] ? ($needsSignatory ? 'Save the school-confirmed name and title printed on the document.' : 'Use the guidance above. The request’s received and due dates stay unchanged.') : 'Check the academic record and printed certification.'"
                                next-owner="Registrar"
                                :next-area="$detail['blocker'] ? 'Review TOR' : 'Confirm issuance'"
                                :next-task="$detail['blocker'] ? 'Open and check the exact document once its sources are ready.' : 'Confirm only after reviewing the exact document.'"
                            />
                        @endif
                    </x-slot:details>

                    <x-slot:footer>
                        @if ($detail['current'])
                            {{ $this->getAction('viewIssued') }}
                            {{ $this->getAction('voidLatest') }}
                        @else
                            @if ($needsSignatory)
                                {{ $this->getAction('setTorSignatory') }}
                            @endif
                            {{ $this->getAction('reviewTor') }}
                            @if ($detail['replacement'])
                                {{ $this->getAction('replaceLatest') }}
                            @elseif (! $this->getAction('issue')->isDisabled())
                                {{ $this->getAction('issue') }}
                            @endif
                        @endif
                    </x-slot:footer>
                </x-servitech-task-state>

                <section class="tala-task-surface accounting-balance-bar" aria-label="Issuance status">
                    <dl class="accounting-balance-bar__metrics accounting-kpi-grid">
                        <div class="accounting-balance-bar__metric">
                            <dt>Academic record</dt>
                            <dd>
                                {{ $detail['current'] ? 'Official TOR issued' : ($detail['blocker'] ? 'Review pending' : 'Released record ready') }}
                                <span class="accounting-kpi-sub">{{ $detail['current'] ? 'Version retained unchanged' : 'Only official released results appear, including any released INC.' }}</span>
                            </dd>
                        </div>
                        <div @class(['accounting-balance-bar__metric', 'is-cleared' => $detail['restrictions']->isEmpty(), 'is-due' => $detail['restrictions']->isNotEmpty()])>
                            <dt>Accounting</dt>
                            <dd>
                                {{ $detail['restrictions']->isEmpty() ? 'No payment hold' : 'Active TOR hold' }}
                                <span class="accounting-kpi-sub">{{ $detail['restrictions']->isEmpty() ? 'No active payment hold.' : $detail['restrictions']->pluck('reason')->implode('; ') }}</span>
                            </dd>
                        </div>
                        <div class="accounting-balance-bar__metric">
                            <dt>Printed signatory</dt>
                            <dd>
                                {{ filled($signatory['name']) ? $signatory['name'] : 'Not configured' }}
                                <span class="accounting-kpi-sub">
                                    @if (filled($signatory['name']))
                                        {{ $signatory['title'] }} · {{ $this->getAction('setTorSignatory')->label('Change TOR signatory')->link() }}
                                    @else
                                        Set signatory before issuing
                                    @endif
                                </span>
                            </dd>
                        </div>
                    </dl>
                </section>

                <x-record-history heading="Request history" :paginator="$this->torHistory" method="gotoTorHistoryPage">
                    @foreach ($this->torHistory as $entry)
                        @php($event = $entry['event'])
                        <x-record-history-item :heading="$event ? (string) str($event->type)->headline() : 'Request recorded by Registrar'" :date="$event?->recorded_at ?? $selected->recorded_at" :icon="$event ? 'heroicon-o-document-check' : 'heroicon-o-inbox-arrow-down'">
                            @if ($event)
                                @if ($event->recorder)<p>{{ $event->recorder->name }}</p>@endif
                                @if ($event->reason)<p>{{ $event->reason }}</p>@endif
                                @if ($event->transcript_snapshot_id)<x-filament::button tag="a" :href="route('transcript-snapshots.show', $event->transcript_snapshot_id)" color="gray" size="sm" icon="heroicon-o-document-text">View {{ $event->reference ?: 'document' }}</x-filament::button>@endif
                            @else
                                <p>Received {{ $selected->requested_on->format('M j, Y') }} · Due {{ $selected->due_on->format('M j, Y') }}</p>
                            @endif
                        </x-record-history-item>
                    @endforeach
                </x-record-history>
            </div>
        @else
            <div class="tala-student-profile" wire:key="tor-table-view">
                @if (blank($this->torSignatory['name']))
                    <x-servitech-task-state
                        heading="Set the name printed on the TOR"
                        description="Save the school-confirmed name and title once for future TORs."
                        icon="heroicon-o-cog-6-tooth"
                        :attention="true"
                    >
                        <x-slot:footer>
                            {{ $this->getAction('setTorSignatory') }}
                        </x-slot:footer>
                    </x-servitech-task-state>
                @endif
                {{ $this->table }}
            </div>
        @endif
    @endif
</x-filament-panels::page>
