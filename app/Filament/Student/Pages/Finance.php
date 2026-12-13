<?php

namespace App\Filament\Student\Pages;

use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\PriorTermBalanceService;
use App\Actions\Finance\PromissoryNoteService;
use App\Actions\Finance\SchoolPaymentChannels;
use App\Actions\Finance\StudentTermAccountPresenter;
use App\Actions\Finance\SubmitPaymentEvidence;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Models\Enrollment;
use App\Models\FinancialAccommodation;
use App\Models\Hold;
use App\Models\PaymentEvidenceVersion;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\SafeUserNotification;
use App\Support\StudentPaymentActions;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * @property-read array<string, mixed> $finance
 */
class Finance extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Fees and payments';

    protected static ?string $title = 'Fees and payments';

    protected string $view = 'filament.student.pages.finance';

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [Dashboard::getUrl(panel: 'student') => 'Overview', ...($this->showHistory
            ? [static::getUrl(panel: 'student') => 'Fees and payments', 'Past statements and payments']
            : ['Fees and payments'])];
    }

    #[Locked]
    public bool $showHistory = false;

    #[Locked]
    public ?int $pastAccountId = null;

    /** @var array<string, mixed>|null */
    private ?array $memoPresentedFinance = null;

    /** @var array<int, array<string, mixed>> */
    private array $memoPositions = [];

    public function mount(): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $view = request()->query('view');
        $accountId = request()->query('account');
        abort_if($view !== null && $view !== 'history', 404);
        abort_if($accountId !== null && ($view !== 'history' || ! is_string($accountId)
            || ! ctype_digit($accountId) || filter_var($accountId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false), 404);
        $this->showHistory = $view === 'history';
        $this->pastAccountId = $accountId !== null ? (int) $accountId : null;
        $this->refreshFinance();
    }

    public function refreshFinance(): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole('student'), 403);
        $this->memoPresentedFinance = null;
        $this->memoPositions = [];
        unset($this->finance);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function finance(): array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole('student'), 403);

        return $this->presentedFinance($actor);
    }

    /** @return array<string, mixed> */
    private function presentedFinance(User $actor): array
    {
        return $this->memoPresentedFinance ??= app(StudentTermAccountPresenter::class)->forUser($actor);
    }

    /** @return array<string, mixed> */
    private function positionForAccount(TermAccount $account): array
    {
        $accountId = (int) $account->id;
        if (isset($this->memoPositions[$accountId])) {
            return $this->memoPositions[$accountId];
        }

        if (isset($this->memoPresentedFinance['account'], $this->memoPresentedFinance['position'])
            && (int) $this->memoPresentedFinance['account']->id === $accountId) {
            return $this->memoPositions[$accountId] = $this->memoPresentedFinance['position'];
        }

        return $this->memoPositions[$accountId] = app(TermAccountProjection::class)->forAccount($account, useLoadedRelations: true);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->hasRole('student'), 403);
        $finance = $this->presentedFinance($actor);
        $account = $finance['account'] ?? null;
        $pastAccounts = TermAccount::query()->with([
            'term.academicYear',
            'enrollment',
            'assessments.lines',
            'assessments.obligations.paymentAllocations.payment',
            'assessments.obligations.coverages',
            'payments',
        ])->where('credential_user_id', $actor->id)
            ->when($account !== null, fn ($query) => $query->where('id', '<>', $account->id))->latest('id')->get();
        $pastAccount = null;
        $pastPosition = null;
        if ($this->pastAccountId !== null) {
            abort_unless($this->showHistory && $pastAccounts->contains('id', $this->pastAccountId), 404);
            $pastAccount = TermAccount::query()->where('credential_user_id', $actor->id)->with([
                'term.academicYear',
                'enrollment',
                'assessments' => fn ($query) => $query->latest('version')->with([
                    'lines',
                    'obligations.paymentAllocations.payment',
                    'obligations.coverages',
                ]),
                'payments' => fn ($query) => $query->latest('paid_at'),
                'paymentEvidenceVersions' => fn ($query) => $query->latest('version'),
                'coverages' => fn ($query) => $query->latest('id'),
            ])->findOrFail($this->pastAccountId);
            $pastPosition = $this->positionForAccount($pastAccount);
        }
        $pastAccountPositions = $pastAccounts->mapWithKeys(fn (TermAccount $record): array => [
            $record->id => $this->positionForAccount($record),
        ]);
        $studentProfile = $account?->enrollment?->studentProfile ?? $actor->studentProfile;
        $unpaidPriorSummary = $studentProfile instanceof StudentProfile
            ? app(PriorTermBalanceService::class)->forStudent($studentProfile, $account?->term)
            : null;
        $pastAccountPromissoryNote = $pastAccount instanceof TermAccount && $studentProfile instanceof StudentProfile
            ? FinancialAccommodation::query()
                ->where('student_profile_id', $studentProfile->id)
                ->where('term_id', $pastAccount->term_id)
                ->whereIn('status', [FinancialAccommodation::StatusPending, FinancialAccommodation::StatusActive])
                ->latest('id')
                ->first()
            : null;
        ($finance['assessment'] ?? null)?->loadMissing('lines');
        $reviewCase = ($this->showHistory ? $pastAccount : $account)?->enrollment;

        $howToPayDisplay = $finance['how_to_pay_display'] ?? app(SchoolPaymentChannels::class)->forDisplay();
        $hasEnabledDigitalPaymentChannels = (bool) ($finance['has_enabled_digital_channels'] ?? ($howToPayDisplay['hasEnabledDigitalChannels'] ?? false));
        $enrollment = $account?->enrollment;
        $isEndedRegistration = $enrollment instanceof Enrollment
            && in_array($enrollment->canonical_outcome, Enrollment::cancelledOutcomes(), true);
        $isCompletedStudent = ($enrollment?->studentProfile ?? $actor->studentProfile)?->lifecycle_status === StudentProfile::LifecycleCompleted;
        $position = $account instanceof TermAccount ? $this->positionForAccount($account) : null;

        return [
            'pastAccounts' => $pastAccounts,
            'activeFinancialHolds' => $actor->studentProfile?->holds()
                ->where('hold_type', Hold::TypeFinancial)
                ->where('status', Hold::StatusActive)
                ->where(fn ($query) => $query->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->get() ?? collect(),
            'unavailableAccountReviews' => $account === null && ! $this->showHistory
                ? Enrollment::query()->where('credential_user_id', $actor->id)->whereDoesntHave('termAccount')->with('term')->get()
                    ->map(fn (Enrollment $case): array => [
                        'id' => $case->id, 'term' => $case->term?->label ?? 'Term unavailable',
                        'status' => app(LifecycleAccountingReview::class)->safeStatus($case),
                    ])->filter(fn (array $review): bool => $review['status']['pending'] + $review['status']['reviewed'] > 0)
                : collect(),
            'studentChangeReviewStatus' => $reviewCase !== null ? app(LifecycleAccountingReview::class)->safeStatus($reviewCase) : null,
            'pastAccount' => $pastAccount,
            'pastPosition' => $pastPosition,
            'pastAccountPositions' => $pastAccountPositions,
            'pastAccountPromissoryNote' => $pastAccountPromissoryNote,
            'unpaidPriorSummary' => $unpaidPriorSummary,
            'accountData' => $finance,
            'howToPayDisplay' => $howToPayDisplay,
            'whereToPayDisplay' => $howToPayDisplay,
            'hasEnabledDigitalPaymentChannels' => $hasEnabledDigitalPaymentChannels,
            'isEndedRegistration' => $isEndedRegistration,
            'isCompletedStudent' => $isCompletedStudent,
            'requirement' => $account instanceof TermAccount && $account->enrollment instanceof Enrollment
                ? app(EnrollmentPaymentRequirementProjection::class)->forEnrollment(
                    $account->enrollment,
                    position: $position,
                    activeAssessment: $finance['assessment'] ?? null,
                    useLoadedRelations: true,
                )
                : null,
            'position' => $position,
            'evidence' => $account?->paymentEvidenceVersions ?? collect(),
            'payments' => $account?->payments ?? collect(),
            'assessmentLines' => ($finance['assessment'] ?? null)?->lines ?? collect(),
            'latestEvidence' => $account?->paymentEvidenceVersions->first(),
        ];
    }

    protected function isCancelledEnrollmentAccount(): bool
    {
        $outcome = data_get($this->finance, 'account.enrollment.canonical_outcome');

        return is_string($outcome) && in_array($outcome, Enrollment::cancelledOutcomes(), true);
    }

    protected function isCompletedStudentAccount(): bool
    {
        $actor = auth()->user();
        $enrollmentProfile = data_get($this->finance, 'account.enrollment.studentProfile');
        $profile = $enrollmentProfile instanceof StudentProfile
            ? $enrollmentProfile
            : ($actor instanceof User ? $actor->studentProfile : null);

        return $profile instanceof StudentProfile
            && $profile->lifecycle_status === StudentProfile::LifecycleCompleted;
    }

    protected function hasPayableObligations(?TermAccount $targetAccount = null): bool
    {
        $account = $targetAccount ?? ($this->showHistory && $this->pastAccountId !== null
            ? TermAccount::query()->where('credential_user_id', auth()->id())->find($this->pastAccountId)
            : ($this->finance['account'] ?? null));
        if (! $account instanceof TermAccount) {
            return false;
        }
        $outcome = $account->enrollment?->canonical_outcome;
        if (is_string($outcome) && in_array($outcome, Enrollment::cancelledOutcomes(), true)) {
            return false;
        }

        $position = $this->positionForAccount($account);

        return $position['state'] !== 'Unavailable'
            && collect($position['obligations'])->contains(fn (array $obligation): bool => $obligation['is_due'] && (float) $obligation['available_balance'] > 0);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function statementAction(): Action
    {
        return $this->financeActions()[0];
    }

    public function submitEvidenceAction(): Action
    {
        return $this->financeActions()[1];
    }

    public function requestPromissoryNoteAction(): Action
    {
        return Action::make('requestPromissoryNote')
            ->label('Request promissory note')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->outlined()
            ->visible(function (): bool {
                $actor = auth()->user();
                if (! $actor instanceof User || ! $actor->studentProfile instanceof StudentProfile) {
                    return false;
                }
                if ($actor->studentProfile->lifecycle_state === StudentProfile::LifecycleGraduated) {
                    return false;
                }
                $summary = app(PriorTermBalanceService::class)->forStudent($actor->studentProfile);

                return ($summary['has_unpaid_balance'] ?? false) === true
                    && ($summary['active_promissory_note'] ?? null) === null
                    && ($summary['pending_promissory_note'] ?? null) === null;
            })
            ->authorize(fn (): bool => auth()->user()?->studentProfile instanceof StudentProfile)
            ->modalHeading('Request a promissory note')
            ->modalDescription('Submit a Promissory Note for Accounting review so your enrollment hold can be lifted while you settle your unpaid prior-term balance.')
            ->fillForm(function (): array {
                $user = auth()->user();

                return [
                    'promissory_maker' => $user instanceof User ? (string) $user->name : '',
                    'promised_due_date' => now(config('app.display_timezone', 'Asia/Manila'))->addDays(30)->toDateString(),
                ];
            })
            ->schema([
                TextInput::make('promissory_maker')
                    ->label('Promissory note maker (Student or Parent/Guardian)')
                    ->required()
                    ->maxLength(255),
                DatePicker::make('promised_due_date')
                    ->label('Promised settlement date')
                    ->required()
                    ->minDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->toDateString())
                    ->maxDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->addDays(180)->toDateString()),
                Textarea::make('reason')
                    ->label('Reason for request')
                    ->placeholder('Briefly explain why you need a Promissory Note for this balance.')
                    ->required()
                    ->rows(3)
                    ->maxLength(1000),
                Checkbox::make('agreement_accepted')
                    ->label('I agree to settle the full unpaid prior-term balance on or before the promised date and understand that non-payment will reinstate my enrollment hold.')
                    ->accepted()
                    ->validationMessages([
                        'accepted' => 'You must agree to the Promissory Note terms before submitting.',
                    ]),
            ])
            ->modalSubmitActionLabel('Submit Promissory Note request')
            ->action(function (array $data, array $arguments): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->studentProfile instanceof StudentProfile, 403);
                $accountId = isset($arguments['account_id']) && is_numeric($arguments['account_id'])
                    ? (int) $arguments['account_id']
                    : $this->pastAccountId;
                $priorAccount = $accountId !== null
                    ? TermAccount::query()->where('credential_user_id', $actor->id)->find($accountId)
                    : null;
                abort_unless($priorAccount instanceof TermAccount, 404);

                try {
                    app(PromissoryNoteService::class)->requestByStudent(
                        $actor->studentProfile,
                        $priorAccount,
                        CarbonImmutable::parse((string) $data['promised_due_date']),
                        (string) $data['promissory_maker'],
                        (string) $data['reason'],
                        $actor,
                    );
                    $this->refreshFinance();
                    Notification::make()
                        ->title('Promissory Note request submitted')
                        ->body('Accounting will review your request and notify you once approved.')
                        ->success()
                        ->send();
                } catch (Throwable $exception) {
                    SafeUserNotification::sendError(
                        'Promissory Note request was not submitted',
                        $exception,
                        'Your request could not be saved. Check the details and try again.',
                        persistent: true,
                    );
                }
            });
    }

    /** @return list<Action> */
    private function financeActions(): array
    {
        return [
            Action::make('statement')
                ->label('Print / Export Statement')
                ->icon('heroicon-o-printer')
                ->url(fn (): string => route('finance.statement', data_get($this->finance, 'assessment.id', 0)))
                ->openUrlInNewTab()
                ->visible(fn (): bool => ! $this->showHistory && ($this->finance['available'] ?? false) === true)
                ->color('gray'),
            StudentPaymentActions::submitReceiptAction(Action::make('submitEvidence'))
                ->label(fn (): string => data_get($this->finance, 'state.latest_evidence_state') === PaymentEvidenceVersion::StateRejected
                    ? 'Upload corrected receipt' : 'Pay Online')
                ->icon('heroicon-o-credit-card')
                ->color('primary')
                ->visible(fn (): bool => ! $this->isCompletedStudentAccount()
                    && app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels()
                    && ($this->hasPayableObligations()
                        || (auth()->user()?->studentProfile instanceof StudentProfile
                            && app(PriorTermBalanceService::class)->forStudent(auth()->user()->studentProfile)['has_unpaid_balance'])))
                ->authorize(fn (): bool => ! $this->isCompletedStudentAccount()
                    && app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels())
                ->action(function (array $data, array $arguments): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    $targetAccountId = isset($arguments['account_id']) && is_numeric($arguments['account_id'])
                        ? (int) $arguments['account_id']
                        : ($this->showHistory ? $this->pastAccountId : null);
                    $finance = $this->presentedFinance($actor);
                    $account = $targetAccountId !== null
                        ? TermAccount::query()->where('credential_user_id', $actor->id)->find($targetAccountId)
                        : ($finance['account'] ?? null);
                    $file = $data['evidence'] ?? null;
                    abort_unless($account instanceof TermAccount && $file instanceof UploadedFile, 404);
                    try {
                        $position = $this->positionForAccount($account);
                        $targets = collect($position['obligations'])
                            ->filter(fn (array $obligation): bool => $obligation['is_due'] && (float) $obligation['available_balance'] > 0)
                            ->pluck('id')->all();
                        $resolvedChannel = StudentPaymentActions::resolveSubmissionChannel($data);
                        app(SubmitPaymentEvidence::class)->execute(
                            $account,
                            $actor,
                            $file,
                            (string) $data['claimed_amount'],
                            $resolvedChannel['channel'],
                            $data['paid_at'],
                            $data['payment_reference'] ?? null,
                            $targets,
                            $resolvedChannel['snapshot'],
                        );
                        $this->refreshFinance();
                        Notification::make()->title('Receipt submitted for Accounting review')->body('Submission posts no payment.')->success()->send();
                    } catch (Throwable $exception) {
                        SafeUserNotification::sendError(
                            'Receipt was not submitted',
                            $exception,
                            'Your receipt could not be saved. No payment was posted. Check your file and details, then try again.',
                            persistent: true,
                        );
                    }
                }),
        ];
    }
}
