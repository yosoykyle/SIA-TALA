<?php

namespace Database\Seeders;

use App\Actions\Academics\RecordAcademicDecision;
use App\Actions\Admissions\AdmissionEvidenceService;
use App\Actions\Admissions\AdmissionReviewGuard;
use App\Actions\Admissions\PublishAdmissionCycle;
use App\Actions\Admissions\PublishAdmissionRequirementSet;
use App\Actions\Admissions\RecordAdmissionDecision;
use App\Actions\Admissions\RecordRegistrarEnrollmentClearance;
use App\Actions\Admissions\RequestAdmissionCorrection;
use App\Actions\Admissions\ReviewPreliminaryEvidence;
use App\Actions\Admissions\SaveAdmissionApplication;
use App\Actions\Admissions\SubmitAdmissionApplication;
use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Completion\RecordTranscriptRequest;
use App\Actions\Enrollment\ConfirmRegistrationProposal;
use App\Actions\Enrollment\FinalizeOfficialEnrollment;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Enrollment\RecordCourseDrop;
use App\Actions\Enrollment\StartRegistrationCase;
use App\Actions\Finance\CreateAssessmentFromPublishedFeePlan;
use App\Actions\Finance\CreateFeePlanDraft;
use App\Actions\Finance\CreateSuccessorFeePlan;
use App\Actions\Finance\PaymentConfirmationService;
use App\Actions\Finance\PublishFeePlan;
use App\Actions\Finance\RecordApprovedCoverage;
use App\Actions\Finance\RecordAuthorizedIndividualAssessment;
use App\Actions\Finance\ReversePaymentPosting;
use App\Actions\Finance\ReviewPaymentEvidence;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Actions\Finance\UpdateFeePlanDraft;
use App\Actions\StudentLifecycle\StudentLifecycleService;
use App\Actions\StudentProfiles\RecordPriorAcademicCredits;
use App\Models\AcademicDecision;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\CompletionReadinessVersion;
use App\Models\CourseComponent;
use App\Models\CourseDropRecord;
use App\Models\CourseEnrollment;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\DegreeConferral;
use App\Models\Enrollment;
use App\Models\EnrollmentSeatReservation;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\GradeOutcomeEvent;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\OfficialOutputRestriction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PreliminaryEvidenceReview;
use App\Models\PriorAcademicCredit;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\StaffInvitation;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\TranscriptIssuanceEvent;
use App\Models\TranscriptRequest;
use App\Models\TranscriptSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action as NotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Idempotent, additive QA showcase seeder that populates realistic Servitech states
 * across Accounting, Registrar, Admissions, Student, Faculty, Academic Head, and
 * System Administration without deleting or disrupting existing baseline records.
 */
class AllStatesQaShowcaseSeeder extends Seeder
{
    public const QaAdmissionCycleCode = 'QA-CYCLE-2026-B';

    public const QaTimetableKey = 'QA-SHOWCASE-TIMETABLE-TERM2';

    private Term $activeTerm;

    private ?Term $priorClosedTerm = null;

    private User $accounting;

    private User $registrar;

    private User $systemAdmin;

    private User $faculty;

    private Program $dbm;

    private Program $dit;

    private Program $dthm;

    private CurriculumVersion $dbmCurriculum;

    private CurriculumVersion $ditCurriculum;

    private CurriculumVersion $dthmCurriculum;

    private AdmissionCycle $qaCycle;

    /** @var array<string, list<int>> */
    private array $qaSectionIdsByProgram = [];

    /** @var array<string, array<string, int>> */
    private array $qaSectionMapByProgram = [];

    public function run(): void
    {
        if (app()->isProduction() || ! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('AllStatesQaShowcaseSeeder is limited to local and testing environments.');
        }

        $mailer = Mail::getFacadeRoot();
        $originalQueue = config('queue.default');
        Mail::fake();
        config(['queue.default' => 'sync']);

        try {
            $this->resolveExistingFoundation();
            $this->ensurePaymentChannels();
            $this->ensureTerm2CalendarWindows();
            $this->ensurePublishedTimetableAndOpenQaSections();
            $this->ensureFeePlans();
            $this->ensureQaAdmissionCycle();

            $this->seedAssessmentReviewStates();
            $this->seedReceiptReviewStates();
            $this->seedWaitingForPaymentStates();
            $this->seedLifecycleChangeReviewStates();
            $this->seedRichStudentAccountStates();
            $this->seedTorRestrictionStates();
            $this->seedConnectedLearnerAndAdminStates();
            $this->ensureAccountingBellNotifications();
        } finally {
            config(['queue.default' => $originalQueue]);
            Mail::swap($mailer);
        }
    }

    private function resolveExistingFoundation(): void
    {
        $this->activeTerm = Term::query()
            ->with('academicYear')
            ->where('state', Term::StateActive)
            ->orderByDesc('starts_on')
            ->firstOrFail();

        $this->priorClosedTerm = Term::query()
            ->with('academicYear')
            ->where('state', Term::StateClosed)
            ->orderBy('id')
            ->first();

        $this->accounting = User::query()
            ->where('email', 'accounting.demo@example.test')
            ->first()
            ?? User::role(User::StaffRoleAccounting)->where('status', User::StatusActive)->orderBy('id')->firstOrFail();

        $this->registrar = User::query()
            ->where('email', 'registrar.demo@example.test')
            ->first()
            ?? User::role(User::StaffRoleRegistrar)->where('status', User::StatusActive)->orderBy('id')->firstOrFail();

        $this->systemAdmin = User::query()
            ->where('email', 'system-admin.demo@example.test')
            ->first()
            ?? User::role(User::StaffRoleSystemSuperAdmin)->where('status', User::StatusActive)->orderBy('id')->firstOrFail();

        $this->faculty = User::query()
            ->where('email', 'faculty.demo@example.test')
            ->first()
            ?? User::role(User::StaffRoleFaculty)->where('status', User::StatusActive)->orderBy('id')->firstOrFail();

        $this->dbm = Program::query()->where('code', 'DBM')->firstOrFail();
        $this->dit = Program::query()->where('code', 'DIT')->firstOrFail();
        $this->dthm = Program::query()->where('code', 'DTHM')->firstOrFail();

        $this->dbmCurriculum = CurriculumVersion::query()->where('program_id', $this->dbm->id)->where('state', CurriculumVersion::StateActive)->orderBy('id')->firstOrFail();
        $this->ditCurriculum = CurriculumVersion::query()->where('program_id', $this->dit->id)->where('state', CurriculumVersion::StateActive)->orderBy('id')->firstOrFail();
        $this->dthmCurriculum = CurriculumVersion::query()->where('program_id', $this->dthm->id)->where('state', CurriculumVersion::StateActive)->orderBy('id')->firstOrFail();
    }

    private function ensurePaymentChannels(): void
    {
        $service = app(SchoolPaymentChannels::class);
        $current = $service->current();

        if ($current['source_version'] !== null && $service->hasEnabledDigitalChannels($current) && ($current['cash']['enabled'] ?? false)) {
            return;
        }

        $service->update([
            'bank_transfer' => [
                'enabled' => true,
                'label' => 'Bank Transfer',
                'accounts' => [
                    [
                        'id' => 'qa-bdo-main',
                        'bank_name' => 'BDO Unibank',
                        'branch' => 'San Pedro, Laguna Branch',
                        'account_name' => 'Servitech Training Institute Inc.',
                        'account_number' => '0045-8012-3490',
                        'instructions' => 'Deposit or transfer via InstaPay/PESONet, then upload your validated deposit slip or transfer receipt with the reference number.',
                    ],
                    [
                        'id' => 'qa-landbank-main',
                        'bank_name' => 'Land Bank of the Philippines',
                        'branch' => 'Biñan Highway Branch',
                        'account_name' => 'Servitech Training Institute Inc.',
                        'account_number' => '1892-1045-7720',
                        'instructions' => 'Indicate the student full name or reference number on the transfer remark before uploading your proof of payment.',
                    ],
                ],
            ],
            'e_wallets' => [
                'enabled' => true,
                'label' => 'E-Wallets',
                'accounts' => [
                    [
                        'id' => 'qa-gcash-cashier',
                        'provider' => 'GCash',
                        'account_name' => 'Servitech Accounting Cashier',
                        'account_number' => '0917 812 4409',
                        'instructions' => 'Send exact amount via GCash Express Send and upload the screenshot showing the 13-digit Ref. No.',
                    ],
                    [
                        'id' => 'qa-maya-cashier',
                        'provider' => 'Maya',
                        'account_name' => 'Servitech Accounting Cashier',
                        'account_number' => '0918 904 5512',
                        'instructions' => 'Send via Maya Wallet and upload the confirmation screenshot showing the Maya Reference ID.',
                    ],
                ],
            ],
            'cash' => [
                'enabled' => true,
                'label' => 'Cash (Campus Cashier)',
                'location' => 'Window 1, Ground Floor Cashier Office, Servitech Main Building',
                'hours' => 'Mon–Fri 8:00 AM – 5:00 PM; Sat 8:00 AM – 12:00 PM',
                'schedule' => [
                    'timezone' => 'Asia/Manila',
                    'days' => [
                        'monday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '17:00'],
                        'tuesday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '17:00'],
                        'wednesday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '17:00'],
                        'thursday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '17:00'],
                        'friday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '17:00'],
                        'saturday' => ['enabled' => true, 'opens' => '08:00', 'closes' => '12:00'],
                        'sunday' => ['enabled' => false, 'opens' => null, 'closes' => null],
                    ],
                    'lunch_break' => ['enabled' => true, 'starts' => '12:00', 'ends' => '13:00'],
                    'holidays' => [],
                    'notes' => 'Bring your Student Number or Registration Reference when paying at the window.',
                ],
                'instructions' => 'Pay directly at the Campus Cashier window to receive your physical Official Receipt (OR) immediately.',
            ],
        ], $this->accounting, 'Configured approved Bank Transfer, E-Wallet, and Campus Cashier channels for QA showcase.');
    }

    private function ensureTerm2CalendarWindows(): void
    {
        $package = TermCalendarPackage::query()
            ->where('term_id', $this->activeTerm->id)
            ->where('state', TermCalendarPackage::StateActive)
            ->latest('version')
            ->first();

        if (! $package instanceof TermCalendarPackage) {
            $package = TermCalendarPackage::query()->create([
                'term_id' => $this->activeTerm->id,
                'version' => 1,
                'state' => TermCalendarPackage::StateActive,
                'administrative_starts_on' => '2026-01-05',
                'administrative_ends_on' => '2027-06-30',
                'classes_start_on' => '2026-01-05',
                'classes_end_on' => '2026-05-30',
                'authority_reference' => 'QA-SHOWCASE-CALENDAR-TERM2',
                'authority_date' => '2025-12-01',
                'recorded_by' => $this->registrar->id,
                'activated_at' => now()->subDays(30),
            ]);
        }

        $windowTypes = [
            TermCalendarWindow::TypeEnrollment,
            TermCalendarWindow::TypeLateEnrollment,
            TermCalendarWindow::TypeEnrollmentAdjustment,
            TermCalendarWindow::TypeCourseDrop,
            TermCalendarWindow::TypeExaminationPeriod,
            TermCalendarWindow::TypeGradeEntry,
        ];

        $opensOn = now('Asia/Manila')->subDays(30)->toDateString();
        $closesOn = now('Asia/Manila')->addDays(120)->toDateString();

        foreach ($windowTypes as $windowType) {
            $existing = TermCalendarWindow::query()
                ->where('term_calendar_package_id', $package->id)
                ->where('window_type', $windowType)
                ->first();

            if (! $existing instanceof TermCalendarWindow) {
                TermCalendarWindow::query()->create([
                    'term_calendar_package_id' => $package->id,
                    'window_type' => $windowType,
                    'opens_on' => $opensOn,
                    'closes_on' => $closesOn,
                    'cutoff_at' => '17:00:00',
                ]);
            } elseif ($existing->closes_on->lt(now('Asia/Manila')->addDays(7))) {
                $existing->update(['closes_on' => $closesOn]);
            }
        }

        foreach (['leave_of_absence', 'withdrawal', 'program_shift', 'subject_drop'] as $processKey) {
            CalendarEvent::query()->firstOrCreate(
                [
                    'term_id' => $this->activeTerm->id,
                    'event_type' => CalendarEvent::TypeWindow,
                    'scope_type' => CalendarEvent::ScopeInstitution,
                    'process_key' => $processKey,
                    'state' => CalendarEvent::StateActive,
                ],
                [
                    'start_at' => now()->subDays(30),
                    'end_at' => now()->addDays(120),
                    'blocks_scheduling' => false,
                    'authority' => 'QA-LIFECYCLE-WINDOW-2026',
                ],
            );
        }
    }

