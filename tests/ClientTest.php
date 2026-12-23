<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

use HetznerCloud\ApiException;

/** API client behaviour, product options and Test Connection. */
final class ClientTest extends ModuleTestCase
{
    public function testTestConnection(): void
    {
        $this->http
            ->expect('GET', '/locations', 200, ['locations' => []])
            ->expectError('GET', '/locations', 401, 'unauthorized');

        self::assertSame(['success' => true, 'error' => ''], hetznercloud_TestConnection($this->params()));
        $failed = hetznercloud_TestConnection($this->params());
        self::assertFalse($failed['success']);
        self::assertStringContainsString('unauthorized', $failed['error']);
    }

    public function testEveryAttemptIsLoggedIncludingRetriedReads(): void
    {
        $this->http
            ->expectTimeout('GET', '/locations')
            ->expectRaw('GET', '/locations', 502, '<html>bad gateway</html>')
            ->expect('GET', '/locations', 200, ['locations' => []]);

        self::assertTrue(hetznercloud_TestConnection($this->params())['success']);
        self::assertCount(3, $GLOBALS['moduleLog']);
        self::assertSame('GET /locations', $GLOBALS['moduleLog'][0]['action']);
        self::assertSame([self::TOKEN], $GLOBALS['moduleLog'][0]['secrets']);
    }

    public function testWritesAreRetriedOnlyWhenHetznerRejectedThem(): void
    {
        $this->linkServer();
        $this->http
            ->expectError('POST', '/servers/42/actions/reboot', 423, 'locked')
            ->expect('POST', '/servers/42/actions/reboot', 201, self::action());
        self::assertSame('success', hetznercloud_adminReboot($this->params()));

        $this->http->expectError('POST', '/servers/42/actions/reboot', 504, 'timeout');
        self::assertStringContainsString('timeout', hetznercloud_adminReboot($this->params()));
    }

    public function testInvalidJsonIsAnError(): void
    {
        $this->http->expectRaw('GET', '/locations', 200, 'oops');
        self::assertFalse(hetznercloud_TestConnection($this->params())['success']);
    }

    public function testConfigOptionsAreLoadedFromTheApi(): void
    {
        $type = ['cores' => 2, 'memory' => 4, 'disk' => 40, 'architecture' => 'arm'];
        $gone = ['name' => 'fsn1', 'deprecation' => ['announced' => '2026-01-01T00:00:00Z']];
        $this->http
            ->expect('GET', '/server_types', 200, [
                'server_types' => [$type + ['name' => 'cax11', 'locations' => [
                    ['name' => 'nbg1', 'deprecation' => null],
                    $gone,
                ]]],
                'meta' => ['pagination' => ['next_page' => 2]],
            ])
            ->expect('GET', '/server_types', 200, [
                'server_types' => [$type + ['name' => 'old1', 'locations' => [$gone]]],
                'meta' => ['pagination' => ['next_page' => null]],
            ])
            ->expect('GET', '/locations', 200, ['locations' => [
                ['name' => 'nbg1', 'city' => 'Nuremberg', 'country' => 'DE'],
            ]])
            ->expect('GET', '/images', 200, ['images' => [
                ['name' => 'debian-12', 'description' => 'Debian 12', 'architecture' => 'x86', 'deprecation' => null],
                ['name' => 'debian-12', 'description' => 'Debian 12', 'architecture' => 'arm', 'deprecation' => null],
                ['name' => 'old', 'description' => 'Old', 'architecture' => 'x86', 'deprecation' => ['x' => 1]],
            ]])
            ->expect('GET', '/images', 200, ['images' => []])
            ->expect('GET', '/images', 200, ['images' => [
                ['id' => 900, 'name' => null, 'description' => 'golden', 'architecture' => 'arm'],
            ]]);

        $types = hetznercloud_LoadServerTypes($this->params());
        self::assertSame(['cax11' => 'CAX11 - 2 vCPU, 4 GB RAM, 40 GB disk, arm (nbg1)'], $types);
        self::assertSame('2', $this->http->requests[1]['query']['page']);
        self::assertSame(['nbg1' => 'nbg1 - Nuremberg, DE'], hetznercloud_LoadLocations($this->params()));
        self::assertEquals(
            ['debian-12' => 'Debian 12 (x86, arm)', '900' => 'Snapshot: golden (arm)'],
            hetznercloud_LoadImages($this->params())
        );
    }

    public function testLoadersThrowSoWhmcsCanShowTheError(): void
    {
        $this->http->expectError('GET', '/server_types', 401, 'unauthorized');
        $this->expectException(ApiException::class);
        hetznercloud_LoadServerTypes($this->params());
    }

    public function testEveryDeclaredFunctionExists(): void
    {
        foreach (hetznercloud_ConfigOptions() as $option) {
            if (isset($option['Loader'])) {
                self::assertTrue(function_exists($option['Loader']));
            }
        }
        foreach (hetznercloud_AdminCustomButtonArray() + hetznercloud_ClientAreaAllowedFunctions() as $function) {
            self::assertTrue(function_exists('hetznercloud_' . $function), $function);
        }
        self::assertTrue(hetznercloud_MetaData()['RequiresServer']);
    }
}
