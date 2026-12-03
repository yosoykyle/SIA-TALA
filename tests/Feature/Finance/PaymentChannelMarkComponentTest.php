<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Actions\Finance\SchoolPaymentChannels;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class PaymentChannelMarkComponentTest extends TestCase
{
    public function test_renders_local_inline_svg_brand_marks_for_all_configured_providers(): void
    {
        $expectedBrandClasses = [
            'GCash' => ['tala-payment-mark--gcash', 'tala-payment-mark--ewallet'],
            'Maya' => ['tala-payment-mark--maya', 'tala-payment-mark--ewallet'],
            'GoTyme Bank' => ['tala-payment-mark--gotyme', 'tala-payment-mark--ewallet'],
            'GrabPay' => ['tala-payment-mark--grabpay', 'tala-payment-mark--ewallet'],
            'ShopeePay' => ['tala-payment-mark--shopeepay', 'tala-payment-mark--ewallet'],
            'PalawanPay' => ['tala-payment-mark--palawanpay', 'tala-payment-mark--ewallet'],
            'Coins.ph' => ['tala-payment-mark--coinsph', 'tala-payment-mark--ewallet'],
            'Other e-wallet' => ['tala-payment-mark--ewallet_fallback', 'tala-payment-mark--ewallet'],
            'Land Bank of the Philippines' => ['tala-payment-mark--landbank', 'tala-payment-mark--bank'],
            'BDO Unibank' => ['tala-payment-mark--bdo', 'tala-payment-mark--bank'],
            'Bank of the Philippine Islands (BPI)' => ['tala-payment-mark--bpi', 'tala-payment-mark--bank'],
            'Metrobank' => ['tala-payment-mark--metrobank', 'tala-payment-mark--bank'],
            'UnionBank' => ['tala-payment-mark--unionbank', 'tala-payment-mark--bank'],
            'Security Bank' => ['tala-payment-mark--securitybank', 'tala-payment-mark--bank'],
            'Philippine National Bank (PNB)' => ['tala-payment-mark--pnb', 'tala-payment-mark--bank'],
            'RCBC' => ['tala-payment-mark--rcbc', 'tala-payment-mark--bank'],
            'Chinabank' => ['tala-payment-mark--chinabank', 'tala-payment-mark--bank'],
            'Development Bank of the Philippines (DBP)' => ['tala-payment-mark--dbp', 'tala-payment-mark--bank'],
            'Cash (Campus Cashier)' => ['tala-payment-mark--cash', 'tala-payment-mark--cash'],
        ];

        foreach (SchoolPaymentChannels::eWalletPresets() as $provider) {
            $this->assertArrayHasKey($provider, $expectedBrandClasses);
        }

        foreach (SchoolPaymentChannels::bankPresets() as $bank) {
            $this->assertArrayHasKey($bank, $expectedBrandClasses);
        }

        $svgFingerprints = [];

        foreach ($expectedBrandClasses as $provider => [$expectedClass, $expectedCategoryClass]) {
            $channelType = in_array($provider, SchoolPaymentChannels::bankPresets(), true)
                ? 'bank_transfer'
                : ($provider === 'Cash (Campus Cashier)' ? 'cash' : 'e_wallets');

            $html = Blade::render(
                '<x-payment-channel-mark :provider="$provider" :channel-type="$channelType" />',
                ['provider' => $provider, 'channelType' => $channelType],
            );

            $this->assertStringContainsString('tala-payment-mark', $html);
            $this->assertStringContainsString($expectedClass, $html);
            $this->assertStringContainsString($expectedCategoryClass, $html);
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringContainsString('stroke="currentColor"', $html);
            $this->assertStringContainsString('stroke-width="1.75"', $html);
            $this->assertStringContainsString('aria-hidden="true"', $html);
            $this->assertStringNotContainsString('<text', $html);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringNotContainsString('http://', $html);
            $this->assertStringNotContainsString('https://', $html);

            preg_match('/<svg\b[^>]*>.*?<\/svg>/s', $html, $matches);
            $this->assertNotEmpty($matches[0] ?? null, "Expected SVG markup for {$provider}");
            $svgFingerprints[$provider] = preg_replace('/\s+/', ' ', trim($matches[0]));
        }

        $this->assertCount(
            count($expectedBrandClasses),
            array_unique(array_values($svgFingerprints)),
            'Each configured payment channel provider must render a distinct vector silhouette.',
        );

        $bankFallback = Blade::render('<x-payment-channel-mark provider="Rural Bank of Cavite" channel-type="bank_transfer" />');
        $this->assertStringContainsString('tala-payment-mark--bank_fallback', $bankFallback);
        $this->assertStringContainsString('tala-payment-mark--bank', $bankFallback);
        $this->assertStringNotContainsString('<text', $bankFallback);
    }

    public function test_how_to_pay_renders_distinct_provider_marks_on_account_cards(): void
    {
        $display = app(SchoolPaymentChannels::class)->forDisplay([
            'bank_transfer' => [
                'enabled' => true,
                'accounts' => [[
                    'id' => 'bank-1',
                    'bank_name' => 'BDO Unibank',
                    'branch' => 'Main',
                    'account_name' => 'Servitech Institute Asia Inc.',
                    'account_number' => '0012-3456-7890',
                ]],
            ],
            'e_wallets' => [
                'enabled' => true,
                'accounts' => [
                    [
                        'id' => 'wallet-1',
                        'provider' => 'GCash',
                        'account_name' => 'Servitech Institute Asia Inc.',
                        'account_number' => '0917 123 4567',
                    ],
                    [
                        'id' => 'wallet-2',
                        'provider' => 'Maya',
                        'account_name' => 'Servitech Institute Asia Inc.',
                        'account_number' => '0918 765 4321',
                    ],
                ],
            ],
            'cash' => [
                'enabled' => true,
                'location' => 'Campus Cashier Window',
            ],
        ]);

        $html = Blade::render(
            '@include("filament.student.pages.how-to-pay", ["display" => $display, "variant" => "page"])',
            ['display' => $display],
        );

        $this->assertStringContainsString('tala-payment-mark--bdo', $html);
        $this->assertStringContainsString('tala-payment-mark--gcash', $html);
        $this->assertStringContainsString('tala-payment-mark--maya', $html);
        $this->assertStringContainsString('tala-payment-mark--cash', $html);
    }
}
