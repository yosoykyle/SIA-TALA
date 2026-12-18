@assets
    @vite('resources/css/tala-enrollment.css')
    <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
@endassets
@php
    $official = (bool) ($isOfficial ?? false);
    $completed = (bool) ($isCompleted ?? false);
    $lifecycleBlocked = (bool) ($isLifecycleBlocked ?? false);
    $proofPending = ! $completed && ! $lifecycleBlocked && $latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateSubmitted;
    $proofRejected = ! $completed && ! $lifecycleBlocked && $latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateRejected;

    $authUser = auth()->user();
    $student = $authUser?->studentProfile;
    $financialHolds = $activeFinancialHolds ?? collect();
    $hasFinancialHolds = $financialHolds->isNotEmpty();
    $activeTorHolds = $torRestrictions ?? collect();
    $hasTorHolds = $activeTorHolds->isNotEmpty();
    $isAwaitingEnrollment = $case === null;

    $hasPriorCredits = ($priorCreditsSummary['count'] ?? 0) > 0;
    $priorPassedCount = (int) ($priorCreditsSummary['passed_count'] ?? 0);
    $formatUnits = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    $priorUnitsFormatted = $formatUnits((float) ($priorCreditsSummary['units'] ?? 0));

    $showNotice = $notice && (! $proofPending || ($notice['tier'] ?? null) !== 'Payment Pending or Rejected');
    $financialHoldCoversNotice = $hasFinancialHolds && ($notice['tier'] ?? null) === 'Enrollment Blocked';
    $showSecondaryNotice = $showNotice && ! ($isAwaitingEnrollment && $financialHoldCoversNotice);

    $paymentDue = ! $completed
        && ! $lifecycleBlocked
        && ! $proofPending
        && ($position['state'] ?? 'Unavailable') !== 'Unavailable'
        && ($position['next_obligation'] ?? null)
        && (float) $position['current_due'] > 0;

    $showResults = $official && ($academicSnapshot['subjects'] ?? 0) > 0;
    $showPlan = ($academicSnapshot['total_units'] ?? 0) > 0;
    $planPercent = $showPlan ? (int) round($academicSnapshot['completed_units'] / $academicSnapshot['total_units'] * 100) : 0;
    $planDoneCount = (int) ($academicSnapshot['plan']['done'] ?? 0);
    $planActiveCount = (int) ($academicSnapshot['plan']['active'] ?? 0);
    $planLaterCount = (int) ($academicSnapshot['plan']['later'] ?? 0);
    $planAttentionCount = (int) ($academicSnapshot['plan']['attention'] ?? 0);
    $planSupplementaryMeta = implode(' · ', array_filter([
        $planActiveCount > 0 ? $planActiveCount.' this term' : null,
        $planAttentionCount > 0 ? $planAttentionCount.' to discuss with the Registrar' : null,
    ]));

    $financialHoldShownInDedicatedCard = $isAwaitingEnrollment && $hasFinancialHolds;
    $financialHoldShownInPaymentCard = ! $isAwaitingEnrollment && ! $proofPending && ($position['state'] ?? 'Unavailable') === 'Unavailable' && $hasFinancialHolds;
    $financialHoldAlreadyShown = $financialHoldShownInDedicatedCard || $financialHoldShownInPaymentCard;
    $noticeHoldMessage = ($showSecondaryNotice && in_array($notice['tier'] ?? null, ['Enrollment Blocked', 'COR Blocked'], true))
        ? ($notice['student_reason'] ?? null)
        : null;

    $remainingHolds = $activeHolds
        ->reject(function (\App\Models\Hold $hold) use ($financialHoldAlreadyShown, $noticeHoldMessage): bool {
            if ($financialHoldAlreadyShown && $hold->hold_type === \App\Models\Hold::TypeFinancial) {
                return true;
            }

            return filled($noticeHoldMessage) && $hold->studentFacingMessage() === $noticeHoldMessage;
        })
        ->values();

    $publishedAnnouncements = $announcements ?? collect();
    $noticeTier = $notice['tier'] ?? null;
    $noticeHasActions = $showSecondaryNotice && $noticeTier === 'Academic Guidance';
    $noticeHasPrimaryAction = $showSecondaryNotice && (
        $noticeTier === 'Academic Guidance'
        || ($noticeTier === 'Payment Pending or Rejected' && $proofRejected)
    );
    $primaryCtaTarget = match (true) {
        $noticeHasPrimaryAction => 'notice',
        $isAwaitingEnrollment => 'enrollment',
        $paymentDue => 'payment',
        default => 'enrollment',
    };

    $identityName = trim((string) ($student?->first_name.' '.$student?->last_name)) ?: 'Student';
    $identityInitials = $student
        ? str($student->first_name)->substr(0, 1).str($student->last_name)->substr(0, 1)
        : 'ST';
    $identityInitials = filled($identityInitials) ? mb_strtoupper($identityInitials) : 'ST';
    $identityPhotoUrl = $authUser?->avatar_path ? $authUser->getFilamentAvatarUrl() : null;
    $identityProgram = $studyContext['program_name'] ?? 'Your program is being recorded';

    $yearAndSectionLabel = collect([
        $identityMeta['year_level_label'] ?? null,
        $identityMeta['section_or_batch_label'] ?? null,
    ])->filter()->implode(' · ');

    $termContextLabel = match (true) {
        $studyContext['is_official'] && filled($studyContext['semester']) => collect([$studyContext['semester'], $studyContext['academic_year']])->filter()->implode(' · '),
        $case?->term !== null && ! $completed => collect([$case->term->label, $case->term->academicYear?->label])->filter()->implode(' · '),
        default => null,
    };

    $openIncCount = (int) ($academicSnapshot['open_inc_count'] ?? 0);
