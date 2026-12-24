<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

use HetznerCloud\Module;
use HetznerCloud\ModuleException;
use HetznerCloud\PriceSync;
use HetznerCloud\PriceSyncJob;

final class PriceSyncTest extends ModuleTestCase
{
    private FakePriceStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new FakePriceStore();
    }

    public function testAddsTheMarginToServerAndIpv4InEveryCurrency(): void
    {
        // (15.50 + 0.50) EUR / 0.8 = 20.00 USD, plus 10%.
        $this->store->products = [self::product(['prices' => [1 => ['monthly' => 20.0], 3 => ['monthly' => 16.0]]])];

        $report = $this->sync();

        self::assertSame(['55/1/monthly=22.00', '55/3/monthly=17.60'], $this->store->writes);
        self::assertSame([], $report['alerts']);
    }

    public function testDryRunReportsWithoutWriting(): void
    {
        $this->store->products = [self::product()];

        $report = $this->sync(apply: false);

        self::assertSame(['CPX22: USD monthly 20.00 -> 22.00'], $report['changes']);
        self::assertSame([], $this->store->writes);
    }

    public function testLongerCyclesAreMultipliedAndDisabledCyclesStayDisabled(): void
    {
        $this->store->products = [self::product(['prices' => [
            1 => ['monthly' => -1.0, 'quarterly' => 60.0, 'annually' => 250.0, 'biennially' => -1.0],
        ]])];

        $this->sync();

        self::assertSame(['55/1/quarterly=66.00', '55/1/annually=264.00'], $this->store->writes);
    }

    public function testPricesAreRoundedUpToACent(): void
    {
        $this->store->products = [self::product(['prices' => [1 => ['monthly' => 20.0]]])];

        $this->sync(margin: 3.333);

        // 20.6666 rounds up, while an exact amount must not gain a cent.
        self::assertSame(['55/1/monthly=20.67'], $this->store->writes);
    }

    public function testADifferenceOfOneCentIsIgnored(): void
    {
        $this->store->products = [self::product(['prices' => [1 => ['monthly' => 21.99]]])];

        self::assertSame([], $this->sync()['changes']);
    }

    public function testLargeChangesKeepAllPricesOfTheProduct(): void
    {
        $this->store->products = [self::product(['prices' => [1 => ['monthly' => 20.0], 3 => ['monthly' => 9.0]]])];

        $report = $this->sync();

        self::assertSame([], $this->store->writes);
        self::assertStringContainsString('EUR monthly would go from 9.00 to 17.60', $report['alerts'][0]);
    }

    public function testProductsWithoutIpv4DoNotPayForIt(): void
    {
        $this->store->products = [self::product(['ipv4' => false])];

        $this->sync();

        // 15.50 / 0.8 = 19.375, plus 10% = 21.3125.
        self::assertSame(['55/1/monthly=21.32'], $this->store->writes);
    }

    public function testWithoutALocationTheMostExpensiveOneCounts(): void
    {
        $this->store->products = [self::product(['location' => '', 'prices' => [1 => ['monthly' => 25.0]]])];

        $this->sync();

        // fsn1: (18.50 + 0.50) / 0.8 = 23.75, plus 10% = 26.125.
        self::assertSame(['55/1/monthly=26.13'], $this->store->writes);
    }

    public function testVatCanBeIncluded(): void
    {
        $this->store->products = [self::product(['prices' => [1 => ['monthly' => 25.0]]])];

        $this->sync(vat: true);

        // (18.445 + 0.595) / 0.8 = 23.80, plus 10%.
        self::assertSame(['55/1/monthly=26.18'], $this->store->writes);
    }

    public function testUnknownTypeKeepsItsPriceAndIsReported(): void
    {
        $this->store->products = [self::product(['type' => 'cx11'])];

        $report = $this->sync();

        self::assertSame(['pause 55'], $this->store->writes);
        self::assertStringContainsString('no price for cx11 in hel1', $report['alerts'][0]);
    }

    public function testSoldOutTypesArePausedAndResumed(): void
    {
        $priced = ['prices' => [1 => ['monthly' => 22.0]]];
        $this->store->products = [
            self::product($priced),
            self::product(['id' => 56, 'paused' => true, 'stock_control' => true] + $priced),
            self::product(['id' => 57, 'stock_control' => true] + $priced),
        ];
        $this->sync(available: false);
        self::assertSame(['pause 55'], $this->store->writes);

        $this->store->writes = [];
        $this->sync(available: true);
        self::assertSame(['resume 56'], $this->store->writes);
    }

    public function testMissingAvailabilityLeavesSalesAlone(): void
    {
        $priced = ['prices' => [1 => ['monthly' => 22.0]]];
        $this->store->products = [self::product($priced), self::product(['id' => 56, 'paused' => true] + $priced)];

        $this->sync(available: null);

        self::assertSame([], $this->store->writes);
    }

    public function testProductsWithACustomerChoiceAreSkipped(): void
    {
        $this->store->products = [self::product(['custom_choice' => true])];

        $report = $this->sync(available: false);

        self::assertSame([], $this->store->writes);
        self::assertStringContainsString('skipped', $report['alerts'][0]);
    }

    public function testReportsServicesThatNoLongerCoverTheirCost(): void
    {
        $service = ['type' => 'cpx22', 'location' => 'hel1', 'ipv4' => true];
        $this->store->services = [
            ['id' => 1, 'monthly' => 19.99] + $service,
            ['id' => 2, 'monthly' => 20.0] + $service,
        ];

        $alerts = $this->sync()['alerts'];

        self::assertCount(1, $alerts);
        self::assertStringContainsString('Service #1 (cpx22) brings in 19.99', $alerts[0]);
    }

    public function testAnApiFailureWritesNothing(): void
    {
        $this->store->products = [self::product()];
        $this->http->expect('GET', '/pricing', 200, self::pricing())
            ->expectError('GET', '/server_types', 403, 'forbidden');

        try {
            $this->priceSync()->run(true);
            self::fail('Expected an exception');
        } catch (ModuleException) {
            self::assertSame([], $this->store->writes);
        }
    }

    public function testAnUnknownCurrencyWritesNothing(): void
    {
        $this->store->products = [self::product()];
        $this->store->currencies = [['id' => 1, 'code' => 'USD', 'rate' => 1.0]];

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('add the currency "EUR"');
        $this->sync();
    }

    public function testAZeroPriceFromTheApiIsRejected(): void
    {
        $pricing = self::pricing();
        $pricing['pricing']['server_types'][0]['prices'][0]['price_monthly']['net'] = '0.0000';
        $this->http->expect('GET', '/pricing', 200, $pricing)
            ->expect('GET', '/server_types', 200, self::types(true));

        $this->expectException(ModuleException::class);
        $this->priceSync()->run(true);
    }

    public function testConfigIsOffByDefaultAndTheExampleIsValid(): void
    {
        self::assertFalse(PriceSyncJob::config('/nonexistent/pricing.php')['enabled']);
        self::assertSame(
            ['enabled' => false, 'margin' => 10.0, 'max_change' => 25.0, 'include_vat' => false],
            PriceSyncJob::config(__DIR__ . '/../modules/servers/hetznercloud/pricing.example.php')
        );
    }

    /** @return array{changes: array<int, string>, alerts: array<int, string>} */
    private function sync(
        bool $apply = true,
        float $margin = 10,
        bool $vat = false,
        ?bool $available = true
    ): array {
        $this->http->expect('GET', '/pricing', 200, self::pricing())
            ->expect('GET', '/server_types', 200, self::types($available));

        return $this->priceSync($margin, $vat)->run($apply);
    }

    private function priceSync(float $margin = 10, bool $vat = false): PriceSync
    {
        return new PriceSync(Module::api($this->params()), $this->store, $margin, 25, $vat);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function product(array $overrides = []): array
    {
        return $overrides + [
            'id' => 55,
            'name' => 'CPX22',
            'type' => 'cpx22',
            'location' => 'hel1',
            'ipv4' => true,
            'custom_choice' => false,
            'stock_control' => false,
            'paused' => false,
            'prices' => [1 => ['monthly' => 20.0]],
        ];
    }

    /** @return array<string, mixed> */
    private static function pricing(): array
    {
        $price = static fn (string $location, string $net, string $gross) => [
            'location' => $location,
            'price_monthly' => ['net' => $net, 'gross' => $gross],
        ];

        return ['pricing' => [
            'currency' => 'EUR',
            'server_types' => [[
                'id' => 1,
                'name' => 'cpx22',
                'prices' => [$price('hel1', '15.5000', '18.4450'), $price('fsn1', '18.5000', '22.0150')],
            ]],
            'primary_ips' => [
                ['type' => 'ipv6', 'prices' => []],
                ['type' => 'ipv4', 'prices' => [$price('hel1', '0.5000', '0.5950'), $price('fsn1', '0.5000', '0.5950')]],
            ],
        ]];
    }

    /** @return array<string, mixed> */
    private static function types(?bool $available): array
    {
        $location = static fn (string $name) => ['name' => $name, 'deprecation' => null]
            + ($available === null ? [] : ['available' => $available]);

        return ['server_types' => [['id' => 1, 'name' => 'cpx22', 'locations' => [$location('hel1'), $location('fsn1')]]]];
    }
}
