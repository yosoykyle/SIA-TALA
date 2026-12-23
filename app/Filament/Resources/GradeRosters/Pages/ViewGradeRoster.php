<?php

namespace App\Filament\Resources\GradeRosters\Pages;

use App\Actions\Academics\AcademicRecordNotificationService;
use App\Actions\Grades\AuthorizeLateGradeEncoding;
use App\Actions\Grades\CurrentClassRosterOutput;
use App\Actions\Grades\GradeChangeRequestService;
use App\Actions\Grades\ManageTeachingAssignment;
use App\Actions\Grades\PostAndReleaseGradeRoster;
use App\Actions\Grades\ReturnGradeRoster;
use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\FacultyGradeRoster;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Resources\GradeRosters\Actions\ExportClassRosterAction;
use App\Filament\Resources\GradeRosters\GradeRosterResource;
use App\Filament\Resources\GradeRosters\Schemas\GradeRosterInfolist;
use App\Filament\Resources\GradeRosters\Tables\GradeRostersTable;
use App\Models\GradeChangeRequest;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\OperationalEvent;
use App\Models\Section;
use App\Models\Term;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use RuntimeException;
use Throwable;

class ViewGradeRoster extends ViewRecord
{
    use HasAcademicOversightReturn;

    protected static string $resource = GradeRosterResource::class;

    #[Url]
    public string $viewTab = 'grade-review';

    #[Url(as: 'history')]
    public bool $submissionHistoryOpen = false;

    public int $submissionHistoryPage = 1;

    public function gotoSubmissionHistoryPage(int $page): void
    {
        $this->submissionHistoryPage = max(1, $page);
    }

    /** @var array<string, mixed> */
    #[Url]
    public array $queue = [];

    /** @var array<string, mixed> */
    #[Url]
    public array $returnFilters = [];

    #[Url]
    public ?string $returnSearch = null;

    #[Locked]
    public int $reviewedVersion = 0;

    private ?bool $cachedMembershipCurrent = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (! $this->isRegistrar() && ! $this->isHeadReader() && GradeRosterResource::isFacultyOnlyActor()) {
            $url = FacultyGradeRoster::getUrl(['roster' => $this->record->getKey()]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

            return;
        }
        if ($this->viewTab === 'history') {
            $this->viewTab = 'grade-review';
            $this->submissionHistoryOpen = true;
        }
        if ($this->submissionHistoryOpen && $this->isRegistrar()) {
            $this->defaultAction = 'classActivity';
        }
        $this->queue = $this->queue === [] ? [] : GradesAndCompletion::classQueueParameters($this->queue, $this->viewTab);
        $this->reviewedVersion = (int) $this->record->current_version_number;
    }

    public function getTitle(): string
    {
        return $this->record->termOffering?->curriculumEntry?->courseSpecification?->title ?? 'Class roster';
    }

    public function content(Schema $schema): Schema
    {
        if ($this->record->state === GradeRoster::StateReleased && ! $this->isHeadReader()) {
            return $schema->components([$this->getRelationManagersContentComponent()]);
        }

        return parent::content($schema);
    }

    public function getSubheading(): string|HtmlString
    {
        $context = $this->classContext();

        if (! $this->isRegistrar()) {
            return $context;
        }

        $roster = $this->gradeRoster();
        $status = match ($roster->state) {
            GradeRoster::StateReleased => 'Released class roster',
            GradeRoster::StateReturned => 'Returned to Faculty',
            default => GradeRostersTable::stateLabel((string) $roster->state),
        };

        $facultyUser = $roster->teachingAssignment?->faculty;
        $faculty = $facultyUser instanceof User ? $facultyUser->getFilamentName() : 'Not recorded';
        $statusClass = $roster->state === GradeRoster::StateReturned ? ' tala-record-class-context--returned' : '';

        return new HtmlString(e($context).'<span class="tala-record-class-context'.$statusClass.'"><strong>'.e($status).'</strong><span>Faculty: '.e($faculty).'</span></span>');
    }

    private function classContext(): string
    {
        return collect([
            $this->record->termOffering?->curriculumEntry?->courseSpecification?->course?->code,
            $this->record->section?->code, $this->record->termOffering?->term?->label,
            $this->record->termOffering?->term?->academicYear?->label,
        ])->filter()->implode(' · ');
    }

    private function isRegistrar(): bool
    {
        return $this->isRegistrarActor();
    }

    private function isHeadReader(): bool
    {
        return $this->isAcademicHeadReader();
    }

