<?php

declare(strict_types=1);

namespace HetznerCloud;

use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** Reads and writes the WHMCS database. */
final class WhmcsPriceStore implements PriceStore
{
    /** WHMCS setting with the IDs of the products whose sales price sync has paused. */
    private const PAUSED = 'HetznerCloudPausedProducts';

    private const MONTHS = [
        'Monthly' => 1,
        'Quarterly' => 3,
        'Semi-Annually' => 6,
        'Annually' => 12,
        'Biennially' => 24,
        'Triennially' => 36,
    ];

    public function currencies(): array
    {
        $currencies = [];
        foreach (Capsule::table('tblcurrencies')->get() as $row) {
            $currencies[] = ['id' => (int) $row->id, 'code' => (string) $row->code, 'rate' => (float) $row->rate];
        }

        return $currencies;
    }

    public function products(): array
    {
        $paused = $this->paused();
        $products = [];
        $rows = Capsule::table('tblproducts')
            ->where('servertype', Module::NAME)
            ->where('paytype', 'recurring')
            ->where('retired', 0)
            ->get();
        foreach ($rows as $row) {
            $prices = [];
            foreach (Capsule::table('tblpricing')->where('type', 'product')->where('relid', $row->id)->get() as $price) {
                foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycle) {
                    $prices[(int) $price->currency][$cycle] = (float) $price->$cycle;
                }
            }
            $products[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'type' => trim((string) $row->configoption1),
                'location' => trim((string) $row->configoption2),
                'ipv4' => (string) $row->configoption6 !== 'on',
                'custom_choice' => $this->hasCustomChoice((int) $row->id),
                'stock_control' => (bool) $row->stockcontrol,
                'paused' => in_array((int) $row->id, $paused, true),
                'prices' => $prices,
            ];
        }

        return $products;
    }

    public function activeServices(): array
    {
        $services = [];
        $rows = Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->join('tblclients', 'tblclients.id', '=', 'tblhosting.userid')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblproducts.servertype', Module::NAME)
            ->where('tblhosting.domainstatus', 'Active')
            ->get([
                'tblhosting.id',
                'tblhosting.packageid',
                'tblhosting.amount',
                'tblhosting.billingcycle',
                'tblproducts.configoption1',
                'tblproducts.configoption2',
                'tblproducts.configoption6',
                'tblcurrencies.rate',
            ]);
        foreach ($rows as $row) {
            $months = self::MONTHS[(string) $row->billingcycle] ?? null;
            // Free and one-time services have no monthly income to compare.
            if ($months === null || (float) $row->rate <= 0 || $this->hasCustomChoice((int) $row->packageid)) {
                continue;
            }
            $services[] = [
                'id' => (int) $row->id,
                'type' => trim((string) $row->configoption1),
                'location' => trim((string) $row->configoption2),
                'ipv4' => (string) $row->configoption6 !== 'on',
                'monthly' => (float) $row->amount / $months / (float) $row->rate,
            ];
        }

        return $services;
    }

    public function setPrice(int $productId, int $currencyId, string $cycle, float $price): void
    {
        Capsule::table('tblpricing')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->where('currency', $currencyId)
            ->update([$cycle => number_format($price, 2, '.', '')]);
    }

    public function pauseSales(int $productId): void
    {
        // Recorded first: a product that is paused but not recorded would never be resumed.
        $this->savePaused(array_merge($this->paused(), [$productId]));
        Capsule::table('tblproducts')->where('id', $productId)->update(['stockcontrol' => 1, 'qty' => 0]);
    }

    public function resumeSales(int $productId): void
    {
        Capsule::table('tblproducts')->where('id', $productId)->update(['stockcontrol' => 0, 'qty' => 0]);
        $this->savePaused(array_diff($this->paused(), [$productId]));
    }

    private function hasCustomChoice(int $productId): bool
    {
        return Capsule::table('tblproductconfiglinks')
            ->join('tblproductconfigoptions', 'tblproductconfigoptions.gid', '=', 'tblproductconfiglinks.gid')
            ->where('tblproductconfiglinks.pid', $productId)
            ->where(static function ($query): void {
                $query->where('optionname', 'like', 'Server Type%')->orWhere('optionname', 'like', 'Location%');
            })
            ->exists();
    }

    /** @return array<int, int> */
    private function paused(): array
    {
        return array_map('intval', array_filter(explode(',', (string) Setting::getValue(self::PAUSED))));
    }

    /** @param array<int, int> $ids */
    private function savePaused(array $ids): void
    {
        Setting::setValue(self::PAUSED, implode(',', array_unique($ids)));
    }
}