    private function ensurePublishedTimetableAndOpenQaSections(): void
    {
        $packageId = TermCalendarPackage::query()
            ->where('term_id', $this->activeTerm->id)
            ->where('state', TermCalendarPackage::StateActive)
            ->value('id');

        $timetable = PublishedTimetableVersion::query()
            ->where('term_id', $this->activeTerm->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->latest('version')
            ->first();

        if (! $timetable instanceof PublishedTimetableVersion) {
            $run = ScheduleGenerationRun::query()->firstOrCreate(
                ['term_id' => $this->activeTerm->id, 'candidate_key' => self::QaTimetableKey],
                [
                    'status' => ScheduleGenerationRun::StatusPublished,
                    'requested_by' => $this->registrar->id,
                    'input_snapshot' => ['source' => 'AllStatesQaShowcaseSeeder'],
                    'input_hash' => hash('sha256', self::QaTimetableKey),
                    'solver_version' => 'qa-showcase-schedule-v1',
                    'candidate_version' => 1,
                    'candidate_state' => 'Published',
                    'candidate_reviewed_by' => $this->registrar->id,
                    'candidate_reviewed_at' => now(),
                    'published_by' => $this->registrar->id,
                    'published_at' => now(),
                    'publication_version' => 1,
                    'publication_note' => 'Published First-Year QA showcase block schedules for AY 2025-2026 Second Semester.',
                ],
            );

            $timetable = PublishedTimetableVersion::query()->create([
                'term_id' => $this->activeTerm->id,
                'schedule_run_id' => $run->id,
                'version' => ((int) PublishedTimetableVersion::query()->where('term_id', $this->activeTerm->id)->max('version')) + 1,
                'state' => PublishedTimetableVersion::StatePublished,
                'authority_reference' => 'QA-TIMETABLE-2026-TERM2',
                'publication_reason' => 'Published block schedules for QA showcase across DBM, DIT, and DTHM.',
                'source_versions' => ['solver_version' => 'qa-showcase-schedule-v1'],
                'impact_summary' => ['active_official_registrations' => 0],
                'content_hash' => hash('sha256', self::QaTimetableKey.'|'.$this->activeTerm->id),
                'published_by' => $this->registrar->id,
                'published_at' => now(),
            ]);
        }

        $rooms = Room::query()->where('is_active', true)->orderBy('id')->get();
        $facultyPool = User::role(User::StaffRoleFaculty)->where('status', User::StatusActive)->orderBy('id')->get();

        $programConfigs = [
            'DBM' => ['curriculum_id' => $this->dbmCurriculum->id, 'day_offset' => 1],
            'DIT' => ['curriculum_id' => $this->ditCurriculum->id, 'day_offset' => 2],
            'DTHM' => ['curriculum_id' => $this->dthmCurriculum->id, 'day_offset' => 3],
        ];

        foreach ($programConfigs as $programCode => $cfg) {
            $offerings = TermOffering::query()
                ->with('curriculumEntry.courseSpecification.course')
                ->where('term_id', $this->activeTerm->id)
                ->whereHas('curriculumEntry', fn ($query) => $query
                    ->where('curriculum_version_id', $cfg['curriculum_id'])
                    ->where('year_level', 'First Year'))
                ->orderBy('id')
                ->get();

            $this->qaSectionIdsByProgram[$programCode] = [];
            $this->qaSectionMapByProgram[$programCode] = [];

            foreach ($offerings as $index => $offering) {
                if ($offering->state !== TermOffering::StateScheduled) {
                    $offering->update(['state' => TermOffering::StateScheduled]);
                }

                $courseCode = (string) $offering->curriculumEntry->courseSpecification->course->code;
                $sectionCode = "QA-{$programCode}-1A-{$courseCode}";

                $section = Section::query()
                    ->where('term_offering_id', $offering->id)
                    ->orderBy('id')
                    ->first()
                    ?? Section::query()->firstOrCreate(
                        ['term_offering_id' => $offering->id, 'code' => $sectionCode],
                        [
                            'term_calendar_package_id' => $packageId,
                            'course_specification_id' => $offering->curriculumEntry->course_specification_id,
                            'class_reference' => $sectionCode,
                            'source' => 'qa_showcase',
                            'delivery_mode' => $offering->modality ?? TermOffering::ModalityFaceToFace,
                            'authority_reference' => 'QA-SEC-2026',
                            'capacity' => 60,
                            'state' => Section::StateOpen,
                            'confirmed_by' => $this->registrar->id,
                            'confirmed_at' => now(),
                        ],
                    );

                if ($section->state !== Section::StateOpen || $section->capacity < 60) {
                    $section->update(['state' => Section::StateOpen, 'capacity' => 60]);
                }

                $this->qaSectionIdsByProgram[$programCode][] = $section->id;
                $this->qaSectionMapByProgram[$programCode][$courseCode] = $section->id;

                $hasMeeting = PublishedTimetableMeeting::query()
                    ->where('published_timetable_version_id', $timetable->id)
                    ->where('section_id', $section->id)
                    ->exists();

                if (! $hasMeeting) {
                    // Schedule non-overlapping 1-hour slots per course within each program block (8 AM to 6 PM).
                    $day = $index < 5 ? $cfg['day_offset'] : ($cfg['day_offset'] + 3);
                    if ($day > 6) {
                        $day = 6;
                    }
                    $slotInDay = $index < 5 ? $index : ($index - 5);
                    $startHour = 8 + ($slotInDay * 2);
                    $startsAt = sprintf('%02d:00:00', $startHour);
                    $endsAt = sprintf('%02d:30:00', $startHour + 1);
                    $room = $rooms[$index % max(1, $rooms->count())];
                    $instructor = $facultyPool[$index % max(1, $facultyPool->count())];
                    $modality = $offering->modality ?? TermOffering::ModalityFaceToFace;

                    PublishedTimetableMeeting::query()->create([
                        'published_timetable_version_id' => $timetable->id,
                        'section_id' => $section->id,
                        'scheduling_demand_id' => null,
                        'faculty_user_id' => $instructor->id,
                        'room_id' => $modality === TermOffering::ModalityOnline ? null : $room->id,
                        'meeting_sequence' => 1,
                        'day_of_week' => $day,
                        'starts_at' => $startsAt,
                        'ends_at' => $endsAt,
                        'modality' => $modality,
                        'location_label' => $modality === TermOffering::ModalityOnline ? 'Online' : (string) $room->code,
                    ]);
                }
            }
        }

        $this->ensureSectionMeetingsForQaTimetables();
    }

    private function ensureSectionMeetingsForQaTimetables(): void
    {
        $versions = PublishedTimetableVersion::query()
            ->where('authority_reference', 'QA-TIMETABLE-2026-TERM2')
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->with('meetings.classOffering')
            ->get();

        foreach ($versions as $timetable) {
            foreach ($timetable->meetings as $meeting) {
                $section = $meeting->classOffering;

                if (! $section instanceof Section) {
                    continue;
                }

                $component = CourseComponent::query()
                    ->where('course_specification_id', $section->course_specification_id)
                    ->orderBy('id')
                    ->first();

                if (! $component instanceof CourseComponent) {
                    continue;
                }

                $deliveryGroup = SectionDeliveryGroup::query()
                    ->where('section_id', $section->id)
                    ->orderBy('id')
                    ->first()
                    ?? SectionDeliveryGroup::query()->firstOrCreate(
                        ['section_id' => $section->id, 'name' => 'Default'],
                        [
                            'expected_count' => max(1, (int) $section->capacity),
                            'modality' => $meeting->modality,
                            'state' => SectionDeliveryGroup::StateReady,
                        ],
                    );

                $demand = SchedulingDemand::query()
                    ->where('term_offering_id', $section->term_offering_id)
                    ->where('course_component_id', $component->id)
                    ->orderBy('id')
                    ->first();

                if (! $demand instanceof SchedulingDemand) {
                    $demand = SchedulingDemand::query()->firstOrCreate(
                        ['demand_key' => "qa-showcase-v{$timetable->id}-s{$section->id}-c{$component->id}"],
                        [
                            'term_offering_id' => $section->term_offering_id,
                            'course_component_id' => $component->id,
                            'section_delivery_group_id' => $deliveryGroup->id,
                            'required_duration_minutes' => 90,
                            'meeting_count' => 1,
                            'modality' => $meeting->modality,
                            'validation_state' => SchedulingDemand::ValidationReadyForReview,
                            'generated_by' => $this->registrar->id,
                            'readiness_checked_at' => now(),
                        ],
                    );
                }

                if ($meeting->scheduling_demand_id !== $demand->id) {
                    $meeting->forceFill(['scheduling_demand_id' => $demand->id])->save();
                }

                SectionMeeting::query()->firstOrCreate(
                    [
                        'schedule_run_id' => $timetable->schedule_run_id,
                        'scheduling_demand_id' => $demand->id,
                        'meeting_sequence' => $meeting->meeting_sequence,
                    ],
                    [
                        'published_timetable_version_id' => $timetable->id,
                        'faculty_user_id' => $meeting->faculty_user_id,
                        'room_id' => $meeting->room_id,
                        'day_of_week' => $meeting->day_of_week,
                        'starts_at' => $meeting->starts_at,
                        'ends_at' => $meeting->ends_at,
                        'modality' => $meeting->modality,
                        'state' => SectionMeeting::StateActive,
                        'published_at' => $timetable->published_at ?? now(),
                    ],
                );
            }
        }
    }

    private function ensureFeePlans(): void
    {
        $draftCreator = app(CreateFeePlanDraft::class);
        $publisher = app(PublishFeePlan::class);
        $successorCreator = app(CreateSuccessorFeePlan::class);
        $draftUpdater = app(UpdateFeePlanDraft::class);

        // 1. DIT: v1 Superseded + v2 Published (per_unit tuition PHP 450/unit + fixed Misc/Lab + variable schedule)
        $ditPublished = FeePlan::query()
            ->where('program_id', $this->dit->id)
            ->where('term_id', $this->activeTerm->id)
            ->where('state', FeePlan::StatePublished)
            ->first();

        if (! $ditPublished instanceof FeePlan) {
            $v1 = FeePlan::query()
                ->where('program_id', $this->dit->id)
                ->where('term_id', $this->activeTerm->id)
                ->orderBy('version')
                ->first();

            if (! $v1 instanceof FeePlan) {
                $v1 = $draftCreator->execute(
                    $this->dit,
                    $this->activeTerm,
                    [
                        ['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'tuition', 'calculation_type' => FeePlanCharge::CalculationPerUnit, 'amount' => '420.00'],
                        ['code' => 'MISC', 'label' => 'Miscellaneous & Registration Fee', 'category' => 'misc', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1800.00'],
                        ['code' => 'COMPLAB', 'label' => 'Computer Laboratory Fee', 'category' => 'laboratory', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1200.00'],
                    ],
                    $this->accounting,
                    [
                        ['code' => 'DP', 'label' => 'Enrollment Downpayment', 'purpose' => 'Initial enrollment clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '3500.00', 'due_at' => '2026-01-10 17:00:00', 'required_for_enrollment' => true],
                        ['code' => 'MIDTERM', 'label' => 'Midterm Installment (50%)', 'purpose' => 'Midterm examination clearance', 'allocation_mode' => FeePlanObligation::AllocationPercentage, 'percentage' => '50.00', 'due_at' => '2026-03-15 17:00:00', 'required_for_enrollment' => false],
                        ['code' => 'FINALS', 'label' => 'Final Balance', 'purpose' => 'Final examination and term clearance', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'due_at' => '2026-05-15 17:00:00', 'required_for_enrollment' => false],
                    ],
                );
            }

            if ($v1->state === FeePlan::StateDraft) {
                $v1 = $publisher->execute($v1, $this->accounting, 'AUTH-DIT-FP-2026-V1', CarbonImmutable::parse('2025-12-05'));
            }

            if ($v1->state === FeePlan::StatePublished) {
                $v2 = $successorCreator->execute($v1, $this->accounting);
                $v2 = $draftUpdater->execute(
                    $v2,
                    [
                        ['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'tuition', 'calculation_type' => FeePlanCharge::CalculationPerUnit, 'amount' => '450.00'],
                        ['code' => 'MISC', 'label' => 'Miscellaneous & Student Services Fee', 'category' => 'misc', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '2150.00'],
                        ['code' => 'COMPLAB', 'label' => 'Computer Laboratory & Network Access Fee', 'category' => 'laboratory', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1500.00'],
                    ],
                    [
                        ['code' => 'DP', 'label' => 'Enrollment Downpayment', 'purpose' => 'Initial enrollment clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '4000.00', 'due_at' => '2026-01-12 17:00:00', 'required_for_enrollment' => true],
                        ['code' => 'MIDTERM', 'label' => 'Midterm Installment (50%)', 'purpose' => 'Midterm examination clearance', 'allocation_mode' => FeePlanObligation::AllocationPercentage, 'percentage' => '50.00', 'due_at' => '2026-03-15 17:00:00', 'required_for_enrollment' => false],
                        ['code' => 'FINALS', 'label' => 'Final Balance', 'purpose' => 'Final examination and term clearance', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'due_at' => '2026-05-15 17:00:00', 'required_for_enrollment' => false],
                    ],
                    $this->accounting,
                );
                $publisher->execute($v2, $this->accounting, 'AUTH-DIT-FP-2026-V2', CarbonImmutable::parse('2025-12-12'));
            }
        }

        // 2. DBM: Published Fixed Fee Plan (PHP 12,500.00 total)
        $dbmPublished = FeePlan::query()
            ->where('program_id', $this->dbm->id)
            ->where('term_id', $this->activeTerm->id)
            ->where('state', FeePlan::StatePublished)
            ->first();

        if (! $dbmPublished instanceof FeePlan) {
            $dbmDraft = FeePlan::query()
                ->where('program_id', $this->dbm->id)
                ->where('term_id', $this->activeTerm->id)
                ->where('state', FeePlan::StateDraft)
                ->first();

            if (! $dbmDraft instanceof FeePlan) {
                $dbmDraft = $draftCreator->execute(
                    $this->dbm,
                    $this->activeTerm,
                    [
                        ['code' => 'TUITION', 'label' => 'Standard Business Technology Tuition', 'category' => 'tuition', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '9500.00'],
                        ['code' => 'MISC', 'label' => 'Miscellaneous & Library Fee', 'category' => 'misc', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '2000.00'],
                        ['code' => 'SIMLAB', 'label' => 'Office Productivity & Simulation Lab Fee', 'category' => 'laboratory', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '1000.00'],
                    ],
                    $this->accounting,
                    [
                        ['code' => 'DP', 'label' => 'Enrollment Downpayment', 'purpose' => 'Initial enrollment clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '4500.00', 'due_at' => '2026-01-12 17:00:00', 'required_for_enrollment' => true],
                        ['code' => 'MIDTERM', 'label' => 'Midterm Installment', 'purpose' => 'Midterm examination clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '4000.00', 'due_at' => '2026-03-15 17:00:00', 'required_for_enrollment' => false],
                        ['code' => 'FINALS', 'label' => 'Final Installment', 'purpose' => 'Final examination and term clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '4000.00', 'due_at' => '2026-05-15 17:00:00', 'required_for_enrollment' => false],
                    ],
                );
            }

            $publisher->execute($dbmDraft, $this->accounting, 'AUTH-DBM-FP-2026-V1', CarbonImmutable::parse('2025-12-10'));
        }

        // 3. DTHM: Draft Fee Plan ONLY (never published so DTHM unassessed enrollment shows Open Fee Plans cue)
        $dthmExists = FeePlan::query()
            ->where('program_id', $this->dthm->id)
            ->where('term_id', $this->activeTerm->id)
            ->exists();

        if (! $dthmExists) {
            $draftCreator->execute(
                $this->dthm,
                $this->activeTerm,
                [
                    ['code' => 'TUITION', 'label' => 'Tuition Fee', 'category' => 'tuition', 'calculation_type' => FeePlanCharge::CalculationPerUnit, 'amount' => '450.00'],
                    ['code' => 'MISC', 'label' => 'Miscellaneous & Student Services Fee', 'category' => 'misc', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '2200.00'],
                    ['code' => 'HOSPLAB', 'label' => 'Culinary & Housekeeping Laboratory Fee', 'category' => 'laboratory', 'calculation_type' => FeePlanCharge::CalculationFixed, 'amount' => '2500.00'],
                ],
                $this->accounting,
                [
                    ['code' => 'DP', 'label' => 'Enrollment Downpayment', 'purpose' => 'Initial enrollment clearance', 'allocation_mode' => FeePlanObligation::AllocationFixed, 'amount' => '4500.00', 'due_at' => '2026-01-12 17:00:00', 'required_for_enrollment' => true],
                    ['code' => 'MIDTERM', 'label' => 'Midterm Installment (50%)', 'purpose' => 'Midterm examination clearance', 'allocation_mode' => FeePlanObligation::AllocationPercentage, 'percentage' => '50.00', 'due_at' => '2026-03-15 17:00:00', 'required_for_enrollment' => false],
                    ['code' => 'FINALS', 'label' => 'Final Balance', 'purpose' => 'Final examination and term clearance', 'allocation_mode' => FeePlanObligation::AllocationBalance, 'due_at' => '2026-05-15 17:00:00', 'required_for_enrollment' => false],
                ],
            );
        }
    }

    private function ensureQaAdmissionCycle(): void
    {
        $existing = AdmissionCycle::query()->where('code', self::QaAdmissionCycleCode)->first();
        if ($existing instanceof AdmissionCycle) {
            $this->qaCycle = $existing;

            return;
        }

        $cycle = AdmissionCycle::query()->create([
            'code' => self::QaAdmissionCycleCode,
            'label' => 'Servitech Second Semester Open Admissions Cycle',
            'term_id' => $this->activeTerm->id,
            'state' => AdmissionCycle::StateDraft,
            'opens_at' => now()->subDays(10),
            'closes_at' => now()->addDays(45),
            'correction_closes_at' => now()->addDays(60),
            'requirements_due_at' => now()->addDays(90),
            'payment_due_at' => now()->addDays(105),
            'period_ends_at' => now()->addDays(120),
            'applicant_instructions' => 'Complete the five-step TALA Application and submit clear copies of your preliminary admission documents.',
            'support_contact' => 'Servitech Admissions Desk · 0947 737 9208',
            'privacy_notice_reference' => 'tala-privacy:2026-qa',
            'registrar_owner_id' => $this->registrar->id,
        ]);

        $cycle->programs()->sync([
            $this->dbm->id => ['accepts_first_year' => true, 'accepts_transferee' => true],
            $this->dit->id => ['accepts_first_year' => true, 'accepts_transferee' => true],
            $this->dthm->id => ['accepts_first_year' => true, 'accepts_transferee' => true],
        ]);

        foreach ([AdmissionApplication::PathFirstYear, AdmissionApplication::PathTransferee] as $path) {
            $set = AdmissionRequirementSet::query()->create([
                'admission_cycle_id' => $cycle->id,
                'application_path' => $path,
                'version' => 1,
                'state' => AdmissionRequirementSet::StateDraft,
                'authority_reference' => 'QA-ADM-REQ-2026-'.$path,
                'effective_at' => $cycle->opens_at,
            ]);

            $set->requirements()->createMany([
                [
                    'code' => $path === AdmissionApplication::PathFirstYear ? 'FORM-138' : 'TRANSFER-CRED',
                    'label' => $path === AdmissionApplication::PathFirstYear ? 'Form 138 / Report Card' : 'Transfer Credential / Honorable Dismissal',
                    'authority_reference' => 'QA-ADM-REQ-CORE',
                    'purpose' => 'Verify prior academic eligibility prior to enrollment.',
                    'credential_classification' => $path === AdmissionApplication::PathFirstYear
                        ? AdmissionRequirement::ClassificationCoreFirstYearCompletionCredential
                        : AdmissionRequirement::ClassificationCoreTransferCredential,
                    'requires_preliminary_evidence' => false,
                    'official_submission_method' => AdmissionRequirement::SubmissionInPerson,
                    'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
                    'applicant_instructions' => 'Present the physical official credential at the Registrar window.',
                    'registrar_instructions' => 'Verify original credential before recording enrollment clearance.',
                    'exception_permitted' => false,
                    'display_order' => 10,
                ],
                [
                    'code' => 'PSA-BIRTH',
                    'label' => 'PSA Birth Certificate',
                    'authority_reference' => 'QA-ADM-REQ-PSA',
                    'purpose' => 'Verify applicant legal identity and date of birth.',
                    'credential_classification' => AdmissionRequirement::ClassificationNonCore,
                    'requires_preliminary_evidence' => true,
                    'official_submission_method' => AdmissionRequirement::SubmissionNone,
                    'due_stage' => AdmissionRequirement::DuePreliminaryReview,
                    'applicant_instructions' => 'Upload one clear PDF, JPEG, or PNG copy of your PSA Birth Certificate.',
                    'registrar_instructions' => 'Confirm name and birth date match the submitted application.',
                    'exception_permitted' => false,
                    'display_order' => 20,
                ],
                [
                    'code' => 'ID-PHOTO',
                    'label' => '2x2 ID Photo',
                    'authority_reference' => 'QA-ADM-REQ-PHOTO',
                    'purpose' => 'Applicant identification photo.',
                    'credential_classification' => AdmissionRequirement::ClassificationNonCore,
                    'requires_preliminary_evidence' => true,
                    'official_submission_method' => AdmissionRequirement::SubmissionNone,
                    'due_stage' => AdmissionRequirement::DuePreliminaryReview,
                    'applicant_instructions' => 'Upload a recent 2x2 ID photo against a white background.',
                    'registrar_instructions' => 'Check photo clarity.',
                    'exception_permitted' => false,
                    'display_order' => 30,
                ],
            ]);

            app(PublishAdmissionRequirementSet::class)->execute($set, $this->registrar, 'QA-ADM-REQ-PUBLISH');
        }

        $this->qaCycle = app(PublishAdmissionCycle::class)->execute($cycle, $this->registrar, 'QA-ADM-CYCLE-PUBLISH');
    }

    private function seedAssessmentReviewStates(): void
    {
        // 2.1 Unassessed Standard Enrollment (DIT)
        $stdProfile = $this->ensureStudentAccount(
            'qa-state-std-unassessed@example.test',
            'Mateo',
            'Lorenzo',
            'Villanueva',
            'QA-2026-0001',
            $this->dit,
            $this->ditCurriculum,
        );
        $this->ensurePlacedProposalOnly($stdProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DIT']);

        // 2.2 Unassessed Individually Advised / Irregular Student (DIT)
        $irrProfile = $this->ensureStudentAccount(
            'qa-state-irr-unassessed@example.test',
            'Camille',
            'Joy',
            'Bautista',
            'QA-2026-0002',
            $this->dit,
            $this->ditCurriculum,
            StudentProfile::StandingIrregular,
        );
        $this->ensureFailedPriorCredit($irrProfile, $this->ditCurriculum, 'CC102');
        $this->ensureAdvisingRequiredDecision($irrProfile);
        $irrSections = array_values(array_filter([
            $this->qaSectionMapByProgram['DIT']['GE04'] ?? null,
            $this->qaSectionMapByProgram['DIT']['GE05'] ?? null,
            $this->qaSectionMapByProgram['DIT']['CC102'] ?? null,
            $this->qaSectionMapByProgram['DIT']['PE02'] ?? null,
        ]));
        $this->ensurePlacedProposalOnly($irrProfile, Enrollment::SelectionIndividuallyAdvised, $irrSections);

        // 2.3 Unassessed Enrollment Missing Published Fee Plan (DTHM - only Draft exists)
        $dthmProfile = $this->ensureStudentAccount(
            'qa-state-dthm-unassessed@example.test',
            'Jerome',
            'Marco',
            'Evangelista',
            'QA-2026-0003',
            $this->dthm,
            $this->dthmCurriculum,
        );
        $this->ensurePlacedProposalOnly($dthmProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DTHM']);

        // 2.4 Course Drop — Accounting Review Pending (DBM)
        $dropProfile = $this->ensureStudentAccount(
            'qa-state-course-drop@example.test',
            'Clarissa',
            'Mae',
            'Mercado',
            'QA-2026-0004',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $dropEnrollment = $this->ensureOfficialStandardEnrollment(
            $dropProfile,
            $this->qaSectionIdsByProgram['DBM'],
            '4500.00',
            'cash',
            'CASH-QA-2026-0004',
            'OR-QA-2026-0004',
        );
        if (! CourseDropRecord::query()->where('enrollment_id', $dropEnrollment->id)->exists()) {
            $dropCourse = CourseEnrollment::query()
                ->where('enrollment_id', $dropEnrollment->id)
                ->where('is_current', true)
                ->where('status', CourseEnrollment::StatusActive)
                ->orderByDesc('id')
                ->firstOrFail();

            app(RecordCourseDrop::class)->execute(
                $dropEnrollment->fresh(),
                $dropCourse,
                $this->registrar,
                'Student requested subject drop due to approved afternoon work shift conflict.',
                'DROP-AUTH-QA-2026-0004',
            );
        }
    }

    private function seedReceiptReviewStates(): void
    {
        // 3.1 Student — Pending GCash Receipt (Exact Match: PHP 4,000.00)
        $gcashProfile = $this->ensureStudentAccount(
            'qa-state-proof-gcash@example.test',
            'Paolo',
            'Miguel',
            'Navarro',
            'QA-2026-0005',
            $this->dit,
            $this->ditCurriculum,
        );
        $gcashEnrollment = $this->ensureAssessedConfirmedEnrollment($gcashProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DIT']);
        $gcashAccount = $gcashEnrollment->termAccount()->firstOrFail();
        if (! $gcashAccount->paymentEvidenceVersions()->exists()) {
            $receipt = $this->createPngReceiptFile(
                'qa-gcash-exact.png',
                'GCash Express Send Receipt',
                'To: Servitech Cashier (0917 812 4409)',
                'Amount: PHP 4,000.00',
                'Ref. No.: 9048271635109',
            );
            app(SubmitPaymentEvidence::class)->execute(
                $gcashAccount,
                $gcashProfile->user,
                $receipt,
                '4000.00',
                'gcash_manual',
                now()->subHours(3)->toDateTimeString(),
                '9048271635109',
                null,
                $this->channelSnapshot('e_wallets', 'qa-gcash-cashier'),
            );
        }

        // 3.2 Student — Pending Bank Transfer Receipt (Underpayment / Discrepancy: PHP 3,500.00 vs PHP 4,500.00 due)
        $bankProfile = $this->ensureStudentAccount(
            'qa-state-proof-discrepancy@example.test',
            'Kristel',
            'Anne',
            'Soriano',
            'QA-2026-0006',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $bankEnrollment = $this->ensureAssessedConfirmedEnrollment($bankProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DBM']);
        $bankAccount = $bankEnrollment->termAccount()->firstOrFail();
        if (! $bankAccount->paymentEvidenceVersions()->exists()) {
            $receipt = $this->createPngReceiptFile(
                'qa-bdo-underpayment.png',
                'BDO Unibank InstaPay Receipt',
                'To: Servitech Training Institute (0045-8012-3490)',
                'Amount: PHP 3,500.00 (Downpayment is PHP 4,500.00)',
                'Ref. No.: BDO-IP-20260114-8821',
            );
            app(SubmitPaymentEvidence::class)->execute(
                $bankAccount,
                $bankProfile->user,
                $receipt,
                '3500.00',
                'bank_transfer',
                now()->subHours(5)->toDateTimeString(),
                'BDO-IP-20260114-8821',
                null,
                $this->channelSnapshot('bank_transfer', 'qa-bdo-main'),
            );
        }

        // 3.3 Pre-Student Applicant — Pending Maya Receipt (student_profile_id = null)
        $appMaya = $this->ensureReadyApplicant(
            'qa-state-app-proof-maya@example.test',
            'Danica',
            'Rose',
            'Pangilinan',
            $this->dit,
            AdmissionApplication::PathFirstYear,
            AdmissionApplication::CredentialSeniorHighSchool,
        );
        $appMayaEnrollment = $this->ensureApplicantAssessedConfirmedEnrollment($appMaya, $this->qaSectionIdsByProgram['DIT']);
        $appMayaAccount = $appMayaEnrollment->termAccount()->firstOrFail();
        if (! $appMayaAccount->paymentEvidenceVersions()->exists()) {
            $receipt = $this->createPngReceiptFile(
                'qa-maya-applicant.png',
                'Maya Wallet Transfer Receipt',
                'To: Servitech Cashier (0918 904 5512)',
                'Amount: PHP 4,000.00',
                'Ref. ID: MAYA-20260115-4419',
            );
            app(SubmitPaymentEvidence::class)->execute(
                $appMayaAccount,
                $appMaya->user,
                $receipt,
                '4000.00',
                'e_wallet',
                now()->subHours(2)->toDateTimeString(),
                'MAYA-20260115-4419',
                null,
                $this->channelSnapshot('e_wallets', 'qa-maya-cashier'),
            );
        }
    }

    private function seedWaitingForPaymentStates(): void
    {
        // 4.1 Student — Assessed & Unpaid (DIT)
        $unpaidProfile = $this->ensureStudentAccount(
            'qa-state-wait-unpaid@example.test',
            'Gabriel',
            'Luis',
            'Alcantara',
            'QA-2026-0007',
            $this->dit,
            $this->ditCurriculum,
        );
        $this->ensureAssessedConfirmedEnrollment($unpaidProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DIT']);

        // 4.2 Student — Assessed with Rejected Receipt (Needs correction)
        $rejectedProfile = $this->ensureStudentAccount(
            'qa-state-wait-rejected@example.test',
            'Alyanna',
            'Marie',
            'Magbanua',
            'QA-2026-0008',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $rejectedEnrollment = $this->ensureAssessedConfirmedEnrollment($rejectedProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DBM']);
        $rejectedAccount = $rejectedEnrollment->termAccount()->firstOrFail();
        if (! $rejectedAccount->paymentEvidenceVersions()->exists()) {
            $receipt = $this->createPngReceiptFile(
                'qa-gcash-cropped.png',
                'GCash Transfer (Cropped Reference)',
                'To: Servitech Cashier',
                'Amount: PHP 4,500.00',
                'Ref. No.: 771029... [cropped]',
            );
            $evidence = app(SubmitPaymentEvidence::class)->execute(
                $rejectedAccount,
                $rejectedProfile->user,
                $receipt,
                '4500.00',
                'gcash_manual',
                now()->subDay()->toDateTimeString(),
                '77102944',
                null,
                $this->channelSnapshot('e_wallets', 'qa-gcash-cashier'),
            );
            app(ReviewPaymentEvidence::class)->reject(
                $evidence,
                $this->accounting,
                'Reference number is cut off in the uploaded screenshot. Please upload a clearer copy.',
            );
        }

        // 4.3 Pre-Student Applicant — Assessed & Waiting for Campus Cashier Payment
        $appCashier = $this->ensureReadyApplicant(
            'qa-state-app-wait-cashier@example.test',
            'Mark Lester',
            'Jose',
            'Ramos',
            $this->dbm,
            AdmissionApplication::PathFirstYear,
            AdmissionApplication::CredentialSeniorHighSchool,
        );
        $this->ensureApplicantAssessedConfirmedEnrollment($appCashier, $this->qaSectionIdsByProgram['DBM']);
    }

    private function seedLifecycleChangeReviewStates(): void
    {
        // 5.1 Applied Leave of Absence (LOA) with pending Accounting review
        $loaProfile = $this->ensureStudentAccount(
            'qa-state-lifecycle-loa@example.test',
            'Tricia Mae',
            'Cruz',
            'Pascual',
            'QA-2026-0009',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $loaEnrollment = $this->ensureOfficialStandardEnrollment(
            $loaProfile,
            $this->qaSectionIdsByProgram['DBM'],
            '4500.00',
            'cash',
            'CASH-QA-2026-0009',
            'OR-QA-2026-0009',
        );
        if (! StudentLifecycleChange::query()->where('private_source_reference', 'QA-LIFECYCLE-LOA-0009')->exists()) {
            $returnTermId = Term::query()
                ->where('starts_on', '>', now('Asia/Manila')->toDateString())
                ->orderBy('starts_on')
                ->value('id');

            app(StudentLifecycleService::class)->record([
                'student_profile_id' => $loaProfile->id,
                'term_id' => $this->activeTerm->id,
                'expected_return_term_id' => $returnTermId,
                'type' => StudentLifecycleChange::TypeLeaveOfAbsence,
                'enrollment_id' => $loaEnrollment->id,
                'requested_on' => now('Asia/Manila')->subDays(2)->toDateString(),
                'effective_on' => now('Asia/Manila')->toDateString(),
                'decided_on' => now('Asia/Manila')->toDateString(),
                'authority' => 'REG-LOA-2026-0009',
                'private_source_reference' => 'QA-LIFECYCLE-LOA-0009',
                'reason' => 'Approved one-semester Leave of Absence due to family medical caregiving.',
            ], $this->registrar);
        }

        // 5.2 Applied Withdrawal with pending Accounting review
        $withdrawProfile = $this->ensureStudentAccount(
            'qa-state-lifecycle-withdrawal@example.test',
            'Rafaelito',
            'Dante',
            'Gonzales',
            'QA-2026-0010',
            $this->dit,
            $this->ditCurriculum,
        );
        $withdrawEnrollment = $this->ensureOfficialStandardEnrollment(
            $withdrawProfile,
            $this->qaSectionIdsByProgram['DIT'],
            '4000.00',
            'gcash_manual',
            'GCASH-QA-2026-0010',
            'OR-QA-2026-0010',
        );
        if (! StudentLifecycleChange::query()->where('private_source_reference', 'QA-LIFECYCLE-WITHDRAW-0010')->exists()) {
            app(StudentLifecycleService::class)->record([
                'student_profile_id' => $withdrawProfile->id,
                'term_id' => $this->activeTerm->id,
                'type' => StudentLifecycleChange::TypeWithdrawal,
                'enrollment_id' => $withdrawEnrollment->id,
                'requested_on' => now('Asia/Manila')->subDays(2)->toDateString(),
                'effective_on' => now('Asia/Manila')->toDateString(),
                'decided_on' => now('Asia/Manila')->toDateString(),
                'authority' => 'REG-WDR-2026-0010',
                'private_source_reference' => 'QA-LIFECYCLE-WITHDRAW-0010',
                'reason' => 'Approved full-term withdrawal due to overseas relocation.',
            ], $this->registrar);
        }
    }

    private function seedRichStudentAccountStates(): void
    {
        // 6.1 Official Enrolled — Paid in Full (Verified Payment + Mapped OR)
        $paidFull = $this->ensureStudentAccount(
            'qa-state-paid-full@example.test',
            'Bianca Joy',
            'Reyes',
            'Sarmiento',
            'QA-2026-0011',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $this->ensureOfficialStandardEnrollment(
            $paidFull,
            $this->qaSectionIdsByProgram['DBM'],
            '12500.00',
            'cash',
            'CASH-QA-2026-0011',
            'OR-QA-2026-0011',
        );

        // 6.2 Official Enrolled — Verified Payment Missing Official Receipt (OR)
        $missingOr = $this->ensureStudentAccount(
            'qa-state-missing-or@example.test',
            'Nathaniel',
            'Paulo',
            'Ocampo',
            'QA-2026-0012',
            $this->dit,
            $this->ditCurriculum,
        );
        $missingOrEnrollment = $this->ensureAssessedConfirmedEnrollment($missingOr, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DIT']);
        $missingOrAccount = $missingOrEnrollment->termAccount()->firstOrFail();
        if (! $missingOrAccount->payments()->exists()) {
            $receipt = $this->createPngReceiptFile(
                'qa-gcash-missing-or.png',
                'GCash Verified Payment (Needs OR)',
                'To: Servitech Cashier (0917 812 4409)',
                'Amount: PHP 4,000.00',
                'Ref. No.: 8832194051120',
            );
            $evidence = app(SubmitPaymentEvidence::class)->execute(
                $missingOrAccount,
                $missingOr->user,
                $receipt,
                '4000.00',
                'gcash_manual',
                now()->subHours(6)->toDateTimeString(),
                '8832194051120',
                null,
                $this->channelSnapshot('e_wallets', 'qa-gcash-cashier'),
            );
            app(ReviewPaymentEvidence::class)->verify($evidence, $this->accounting, '4000.00', 'CHK-GCASH-QA-0012');
        }

        // 6.3 Official Enrolled — Approved Coverage (Scholarship / Subsidy) + Mixed Payment
        $coverageProfile = $this->ensureStudentAccount(
            'qa-state-coverage-mixed@example.test',
            'Angela Denise',
            'Santos',
            'Tolentino',
            'QA-2026-0013',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $coverageEnrollment = $this->ensureAssessedConfirmedEnrollment($coverageProfile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DBM']);
        $coverageAccount = $coverageEnrollment->termAccount()->with('assessments.obligations')->firstOrFail();
        $coverageAssessment = $coverageAccount->assessments->where('state', Assessment::StateActive)->sortByDesc('version')->firstOrFail();
        if (! ApprovedCoverage::query()->where('term_account_id', $coverageAccount->id)->exists()) {
            $dpObligation = $coverageAssessment->obligations->sortBy('sequence')->firstOrFail();
            app(RecordApprovedCoverage::class)->execute($coverageAccount, $dpObligation, [
                'category' => ApprovedCoverage::CategoryScholarship,
                'safe_source_description' => 'TESDA TWSP Grant 2026 — Downpayment Voucher',
                'authority_reference' => 'TESDA-TWSP-2026-0013',
                'authority_date' => now('Asia/Manila')->subDays(3)->toDateString(),
                'effective_date' => now('Asia/Manila')->subDays(2)->toDateString(),
                'amount' => '4500.00',
            ], $this->accounting);
        }
        $coverageEnrollment = $coverageEnrollment->fresh();
        if (! $coverageAccount->payments()->exists()) {
            app(PaymentConfirmationService::class)->confirmManualPayment(
                enrollmentId: $coverageEnrollment->id,
                amount: '4000.00',
                channel: 'bank_transfer',
                paymentReference: 'BDO-QA-2026-0013',
                actor: $this->accounting,
                confirmedAt: CarbonImmutable::now()->subHours(4),
                orNumber: 'OR-QA-2026-0013',
                channelSnapshot: $this->channelSnapshot('bank_transfer', 'qa-bdo-main'),
            );
        }

        // 6.4 Official Enrolled — Payment Reversal / Refund Recorded
        $reversalProfile = $this->ensureStudentAccount(
            'qa-state-payment-reversal@example.test',
            'Christian Paul',
            'Ramos',
            'Mendoza',
            'QA-2026-0014',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $reversalEnrollment = $this->ensureOfficialStandardEnrollment(
            $reversalProfile,
            $this->qaSectionIdsByProgram['DBM'],
            '4500.00',
            'bank_transfer',
            'BDO-QA-2026-0014-DP',
            'OR-QA-2026-0014A',
        );
        $reversalAccount = $reversalEnrollment->termAccount()->firstOrFail();
        $secondPayment = Payment::query()->where('provider_reference', 'BDO-QA-2026-0014-MID')->first();
        if (! $secondPayment instanceof Payment) {
            app(PaymentConfirmationService::class)->confirmManualPayment(
                enrollmentId: $reversalEnrollment->id,
                amount: '4000.00',
                channel: 'bank_transfer',
                paymentReference: 'BDO-QA-2026-0014-MID',
                actor: $this->accounting,
                confirmedAt: CarbonImmutable::now()->subDays(2),
                orNumber: 'OR-QA-2026-0014B',
                channelSnapshot: $this->channelSnapshot('bank_transfer', 'qa-bdo-main'),
            );
            $secondPayment = Payment::query()->where('provider_reference', 'BDO-QA-2026-0014-MID')->firstOrFail();
        }
        if (! Payment::query()->where('reverses_payment_id', $secondPayment->id)->exists()) {
            app(ReversePaymentPosting::class)->execute(
                $secondPayment,
                $this->accounting,
                'REV-AUTH-QA-2026-0014',
                'Refunded duplicate midterm bank transfer upon bank reconciliation.',
                'REFUND-QA-2026-0014',
                '4000.00',
                now()->subDay()->toDateTimeString(),
            );
        }

        // 6.5 Official Enrolled — Zero-Due (NoPaymentRequired waiver)
        $zeroProfile = $this->ensureStudentAccount(
            'qa-state-zero-due@example.test',
            'Erica Mae',
            'Cruz',
            'Pangilinan',
            'QA-2026-0015',
            $this->dit,
            $this->ditCurriculum,
        );
        $this->ensureZeroDueOfficialEnrollment($zeroProfile);

        // 6.6 Waiting for Registrar (InProgress with NO proposal/subjects reserved yet)
        $waitingRegProfile = $this->ensureStudentAccount(
            'qa-state-waiting-registrar@example.test',
            'Kevin Andre',
            'Torres',
            'Lim',
            'QA-2026-0016',
            $this->dit,
            $this->ditCurriculum,
        );
        if (! Enrollment::query()->where('student_profile_id', $waitingRegProfile->id)->where('term_id', $this->activeTerm->id)->exists()) {
            Enrollment::query()->create([
                'student_profile_id' => $waitingRegProfile->id,
                'credential_user_id' => $waitingRegProfile->user_id,
                'term_id' => $this->activeTerm->id,
                'case_reference' => 'REG-QA-2026-0016',
                'status' => 'pending',
                'student_type' => 'irregular',
                'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'started_by' => $this->registrar->id,
                'start_method' => Enrollment::StartRegistrarAssisted,
                'started_at' => now()->subDays(1),
                'status_reason' => 'Awaiting Registrar subject advising before Accounting assessment.',
            ]);
        }

        // 6.7 Ended / Cancelled Enrollment (with retained payment history)
        $cancelledProfile = $this->ensureStudentAccount(
            'qa-state-cancelled-history@example.test',
            'Marisol Joy',
            'Navarro',
            'Enriquez',
            'QA-2026-0017',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $this->ensureCancelledEnrollmentWithRetainedPayment($cancelledProfile);
    }

    private function seedTorRestrictionStates(): void
    {
        // 7.1 Student with Active TOR Payment Hold
        $activeHoldProfile = $this->ensureStudentAccount(
            'qa-state-tor-active-hold@example.test',
            'Bryan Carlo',
            'Alvarez',
            'Vergara',
            'QA-2026-0018',
            $this->dbm,
            $this->dbmCurriculum,
        );
        app(RecordTranscriptRequest::class)->execute(
            $activeHoldProfile,
            $this->registrar,
            'TOR-QA-2026-0018',
            now('Asia/Manila')->subDays(5)->toDateString(),
        );
        app(OfficialOutputRestrictionService::class)->record(
            $activeHoldProfile,
            $this->accounting,
            'Unsettled simulation laboratory breakage and library balance of PHP 1,250.00.',
            'ACCT-HOLD-QA-2026-018',
        );

        // 7.2 Student with Lifted/Resolved TOR Payment Hold
        $liftedHoldProfile = $this->ensureStudentAccount(
            'qa-state-tor-lifted-hold@example.test',
            'Vanessa Anne',
            'Mendoza',
            'Castillo',
            'QA-2026-0019',
            $this->dit,
            $this->ditCurriculum,
        );
        app(RecordTranscriptRequest::class)->execute(
            $liftedHoldProfile,
            $this->registrar,
            'TOR-QA-2026-0019',
            now('Asia/Manila')->subDays(8)->toDateString(),
        );
        $existingLifted = OfficialOutputRestriction::query()
            ->where('student_profile_id', $liftedHoldProfile->id)
            ->where('source_reference', 'ACCT-HOLD-QA-2026-019')
            ->first();
        if (! $existingLifted instanceof OfficialOutputRestriction) {
            $restriction = app(OfficialOutputRestrictionService::class)->record(
                $liftedHoldProfile,
                $this->accounting,
                'Prior semester computer lab clearance pending settlement.',
                'ACCT-HOLD-QA-2026-019',
            );
            app(OfficialOutputRestrictionService::class)->resolve(
                $restriction,
                $this->accounting,
                'Balance settled in full at Campus Cashier under OR-QA-2026-0019.',
            );
        }

        // 7.3 Student with Open TOR Request & No Payment Hold
        $noHoldProfile = $this->ensureStudentAccount(
            'qa-state-tor-no-hold@example.test',
            'Carlo Miguel',
            'Reyes',
            'Aquino',
            'QA-2026-0020',
            $this->dthm,
            $this->dthmCurriculum,
        );
        app(RecordTranscriptRequest::class)->execute(
            $noHoldProfile,
            $this->registrar,
            'TOR-QA-2026-0020',
            now('Asia/Manila')->subDays(3)->toDateString(),
        );
    }

    private function seedConnectedLearnerAndAdminStates(): void
    {
        // 8.1 Transferee / Credited Student (with PriorAcademicCredit records + remaining DIT load)
        $transfereeProfile = $this->ensureStudentAccount(
            'qa-state-transferee@example.test',
            'Samantha Nicole',
            'Diaz',
            'Velasco',
            'QA-2026-0021',
            $this->dit,
            $this->ditCurriculum,
        );
        $creditedSpecs = CurriculumEntry::query()
            ->with('courseSpecification.course')
            ->where('curriculum_version_id', $this->ditCurriculum->id)
            ->where('year_level', 'First Year')
            ->where('term_type', Term::TypeSecondSemester)
            ->whereHas('courseSpecification.course', fn ($q) => $q->whereIn('code', ['GE04', 'GE05', 'GE06']))
            ->get();

        if ($creditedSpecs->isNotEmpty()) {
            app(RecordPriorAcademicCredits::class)->appendCredits(
                $transfereeProfile,
                $creditedSpecs->map(fn (CurriculumEntry $entry): array => [
                    'course_specification_id' => $entry->course_specification_id,
                    'curriculum_entry_id' => $entry->id,
                    'academic_year_label' => 'AY 2024-2025',
                    'term_label' => 'First Semester',
                    'year_level' => 1,
                    'final_grade' => 'TC',
                    'result_status' => PriorAcademicCredit::ResultCredited,
                    'source_school' => 'Laguna State Polytechnic University',
                    'is_external_transfer' => true,
                ])->values()->all(),
                $this->registrar,
            );
        }
        $transfereeSections = array_values(array_filter([
            $this->qaSectionMapByProgram['DIT']['CC102'] ?? null,
            $this->qaSectionMapByProgram['DIT']['PHY101'] ?? null,
            $this->qaSectionMapByProgram['DIT']['CC103'] ?? null,
            $this->qaSectionMapByProgram['DIT']['NSTP02'] ?? null,
            $this->qaSectionMapByProgram['DIT']['PE02'] ?? null,
        ]));
        $this->ensureOfficialIndividualEnrollment(
            $transfereeProfile,
            $transfereeSections,
            Assessment::CategoryIndividuallyAdvised,
            'AUTH-TRANSFER-QA-2026-0021',
            '6300.00',
            '2300.00',
            'CASH-QA-2026-0021',
            'OR-QA-2026-0021',
        );

        // 8.2 Student with an Open INC Grade (Term 1 closed grade roster posted with INC)
        $incProfile = $this->ensureStudentAccount(
            'qa-state-open-inc@example.test',
            'Daniela Rose',
            'Villanueva',
            'Mercado',
            'QA-2026-0022',
            $this->dbm,
            $this->dbmCurriculum,
        );
        $this->ensureOpenIncGrade($incProfile);

        // 8.3 Graduated / Alumni Student (LifecycleCompleted, DegreeConferral, historical cleared finance, issued TOR)
        $alumniProfile = $this->ensureStudentAccount(
            'qa-state-alumni@example.test',
            'Lorenzo Miguel',
            'Castro',
            'Abad',
            'QA-2025-0023',
            $this->dbm,
            $this->dbmCurriculum,
            StudentProfile::StandingRegular,
            StudentProfile::LifecycleCompleted,
        );
        $this->ensureGraduatedAlumniHistory($alumniProfile);

        // 8.4 Applicants in Draft, Submitted, Correction Requested (ActionNeeded), and Admitted & Cleared states
        $this->ensureDraftApplicant(
            'qa-state-app-draft@example.test',
            'Patricia Anne',
            'Santos',
            'Villareal',
            $this->dit,
        );
        $this->ensureSubmittedApplicant(
            'qa-state-app-submitted@example.test',
            'Miguel Angelo',
            'Torres',
            'Flores',
            $this->dbm,
        );
        $this->ensureCorrectionRequestedApplicant(
            'qa-state-app-correction@example.test',
            'Katrina Louise',
            'Navarro',
            'Ramos',
            $this->dthm,
        );
        $this->ensureReadyApplicant(
            'qa-state-app-admitted-cleared@example.test',
            'Jose Gabriel',
            'Aquino',
            'Dizon',
            $this->dit,
            AdmissionApplication::PathFirstYear,
            AdmissionApplication::CredentialSeniorHighSchool,
        );

        // 8.5 System Admin attention state: Pending staff invitation
        $invitedStaff = $this->ensureUser(
            'qa-state-staff-invited@example.test',
            'Rowena',
            'Santos',
            'Cruz',
            User::StaffRoleAccounting,
            User::StatusInvitationPending,
            verified: false,
        );
        if (! StaffInvitation::query()->where('user_id', $invitedStaff->id)->whereNull('accepted_at')->exists()) {
            StaffInvitation::query()->create([
                'user_id' => $invitedStaff->id,
                'invited_by' => $this->systemAdmin->id,
                'email' => $invitedStaff->email,
                'staff_roles' => [User::StaffRoleAccounting],
                'token_digest' => hash('sha256', 'qa-staff-invite-'.$invitedStaff->email),
                'reason' => 'Onboarding new Accounting Clerk for Second Semester collections.',
                'authority' => 'HR-APPT-2026-041',
                'evidence_reference' => 'MEMO-FIN-2026-012',
                'expires_at' => now()->addDays(7),
                'sent_at' => now()->subDay(),
            ]);
        }
    }

    private function ensureUser(
        string $email,
        string $firstName,
        ?string $middleName,
        string $lastName,
        string $role,
        string $status = User::StatusActive,
        bool $verified = true,
    ): User {
        $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));
        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User) {
            $user = User::query()->create([
                'name' => $fullName,
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'username' => Str::slug(Str::before($email, '@')),
                'email' => $email,
                'password' => Hash::make('password'),
                'status' => $status,
                'email_verified_at' => $verified ? now() : null,
            ]);
        } else {
            $user->forceFill([
                'name' => $fullName,
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'status' => $status,
                'email_verified_at' => $verified ? ($user->email_verified_at ?? now()) : null,
            ])->save();
        }

        if (! $user->hasRole($role)) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function ensureStudentAccount(
        string $email,
        string $firstName,
        ?string $middleName,
        string $lastName,
        string $studentNumber,
        Program $program,
        CurriculumVersion $curriculum,
        string $standing = StudentProfile::StandingRegular,
        string $lifecycleStatus = StudentProfile::LifecycleActive,
    ): StudentProfile {
        $user = $this->ensureUser($email, $firstName, $middleName, $lastName, 'student');
        $entryTerm = $this->priorClosedTerm ?? $this->activeTerm;

        $profile = StudentProfile::query()->where('student_number', $studentNumber)->first();
        if (! $profile instanceof StudentProfile) {
            $profile = StudentProfile::query()->create([
                'user_id' => $user->id,
                'student_number' => $studentNumber,
                'entry_term_id' => $entryTerm->id,
                'entry_academic_year_id' => $entryTerm->academic_year_id,
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'birth_date' => '2005-05-15',
                'program_id' => $program->id,
                'curriculum_version_id' => $curriculum->id,
                'lifecycle_status' => $lifecycleStatus,
                'academic_standing' => $standing,
                'email' => $email,
                'phone' => '09171234000',
                'address' => 'San Pedro, Laguna',
                'emergency_contact_name' => 'Elena '.$lastName,
                'emergency_contact_phone' => '09181234000',
            ]);
        }

        return $profile->load('user');
    }

    /** @param list<int> $sectionIds */
    private function ensurePlacedProposalOnly(StudentProfile $profile, string $selectionBasis, array $sectionIds): Enrollment
    {
        $existing = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->current_proposal_version_id !== null) {
            return $existing;
        }

        $enrollment = $existing instanceof Enrollment
            ? $existing->fresh()
            : Enrollment::query()->create([
                'student_profile_id' => $profile->id,
                'credential_user_id' => $profile->user_id,
                'term_id' => $this->activeTerm->id,
                'case_reference' => 'REG-'.$profile->student_number,
                'status' => 'pending',
                'student_type' => $selectionBasis === Enrollment::SelectionIndividuallyAdvised ? 'irregular' : 'regular',
                'selection_basis' => $selectionBasis,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'started_by' => $this->registrar->id,
                'start_method' => Enrollment::StartRegistrarAssisted,
                'started_at' => now()->subDays(2),
                'status_reason' => 'Reserved class offerings ready for Accounting assessment.',
                'lock_version' => 1,
            ])->fresh();

        $proposal = app(PrepareRegistrationProposal::class)->execute($enrollment, $this->registrar, $sectionIds, (int) $enrollment->lock_version);
        app(PlaceRegistrationProposal::class)->execute($proposal, $this->registrar);

        return $enrollment->fresh();
    }

    /** @param list<int> $sectionIds */
    private function ensureAssessedConfirmedEnrollment(StudentProfile $profile, string $selectionBasis, array $sectionIds): Enrollment
    {
        $existing = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->termAccount()->exists()) {
            return $existing->fresh();
        }

        $enrollment = $this->ensurePlacedProposalOnly($profile, $selectionBasis, $sectionIds);

        if (! $enrollment->termAccount()->exists()) {
            app(CreateAssessmentFromPublishedFeePlan::class)->execute($enrollment->fresh(), $this->accounting);
        }

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        $proposal = $enrollment->currentProposalVersion;
        if ($proposal instanceof RegistrationProposalVersion && $proposal->state !== RegistrationProposalVersion::StateConfirmed) {
            app(IssueRegistrationProposal::class)->execute($proposal, $this->registrar);
            $proposal = $proposal->fresh();
            if ($proposal->state !== RegistrationProposalVersion::StateConfirmed) {
                app(ConfirmRegistrationProposal::class)->execute($proposal, $profile->user, $this->registrar, 'REG-ASSISTED-QA');
            }
        }

        return $enrollment->fresh();
    }

    /** @param list<int> $sectionIds */
    private function ensureOfficialStandardEnrollment(
        StudentProfile $profile,
        array $sectionIds,
        string $amount,
        string $channel,
        string $paymentReference,
        string $orNumber,
    ): Enrollment {
        $enrollment = $this->ensureAssessedConfirmedEnrollment($profile, Enrollment::SelectionStandardCurriculum, $sectionIds);

        if ($enrollment->canonical_outcome !== Enrollment::OutcomeOfficiallyEnrolled) {
            if (! Payment::query()->where('provider_reference', $paymentReference)->exists()) {
                app(PaymentConfirmationService::class)->confirmManualPayment(
                    enrollmentId: $enrollment->id,
                    amount: $amount,
                    channel: $channel,
                    paymentReference: $paymentReference,
                    actor: $this->accounting,
                    confirmedAt: CarbonImmutable::now()->subDays(3),
                    orNumber: $orNumber,
                    channelSnapshot: $channel === 'cash' ? null : $this->channelSnapshot($channel === 'bank_transfer' ? 'bank_transfer' : 'e_wallets', $channel === 'bank_transfer' ? 'qa-bdo-main' : 'qa-gcash-cashier'),
                );
            }

            $enrollment = $enrollment->fresh();
            if ($enrollment->canonical_outcome !== Enrollment::OutcomeOfficiallyEnrolled) {
                app(FinalizeOfficialEnrollment::class)->execute($enrollment, $this->registrar, 'QA showcase official enrollment.');
            }
        }

        return $enrollment->fresh();
    }

    /** @param list<int> $sectionIds */
    private function ensureOfficialIndividualEnrollment(
        StudentProfile $profile,
        array $sectionIds,
        string $category,
        string $authorityReference,
        string $totalAmount,
        string $downpaymentAmount,
        string $paymentReference,
        string $orNumber,
    ): Enrollment {
        $existing = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled) {
            return $existing;
        }

        $enrollment = $this->ensurePlacedProposalOnly($profile, Enrollment::SelectionIndividuallyAdvised, $sectionIds);

        if (! $enrollment->termAccount()->exists()) {
            $balance = number_format((float) $totalAmount - (float) $downpaymentAmount, 2, '.', '');
            app(RecordAuthorizedIndividualAssessment::class)->execute(
                $enrollment->fresh(),
                $this->accounting,
                $category,
                $authorityReference,
                CarbonImmutable::now()->subDays(4),
                [
                    ['code' => 'TUITION-IND', 'label' => 'Assessed Subject Load Tuition', 'amount' => number_format((float) $totalAmount - 1800, 2, '.', '')],
                    ['code' => 'MISC-IND', 'label' => 'Miscellaneous & Registration Fee', 'amount' => '1800.00'],
                ],
                [
                    ['code' => 'DP', 'label' => 'Enrollment Downpayment', 'purpose' => 'Initial enrollment clearance', 'amount' => $downpaymentAmount, 'due_at' => '2026-01-12 17:00:00', 'required_for_enrollment' => true],
                    ['code' => 'FINALS', 'label' => 'Final Balance', 'purpose' => 'Term clearance', 'amount' => $balance, 'due_at' => '2026-05-15 17:00:00', 'required_for_enrollment' => false],
                ],
            );
        }

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        $proposal = $enrollment->currentProposalVersion;
        if ($proposal instanceof RegistrationProposalVersion && $proposal->state !== RegistrationProposalVersion::StateConfirmed) {
            app(IssueRegistrationProposal::class)->execute($proposal, $this->registrar);
            $proposal = $proposal->fresh();
            if ($proposal->state !== RegistrationProposalVersion::StateConfirmed) {
                app(ConfirmRegistrationProposal::class)->execute($proposal, $profile->user, $this->registrar, 'REG-IND-CONFIRM');
            }
        }

        if (! Payment::query()->where('provider_reference', $paymentReference)->exists()) {
            app(PaymentConfirmationService::class)->confirmManualPayment(
                enrollmentId: $enrollment->id,
                amount: $downpaymentAmount,
                channel: 'cash',
                paymentReference: $paymentReference,
                actor: $this->accounting,
                confirmedAt: CarbonImmutable::now()->subDays(2),
                orNumber: $orNumber,
            );
        }

        return $enrollment->fresh();
    }

    private function ensureZeroDueOfficialEnrollment(StudentProfile $profile): Enrollment
    {
        $existing = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled) {
            return $existing;
        }

        $sections = array_values(array_slice($this->qaSectionIdsByProgram['DIT'], 0, 5));
        $enrollment = $this->ensurePlacedProposalOnly($profile, Enrollment::SelectionIndividuallyAdvised, $sections);

        if (! $enrollment->termAccount()->exists()) {
            app(RecordAuthorizedIndividualAssessment::class)->execute(
                $enrollment->fresh(),
                $this->accounting,
                Assessment::CategoryIndividuallyAdvised,
                'AUTH-QA-SCHOLAR-FULL-0015',
                CarbonImmutable::now()->subDays(3),
                [
                    ['code' => 'FULL-SCHOLAR-WAIVER', 'label' => '100% Institutional Merit Scholarship Waiver', 'amount' => '0.00'],
                ],
                [
                    ['code' => 'DP', 'label' => 'Enrollment Clearance (Full Scholarship)', 'purpose' => 'Zero-due enrollment clearance', 'amount' => '0.00', 'due_at' => '2026-01-12 17:00:00', 'required_for_enrollment' => true],
                ],
                noPaymentRequiredAuthorityReference: 'BOARD-RES-2026-FULL-SCHOLAR-015',
            );
        }

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        $proposal = $enrollment->currentProposalVersion;
        if ($proposal instanceof RegistrationProposalVersion && $proposal->state !== RegistrationProposalVersion::StateConfirmed) {
            app(IssueRegistrationProposal::class)->execute($proposal, $this->registrar);
            $proposal = $proposal->fresh();
            if ($proposal->state !== RegistrationProposalVersion::StateConfirmed) {
                app(ConfirmRegistrationProposal::class)->execute($proposal, $profile->user, $this->registrar, 'REG-SCHOLAR-WAIVER');
            }
        }

        $enrollment = $enrollment->fresh();
        if ($enrollment->canonical_outcome !== Enrollment::OutcomeOfficiallyEnrolled) {
            app(FinalizeOfficialEnrollment::class)->execute($enrollment, $this->registrar, 'Zero-due full scholar enrollment finalized.');
        }

        return $enrollment->fresh();
    }

    private function ensureCancelledEnrollmentWithRetainedPayment(StudentProfile $profile): Enrollment
    {
        $existing = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->canonical_outcome === Enrollment::OutcomeCancelled) {
            return $existing;
        }

        $enrollment = $this->ensureAssessedConfirmedEnrollment($profile, Enrollment::SelectionStandardCurriculum, $this->qaSectionIdsByProgram['DBM']);
        $account = $enrollment->termAccount()->firstOrFail();

        if (! $account->payments()->exists()) {
            app(PaymentConfirmationService::class)->confirmManualPayment(
                enrollmentId: $enrollment->id,
                amount: '4500.00',
                channel: 'cash',
                paymentReference: 'CASH-QA-2026-0017',
                actor: $this->accounting,
                confirmedAt: CarbonImmutable::now()->subDays(4),
                orNumber: 'OR-QA-2026-0017',
            );
        }

        $enrollment = $enrollment->fresh();
        if ($enrollment->canonical_outcome !== Enrollment::OutcomeCancelled) {
            EnrollmentSeatReservation::query()
                ->where('enrollment_id', $enrollment->id)
                ->whereIn('status', EnrollmentSeatReservation::capacityHoldingStatuses())
                ->update(['status' => EnrollmentSeatReservation::StatusReleased, 'released_at' => now()]);

            $enrollment->update([
                'status' => 'cancelled',
                'canonical_outcome' => Enrollment::OutcomeCancelled,
                'cancelled_at' => now()->subDays(2),
                'status_reason' => 'Enrollment cancelled at student request; verified payment receipt history retained for refund processing.',
                'lock_version' => $enrollment->lock_version + 1,
            ]);

            RegistrationCaseEvent::query()->create([
                'enrollment_id' => $enrollment->id,
                'sequence' => ((int) $enrollment->registrationEvents()->max('sequence')) + 1,
                'event_type' => 'EnrollmentCancelled',
                'from_outcome' => Enrollment::OutcomeInProgress,
                'to_outcome' => Enrollment::OutcomeCancelled,
                'reason' => 'Cancelled prior to finalization; payment history retained.',
                'actor_id' => $this->registrar->id,
                'recorded_at' => now()->subDays(2),
            ]);
        }

        return $enrollment->fresh();
    }

    private function ensureReadyApplicant(
        string $email,
        string $firstName,
        ?string $middleName,
        string $lastName,
        Program $program,
        string $path,
        string $credentialBasis,
    ): AdmissionApplication {
        $user = $this->ensureUser($email, $firstName, $middleName, $lastName, 'applicant');
        $application = AdmissionApplication::query()
            ->where('admission_cycle_id', $this->qaCycle->id)
            ->where('user_id', $user->id)
            ->first()
            ?? $this->saveApplicationBase($user, $program, $path, $credentialBasis, $firstName, $middleName, $lastName);

        if ($application->application_state === AdmissionApplication::StateDraft) {
            $application = $this->uploadPreliminaryEvidenceAndSubmit($application, $user);
        }

        $application = $application->fresh();
        if (! $application->reviewHasStarted()) {
            app(AdmissionReviewGuard::class)->start($application, $this->registrar, $application->current_submission_version_id);
        }

        foreach ($application->evidenceVersions()->whereDoesntHave('preliminaryReviews')->get() as $file) {
            app(ReviewPreliminaryEvidence::class)->execute($file, $this->registrar, PreliminaryEvidenceReview::ResultAccepted, 'Preliminary admission copy accepted.');
        }

        $application = $application->fresh();
        if ($application->application_state !== AdmissionApplication::StateAdmitted) {
            app(RecordAdmissionDecision::class)->execute(
                $application,
                $this->registrar,
                AdmissionDecision::DecisionAdmitted,
                'Applicant meets admission requirements for Second Semester.',
                'ADM-DEC-QA-'.$application->id,
                'Admitted. Proceed to Registrar enrollment clearance.',
            );
        }

        $application = $application->fresh();
        if (! $application->enrollmentClearances()->whereDoesntHave('successor')->where('result', 'Cleared')->exists()) {
            app(RecordRegistrarEnrollmentClearance::class)->execute(
                $application,
                $this->registrar,
                'Cleared',
                true,
                authorityReference: 'ADM-CLR-QA-'.$application->id,
                expectedDecisionId: $application->decisions()->whereDoesntHave('successor')->sole()->id,
                expectedSubmissionVersionId: $application->current_submission_version_id,
            );
        }

        return $application->fresh();
    }

    private function ensureDraftApplicant(string $email, string $firstName, ?string $middleName, string $lastName, Program $program): AdmissionApplication
    {
        $user = $this->ensureUser($email, $firstName, $middleName, $lastName, 'applicant');
        $existing = AdmissionApplication::query()->where('admission_cycle_id', $this->qaCycle->id)->where('user_id', $user->id)->first();
        if ($existing instanceof AdmissionApplication) {
            return $existing;
        }

        return $this->saveApplicationBase($user, $program, AdmissionApplication::PathFirstYear, AdmissionApplication::CredentialSeniorHighSchool, $firstName, $middleName, $lastName);
    }

    private function ensureSubmittedApplicant(string $email, string $firstName, ?string $middleName, string $lastName, Program $program): AdmissionApplication
    {
        $user = $this->ensureUser($email, $firstName, $middleName, $lastName, 'applicant');
        $existing = AdmissionApplication::query()->where('admission_cycle_id', $this->qaCycle->id)->where('user_id', $user->id)->first();
        if ($existing instanceof AdmissionApplication) {
            return $existing;
        }

        $application = $this->saveApplicationBase($user, $program, AdmissionApplication::PathFirstYear, AdmissionApplication::CredentialSeniorHighSchool, $firstName, $middleName, $lastName);

        return $this->uploadPreliminaryEvidenceAndSubmit($application, $user);
    }

    private function ensureCorrectionRequestedApplicant(string $email, string $firstName, ?string $middleName, string $lastName, Program $program): AdmissionApplication
    {
        $user = $this->ensureUser($email, $firstName, $middleName, $lastName, 'applicant');
        $existing = AdmissionApplication::query()->where('admission_cycle_id', $this->qaCycle->id)->where('user_id', $user->id)->first();
        if ($existing instanceof AdmissionApplication) {
            return $existing;
        }

        $application = $this->saveApplicationBase($user, $program, AdmissionApplication::PathFirstYear, AdmissionApplication::CredentialSeniorHighSchool, $firstName, $middleName, $lastName);
        $application = $this->uploadPreliminaryEvidenceAndSubmit($application, $user);

        app(AdmissionReviewGuard::class)->start($application, $this->registrar, $application->current_submission_version_id);
        $requirement = $this->qaCycle->requirementSets()
            ->where('application_path', AdmissionApplication::PathFirstYear)
            ->sole()
            ->requirements()
            ->where('code', 'PSA-BIRTH')
            ->firstOrFail();

        $psaEvidence = $application->evidenceVersions()->where('admission_requirement_id', $requirement->id)->first();
        if ($psaEvidence !== null) {
            app(ReviewPreliminaryEvidence::class)->execute($psaEvidence, $this->registrar, PreliminaryEvidenceReview::ResultActionNeeded, 'Uploaded birth certificate scan is blurry.', expectedSubmissionVersionId: $application->current_submission_version_id);
        }

        app(RequestAdmissionCorrection::class)->execute(
            $application->fresh(),
            $this->registrar,
            [['type' => ApplicationCorrectionItem::ScopeEvidence, 'key' => $requirement->code, 'admission_requirement_id' => $requirement->id]],
            'Please upload a clearer scan of your PSA Birth Certificate showing the registry number.',
            'Applicant',
            now()->addDays(14),
        );

        return $application->fresh();
    }

    private function saveApplicationBase(
        User $user,
        Program $program,
        string $path,
        string $credentialBasis,
        string $firstName,
        ?string $middleName,
        string $lastName,
    ): AdmissionApplication {
        return app(SaveAdmissionApplication::class)->execute($user, $this->qaCycle, [
            'program_id' => $program->id,
            'application_path' => $path,
            'credential_basis' => $credentialBasis,
            'first_name' => $firstName,
            'middle_name' => $middleName,
            'last_name' => $lastName,
            'birth_date' => '2006-04-12',
            'citizenship_country_code' => 'PH',
            'phone' => '091755501'.str_pad((string) ($user->id % 100), 2, '0', STR_PAD_LEFT),
            'current_city_municipality' => 'San Pedro',
            'current_province' => 'Laguna',
            'prior_school_name' => 'San Pedro National High School',
            'prior_school_country_code' => 'PH',
            'prior_school_completion_year' => now()->year - 1,
            'privacy_acknowledged' => true,
            'accuracy_declared' => true,
            'lrn_availability' => 'Provided',
            'lrn' => sprintf('%012d', 100000000000 + $user->id),
        ]);
    }

    private function uploadPreliminaryEvidenceAndSubmit(AdmissionApplication $application, User $user): AdmissionApplication
    {
        $requirements = $this->qaCycle->requirementSets()
            ->where('application_path', $application->application_path)
            ->sole()
            ->requirements()
            ->where('requires_preliminary_evidence', true)
            ->get();

        foreach ($requirements as $requirement) {
            if ($application->evidenceVersions()->where('admission_requirement_id', $requirement->id)->exists()) {
                continue;
            }
            $file = $this->createPngReceiptFile(
                'adm-'.$application->id.'-'.strtolower($requirement->code).'.png',
                'Servitech Admission Document',
                'Requirement: '.$requirement->label,
                'Applicant: '.$user->name,
                'Submitted: '.now()->format('M j, Y'),
            );
            app(AdmissionEvidenceService::class)->store($application, $requirement, $user, $file);
        }

        return app(SubmitAdmissionApplication::class)->execute($application->fresh(), $user);
    }

    /** @param list<int> $sectionIds */
    private function ensureApplicantAssessedConfirmedEnrollment(AdmissionApplication $application, array $sectionIds): Enrollment
    {
        $existing = Enrollment::query()
            ->where('admission_application_id', $application->id)
            ->where('term_id', $this->activeTerm->id)
            ->first();

        if ($existing instanceof Enrollment && $existing->termAccount()->exists()) {
            return $existing->fresh();
        }

        $enrollment = $existing instanceof Enrollment
            ? $existing
            : app(StartRegistrationCase::class)->forReadyApplicant($application, $this->activeTerm, $this->registrar, 'RegistrarAssisted', 'REG-APP-START-'.$application->id);

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        if ($enrollment->currentProposalVersion === null) {
            $proposal = app(PrepareRegistrationProposal::class)->execute($enrollment, $this->registrar, $sectionIds, (int) ($enrollment->lock_version ?? 1));
            app(PlaceRegistrationProposal::class)->execute($proposal, $this->registrar);
        }

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        if (! $enrollment->termAccount()->exists()) {
            app(CreateAssessmentFromPublishedFeePlan::class)->execute($enrollment, $this->accounting);
        }

        $enrollment = $enrollment->fresh(['currentProposalVersion']);
        $proposal = $enrollment->currentProposalVersion;
        if ($proposal instanceof RegistrationProposalVersion && $proposal->state !== RegistrationProposalVersion::StateConfirmed) {
            app(IssueRegistrationProposal::class)->execute($proposal, $this->registrar);
            $proposal = $proposal->fresh();
            if ($proposal->state !== RegistrationProposalVersion::StateConfirmed) {
                app(ConfirmRegistrationProposal::class)->execute($proposal, $application->user, $this->registrar, 'REG-APP-CONFIRM-'.$application->id);
            }
        }

        return $enrollment->fresh();
    }

    private function ensureFailedPriorCredit(StudentProfile $profile, CurriculumVersion $curriculum, string $courseCode): void
    {
        if (PriorAcademicCredit::query()->where('student_profile_id', $profile->id)->exists()) {
            return;
        }

        $entry = CurriculumEntry::query()
            ->with('courseSpecification.course')
            ->where('curriculum_version_id', $curriculum->id)
            ->whereHas('courseSpecification.course', fn ($q) => $q->where('code', $courseCode))
            ->first();

        if (! $entry instanceof CurriculumEntry) {
            return;
        }

        app(RecordPriorAcademicCredits::class)->appendCredits($profile, [[
            'course_specification_id' => $entry->course_specification_id,
            'curriculum_entry_id' => $entry->id,
            'term_id' => $this->priorClosedTerm?->id,
            'academic_year_label' => 'AY 2025-2026',
            'term_label' => 'First Semester',
            'year_level' => 1,
            'final_grade' => '5.00',
            'result_status' => PriorAcademicCredit::ResultFailed,
            'is_external_transfer' => false,
        ]], $this->registrar);
    }

    private function ensureAdvisingRequiredDecision(StudentProfile $profile): void
    {
        if (AcademicDecision::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $this->activeTerm->id)
            ->where('state', AcademicDecision::StateActive)
            ->exists()) {
            return;
        }

        app(RecordAcademicDecision::class)->execute(
            $profile,
            $this->activeTerm,
            AcademicDecision::EffectAdvisingRequired,
            'ACAD-ADV-QA-2026-0002',
            now('Asia/Manila')->subDays(3),
            'Prior semester failed subject requires Registrar advising and reduced unit load.',
            now('Asia/Manila')->subDays(3),
            null,
            $this->registrar,
            StudentProfile::StandingIrregular,
        );
    }

    private function ensureOpenIncGrade(StudentProfile $profile): void
    {
        $term = $this->priorClosedTerm;
        if (! $term instanceof Term) {
            return;
        }

        if (Enrollment::query()->where('student_profile_id', $profile->id)->where('term_id', $term->id)->exists()) {
            return;
        }

        $entry = CurriculumEntry::query()
            ->with('courseSpecification.course')
            ->where('curriculum_version_id', $this->dbmCurriculum->id)
            ->where('year_level', 'First Year')
            ->orderBy('sequence')
            ->firstOrFail();

        $offering = TermOffering::query()->firstOrCreate(
            ['term_id' => $term->id, 'curriculum_entry_id' => $entry->id, 'delivery_variant' => TermOffering::ArrangementNormalClass],
            ['category' => TermOffering::CategoryRegular, 'modality' => TermOffering::ModalityFaceToFace, 'expected_count' => 10, 'state' => TermOffering::StateScheduled],
        );

        $section = Section::query()->firstOrCreate(
            ['term_offering_id' => $offering->id, 'code' => 'QA-DBM-T1-INC'],
            ['course_specification_id' => $entry->course_specification_id, 'class_reference' => 'QA-DBM-T1-INC', 'capacity' => 40, 'state' => Section::StateOpen],
        );

        $sectionCohort = TermCohort::query()
            ->where('term_id', $term->id)
            ->where('program_id', $profile->program_id)
            ->where('state', 'Confirmed')
            ->orderBy('reference')
            ->first();

        $enrollment = Enrollment::query()->create([
            'student_profile_id' => $profile->id,
            'credential_user_id' => $profile->user_id,
            'term_id' => $term->id,
            'student_section_id' => $sectionCohort?->id,
            'case_reference' => 'REG-QA-INC-2025',
            'status' => 'officially_enrolled',
            'student_type' => 'regular',
            'selection_basis' => Enrollment::SelectionStandardCurriculum,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => '2025-06-10 09:00:00',
            'finalized_by' => $this->registrar->id,
        ]);

        $courseEnrollment = CourseEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_offering_id' => $offering->id,
            'section_id' => $section->id,
            'is_current' => true,
            'status' => CourseEnrollment::StatusActive,
            'units_snapshot' => $entry->courseSpecification->credit_units,
            'added_at' => '2025-06-10 09:00:00',
        ]);

        $roster = GradeRoster::query()->firstOrCreate(
            ['term_offering_id' => $offering->id, 'section_id' => $section->id, 'faculty_user_id' => $this->faculty->id],
            ['state' => GradeRoster::StateReleased, 'grading_profile_snapshot' => config('grades.servitech_v1'), 'submitted_by' => $this->faculty->id, 'submitted_at' => now()->subDays(20), 'reviewed_by' => $this->registrar->id, 'reviewed_at' => now()->subDays(18), 'released_by' => $this->registrar->id, 'released_at' => now()->subDays(15)],
        );

        $row = GradeRosterRow::query()->create([
            'grade_roster_id' => $roster->id,
            'course_enrollment_id' => $courseEnrollment->id,
            'final_result' => 'INC',
            'inc_completion_note' => 'Pending final project portfolio defense.',
            'is_current_membership' => true,
            'current_outcome_code' => 'INC',
            'current_outcome_category' => GradeRosterRow::CategoryIncomplete,
            'released_at' => now()->subDays(15),
        ]);

        GradeOutcomeEvent::query()->create([
            'grade_roster_row_id' => $row->id,
            'event_type' => GradeOutcomeEvent::TypeInitialRelease,
            'result_code' => 'INC',
            'source_term_ends_on' => $term->ends_on,
            'inc_completion_note' => 'Pending final project portfolio defense.',
            'new_category' => GradeRosterRow::CategoryIncomplete,
            'deadline' => now('Asia/Manila')->addDays(180)->toDateString(),
            'authority' => 'GRADE-ROSTER-QA-INC-0022',
            'reason' => 'Released INC pending final project defense.',
            'recorded_by' => $this->registrar->id,
            'released_at' => now()->subDays(15),
            'source_key' => 'qa-inc-initial-'.$row->id,
        ]);
    }

    private function ensureGraduatedAlumniHistory(StudentProfile $profile): void
    {
        $term = $this->priorClosedTerm;
        if (! $term instanceof Term) {
            return;
        }

        $enrollment = Enrollment::query()
            ->where('student_profile_id', $profile->id)
            ->where('term_id', $term->id)
            ->first();

        if (! $enrollment instanceof Enrollment) {
            $alumniCohort = TermCohort::query()
                ->where('term_id', $term->id)
                ->where('program_id', $profile->program_id)
                ->where('state', 'Confirmed')
                ->orderBy('reference')
                ->first();

            $enrollment = Enrollment::query()->create([
                'student_profile_id' => $profile->id,
                'credential_user_id' => $profile->user_id,
                'term_id' => $term->id,
                'student_section_id' => $alumniCohort?->id,
                'case_reference' => 'REG-QA-ALUMNI-2025',
                'status' => 'officially_enrolled',
                'student_type' => 'regular',
                'selection_basis' => Enrollment::SelectionStandardCurriculum,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'officially_enrolled_at' => '2025-06-10 09:00:00',
                'finalized_by' => $this->registrar->id,
            ]);

            $account = TermAccount::query()->create([
                'enrollment_id' => $enrollment->id,
                'credential_user_id' => $profile->user_id,
                'term_id' => $term->id,
                'state' => TermAccount::StateCleared,
            ]);

            $assessment = Assessment::query()->create([
                'enrollment_id' => $enrollment->id,
                'term_account_id' => $account->id,
                'assessment_basis' => 'AuthorizedIndividualAssessment',
                'reason_category' => Assessment::CategoryAuthorizedAdjustment,
                'authority_reference' => 'AUTH-ALUMNI-2025-0023',
                'authority_date' => '2025-06-10',
                'source_snapshot' => ['alumni_historical' => true],
                'content_hash' => hash('sha256', 'QA-ALUMNI-ASSESS-2025-0023'),
                'version' => 1,
                'state' => Assessment::StateActive,
                'currency' => 'PHP',
                'subtotal' => '12500.00',
                'discount_total' => '0.00',
                'total' => '12500.00',
                'required_downpayment' => '12500.00',
                'activated_by' => $this->accounting->id,
                'activated_at' => '2025-06-10 09:00:00',
            ]);

            $obligation = $assessment->obligations()->create([
                'sequence' => 1,
                'code' => 'FULL',
                'label' => 'Full Term Assessment',
                'purpose' => 'Term tuition and fees',
                'amount' => '12500.00',
                'due_at' => '2025-06-15 17:00:00',
                'required_for_enrollment' => true,
            ]);

            $payment = Payment::query()->create([
                'term_account_id' => $account->id,
                'student_profile_id' => $profile->id,
                'term_id' => $term->id,
                'method' => 'cash',
                'channel' => 'cash',
                'amount' => '12500.00',
                'currency' => 'PHP',
                'evidence_status' => 'verified',
                'state' => Payment::StatePosted,
                'paid_at' => '2025-06-10 10:00:00',
                'verified_at' => '2025-06-10 10:00:00',
                'verified_by' => $this->accounting->id,
                'verification_basis' => 'ManualConfirmation',
                'or_number' => 'OR-QA-2025-0023',
                'or_mapped_by' => $this->accounting->id,
                'or_mapped_at' => '2025-06-10 10:00:00',
                'provider_reference' => 'CASH-QA-2025-0023',
            ]);

            PaymentAllocation::query()->create([
                'payment_id' => $payment->id,
                'sequence' => 1,
                'assessment_obligation_id' => $obligation->id,
                'amount' => '12500.00',
            ]);
        }

        if (! DegreeConferral::query()->where('student_profile_id', $profile->id)->exists()) {
            $readiness = CompletionReadinessVersion::query()->create([
                'student_profile_id' => $profile->id,
                'version' => 1,
                'state' => 'ReadyForConferral',
                'source_fingerprint' => hash('sha256', 'QA-ALUMNI-READINESS-'.$profile->id),
                'source_snapshot' => ['final_term_enrollment_id' => $enrollment->id],
                'blockers' => [],
                'generated_by' => $this->registrar->id,
                'generated_at' => '2025-11-15 10:00:00',
            ]);

            $conferral = DegreeConferral::query()->create([
                'student_profile_id' => $profile->id,
                'completion_readiness_version_id' => $readiness->id,
                'curriculum_version_id' => $this->dbmCurriculum->id,
                'version' => 1,
                'active_scope_key' => 'active',
                'program_name_snapshot' => $this->dbm->name,
                'degree_name' => 'Diploma in Business Management Technology',
                'conferred_on' => '2025-11-20',
                'authority_reference' => 'BOT-GRAD-2025-0023',
                'honor_text' => 'With Distinction',
                'honor_authority_reference' => 'BOT-HONOR-2025-0023',
                'source_fingerprint' => hash('sha256', 'QA-ALUMNI-CONFERRAL-'.$profile->id),
                'final_evaluation_snapshot' => ['status' => 'Completed', 'program' => $this->dbm->code],
                'recorded_by' => $this->registrar->id,
                'recorded_at' => '2025-11-20 14:00:00',
            ]);

            $torRequest = app(RecordTranscriptRequest::class)->execute(
                $conferral,
                $this->registrar,
                'TOR-QA-2025-0023',
                '2025-11-25',
                'Maribel Dizon',
                'College Registrar',
                TranscriptRequest::SealPlacementInstruction,
                null,
                null,
                'Affix official dry seal over lower-right signatory block.',
            );

            $torRequest->update(['state' => TranscriptRequest::StateIssued]);

            $snapshot = TranscriptSnapshot::query()->create([
                'transcript_request_id' => $torRequest->id,
                'degree_conferral_id' => $conferral->id,
                'version' => 1,
                'reference' => 'TOR-2025-QA0023-V1',
                'template_version' => TranscriptRequest::TemplateServitechV1,
                'source_fingerprint' => hash('sha256', 'QA-TOR-SNAPSHOT-'.$torRequest->id),
                'content' => [
                    'student' => ['name' => $profile->first_name.' '.$profile->last_name, 'student_number' => $profile->student_number],
                    'conferral' => ['id' => $conferral->id, 'degree_name' => $conferral->degree_name, 'conferred_on' => '2025-11-20'],
                    'academic_years' => [],
                ],
                'status' => TranscriptSnapshot::StatusIssued,
                'issued_by' => $this->registrar->id,
                'issued_at' => '2025-11-26 11:00:00',
            ]);

            TranscriptIssuanceEvent::query()->create([
                'transcript_request_id' => $torRequest->id,
                'transcript_snapshot_id' => $snapshot->id,
                'type' => TranscriptIssuanceEvent::TypeIssued,
                'reference' => 'TOR-2025-QA0023-V1-ISSUED',
                'authority_reference' => 'REG-TOR-ISSUED-0023',
                'recorded_by' => $this->registrar->id,
                'recorded_at' => '2025-11-26 11:00:00',
            ]);
        }
    }

    private function ensureAccountingBellNotifications(): void
    {
        if ($this->accounting->unreadNotifications()->count() >= 2) {
            return;
        }

        $gcashEnrollment = Enrollment::query()
            ->whereHas('credentialUser', fn ($q) => $q->where('email', 'qa-state-proof-gcash@example.test'))
            ->first();

        $dropEnrollment = Enrollment::query()
            ->whereHas('credentialUser', fn ($q) => $q->where('email', 'qa-state-course-drop@example.test'))
            ->first();

        if ($gcashEnrollment instanceof Enrollment) {
            FilamentNotification::make()
                ->title('New payment receipt submitted')
                ->body('Paolo Navarro submitted a PHP 4,000.00 GCash payment receipt for verification.')
                ->info()
                ->actions([
                    NotificationAction::make('reviewReceipt')
                        ->label('Review receipt')
                        ->url("/admin/enrollments/{$gcashEnrollment->id}?from_tab=payment_proof"),
                ])
                ->sendToDatabase($this->accounting);
        }

        if ($dropEnrollment instanceof Enrollment) {
            FilamentNotification::make()
                ->title('Course drop needs assessment review')
                ->body('Clarissa Mercado had a course drop recorded by the Registrar. Review charges and balance.')
                ->warning()
                ->actions([
                    NotificationAction::make('reviewCourseDrop')
                        ->label('Review account')
                        ->url("/admin/enrollments/{$dropEnrollment->id}?from_tab=assessment_required"),
                ])
                ->sendToDatabase($this->accounting);
        }
    }

    /** @return array<string, mixed>|null */
    private function channelSnapshot(string $group, string $accountId): ?array
    {
        return app(SchoolPaymentChannels::class)->resolveAccountSnapshot($group, $accountId);
    }

    private function createPngReceiptFile(
        string $filename,
        string $title,
        string $lineOne,
        string $lineTwo,
        string $lineThree,
    ): UploadedFile {
        $width = 640;
        $height = 360;
        $image = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($image, 248, 250, 252);
        $headerBg = imagecolorallocate($image, 15, 23, 42);
        $border = imagecolorallocate($image, 203, 213, 225);
        $white = imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 30, 41, 59);
        $muted = imagecolorallocate($image, 71, 85, 105);
        $accent = imagecolorallocate($image, 5, 150, 105);

        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $bg);
        imagerectangle($image, 12, 12, $width - 13, $height - 13, $border);
        imagefilledrectangle($image, 12, 12, $width - 13, 76, $headerBg);

        imagestring($image, 5, 32, 34, $title, $white);
        imagestring($image, 4, 32, 112, $lineOne, $ink);
        imagestring($image, 5, 32, 158, $lineTwo, $accent);
        imagestring($image, 4, 32, 208, $lineThree, $ink);
        imagestring($image, 3, 32, 275, 'Servitech Training Institute Inc. — Official QA Receipt Preview', $muted);

        $tmpPath = tempnam(sys_get_temp_dir(), 'tala_qa_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to allocate temporary file for QA PNG receipt.');
        }

        $pngPath = $tmpPath.'.png';
        @unlink($tmpPath);
        imagepng($image, $pngPath);
        imagedestroy($image);

        return new UploadedFile($pngPath, $filename, 'image/png', null, true);
    }
}
