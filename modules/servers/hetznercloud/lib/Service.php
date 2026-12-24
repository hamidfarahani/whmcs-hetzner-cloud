<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Typed access to the $params array WHMCS passes to every module function. */
final class Service
{
    public const SERVER_ID = 'Hetzner Server ID';
    public const STATE = 'Hetzner Module State';

    /** @param array<string, mixed> $params */
    public function __construct(private readonly array $params)
    {
    }

    /** Identifies the service (or product addon) in Hetzner labels, e.g. "s12" or "s12-a5". */
    public function key(): string
    {
        $key = 's' . (int) ($this->params['serviceid'] ?? 0);
        $addon = (int) ($this->params['addonId'] ?? 0);

        return $addon > 0 ? $key . '-a' . $addon : $key;
    }

    public function domain(): string
    {
        return trim((string) ($this->params['domain'] ?? ''));
    }

    /** A product setting, by its 1-based position in hetznercloud_ConfigOptions(). */
    public function setting(int $number): string
    {
        return trim((string) ($this->params['configoption' . $number] ?? ''));
    }

    /** A product setting the customer may override with a WHMCS Configurable Option. */
    public function choice(int $number, string $configurableOption): string
    {
        $value = trim((string) ($this->params['configoptions'][$configurableOption] ?? ''));

        return $value !== '' ? $value : $this->setting($number);
    }

    public function customField(string $name): string
    {
        return trim((string) ($this->params['customfields'][$name] ?? ''));
    }

    public function serverId(): int
    {
        return (int) $this->property(self::SERVER_ID);
    }

    public function isActive(): bool
    {
        $model = $this->params['model'] ?? null;
        if (!is_object($model)) {
            return false;
        }

        // Services expose domainStatus, product addons expose status.
        return (string) ($model->domainStatus ?? $model->status ?? '') === 'Active';
    }

    /** @return array<string, mixed> progress that must survive a failed or interrupted module command */
    public function state(): array
    {
        $state = json_decode(html_entity_decode($this->property(self::STATE), ENT_QUOTES), true);

        return is_array($state) ? $state : [];
    }

    /** @param array<string, mixed> $state */
    public function saveState(array $state): void
    {
        $this->save([self::STATE => $state === [] ? '' : (string) json_encode($state)]);
    }

    /** @param array<string, string> $properties */
    public function save(array $properties): void
    {
        $this->properties()->save($properties);
    }

    /** Service properties only reach a custom field, but emails read the service's own IP column. */
    public function saveIp(string $ip): void
    {
        $this->save(['Dedicated IP' => $ip]);
        if ((int) ($this->params['addonId'] ?? 0) === 0 && class_exists('\WHMCS\Database\Capsule')) {
            \WHMCS\Database\Capsule::table('tblhosting')
                ->where('id', (int) ($this->params['serviceid'] ?? 0))
                ->update(['dedicatedip' => $ip]);
        }
    }

    private function property(string $name): string
    {
        return trim((string) $this->properties()->get($name));
    }

    private function properties(): object
    {
        $properties = $this->params['model']->serviceProperties ?? null;
        if (!is_object($properties)) {
            throw new ModuleException('WHMCS did not provide the service record.');
        }

        return $properties;
    }
}
