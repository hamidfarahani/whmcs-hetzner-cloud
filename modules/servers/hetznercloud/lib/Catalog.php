<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Live lists of what can be ordered from Hetzner. */
final class Catalog
{
    public function __construct(private readonly HetznerClient $api)
    {
    }

    /** @return array<string, string> */
    public function serverTypes(): array
    {
        $options = [];
        foreach ($this->api->all('/server_types', 'server_types') as $type) {
            $locations = [];
            foreach ($type['locations'] ?? [] as $location) {
                if (($location['deprecation'] ?? null) === null) {
                    $locations[] = $location['name'];
                }
            }
            if ($locations === []) {
                continue;
            }
            $options[$type['name']] = sprintf(
                '%s - %s vCPU, %s GB RAM, %s GB disk, %s (%s)',
                strtoupper($type['name']),
                $type['cores'],
                $type['memory'],
                $type['disk'],
                $type['architecture'],
                implode(', ', $locations)
            );
        }

        return $options;
    }

    /** @return array<string, string> */
    public function locations(): array
    {
        $options = [];
        foreach ($this->api->all('/locations', 'locations') as $location) {
            $options[$location['name']] = sprintf(
                '%s - %s, %s',
                $location['name'],
                $location['city'],
                $location['country']
            );
        }

        return $options;
    }

    /** @return array<string, string> images an admin may put on a product, including own snapshots */
    public function images(): array
    {
        $options = [];
        foreach ($this->publicImages([]) as $image) {
            $options[$image['name']][] = $image;
        }
        foreach ($options as $name => $variants) {
            $options[$name] = sprintf(
                '%s (%s)',
                $variants[0]['description'],
                implode(', ', array_unique(array_column($variants, 'architecture')))
            );
        }
        foreach ($this->api->all('/images', 'images', ['type' => 'snapshot', 'status' => 'available']) as $image) {
            $options[(string) $image['id']] = sprintf(
                'Snapshot: %s (%s)',
                $image['description'],
                $image['architecture']
            );
        }

        return $options;
    }

    /**
     * Images a customer may reinstall with. Snapshots and backups are left out on purpose:
     * they belong to the reseller's project and can hold another customer's data.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, string>
     */
    public function rebuildImages(array $server): array
    {
        $options = [];
        $disk = (float) ($server['primary_disk_size'] ?? $server['server_type']['disk'] ?? 0);
        foreach ($this->publicImages(['architecture' => $server['server_type']['architecture']]) as $image) {
            if ((float) $image['disk_size'] <= $disk) {
                $options[$image['name']] = (string) $image['description'];
            }
        }
        natcasesort($options);

        return $options;
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<int, array<string, mixed>>
     */
    private function publicImages(array $query): array
    {
        $images = [];
        foreach (['system', 'app'] as $type) {
            $found = $this->api->all('/images', 'images', $query + ['type' => $type, 'status' => 'available']);
            foreach ($found as $image) {
                if (($image['name'] ?? null) !== null && ($image['deprecation'] ?? null) === null) {
                    $images[] = $image;
                }
            }
        }

        return $images;
    }
}
