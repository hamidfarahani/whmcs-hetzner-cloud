<?php

declare(strict_types=1);

namespace HetznerCloud;

/**
 * Keeps product prices at Hetzner's current cost plus a margin, and stops sales of sold-out types.
 *
 * Only prices for new orders are changed. Existing services keep their price; those that no longer
 * cover their cost are reported instead.
 */
final class PriceSync
{
    /** Months in each WHMCS billing cycle, by its column in tblpricing. */
    private const CYCLES = [
        'monthly' => 1,
        'quarterly' => 3,
        'semiannually' => 6,
        'annually' => 12,
        'biennially' => 24,
        'triennially' => 36,
    ];

    /**
     * @param float $margin percentage added to the cost
     * @param float $maxChange percentage by which a price may move without a person approving it
     */
    public function __construct(
        private readonly HetznerClient $api,
        private readonly PriceStore $store,
        private readonly float $margin,
        private readonly float $maxChange,
        private readonly bool $includeVat = false
    ) {
        if ($margin < 0 || $maxChange <= 0) {
            throw new ModuleException('Price sync: the margin cannot be negative and max_change must be positive.');
        }
    }

    /**
     * @return array{changes: array<int, string>, alerts: array<int, string>}
     */
    public function run(bool $apply): array
    {
        // Everything is read before anything is written, so an API failure changes nothing.
        $pricing = $this->api->get('/pricing')['pricing'] ?? [];
        $types = $this->api->all('/server_types', 'server_types');
        $rates = $this->store->currencies();
        $currency = (string) ($pricing['currency'] ?? '');
        $source = null;
        foreach ($rates as $rate) {
            if ($rate['code'] === $currency) {
                $source = $rate['rate'];
            }
        }
        if ($source === null || $source <= 0) {
            throw new ModuleException("Price sync: add the currency \"$currency\" to WHMCS, with its exchange rate.");
        }

        $costs = $this->costs($pricing, $source);
        $available = $this->availability($types);
        $report = ['changes' => [], 'alerts' => []];
        foreach ($this->store->products() as $product) {
            $this->syncProduct($product, $costs, $available, $rates, $apply, $report);
        }
        foreach ($this->store->activeServices() as $service) {
            $cost = $this->cost($costs, $service['type'], $service['location'], $service['ipv4']);
            if ($cost !== null && $service['monthly'] < $cost) {
                $report['alerts'][] = sprintf(
                    'Service #%d (%s) brings in %.2f a month but costs about %.2f at current prices.',
                    $service['id'],
                    $service['type'],
                    $service['monthly'],
                    $cost
                );
            }
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $costs
     * @param array<string, array<string, bool|null>> $available
     * @param array<int, array{id: int, code: string, rate: float}> $rates
     * @param array{changes: array<int, string>, alerts: array<int, string>} $report
     */
    private function syncProduct(
        array $product,
        array $costs,
        array $available,
        array $rates,
        bool $apply,
        array &$report
    ): void {
        $name = $product['name'];
        if ($product['custom_choice']) {
            $report['alerts'][] = "$name: skipped, because customers choose its server type or location.";

            return;
        }

        $this->syncSales($product, $available, $apply, $report);

        $cost = $this->cost($costs, $product['type'], $product['location'], $product['ipv4']);
        if ($cost === null) {
            $where = $product['location'] === '' ? 'any location' : $product['location'];
            $report['alerts'][] = "$name: Hetzner lists no price for {$product['type']} in $where. Price kept.";

            return;
        }

        $monthly = $cost * (1 + $this->margin / 100);
        $updates = [];
        foreach ($rates as $rate) {
            foreach (self::CYCLES as $cycle => $months) {
                $old = $product['prices'][$rate['id']][$cycle] ?? -1.0;
                // WHMCS stores a disabled billing cycle as -1.
                if ($old < 0) {
                    continue;
                }
                $new = self::roundUp($monthly * $months * $rate['rate']);
                // WHMCS's own currency update rounds differently; a cent is not worth a daily change.
                if (abs($new - $old) < 0.015) {
                    continue;
                }
                if ($old > 0 && abs($new - $old) / $old * 100 > $this->maxChange) {
                    $report['alerts'][] = sprintf(
                        '%s: %s %s would go from %.2f to %.2f, over the %s%% limit. All its prices were kept.',
                        $name,
                        $rate['code'],
                        $cycle,
                        $old,
                        $new,
                        $this->maxChange
                    );

                    return;
                }
                $updates[] = [$rate, $cycle, $old, $new];
            }
        }
        foreach ($updates as [$rate, $cycle, $old, $new]) {
            if ($apply) {
                $this->store->setPrice($product['id'], $rate['id'], $cycle, $new);
            }
            $report['changes'][] = sprintf('%s: %s %s %.2f -> %.2f', $name, $rate['code'], $cycle, $old, $new);
        }
    }

    /**
     * Pauses only products the admin sells without stock control, and resumes only what it paused.
     *
     * @param array<string, mixed> $product
     * @param array<string, array<string, bool|null>> $available
     * @param array{changes: array<int, string>, alerts: array<int, string>} $report
     */
    private function syncSales(array $product, array $available, bool $apply, array &$report): void
    {
        $locations = $available[$product['type']] ?? [];
        if ($product['location'] !== '') {
            // A location that is no longer listed does not offer the type any more.
            $states = [array_key_exists($product['location'], $locations) ? $locations[$product['location']] : false];
        } else {
            $states = $locations === [] ? [false] : array_values($locations);
        }
        if (!in_array(true, $states, true) && in_array(null, $states, true)) {
            return; // The API did not say, so leave sales as they are.
        }
        $canSell = in_array(true, $states, true);

        if (!$canSell && !$product['paused'] && !$product['stock_control']) {
            if ($apply) {
                $this->store->pauseSales($product['id']);
            }
            $report['changes'][] = "{$product['name']}: sold out at Hetzner, sales paused";
        } elseif ($canSell && $product['paused']) {
            if ($apply) {
                $this->store->resumeSales($product['id']);
            }
            $report['changes'][] = "{$product['name']}: available again, sales resumed";
        }
    }

    /**
     * @param array<string, mixed> $pricing
     *
     * @return array{types: array<string, array<string, float>>, ipv4: array<string, float>} in the default currency
     */
    private function costs(array $pricing, float $source): array
    {
        $costs = ['types' => [], 'ipv4' => []];
        foreach ($pricing['server_types'] ?? [] as $type) {
            foreach ($type['prices'] ?? [] as $price) {
                $costs['types'][$type['name']][$price['location']] = $this->amount($price) / $source;
            }
        }
        foreach ($pricing['primary_ips'] ?? [] as $ip) {
            if (($ip['type'] ?? '') === 'ipv4') {
                foreach ($ip['prices'] ?? [] as $price) {
                    $costs['ipv4'][$price['location']] = $this->amount($price) / $source;
                }
            }
        }

        return $costs;
    }

    /** @param array<string, mixed> $price */
    private function amount(array $price): float
    {
        $value = $price['price_monthly'][$this->includeVat ? 'gross' : 'net'] ?? null;
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new ModuleException('Price sync: Hetzner returned a price that is not a positive number.');
        }

        return (float) $value;
    }

    /**
     * Without a fixed location Hetzner chooses one, so the most expensive location counts.
     *
     * @param array<string, mixed> $costs
     */
    private function cost(array $costs, string $type, string $location, bool $ipv4): ?float
    {
        $totals = [];
        foreach ($costs['types'][$type] ?? [] as $place => $server) {
            if ($location !== '' && $place !== $location) {
                continue;
            }
            if ($ipv4 && !isset($costs['ipv4'][$place])) {
                return null;
            }
            $totals[] = $server + ($ipv4 ? $costs['ipv4'][$place] : 0.0);
        }

        return $totals === [] ? null : max($totals);
    }

    /**
     * @param array<int, array<string, mixed>> $types
     *
     * @return array<string, array<string, bool|null>> null when the API does not say
     */
    private function availability(array $types): array
    {
        $result = [];
        foreach ($types as $type) {
            foreach ($type['locations'] ?? [] as $location) {
                $state = $location['available'] ?? null;
                $result[$type['name']][$location['name']] = is_bool($state) ? $state : null;
            }
        }

        return $result;
    }

    private static function roundUp(float $value): float
    {
        // The inner round removes floating-point noise that would otherwise add a cent.
        return ceil(round($value * 100, 4)) / 100;
    }
}