    protected function classRostersReturnUrl(): string
    {
        return GradeRosterResource::getUrl('index', array_filter([
            'oversightTermId' => $this->resolvedOversightTermId(),
            'filters' => $this->returnFilters !== [] ? $this->returnFilters : null,
            'search' => filled($this->returnSearch) ? $this->returnSearch : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    public function getExtraBodyAttributes(): array
    {
        return $this->isHeadReader() ? ['class' => 'tala-head-rosters-page'] : parent::getExtraBodyAttributes();
    }

    protected function getHeaderActions(): array
    {
        $reopenAction = Action::make('authorizeLateGradeEncoding')
            ->label('Reopen grade entry')
            ->modalHeading('Reopen grade entry')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription(fn (): string => 'Allow the designated Faculty member to edit and resubmit final results for '.$this->getTitle().' during these dates. This applies only to this class roster; submitted results still require Registrar review before release.')
            ->modalSubmitActionLabel('Reopen grade entry')
            ->schema([
                DateTimePicker::make('opens_at')
                    ->label('Opens at')
                    ->seconds(false)
                    ->required()
                    ->validationMessages([
                        'required' => 'Enter when late grade entry opens.',
                    ]),
                DateTimePicker::make('closes_at')
                    ->label('Closes at')
                    ->seconds(false)
                    ->after('opens_at')
                    ->required()
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (blank($value)) {
                            return;
                        }

                        $displayTimezone = (string) config('app.display_timezone', 'Asia/Manila');
                        $closesAt = CarbonImmutable::parse((string) $value, $displayTimezone);
                        $nowManila = CarbonImmutable::now($displayTimezone);

                        if ($closesAt->lessThanOrEqualTo($nowManila)) {
                            $fail('Closing date and time must be in the future (Philippine Time).');
                        }
                    })
                    ->validationMessages([
                        'required' => 'Enter when late grade entry closes.',
                        'after' => 'Closing date and time must be after the opening date and time.',
                    ]),
                Textarea::make('reason')
                    ->required()
                    ->maxLength(2000),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Authorized automatically by']),
            ])
            ->visible(fn (): bool => $this->isRegistrar()
                && app(AuthorizeLateGradeEncoding::class)->eligible($this->gradeRoster()))
            ->authorize(fn (): bool => $this->isRegistrar())
            ->action(function (array $data): void {
                $actor = auth()->user();

                if (! $actor instanceof User) {
                    return;
                }

                try {
                    app(AuthorizeLateGradeEncoding::class)->execute(
                        $this->gradeRoster(),
                        LateGradeAuthorization::PeriodFinal,
                        Carbon::parse($data['opens_at']),
                        Carbon::parse($data['closes_at']),
                        (string) $data['reason'],
                        $actor,
                    );
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Grade entry was not reopened')->body($exception->getMessage())->danger()->send();

                    throw new Halt;
                }

                Notification::make()->title('Grade entry reopening recorded')->success()->send();
            });

        return [
            Action::make('backToClassRosters')->label('Back to class rosters')->color('gray')
                ->url(fn (): string => $this->classRostersReturnUrl())
                ->visible(fn (): bool => $this->isHeadReader()),
            $this->refreshMembershipAction(),
            $reopenAction,
            ActionGroup::make([
                $this->exportRosterAction(),
                $this->classActivityAction()->visible(fn (): bool => $this->isRegistrar())->authorize(fn (): bool => $this->isRegistrar()),
                $this->classDeliveryAction()->visible(fn (): bool => $this->isRegistrar())->authorize(fn (): bool => $this->isRegistrar()),
                $this->reassignFacultyAction(),
            ])
                ->label('Class actions')
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->color('gray')
                ->button()
                ->visible(fn (): bool => $this->isRegistrar()),
        ];
    }

    public function exportRosterAction(): Action
    {
        return ExportClassRosterAction::make('exportRoster')
            ->record(fn (): GradeRoster => $this->gradeRoster())
            ->visible(fn (): bool => $this->isRegistrar()
                && $this->record->rows()->where('is_current_membership', true)->exists())
            ->authorize(fn (): bool => $this->isRegistrar());
    }

    public function refreshMembershipAction(): Action
    {
        return Action::make('refreshMembership')
            ->label(fn (): string => $this->isMembershipCurrent() ? 'Refresh class list' : 'Refresh class list · Out of sync')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color(fn (): string => $this->isMembershipCurrent() ? 'gray' : 'warning')
            ->outlined()
            ->requiresConfirmation()
            ->modalHeading('Refresh class list')
            ->modalDescription(fn (): string => $this->isMembershipCurrent()
                ? 'Sync the grade roster with current official enrollments for this section. Existing saved draft grades remain unchanged.'
                : 'Official enrollments for this section do not match the grade roster. Sync now to update the class list while keeping existing saved draft grades intact. If this roster was submitted and membership changed, it will return to Draft for faculty review and resubmission.')
            ->modalSubmitActionLabel('Refresh class list')
            ->visible(fn (): bool => $this->canRefreshMembership())
            ->authorize(fn (): bool => $this->canRefreshMembership())
            ->action(function (): void {
                $actor = auth()->user();

                if (! $actor instanceof User) {
                    return;
                }

                $roster = $this->gradeRoster()->loadMissing(['section', 'termOffering.term']);

                if (! $this->canRefreshMembership($roster)) {
                    Notification::make()
                        ->title('Class list was not refreshed')
                        ->body('Only open, unreleased class rosters can be refreshed.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                if (! $roster->section instanceof Section) {
                    Notification::make()
                        ->title('Class list was not refreshed')
                        ->body('The class section for this roster is unavailable.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $previousSignature = $roster->membership_signature;
                $previousLockVersion = (int) $roster->lock_version;
                $previousState = $roster->state;

                try {
                    $refreshed = app(SynchronizeOfficialGradeRoster::class)->execute($roster->section, $actor);
                } catch (RuntimeException $exception) {
                    Notification::make()
                        ->title('Class list was not refreshed')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $this->cachedMembershipCurrent = null;
                $this->record = $refreshed->fresh([
                    'termOffering.term.academicYear',
                    'termOffering.curriculumEntry.courseSpecification.course',
                    'section',
                    'teachingAssignment.faculty',
                    'rows.courseEnrollment.enrollment.studentProfile',
                ]);
                $this->reviewedVersion = (int) $this->record->current_version_number;

                $membershipChanged = $previousSignature !== $refreshed->membership_signature
                    || $previousLockVersion !== (int) $refreshed->lock_version;

                if ($membershipChanged
                    && $previousState === GradeRoster::StateSubmitted
                    && $refreshed->state === GradeRoster::StateDraft) {
                    Notification::make()
                        ->title('Class list refreshed')
                        ->body('Official enrollments were synced. Because membership changed, the submitted roster returned to Draft for faculty review and resubmission.')
                        ->warning()
                        ->send();

                    return;
                }

                if ($membershipChanged) {
                    Notification::make()
                        ->title('Class list refreshed')
                        ->body('Official enrollments are now synced with the grade roster. Saved draft grades were kept intact.')
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Class list is already up to date')
                    ->body('Official enrollments already match the current grade roster.')
                    ->success()
                    ->send();
            });
    }

    public function classActivityAction(): Action
    {
        return Action::make('classActivity')->label('Class activity')->icon('heroicon-o-clock')->color('gray')
            ->slideOver()->modalHeading('Class submission history')->modalWidth(Width::ThreeExtraLarge)->stickyModalHeader()->stickyModalFooter()
            ->modalDescription(fn (): string => $this->getTitle().' · '.$this->classContext())
            ->modalContent(fn (): View => view('filament.admin.grade-rosters.submission-history', [
                'submissionHistory' => GradeRosterInfolist::submissionHistory($this->gradeRoster(), $this->submissionHistoryPage),
            ]))
            ->modalSubmitAction(false)->modalCancelActionLabel('Close');
    }

    public function classDeliveryAction(): Action
    {
        return Action::make('classDelivery')->label('Delivery')->icon('heroicon-o-envelope')->color('gray')
            ->slideOver()->modalHeading('Teaching assignment and notification delivery')->modalWidth(Width::ThreeExtraLarge)->stickyModalHeader()->stickyModalFooter()
            ->modalDescription(fn (): string => $this->getTitle().' · '.$this->classContext())
            ->modalContent(fn (): View => view('filament.admin.grade-rosters.class-delivery', [
                'roster' => $this->gradeRoster(),
                'notifications' => GradeRosterInfolist::notificationQuery($this->gradeRoster())->latest('occurred_at')->get(),
            ]))
            ->modalSubmitAction(false)->modalCancelActionLabel('Close');
    }

    public function reassignFacultyAction(): Action
    {
        return Action::make('reassignFaculty')
            ->label('Reassign faculty')
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->modalHeading('Reassign faculty')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription(fn (): string => 'Transfer designated class grades ownership for '.$this->getTitle().' ('.$this->classContext().'). Any unsubmitted or submitted version is returned to Draft for the newly designated faculty member.')
            ->modalSubmitActionLabel('Reassign faculty')
            ->visible(fn (): bool => $this->isRegistrar() && $this->gradeRoster()->state !== GradeRoster::StateReleased)
            ->authorize(fn (): bool => $this->isRegistrar())
            ->schema([
                Select::make('faculty_user_id')
                    ->label('Replacement faculty')
                    ->options(fn (): array => $this->reassignableFacultyOptions())
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('co_faculty_user_id')
                    ->label('Co-faculty (optional)')
                    ->helperText('Optionally add a co-faculty member for read-only class list visibility.')
                    ->options(fn (): array => $this->reassignableFacultyOptions())
                    ->searchable()
                    ->preload(),
                Checkbox::make('add_co_faculty')
                    ->label('Keep outgoing designated faculty as co-faculty')
                    ->helperText('Retains read-only class list access for the previous designated faculty member.')
                    ->default(false),
                Textarea::make('reason')
                    ->label('Reassignment reason')
                    ->required()
                    ->maxLength(2000),
                SchemaSection::make('Optional memo or reference')
                    ->description('Leave blank unless citing a separate memo; your reassignment reason is recorded automatically.')
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->schema([
                        Textarea::make('authority_reference')
                            ->label('Approval note or memo (optional)')
                            ->hiddenLabel()
                            ->rows(2)
                            ->maxLength(255),
                    ]),
                SchemaView::make('filament.components.auto-attribution-strip')
                    ->viewData(['actionLabel' => 'Reassigned automatically by']),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();

                if (! $actor instanceof User) {
                    return;
                }

                $roster = $this->gradeRoster();

                if ($roster->state === GradeRoster::StateReleased) {
                    Notification::make()
                        ->title('Faculty was not reassigned')
                        ->body('Released class grades cannot be reassigned.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $section = $roster->section;

                if (! $section instanceof Section) {
                    Notification::make()
                        ->title('Faculty was not reassigned')
                        ->body('The class section for this roster is unavailable.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $faculty = User::query()->find((int) ($data['faculty_user_id'] ?? 0));

                if (! $faculty instanceof User) {
                    Notification::make()
                        ->title('Faculty was not reassigned')
                        ->body('Select a valid replacement faculty member.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $previousFacultyId = $roster->faculty_user_id ? (int) $roster->faculty_user_id : null;
                $reason = trim((string) ($data['reason'] ?? ''));
                $authority = filled($data['authority_reference'] ?? null)
                    ? trim((string) $data['authority_reference'])
                    : $reason;
                $coFaculty = filled($data['co_faculty_user_id'] ?? null)
                    ? User::query()->find((int) $data['co_faculty_user_id'])
                    : null;
                $keepOutgoingAsCoFaculty = (bool) ($data['add_co_faculty'] ?? false);

                try {
                    app(ManageTeachingAssignment::class)->designate($section, $faculty, $actor, $authority);

                    if ($coFaculty instanceof User && (int) $coFaculty->id !== (int) $faculty->id) {
                        app(ManageTeachingAssignment::class)->addCoFaculty($section, $coFaculty, $actor, $authority);
                    }

                    if ($keepOutgoingAsCoFaculty && $previousFacultyId !== null && $previousFacultyId !== (int) $faculty->id) {
                        $outgoingFaculty = User::query()->find($previousFacultyId);

                        if ($outgoingFaculty instanceof User) {
                            app(ManageTeachingAssignment::class)->addCoFaculty($section, $outgoingFaculty, $actor, $authority);
                        }
                    }
                } catch (RuntimeException|AuthorizationException $exception) {
                    Notification::make()
                        ->title('Faculty was not reassigned')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                $timestamp = now()->toDateTimeString();
                DB::table('activity_log')->insert([
                    'log_name' => 'grades',
                    'description' => 'Grade roster faculty reassigned.',
                    'subject_type' => GradeRoster::class,
                    'subject_id' => $roster->id,
                    'event' => 'grade_roster_faculty_reassigned',
                    'causer_type' => User::class,
                    'causer_id' => $actor->id,
                    'properties' => json_encode([
                        'grade_roster_id' => (int) $roster->id,
                        'section_id' => (int) $section->id,
                        'previous_faculty_user_id' => $previousFacultyId,
                        'replacement_faculty_user_id' => (int) $faculty->id,
                        'co_faculty_user_id' => $coFaculty?->id,
                        'keep_outgoing_as_co_faculty' => $keepOutgoingAsCoFaculty,
                        'authority_reference' => $authority,
                        'reason' => $reason,
                        'actor_user_id' => (int) $actor->id,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

                $this->record = $this->gradeRoster()->fresh([
                    'termOffering.term.academicYear',
                    'termOffering.curriculumEntry.courseSpecification.course',
                    'section',
                    'teachingAssignment.faculty',
                ]);
                $this->reviewedVersion = (int) $this->record->current_version_number;

                Notification::make()
                    ->title('Faculty reassigned')
                    ->body('Designated class grades ownership transferred to '.$faculty->getFilamentName().'.')
                    ->success()
                    ->send();
            });
    }

    /** @return array<int, string> */
    private function reassignableFacultyOptions(): array
    {
        return User::query()
            ->role(User::StaffRoleFaculty)
            ->where('status', User::StatusActive)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => $user->getFilamentName()])
            ->all();
    }

    public function returnAction(): Action
    {
        return Action::make('return')
            ->label('Return for changes')->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Return selected rows')
            ->modalDescription('Choose the students whose results need correction. Other rows stay unchanged; Faculty resubmits the complete class roster.')
            ->schema([
                CheckboxList::make('row_ids')->label('Students to return')->required()->searchable()
                    ->options(fn (): array => $this->gradeRoster()->rows()->where('is_current_membership', true)
                        ->with('courseEnrollment.enrollment.studentProfile')->get()->mapWithKeys(function ($row): array {
                            $student = $row->courseEnrollment?->enrollment?->studentProfile;

                            return [$row->id => collect([$student?->student_number, $student?->last_name, $student?->first_name, $row->final_result])->filter()->implode(' · ')];
                        })->all()),
                Textarea::make('reason')->required()->minLength(10)->maxLength(1000),
            ])
            ->visible(fn (): bool => $this->isRegistrar() && $this->gradeRoster()->state === GradeRoster::StateSubmitted)
            ->authorize(fn (): bool => $this->isRegistrar())
            ->action(function (array $data): void {
                try {
                    app(ReturnGradeRoster::class)->execute($this->gradeRoster(), auth()->user(), (string) $data['reason'], array_map('intval', $data['row_ids']), $this->reviewedVersion);
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Roster was not returned')->body($exception->getMessage())->danger()->send();

                    throw new Halt;
                }
                $url = GradeRosterResource::getUrl('view', ['record' => $this->record, 'viewTab' => $this->viewTab, 'queue' => GradesAndCompletion::classQueueParameters($this->queue, $this->viewTab)]);
                $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
                Notification::make()->title('Grade roster returned')->warning()->send();
            });
    }

    public function postAndReleaseAction(): Action
    {
        return Action::make('postAndRelease')
            ->label('Release class grades')->color('primary')
            ->modalWidth(Width::Large)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Release the complete class grades to students. Affected active enrollment cases will be sent to the Registrar for review; subjects are not changed automatically.')
            ->requiresConfirmation()
            ->modalSubmitActionLabel('Release class grades')
            ->visible(fn (): bool => $this->isRegistrar() && $this->gradeRoster()->state === GradeRoster::StateSubmitted)
            ->authorize(fn (): bool => $this->isRegistrar())
            ->action(function (): void {
                try {
                    app(PostAndReleaseGradeRoster::class)->execute($this->gradeRoster(), auth()->user(), expectedVersion: $this->reviewedVersion);
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Roster was not released')->body($exception->getMessage())->danger()->send();

                    throw new Halt;
                }
                $url = GradeRosterResource::getUrl('view', ['record' => $this->record, 'viewTab' => $this->viewTab, 'queue' => GradesAndCompletion::classQueueParameters($this->queue, $this->viewTab)]);
                $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
                Notification::make()->title('Grade roster posted and released')->success()->send();
            });
    }

    public function declineReopeningRequestAction(): Action
    {
        return Action::make('declineReopeningRequest')
            ->label('Decline request')
            ->color('gray')
            ->outlined()
            ->size('sm')
            ->modalHeading('Decline grade reopening request')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Explain why grade entry will not be reopened. The Faculty member will be notified with your reply.')
            ->modalSubmitActionLabel('Decline request')
            ->visible(fn (): bool => $this->isRegistrar()
                && app(GradeChangeRequestService::class)->openReopeningRequest($this->gradeRoster()) instanceof GradeChangeRequest)
            ->authorize(fn (): bool => $this->isRegistrar())
            ->schema([
                Textarea::make('reply')
                    ->label('Reply to Faculty')
                    ->required()
                    ->minLength(10)
                    ->maxLength(1000)
                    ->rows(3),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                $openRequest = app(GradeChangeRequestService::class)->openReopeningRequest($this->gradeRoster());

                if (! $actor instanceof User || ! $openRequest instanceof GradeChangeRequest) {
                    Notification::make()->title('No pending request found')->warning()->send();

                    return;
                }

                try {
                    app(GradeChangeRequestService::class)->decline($openRequest, $actor, (string) ($data['reply'] ?? ''));
                } catch (AuthorizationException|RuntimeException $exception) {
                    Notification::make()->title('Request was not declined')->body($exception->getMessage())->danger()->send();

                    throw new Halt;
                }

                Notification::make()->title('Grade reopening request declined')->info()->send();
            });
    }

    public function resendAcademicNoticeAction(): Action
    {
        return Action::make('resendAcademicNotice')->label('Retry notification')->color('gray')
            ->modalSubmitActionLabel('Retry notification')
            ->modalDescription('Retry one failed or pending notice. This does not change grades or release results.')
            ->visible(fn (): bool => $this->isRegistrar() && $this->retryableNotifications()->exists())
            ->authorize(fn (): bool => $this->isRegistrar())
            ->schema([Select::make('notification_id')->label('Failed or pending notice')->placeholder('Choose the notice to retry')->required()
                ->options(fn (): array => $this->retryableNotifications()->get()->mapWithKeys(fn (OperationalEvent $event): array => [$event->id => str($event->event_type)->replace('_', ' ')->ucfirst().' · '.str($event->status)->lower()->headline()])->all())])
            ->action(function (array $data): void {
                $event = GradeRosterInfolist::notificationQuery($this->gradeRoster())->find((int) $data['notification_id']);
                if (! $event) {
                    Notification::make()->title('Notice is no longer available')->warning()->send();
                    throw new Halt;
                }
                try {
                    app(AcademicRecordNotificationService::class)->resend($event, auth()->user());
                } catch (ValidationException $exception) {
                    Notification::make()->title('Unable to retry notice')->body($exception->getMessage())->warning()->send();
                    throw new Halt;
                }
                Notification::make()->title('Notification retry queued')->success()->send();
            });
    }

    public function getBreadcrumbs(): array
    {
        if ($this->isHeadReader()) {
            return [
                $this->oversightReturnUrl() => 'Academic Oversight',
                $this->classRostersReturnUrl() => 'Class rosters',
                $this->record->section?->code ?? 'Class roster',
            ];
        }

        return [GradesAndCompletion::getUrl(['viewTab' => $this->viewTab, ...($this->queue === [] ? [] : GradesAndCompletion::classQueueParameters($this->queue, $this->viewTab))]) => GradesAndCompletion::tabs()[$this->viewTab] ?? 'Grade review',
            $this->record->section?->code ?? 'Class roster'];
    }

    private function retryableNotifications(): Builder
    {
        return app(AcademicRecordNotificationService::class)->retryableQuery(GradeRosterInfolist::notificationQuery($this->gradeRoster()));
    }

    private function canRefreshMembership(?GradeRoster $roster = null): bool
    {
        if (! $this->isRegistrar()) {
            return false;
        }

        $roster ??= $this->gradeRoster();
        $roster->loadMissing('termOffering.term');

        return $roster->state !== GradeRoster::StateReleased
            && $roster->termOffering?->term?->state !== Term::StateClosed;
    }

    private function isMembershipCurrent(): bool
    {
        if ($this->cachedMembershipCurrent !== null) {
            return $this->cachedMembershipCurrent;
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! $this->isRegistrar()) {
            return $this->cachedMembershipCurrent = true;
        }

        try {
            $snapshot = app(CurrentClassRosterOutput::class)->membershipSnapshot($this->gradeRoster(), $actor);

            return $this->cachedMembershipCurrent = (bool) $snapshot['isCurrent'];
        } catch (Throwable) {
            return $this->cachedMembershipCurrent = true;
        }
    }

    private function gradeRoster(): GradeRoster
    {
        return GradeRoster::query()->findOrFail($this->record->getKey());
    }
}
