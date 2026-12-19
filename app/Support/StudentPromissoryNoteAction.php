<?php

namespace App\Support;

use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Finance\PriorTermBalanceService;
use App\Actions\Finance\PromissoryNoteService;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Shared Promissory Note application modal used on both Student Hub Enrollment and Fees & Payments.
 */
final class StudentPromissoryNoteAction
{
    /**
     * @param  Closure(): ?int  $defaultAccountIdResolver
     * @param  Closure(): void  $onSubmitted
     */
    public static function make(
        Closure $defaultAccountIdResolver,
        Closure $onSubmitted,
        string $label = 'Apply for promissory note',
    ): Action {
        return Action::make('requestPromissoryNote')
            ->label($label)
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->outlined()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->visible(function (): bool {
                $actor = auth()->user();
                if (! $actor instanceof User || ! $actor->studentProfile instanceof StudentProfile) {
                    return false;
                }
                if ($actor->studentProfile->lifecycle_status === StudentProfile::LifecycleCompleted) {
                    return false;
                }
                $summary = app(PriorTermBalanceService::class)->forStudent($actor->studentProfile);

                return $summary['has_unpaid_balance'] === true
                    && $summary['active_promissory_note'] === null
                    && $summary['pending_promissory_note'] === null;
            })
            ->authorize(fn (): bool => auth()->user()?->studentProfile instanceof StudentProfile)
            ->modalHeading('Apply for promissory note')
            ->modalDescription('Submit a Promissory Note for Accounting review so your enrollment hold can be lifted while you settle your unpaid prior-term balance.')
            ->fillForm(function (): array {
                $user = auth()->user();

                return [
                    'promissory_maker' => $user instanceof User ? (string) $user->name : '',
                    'promised_due_date' => now(config('app.display_timezone', 'Asia/Manila'))->addDays(30)->toDateString(),
                ];
            })
            ->schema([
                SchemaView::make('filament.student.components.promissory-note-summary')
                    ->viewData(fn (array $arguments): array => [
                        'summary' => self::summaryForModal($arguments, $defaultAccountIdResolver),
                    ]),
                Textarea::make('reason')
                    ->label('Reason for delay or payment transfer')
                    ->placeholder('Briefly explain why you need to defer settlement of this prior-term balance.')
                    ->required()
                    ->rows(3)
                    ->maxLength(1000),
                DatePicker::make('promised_due_date')
                    ->label('Target payment date')
                    ->required()
                    ->minDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->toDateString())
                    ->maxDate(fn (): string => now(config('app.display_timezone', 'Asia/Manila'))->addDays(180)->toDateString()),
                FileUpload::make('supporting_document')
                    ->label('Valid ID, parent authorization letter, or DSWD/LGU certification (optional)')
                    ->storeFiles(false)
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->maxSize(5120)
                    ->helperText('PDF, JPG, or PNG · up to 5 MB. Private to you and the Accounting Office.'),
                TextInput::make('promissory_maker')
                    ->label('Electronic signature (full legal name of student or parent/guardian)')
                    ->required()
                    ->maxLength(255)
                    ->helperText('Typing your full name serves as your electronic signature under RA 8792 (E-Commerce Act).'),
                Checkbox::make('agreement_accepted')
                    ->label('I agree to the terms and conditions and promise to settle the exact unpaid prior-term balance on or before the target payment date. I understand that non-payment will reinstate my enrollment hold.')
                    ->accepted()
                    ->validationMessages([
                        'accepted' => 'You must agree to the Promissory Note terms before submitting.',
                    ]),
            ])
            ->modalSubmitActionLabel('Submit promissory note')
            ->action(function (array $data, array $arguments) use ($defaultAccountIdResolver, $onSubmitted): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User && $actor->studentProfile instanceof StudentProfile, 403);

                $priorAccount = self::resolvePriorAccount($actor, $arguments, $defaultAccountIdResolver);
                abort_unless($priorAccount instanceof TermAccount, 404);

                try {
                    $service = app(PromissoryNoteService::class);
                    $evidencePath = null;
                    $uploaded = $data['supporting_document'] ?? null;
                    if ($uploaded instanceof UploadedFile) {
                        $evidencePath = $service->storeSupportingDocument($uploaded, $actor->studentProfile, $priorAccount);
                    }

                    $service->requestByStudent(
                        $actor->studentProfile,
                        $priorAccount,
                        CarbonImmutable::parse((string) $data['promised_due_date']),
                        (string) $data['promissory_maker'],
                        (string) $data['reason'],
                        $actor,
                        $evidencePath,
                    );

                    $onSubmitted();

                    Notification::make()
                        ->title('Promissory note application submitted')
                        ->body('Accounting will review your application and notify you once approved or declined.')
                        ->success()
                        ->send();
                } catch (Throwable $exception) {
                    SafeUserNotification::sendError(
                        'Promissory note application was not submitted',
                        $exception,
                        'Your application could not be saved. Check the details and try again.',
                        persistent: true,
                    );
                }
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): ?int  $defaultAccountIdResolver
     */
    private static function resolvePriorAccount(User $actor, array $arguments, Closure $defaultAccountIdResolver): ?TermAccount
    {
        $accountId = isset($arguments['account_id']) && is_numeric($arguments['account_id'])
            ? (int) $arguments['account_id']
            : $defaultAccountIdResolver();

        if ($accountId !== null) {
            return TermAccount::query()->where('credential_user_id', $actor->id)->find($accountId);
        }

        if (! $actor->studentProfile instanceof StudentProfile) {
            return null;
        }

        $summary = app(PriorTermBalanceService::class)->forStudent($actor->studentProfile);
        $first = $summary['accounts'][0]['account'] ?? null;

        return $first instanceof TermAccount ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): ?int  $defaultAccountIdResolver
     * @return array<string, string>
     */
    private static function summaryForModal(array $arguments, Closure $defaultAccountIdResolver): array
    {
        $actor = auth()->user();
        if (! $actor instanceof User || ! $actor->studentProfile instanceof StudentProfile) {
            return [];
        }

        $profile = $actor->studentProfile->loadMissing('program');
        $summary = app(PriorTermBalanceService::class)->forStudent($profile);
        $targetAccountId = isset($arguments['account_id']) && is_numeric($arguments['account_id'])
            ? (int) $arguments['account_id']
            : $defaultAccountIdResolver();

        $row = collect($summary['accounts'])
            ->first(fn (array $item): bool => $targetAccountId === null || (int) $item['account']->id === $targetAccountId)
            ?? ($summary['accounts'][0] ?? null);

        $yearStanding = app(StudentYearLevelResolver::class)->forStudent($profile);
        $yearLabel = trim($yearStanding['display_label']);
        $program = $profile->program;
        $programLabel = $program !== null ? (string) ($program->name ?: $program->code) : 'Not assigned';
        $yearAndProgram = collect([$yearLabel !== '' ? $yearLabel : null, $programLabel])->filter()->implode(' · ');

        $priorTermLabel = $row !== null
            ? collect([$row['term_label'], $row['academic_year_label']])->filter()->implode(' ')
            : 'Prior Term';
        $exactAmount = $row !== null
            ? $row['remaining_balance']
            : $summary['total_unpaid'];

        return [
            'student_number' => (string) ($profile->student_number ?? 'Not assigned'),
            'student_name' => (string) $actor->name,
            'year_and_program' => $yearAndProgram,
            'prior_term_label' => $priorTermLabel !== '' ? $priorTermLabel : 'Prior Term',
            'exact_balance' => 'PHP '.number_format((float) $exactAmount, 2),
        ];
    }
}
