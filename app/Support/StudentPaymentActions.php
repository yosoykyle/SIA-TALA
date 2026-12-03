<?php

namespace App\Support;

use App\Actions\Finance\SchoolPaymentChannels;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

final class StudentPaymentActions
{
    public static function submitReceiptAction(Action $action): Action
    {
        return $action
            ->visible(fn (): bool => app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels())
            ->authorize(fn (): bool => app(SchoolPaymentChannels::class)->hasEnabledDigitalChannels())
            ->modalHeading('Pay Online (Manual Transfer & Receipt Upload)')
            ->modalDescription('Choose your transfer method, enter your receipt details, and upload proof for Accounting review.')
            ->modalSubmitActionLabel('Submit receipt')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalAlignment(Alignment::Start)
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalHeader()->stickyModalFooter()
            ->schema([
                SchemaView::make('filament.student.pages.pay-online-steps')
                    ->viewData(fn (): array => [
                        'display' => app(SchoolPaymentChannels::class)->forDisplay(),
                        'channels' => app(SchoolPaymentChannels::class)->enabledChannels(),
                    ]),
                Radio::make('channel')
                    ->label('Payment method')
                    ->options(fn (): array => self::digitalMethodOptionLabels())
                    ->descriptions(fn (): array => self::digitalMethodDescriptions())
                    ->default(function (): ?string {
                        $options = app(SchoolPaymentChannels::class)->digitalMethodOptions();

                        return count($options) === 1 ? array_key_first($options) : null;
                    })
                    ->columns(['default' => 1, 'sm' => 2])
                    ->gridDirection(GridDirection::Row)
                    ->extraAttributes([
                        'class' => 'tala-choice-options tala-choice-options--cards',
                    ])
                    ->live()
                    ->afterStateUpdated(fn (Set $set): mixed => $set('channel_account_id', null))
                    ->required()
                    ->columnSpanFull(),
                Select::make('channel_account_id')
                    ->label('School account used')
                    ->placeholder('Select the specific school account you paid to')
                    ->options(fn (Get $get): array => filled($get('channel'))
                        ? app(SchoolPaymentChannels::class)->accountOptionsForGroup((string) $get('channel'))
                        : [])
                    ->visible(fn (Get $get): bool => filled($get('channel'))
                        && count(app(SchoolPaymentChannels::class)->accountOptionsForGroup((string) $get('channel'))) > 1)
                    ->required(fn (Get $get): bool => filled($get('channel'))
                        && count(app(SchoolPaymentChannels::class)->accountOptionsForGroup((string) $get('channel'))) > 1)
                    ->live(),
                FileUpload::make('evidence')->label('Transfer receipt or screenshot')->storeFiles(false)
                    ->helperText('PDF, JPG or PNG · up to 10 MB. Private to you and authorized school staff.')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(10240)->required()
                    ->validationMessages(['required' => 'Choose a PDF, JPG or PNG receipt.']),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('claimed_amount')->label('Amount paid')->numeric()->minValue(0.01)->prefix('PHP')->required()
                        ->helperText('Use the amount on your receipt.')
                        ->validationMessages(['min' => 'Enter an amount greater than zero.']),
                    DateTimePicker::make('paid_at')->label('Date and time paid')->timezone(DisplayDate::timezone())
                        ->helperText('Philippine Time (Asia/Manila)')->required()->seconds(false)
                        ->maxDate(fn () => DisplayDate::now()->addMinutes(5))
                        ->validationMessages([
                            'before_or_equal' => 'Payment date and time cannot be in the future (Philippine Time).',
                        ]),
                ]),
                TextInput::make('payment_reference')
                    ->label(fn (Get $get): string => self::referenceGuidanceForForm($get)['label'])
                    ->maxLength(255)
                    ->placeholder(fn (Get $get): string => self::referenceGuidanceForForm($get)['placeholder'])
                    ->helperText(fn (Get $get): string => self::referenceGuidanceForForm($get)['hint']),
            ]);
    }

    public static function proof(Action $action): Action
    {
        return self::submitReceiptAction($action);
    }

    /**
     * Resolve canonical evidence channel and immutable account snapshot from submitted modal data.
     *
     * @param  array<string, mixed>  $data
     * @return array{channel: string, snapshot: array<string, mixed>|null}
     */
    public static function resolveSubmissionChannel(array $data): array
    {
        $channels = app(SchoolPaymentChannels::class);
        $selectedGroup = (string) ($data['channel'] ?? '');
        $selectedAccountId = filled($data['channel_account_id'] ?? null)
            ? (string) $data['channel_account_id']
            : null;

        return [
            'channel' => $channels->resolveEvidenceChannel($selectedGroup, $selectedAccountId),
            'snapshot' => $channels->resolveAccountSnapshot($selectedGroup, $selectedAccountId),
        ];
    }

    /** @return array<string, HtmlString> */
    private static function digitalMethodOptionLabels(): array
    {
        $channels = app(SchoolPaymentChannels::class);
        $accounts = collect($channels->activeDigitalAccounts());
        $labels = [];

        foreach ($channels->digitalMethodOptions() as $key => $label) {
            $groupAccounts = $accounts->where('group', $key)->values();
            $provider = $groupAccounts->count() === 1
                ? (string) ($groupAccounts->first()['provider_or_bank'] ?? $label)
                : null;

            $labels[$key] = new HtmlString(Blade::render(
                '<span class="tala-payment-method-option"><x-payment-channel-mark :provider="$provider" :channel-type="$channelType" size="sm" /><span>{{ $label }}</span></span>',
                [
                    'provider' => $provider,
                    'channelType' => $key,
                    'label' => $label,
                ],
            ));
        }

        return $labels;
    }

    /** @return array<string, string> */
    private static function digitalMethodDescriptions(): array
    {
        $channels = app(SchoolPaymentChannels::class);
        $descriptions = [];

        foreach ($channels->digitalMethodOptions() as $key => $label) {
            $accounts = $channels->accountOptionsForGroup($key);
            $count = count($accounts);
            $descriptions[$key] = match ($key) {
                'bank_transfer' => $count > 0
                    ? 'InstaPay, PESONet, or deposit slip · '.$count.' '.str('account')->plural($count)
                    : 'InstaPay, PESONet, or bank deposit slip',
                default => $count > 0
                    ? 'GCash, Maya, or e-wallet screenshot · '.$count.' '.str('account')->plural($count)
                    : 'E-wallet transfer confirmation screenshot',
            };
        }

        return $descriptions;
    }

    /** @return array{label: string, placeholder: string, hint: string} */
    private static function referenceGuidanceForForm(Get $get): array
    {
        $channel = filled($get('channel')) ? (string) $get('channel') : null;

        if ($channel === null) {
            return SchoolPaymentChannels::referenceGuidance(null, null);
        }

        $accountId = filled($get('channel_account_id')) ? (string) $get('channel_account_id') : null;
        $snapshot = app(SchoolPaymentChannels::class)->resolveAccountSnapshot($channel, $accountId);

        return SchoolPaymentChannels::referenceGuidance($channel, $snapshot['provider_or_bank'] ?? null);
    }
}
