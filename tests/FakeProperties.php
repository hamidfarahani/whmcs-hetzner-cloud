<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

/** In-memory version of the WHMCS service properties object. */
final class FakeProperties
{
    /** @var array<string, string> */
    public array $values = [];

    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    /** @param array<string, string> $values */
    public function save(array $values): void
    {
        $this->values = $values + $this->values;
    }
}
