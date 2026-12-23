<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

use HetznerCloud\Module;
use PHPUnit\Framework\TestCase;

abstract class ModuleTestCase extends TestCase
{
    protected const TOKEN = 'test-token-value';

    protected FakeTransport $http;
    protected FakeProperties $properties;
    protected string $serviceStatus = 'Active';
    protected int $slept = 0;

    protected function setUp(): void
    {
        $this->http = new FakeTransport();
        $this->properties = new FakeProperties();
        Module::$transportFactory = fn () => $this->http;
        Module::$sleep = function (int $seconds): void {
            $this->slept += $seconds;
        };
        $GLOBALS['moduleLog'] = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function assertPostConditions(): void
    {
        $this->http->assertDone();
        // Holds for every scenario: no secret may reach the Module Log.
        $log = json_encode(array_map(
            static fn (array $entry) => array_diff_key($entry, ['secrets' => true]),
            $GLOBALS['moduleLog']
        ));
        foreach ([self::TOKEN, 'r00t-secret', 'vnc-secret', 'wss://', 'cloud-config'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $log);
        }
    }

    protected function linkServer(int $id = 42): void
    {
        $this->properties->values['Hetzner Server ID'] = (string) $id;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function params(array $overrides = []): array
    {
        return $overrides + [
            'serviceid' => 12,
            'domain' => 'web.example.com',
            'serverpassword' => self::TOKEN,
            'configoption1' => 'cax11',
            'configoption2' => 'fsn1',
            'configoption3' => 'ubuntu-24.04',
            'configoptions' => [],
            'customfields' => [],
            'model' => (object) [
                'domainStatus' => $this->serviceStatus,
                'serviceProperties' => $this->properties,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected static function server(string $status = 'running', array $overrides = []): array
    {
        return ['server' => $overrides + [
            'id' => 42,
            'name' => 'web.example.com',
            'status' => $status,
            'labels' => ['whmcs-service' => 's12'],
            'volumes' => [],
            'primary_disk_size' => 40,
            'outgoing_traffic' => 1099511627776,
            'ingoing_traffic' => 1073741824,
            'included_traffic' => 21990232555520,
            'server_type' => [
                'id' => 45, 'name' => 'cax11', 'cores' => 2, 'memory' => 4, 'disk' => 40, 'architecture' => 'arm',
            ],
            'location' => ['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE'],
            'image' => ['description' => 'Ubuntu 24.04'],
            'public_net' => [
                'ipv4' => ['id' => 7, 'ip' => '192.0.2.10'],
                'ipv6' => ['id' => 8, 'ip' => '2001:db8::/64'],
            ],
        ]];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    protected static function action(string $status = 'success', array $extra = []): array
    {
        $error = $status === 'error' ? ['code' => 'action_failed', 'message' => 'Action failed'] : null;

        return $extra + ['action' => ['id' => 99, 'status' => $status, 'error' => $error]];
    }
}
