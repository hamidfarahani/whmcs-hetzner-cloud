<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

use HetznerCloud\PriceStore;

/** In-memory WHMCS products and services. */
final class FakePriceStore implements PriceStore
{
    /** @var array<int, array{id: int, code: string, rate: float}> */
    public array $currencies = [
        ['id' => 1, 'code' => 'USD', 'rate' => 1.0],
        ['id' => 3, 'code' => 'EUR', 'rate' => 0.8],
    ];

    /** @var array<int, array<string, mixed>> */
    public array $products = [];

    /** @var array<int, array<string, mixed>> */
    public array $services = [];

    /** @var array<int, string> */
    public array $writes = [];

    public function currencies(): array
    {
        return $this->currencies;
    }

    public function products(): array
    {
        return $this->products;
    }

    public function activeServices(): array
    {
        return $this->services;
    }

    public function setPrice(int $productId, int $currencyId, string $cycle, float $price): void
    {
        $this->writes[] = sprintf('%d/%d/%s=%.2f', $productId, $currencyId, $cycle, $price);
    }

    public function pauseSales(int $productId): void
    {
        $this->writes[] = "pause $productId";
    }

    public function resumeSales(int $productId): void
    {
        $this->writes[] = "resume $productId";
    }
}
