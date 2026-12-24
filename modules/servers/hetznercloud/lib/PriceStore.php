<?php

declare(strict_types=1);

namespace HetznerCloud;

/** The WHMCS data that price sync reads and writes. */
interface PriceStore
{
    /** @return array<int, array{id: int, code: string, rate: float}> rates relative to the default currency */
    public function currencies(): array;

    /**
     * @return array<int, array{
     *     id: int, name: string, type: string, location: string, ipv4: bool, custom_choice: bool,
     *     stock_control: bool, paused: bool, prices: array<int, array<string, float>>
     * }>
     */
    public function products(): array;

    /**
     * @return array<int, array{id: int, type: string, location: string, ipv4: bool, monthly: float}>
     *     income per month in the default currency
     */
    public function activeServices(): array;

    public function setPrice(int $productId, int $currencyId, string $cycle, float $price): void;

    public function pauseSales(int $productId): void;

    public function resumeSales(int $productId): void;
}