@endphp
<div class="learner-enrollment student-home student-review-home">
    <div class="student-overview-hero">
        <x-record-identity
            :name="$identityName"
            :number="$student?->student_number"
            number-label="Student number"
            :program="$identityProgram"
            :initials="$identityInitials"
            :photo-url="$identityPhotoUrl"
            role="group"
            aria-label="Student identity"
        >
            <x-slot:status>
                <x-filament::badge :color="$identityMeta['enrollment_status_color']" size="sm">
                    <span class="sr-only">Enrollment status: </span>{{ $identityMeta['enrollment_status_label'] }}
                </x-filament::badge>
            </x-slot:status>
            <x-slot:aside>
                <dl class="tala-identity-facts" aria-label="Student standing and placement">
                    <div>
                        <dt>Standing</dt>
                        <dd>{{ $identityMeta['student_type_label'] }}</dd>
                    </div>
                    @if (filled($yearAndSectionLabel))
                        <div>
                            <dt>Placement</dt>
                            <dd>{{ $yearAndSectionLabel }}</dd>
                        </div>
                    @endif
                    @if (filled($termContextLabel))
                        <div>
                            <dt>Term</dt>
                            <dd>{{ $termContextLabel }}</dd>
                        </div>
                    @endif
                </dl>
            </x-slot:aside>
        </x-record-identity>
    </div>

    <div class="student-overview-grid">
        @if ($showSecondaryNotice)
            @php
                $tier = $notice['tier'] ?? null;
                $irregular = $notice['irregular'] ?? null;
                $irregularReasons = $irregular['reasons'] ?? [];
                $irregularPrimaryCode = $irregularReasons[0]['code'] ?? null;
                $isRejectedPaymentNotice = $tier === 'Payment Pending or Rejected' && $proofRejected;

                $noticeBadgeColor = match (true) {
                    $isRejectedPaymentNotice => 'danger',
                    $irregular !== null && $irregularPrimaryCode === 'failed' => 'danger',
                    in_array($tier, ['Enrollment Blocked', 'COR Blocked'], true) => 'danger',
                    default => 'warning',
                };

                $noticeHeading = match ($tier) {
                    'Payment Pending or Rejected' => $proofRejected ? 'Submitted receipt needs correction' : 'Submitted receipt is under review',
                    'Enrollment Blocked' => 'Enrollment is currently blocked',
                    'COR Blocked' => 'Certificate of Registration (COR) is on hold',
                    'INC Grace Warning' => 'Incomplete (INC) grade — action needed before deadline',
                    'Capacity Pending' => 'Section placement pending',
                    'Missing Requirements' => 'Outstanding requirement',
                    'Academic Guidance' => $irregular
                        ? ($irregular['confirmed'] ? 'Status: '.$irregular['status_label'] : 'Flagged for irregular review')
                        : 'Academic guidance',
                    default => (string) $tier,
                };

                $noticeBadgeLabel = match ($tier) {
                    'Payment Pending or Rejected' => $proofRejected ? 'Needs correction' : 'Under review',
                    'Enrollment Blocked' => 'Action required',
                    'COR Blocked' => 'COR on hold',
                    'INC Grace Warning' => 'Grace period warning',
                    'Capacity Pending' => 'Registrar action',
                    'Missing Requirements' => 'Action required',
                    'Academic Guidance' => $irregular
                        ? ($irregular['confirmed'] ? 'Confirmed irregular' : 'Pending Registrar review')
                        : 'Registrar advising',
                    default => 'Attention',
                };

                $noticeIcon = $noticeBadgeColor === 'danger' ? 'heroicon-o-exclamation-circle' : 'heroicon-o-exclamation-triangle';
            @endphp
            <section @class([
                'student-overview-card',
                'student-overview-card--full',
                'tala-task-surface',
                'student-card--two-tone',
                'student-overview-alert',
                'student-overview-alert--danger' => $noticeBadgeColor === 'danger',
            ]) aria-label="Needs your attention">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span @class([
                                'student-overview-card__icon',
                                'student-overview-card__icon--danger' => $noticeBadgeColor === 'danger',
                                'student-overview-card__icon--warning' => $noticeBadgeColor !== 'danger',
                            ]) aria-hidden="true">
                                <x-filament::icon :icon="$noticeIcon" />
                            </span>
                            <div class="student-overview-alert__heading-stack">
                                <h2>{{ $noticeHeading }}</h2>
                                @if (($irregular || $tier === 'Academic Guidance') && filled($notice['scope_label'] ?? null))
                                    <p class="student-overview-alert__subtitle">{{ $notice['scope_label'] }}</p>
                                @endif
                            </div>
                        </div>
                        <x-filament::badge :color="$noticeBadgeColor" size="sm">{{ $noticeBadgeLabel }}</x-filament::badge>
                    </div>

                    @if ($irregular)
                        @if ($irregularReasons !== [])
                            <ol class="student-overview-alert__reasons">
                                @foreach ($irregularReasons as $index => $reason)
                                    @php
                                        $isPrimary = $index === 0;
                                        $code = $reason['code'] ?? 'other';
                                        $tierBadgeColor = $isPrimary
                                            ? ($code === 'failed' ? 'danger' : 'warning')
                                            : 'gray';
                                        $rawDetails = trim((string) ($reason['details'] ?? ''));
                                        $subjectCount = is_array($reason['subjects'] ?? null) ? count($reason['subjects']) : 0;
                                        $leadCopy = null;
                                        $parsedItems = [];
                                        $tailCopy = null;

                                        if (preg_match('/^(No final result is recorded yet for|You did not pass|Approved drop:)\s+(.+?)\.?$/u', $rawDetails, $detailMatch) === 1) {
                                            $leadCopy = match ($detailMatch[1]) {
                                                'No final result is recorded yet for' => 'Final grades are still pending for the following '.\Illuminate\Support\Str::plural('subject', max(1, $subjectCount)).':',
                                                'You did not pass' => 'Did not pass the following '.\Illuminate\Support\Str::plural('subject', max(1, $subjectCount)).':',
                                                'Approved drop:' => 'Approved dropped '.\Illuminate\Support\Str::plural('subject', max(1, $subjectCount)).':',
                                                default => $detailMatch[1],
                                            };
                                            $bodyText = $detailMatch[2];
                                            if (str_contains($bodyText, '. You need to take it again')) {
                                                [$bodyText, $tailCopy] = explode('. You need to take it again', $bodyText, 2);
                                                $tailCopy = 'You need to take it again'.rtrim($tailCopy, '.').'.';
                                            }
                                            $parsedItems = array_values(array_filter(array_map('trim', explode(';', rtrim($bodyText, '.')))));
                                        } elseif (str_contains($rawDetails, '; ')) {
                                            $parsedItems = array_values(array_filter(array_map('trim', explode(';', rtrim($rawDetails, '.')))));
                                        }

                                        $visibleItems = array_slice($parsedItems, 0, 4);
                                        $hiddenItems = array_slice($parsedItems, 4);
                                    @endphp
                                    <li class="student-overview-alert__reason-item">
                                        <div class="student-overview-alert__reason-head">
                                            <x-filament::badge :color="$tierBadgeColor" size="sm">
                                                {{ $isPrimary ? 'Primary reason' : 'Secondary reason' }}
                                            </x-filament::badge>
                                            <strong class="text-sm font-semibold">{{ $reason['label'] }}</strong>
                                            @if ($subjectCount > 0)
                                                <span class="student-overview-alert__count tala-tabular-nums">
                                                    {{ $subjectCount }} {{ \Illuminate\Support\Str::plural('subject', $subjectCount) }}
                                                </span>
                                            @endif
                                        </div>
                                        @if ($parsedItems !== [])
                                            @if ($leadCopy !== null)
                                                <p class="student-overview-alert__lead">{{ $leadCopy }}</p>
                                            @endif
                                            <div x-data="{ expanded: false }">
                                                <ul class="student-overview-alert__chips">
                                                    @foreach ($visibleItems as $itemText)
                                                        <li class="student-overview-alert__chip">{{ $itemText }}</li>
                                                    @endforeach
                                                    @foreach ($hiddenItems as $itemText)
                                                        <li class="student-overview-alert__chip" x-show="expanded" x-cloak>{{ $itemText }}</li>
                                                    @endforeach
                                                </ul>
                                                @if ($hiddenItems !== [])
                                                    <button
                                                        type="button"
                                                        class="student-overview-alert__toggle"
                                                        x-on:click="expanded = ! expanded"
                                                        x-bind:aria-expanded="expanded.toString()"
                                                        x-text="expanded ? 'Show fewer subjects' : '+{{ count($hiddenItems) }} more {{ \Illuminate\Support\Str::plural('subject', count($hiddenItems)) }}'"
                                                    >+{{ count($hiddenItems) }} more {{ \Illuminate\Support\Str::plural('subject', count($hiddenItems)) }}</button>
                                                @endif
                                            </div>
                                            @if ($tailCopy !== null)
                                                <p class="student-overview-alert__lead">{{ $tailCopy }}</p>
                                            @endif
                                        @else
                                            <p class="student-tile-meta">{{ $rawDetails }}</p>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                        @if ($notice['required_action'])
                            <p class="student-overview-alert__guidance">{{ $notice['required_action'] }}</p>
                        @endif
                    @else
                        <p>{{ $notice['student_reason'] }}</p>
                        @if ($isRejectedPaymentNotice && filled($latestEvidence?->review_note))
                            <p class="student-overview-alert__note"><strong>Reviewer note:</strong> {{ $latestEvidence->review_note }}</p>
                        @endif
                        @if ($notice['required_action'])
                            <p class="student-tile-meta">{{ $notice['required_action'] }}</p>
                        @endif
                    @endif

                    @if (! $noticeHasActions && ! $isRejectedPaymentNotice && $notice['office_to_contact'])
                        <p class="student-tile-meta border-t border-[var(--tala-edge)] pt-2.5">Contact {{ $notice['office_to_contact'] }}.</p>
                    @endif
                </div>

                @if ($noticeHasActions)
                    <div class="student-card__footer tala-card__footer">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button
                                tag="a"
                                :color="$primaryCtaTarget === 'notice' ? 'primary' : 'gray'"
                                :outlined="$primaryCtaTarget !== 'notice'"
                                :href="\App\Filament\Student\Pages\Enrollment::getUrl(array_filter(['term' => $notice['term_id']]), panel: 'student')"
                                icon="heroicon-m-arrow-right"
                                icon-position="after"
                            >Review enrollment</x-filament::button>
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                        </div>
                    </div>
                @elseif ($isRejectedPaymentNotice)
                    <div class="student-card__footer tala-card__footer">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button
                                tag="a"
                                color="primary"
                                :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')"
                                icon="heroicon-o-arrow-up-tray"
                            >Upload corrected receipt</x-filament::button>
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>
                        </div>
                    </div>
                @elseif (in_array($tier, ['Enrollment Blocked', 'COR Blocked'], true))
                    <div class="student-card__footer tala-card__footer">
                        <x-filament::button
                            tag="a"
                            color="gray"
                            outlined
                            :href="($notice['office_to_contact'] ?? null) === 'Accounting Office'
                                ? \App\Filament\Student\Pages\Finance::getUrl(panel: 'student')
                                : \App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')"
                        >{{ ($notice['office_to_contact'] ?? null) === 'Accounting Office' ? 'View fees and payments' : 'View enrollment' }}</x-filament::button>
                    </div>
                @elseif ($tier === 'INC Grace Warning')
                    <div class="student-card__footer tala-card__footer">
                        <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades &amp; INC details</x-filament::button>
                    </div>
                @endif
            </section>
        @endif

        @if ($isAwaitingEnrollment && $hasFinancialHolds)
            @php
                $holdMessages = $financialHolds->map(fn (\App\Models\Hold $hold): string => $hold->studentFacingMessage())->filter()->unique()->values();
                $holdNotes = $financialHolds
                    ->filter(fn (\App\Models\Hold $hold): bool => filled($hold->reason) && $hold->reason !== $hold->studentFacingMessage() && $hold->reason !== $hold->staff_only_reason)
                    ->pluck('reason')
                    ->unique()
                    ->values();
            @endphp
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone student-overview-alert student-overview-alert--danger" role="status" aria-labelledby="overview-financial-hold-heading">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon student-overview-card__icon--danger" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-exclamation-circle" />
                            </span>
                            <h2 id="overview-financial-hold-heading">Financial hold on your account</h2>
                        </div>
                        <x-filament::badge color="danger" size="sm">Prior-balance hold</x-filament::badge>
                    </div>
                    @foreach ($holdMessages as $msg)
                        <p>{{ $msg }}</p>
                    @endforeach
                    @foreach ($holdNotes as $note)
                        <p class="student-tile-meta"><strong>Hold note:</strong> {{ $note }}</p>
                    @endforeach
                    <p class="student-tile-meta">Once settled, the Accounting Office or Registrar will lift this hold so you can enroll and request official records.</p>
                </div>
                <div class="student-card__footer tala-card__footer">
                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>
                </div>
            </section>
        @endif

        @if ($hasTorHolds)
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone student-overview-alert student-overview-alert--danger" role="status" aria-labelledby="overview-tor-hold-heading">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon student-overview-card__icon--danger" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-document-text" />
                            </span>
                            <h2 id="overview-tor-hold-heading">Transcript (TOR) payment hold</h2>
                        </div>
                        <x-filament::badge color="danger" size="sm">Active TOR hold</x-filament::badge>
                    </div>
                    @foreach ($activeTorHolds as $restriction)
                        <p>{{ $restriction->reason }}</p>
                    @endforeach
                    <p class="student-tile-meta">Settle this balance with the Accounting Office so your Transcript of Records can be released.</p>
                </div>
                <div class="student-card__footer tala-card__footer">
                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')">View fees and payments</x-filament::button>
                </div>
            </section>
        @endif

        @if ($completed)
            <div class="student-overview-bento-row">
                <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="overview-alumni-heading">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon student-overview-card__icon--success" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-academic-cap" />
                                </span>
                                <h2 id="overview-alumni-heading">Program completed</h2>
                            </div>
                            <x-filament::badge color="success" size="sm">Graduated</x-filament::badge>
                        </div>
                        <p>{{ $conferredDegree?->degree_name ? 'Conferred degree: '.$conferredDegree->degree_name.'.' : $identityMeta['enrollment_card_description'] }}</p>
                        <dl class="student-overview-facts-strip" aria-label="Graduation summary">
                            <div>
                                <dt>Program</dt>
                                <dd>{{ $identityProgram }}</dd>
                            </div>
                            @if (filled($academicSnapshot['cumulative_gwa'] ?? null))
                                <div>
                                    <dt>Cumulative GWA</dt>
                                    <dd>{{ $academicSnapshot['cumulative_gwa'] }}</dd>
                                </div>
                            @endif
                            @if ($conferredDegree?->conferred_on)
                                <div>
                                    <dt>Conferred</dt>
                                    <dd>{{ $conferredDegree->conferred_on->format('M j, Y') }}</dd>
                                </div>
                            @endif
                        </dl>
                    </div>
                    <div class="student-card__footer tala-card__footer">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button tag="a" color="primary" :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')" icon="heroicon-m-arrow-right" icon-position="after">View grades</x-filament::button>
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\CorView::getUrl(panel: 'student')">View Certificate (COR)</x-filament::button>
                        </div>
                    </div>
                </section>

                @include('filament.student.pages.partials.overview-study-plan-card')
            </div>
        @elseif ($lifecycleBlocked)
            <div class="student-overview-bento-row">
                <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="overview-lifecycle-heading">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon student-overview-card__icon--warning" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-pause-circle" />
                                </span>
                                <h2 id="overview-lifecycle-heading">{{ $identityMeta['enrollment_card_title'] }}</h2>
                            </div>
                            <x-filament::badge :color="$identityMeta['enrollment_status_color']" size="sm">{{ $identityMeta['enrollment_status_label'] }}</x-filament::badge>
                        </div>
                        <p>{{ $identityMeta['enrollment_card_description'] }}</p>
                    </div>
                    <div class="student-card__footer tala-card__footer">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button tag="a" color="primary" :href="\App\Filament\Student\Pages\Profile::getUrl(panel: 'student')">Student details</x-filament::button>
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                        </div>
                    </div>
                </section>

                @include('filament.student.pages.partials.overview-study-plan-card', ['badgeColor' => 'gray'])
            </div>
        @elseif ($isAwaitingEnrollment)
            <div class="student-overview-bento-row">
                <section class="student-overview-card student-overview-welcome tala-task-surface student-card--two-tone" aria-labelledby="overview-readiness-heading">
                    <div class="student-card__body">
                        @php
                            $blockedByReadiness = ($context['missing_fee_plan'] ?? false) || ($context['missing_timetable'] ?? false);
                        @endphp
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-clipboard-document-check" />
                                </span>
                                <h2 id="overview-readiness-heading">{{ $hasPriorCredits ? 'Welcome back, '.($student?->first_name ?: 'Student') : $identityMeta['enrollment_card_title'] }}</h2>
                            </div>
                            <x-filament::badge :color="$hasFinancialHolds ? 'danger' : (($context['can_start'] ?? false) ? 'success' : ($blockedByReadiness ? 'warning' : 'gray'))" size="sm">
                                {{ $hasFinancialHolds ? 'On hold' : (($context['can_start'] ?? false) ? 'Enrollment open' : ($blockedByReadiness ? 'Awaiting setup' : 'Pending')) }}
                            </x-filament::badge>
                        </div>
                        <p class="student-tile-meta">{{ $context['term']?->label ?? 'The Registrar will confirm the enrollment period.' }}</p>
                        @if (($context['can_start'] ?? false) && ! $hasFinancialHolds)
                            <p>Enrollment is open for {{ $context['term']?->label }}. Review your study plan or go to Enrollment when you are ready to register.</p>
                        @elseif ($hasFinancialHolds)
                            <p>Your student record is active. Coordinate with Accounting to clear your prior-balance hold before next-term enrollment.</p>
                        @elseif (($context['blocked_reason'] ?? $context['reason']) !== null)
                            <p>{{ $context['blocked_reason'] ?? $context['reason'] }}</p>
                        @else
                            <p>Your student record is active. No enrollment period is open right now — review your study plan and recorded credits while waiting for next term.</p>
                        @endif
                        <dl class="student-overview-facts-strip" aria-label="Student standing summary">
                            <div>
                                <dt>Program</dt>
                                <dd>{{ $studyContext['program_name'] ?? 'Being recorded' }}</dd>
                            </div>
                            <div>
                                <dt>Year standing</dt>
                                <dd>{{ $studyContext['study_level_label'] !== 'Unavailable' ? $studyContext['study_level_label'].' (provisional)' : 'Pending enrollment' }}</dd>
                            </div>
                            <div>
                                <dt>{{ $openIncCount > 0 ? 'Open INC grades' : 'Prior credits' }}</dt>
                                <dd>
                                    @if ($openIncCount > 0)
                                        {{ $openIncCount }} {{ $openIncCount === 1 ? 'subject' : 'subjects' }}
                                    @elseif ($hasPriorCredits)
                                        {{ $priorPassedCount }} {{ $priorPassedCount === 1 ? 'subject' : 'subjects' }} ({{ $priorUnitsFormatted }} {{ (float) ($priorCreditsSummary['units'] ?? 0) === 1.0 ? 'unit' : 'units' }})
                                    @else
                                        None recorded yet
                                    @endif
                                </dd>
                            </div>
                        </dl>
                    </div>
                    <div class="student-card__footer tala-card__footer">
                        <div class="flex flex-wrap items-center gap-2">
                            @if (($context['can_start'] ?? false) && ! $hasFinancialHolds)
                                <x-filament::button
                                    tag="a"
                                    :color="$primaryCtaTarget === 'enrollment' ? 'primary' : 'gray'"
                                    :outlined="$primaryCtaTarget !== 'enrollment'"
                                    :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')"
                                    icon="heroicon-m-arrow-right"
                                    icon-position="after"
                                >Go to Enrollment</x-filament::button>
                                @if (! $showPlan)
                                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(['view' => 'plan'], panel: 'student')">Review your study plan</x-filament::button>
                                @endif
                                @if ($hasPriorCredits || $openIncCount > 0)
                                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                                @endif
                            @else
                                <x-filament::button
                                    tag="a"
                                    :color="$primaryCtaTarget === 'enrollment' ? 'primary' : 'gray'"
                                    :outlined="$primaryCtaTarget !== 'enrollment'"
                                    :href="\App\Filament\Student\Pages\Academics::getUrl(['view' => 'plan'], panel: 'student')"
                                    icon="heroicon-m-arrow-right"
                                    icon-position="after"
                                >Review your study plan</x-filament::button>
                                @if ($hasPriorCredits || $openIncCount > 0)
                                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                                @elseif (! $blockedByReadiness)
                                    <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')">Go to Enrollment</x-filament::button>
                                @endif
                            @endif
                        </div>
                    </div>
                </section>

                @include('filament.student.pages.partials.overview-study-plan-card', ['badgeColor' => 'gray'])
            </div>
        @else
            <div class="student-overview-bento-row">
                <section class="student-overview-card student-overview-payment tala-task-surface student-card--two-tone" aria-labelledby="overview-payment-heading">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span @class([
                                    'student-overview-card__icon',
                                    'student-overview-card__icon--warning' => $proofPending,
                                    'student-overview-card__icon--danger' => ($position['state'] ?? 'Unavailable') === 'Unavailable' && $hasFinancialHolds || $paymentDue,
                                    'student-overview-card__icon--success' => ! $proofPending && ($position['state'] ?? 'Unavailable') !== 'Unavailable' && ! ($position['next_obligation'] ?? null),
                                ]) aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-banknotes" />
                                </span>
                                @if ($proofPending)
                                    <h2 id="overview-payment-heading">Your submitted receipt is under review</h2>
                                @elseif (($position['state'] ?? 'Unavailable') === 'Unavailable' && $hasFinancialHolds)
                                    <h2 id="overview-payment-heading">Financial hold on your account</h2>
                                @elseif (($position['state'] ?? 'Unavailable') === 'Unavailable')
                                    <h2 id="overview-payment-heading">Accounting is updating your fees</h2>
                                @elseif ($position['next_obligation'] ?? null)
                                    <h2 id="overview-payment-heading">{{ (float) $position['current_due'] > 0 ? 'Your next payment is due' : 'Your next scheduled payment' }}</h2>
                                @else
                                    <h2 id="overview-payment-heading">No remaining balance</h2>
                                @endif
                            </div>
                            @if ($proofPending)
                                <x-filament::badge color="warning" size="sm">Under review</x-filament::badge>
                            @elseif (($position['state'] ?? 'Unavailable') === 'Unavailable' && $hasFinancialHolds)
                                <x-filament::badge color="danger" size="sm">Hold active</x-filament::badge>
                            @elseif ($paymentDue)
                                <x-filament::badge color="danger" size="sm">Payment due</x-filament::badge>
                            @elseif (($position['state'] ?? 'Unavailable') !== 'Unavailable' && ! ($position['next_obligation'] ?? null))
                                <x-filament::badge color="success" size="sm">Settled</x-filament::badge>
                            @endif
                        </div>

                        @if ($proofPending)
                            <p>Accounting is reviewing your PHP {{ number_format((float) $latestEvidence->claimed_amount, 2) }} receipt. No action is needed while it is reviewed.</p>
                        @elseif (($position['state'] ?? 'Unavailable') === 'Unavailable' && $hasFinancialHolds)
                            @foreach ($financialHolds as $hold)
                                <p>{{ $hold->studentFacingMessage() }}</p>
                                @if (filled($hold->reason) && $hold->reason !== $hold->studentFacingMessage() && $hold->reason !== $hold->staff_only_reason)
                                    <p class="student-tile-meta"><strong>Hold note:</strong> {{ $hold->reason }}</p>
                                @endif
                            @endforeach
                            <p class="student-tile-meta">Once settled, the Accounting Office or Registrar will lift this hold.</p>
                        @elseif (($position['state'] ?? 'Unavailable') === 'Unavailable')
                            <p>Your balance will appear when your assessment is ready.</p>
                        @elseif ($position['next_obligation'] ?? null)
                            <p class="student-tile-figure">PHP {{ number_format((float) $position['next_obligation']['balance'], 2) }}</p>
                            <p class="student-tile-meta">{{ $position['next_obligation']['due_at'] ? 'Due '.\Carbon\CarbonImmutable::parse($position['next_obligation']['due_at'])->timezone(config('app.display_timezone'))->format('M j, Y') : 'Ask Accounting for the due date' }}</p>
                        @else
                            <p>Your current term account has no outstanding payment.</p>
                        @endif

                        @if (! $proofPending && ($position['state'] ?? 'Unavailable') !== 'Unavailable' && ($position['obligations'] ?? []) !== [])
                            @php
                                $unpaidObligations = collect($position['obligations'])
                                    ->filter(fn (array $obligation): bool => (float) ($obligation['balance'] ?? 0) > 0 && ($obligation['balance'] ?? '0.00') !== '0.00')
                                    ->values()
                                    ->all();
                            @endphp
                            @if ($unpaidObligations !== [])
                                <ul class="student-tile-schedule" aria-label="Unpaid fees this term">
                                    @foreach (array_slice($unpaidObligations, 0, 4) as $obligation)
                                        @php
                                            $dueLabel = filled($obligation['due_at'] ?? null)
                                                ? 'Due '.\Carbon\CarbonImmutable::parse($obligation['due_at'])->timezone(config('app.display_timezone'))->format('M j, Y')
                                                : 'Ask Accounting for the due date';
                                        @endphp
                                        <li @class(['student-tile-schedule-due' => $obligation['is_due']])>
                                            <span class="student-tile-schedule-info">
                                                <span>{{ $obligation['label'] }}</span>
                                                <span class="student-tile-schedule-due-date">{{ $dueLabel }}</span>
                                            </span>
                                            <span class="student-tile-schedule-amount">PHP {{ number_format((float) $obligation['balance'], 2) }}</span>
                                            <x-filament::badge :color="$obligation['is_due'] ? 'danger' : 'gray'" size="sm">
                                                {{ $obligation['is_due'] ? 'Due' : 'Upcoming' }}
                                            </x-filament::badge>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="student-tile-meta">All current term fees are settled.</p>
                            @endif
                        @endif
                    </div>

                    <div class="student-card__footer tala-card__footer">
                        <x-filament::button
                            tag="a"
                            :color="$primaryCtaTarget === 'payment' ? 'primary' : 'gray'"
                            :outlined="$primaryCtaTarget !== 'payment'"
                            :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')"
                        >View fees and payments</x-filament::button>
                    </div>
                </section>

                <section class="student-overview-card student-overview-enrollment tala-task-surface student-card--two-tone" aria-labelledby="overview-enrollment-heading">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span @class([
                                    'student-overview-card__icon',
                                    'student-overview-card__icon--success' => $official,
                                    'student-overview-card__icon--danger' => $identityMeta['enrollment_status_color'] === 'danger',
                                    'student-overview-card__icon--warning' => $identityMeta['enrollment_status_color'] === 'warning',
                                ]) aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-clipboard-document-check" />
                                </span>
                                <h2 id="overview-enrollment-heading">{{ $identityMeta['enrollment_card_title'] }}</h2>
                            </div>
                            @if ($official)
                                <x-filament::badge color="success" size="sm">Official</x-filament::badge>
                            @else
                                <x-filament::badge :color="$identityMeta['enrollment_status_color']" size="sm">{{ $identityMeta['enrollment_status_label'] }}</x-filament::badge>
                            @endif
                        </div>

                        <p class="student-tile-meta">
                            {{ $case?->term?->label ?? $context['term']?->label ?? 'The Registrar will confirm the enrollment period.' }}
                            @if ($showResults)
                                · {{ $academicSnapshot['subjects'] }} {{ $academicSnapshot['subjects'] === 1 ? 'subject' : 'subjects' }}
                            @elseif (($academicSnapshot['proposed_subjects'] ?? 0) > 0)
                                · {{ $academicSnapshot['proposed_subjects'] }} {{ $academicSnapshot['proposed_subjects'] === 1 ? 'subject' : 'subjects' }}
                            @endif
                        </p>

                        @if ($official || ! $showSecondaryNotice || ($context['reason'] ?? null) !== ($notice['student_reason'] ?? null))
                            <p>{{ $identityMeta['enrollment_card_description'] }}</p>
                        @endif
                    </div>
                    <div class="student-card__footer tala-card__footer">
                        <x-filament::button
                            tag="a"
                            :color="$primaryCtaTarget === 'enrollment' ? 'primary' : 'gray'"
                            :outlined="$primaryCtaTarget !== 'enrollment'"
                            :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')"
                            icon="heroicon-m-arrow-right"
                            icon-position="after"
                        >View enrollment</x-filament::button>
                    </div>
                </section>
            </div>

            @if ($showResults || $showPlan)
                <div class="student-overview-bento-row">
                    @if ($showResults)
                        <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="overview-results-heading">
                            <div class="student-card__body">
                                <div class="student-tile-split">
                                    <div class="student-tile-ring" style="--tile-progress: {{ (int) round($academicSnapshot['released'] / $academicSnapshot['subjects'] * 100) }}" aria-hidden="true">{{ $academicSnapshot['released'] }}/{{ $academicSnapshot['subjects'] }}</div>
                                    <div>
                                        <h2 id="overview-results-heading">{{ $academicSnapshot['released'] }} of {{ $academicSnapshot['subjects'] }} released</h2>
                                        <p class="student-tile-meta">{{ $academicSnapshot['incomplete'] > 0 ? $academicSnapshot['incomplete'].' incomplete (INC) to finish' : 'Results appear as your Faculty and the Registrar release them.' }}</p>
                                    </div>
                                </div>
                            </div>
                            <div class="student-card__footer tala-card__footer">
                                <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                            </div>
                        </section>
                    @endif

                    @if ($showPlan)
                        @include('filament.student.pages.partials.overview-study-plan-card', ['badgeColor' => 'gray'])
                    @endif
                </div>
            @endif
        @endif

        @if (filled($infoNotice ?? null) && ! ($showResults && ($infoNotice['tier'] ?? null) === 'Grades Released'))
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone student-overview-info-notice" aria-labelledby="overview-info-notice-heading">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <h2 id="overview-info-notice-heading">
                            {{ ($infoNotice['tier'] ?? null) === 'Grades Released' ? 'Grades released' : 'Account update' }}
                        </h2>
                        <x-filament::badge color="gray" size="sm">Update</x-filament::badge>
                    </div>
                    <p>{{ $infoNotice['student_reason'] }}</p>
                </div>
                @if (($infoNotice['tier'] ?? null) === 'Grades Released')
                    <div class="student-card__footer tala-card__footer">
                        <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(panel: 'student')">View grades</x-filament::button>
                    </div>
                @endif
            </section>
        @endif

        @if ($publishedAnnouncements->isNotEmpty())
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="overview-announcements-heading">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-megaphone" />
                            </span>
                            <h2 id="overview-announcements-heading">School updates</h2>
                        </div>
                    </div>
                    <ul class="m-0 list-none divide-y divide-[var(--tala-edge)] border-t border-[var(--tala-edge)] p-0">
                        @foreach ($publishedAnnouncements as $announcement)
                            <li class="flex flex-wrap items-start justify-between gap-3 py-2.5 first:pt-2.5 last:pb-0">
                                <div class="grid min-w-0 gap-0.5">
                                    <strong class="text-sm font-semibold">{{ $announcement->title }}</strong>
                                    <p class="student-tile-meta">{{ $announcement->message }}</p>
                                </div>
                                @if (filled($announcement->link_url) && filled($announcement->link_label))
                                    <x-filament::button tag="a" size="sm" color="gray" outlined :href="$announcement->link_url">
                                        {{ $announcement->link_label }}
                                    </x-filament::button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif

        @if ($remainingHolds->isNotEmpty())
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="overview-holds-heading">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <h2 id="overview-holds-heading">School matters to resolve</h2>
                        <x-filament::badge color="warning" size="sm">{{ $remainingHolds->count() }} {{ $remainingHolds->count() === 1 ? 'matter' : 'matters' }}</x-filament::badge>
                    </div>
                    <ul class="m-0 list-none divide-y divide-[var(--tala-edge)] border-t border-[var(--tala-edge)] p-0">
                        @foreach ($remainingHolds as $hold)
                            <li class="py-2 text-sm first:pt-2.5 last:pb-0">{{ $hold->studentFacingMessage() }}</li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif
    </div>
</div>
