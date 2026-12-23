<?php

/**
 * Hetzner Cloud provisioning module for WHMCS.
 *
 * @license MIT
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use HetznerCloud\Catalog;
use HetznerCloud\ClientArea;
use HetznerCloud\Module;
use HetznerCloud\Provisioner;

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'HetznerCloud\\')) {
        $file = __DIR__ . '/lib/' . substr($class, strlen('HetznerCloud\\')) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

function hetznercloud_MetaData(): array
{
    return [
        'DisplayName' => 'Hetzner Cloud',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
    ];
}

/** The order matters: WHMCS passes these as configoption1, configoption2, ... */
function hetznercloud_ConfigOptions(): array
{
    return [
        'Server Type' => [
            'Type' => 'text',
            'Size' => '25',
            'Loader' => 'hetznercloud_LoadServerTypes',
            'SimpleMode' => true,
            'Description' => 'The locations that offer each type are shown in brackets',
        ],
        'Location' => [
            'Type' => 'text',
            'Size' => '25',
            'Loader' => 'hetznercloud_LoadLocations',
            'SimpleMode' => true,
        ],
        'Image' => [
            'Type' => 'text',
            'Size' => '25',
            'Loader' => 'hetznercloud_LoadImages',
            'SimpleMode' => true,
            'Description' => 'Must support the architecture of the server type',
        ],
        'SSH Keys' => [
            'Type' => 'text',
            'Size' => '50',
            'SimpleMode' => true,
            'Description' => 'Optional. Names or IDs of keys in your Hetzner project, separated by commas',
        ],
        'User Data' => [
            'Type' => 'textarea',
            'Rows' => '6',
            'Cols' => '60',
            'SimpleMode' => true,
            'Description' => 'Optional cloud-init user data, up to 32 KiB',
        ],
        'Disable IPv4' => [
            'Type' => 'yesno',
            'Description' => 'Create servers without a public IPv4 address',
        ],
        'Disable IPv6' => [
            'Type' => 'yesno',
            'Description' => 'Create servers without a public IPv6 network',
        ],
        'Upgrade Disk' => [
            'Type' => 'yesno',
            'Description' => 'Enlarge the disk when changing package. The server can then never be downgraded',
        ],
    ];
}

function hetznercloud_LoadServerTypes(array $params): array
{
    return (new Catalog(Module::api($params)))->serverTypes();
}

function hetznercloud_LoadLocations(array $params): array
{
    return (new Catalog(Module::api($params)))->locations();
}

function hetznercloud_LoadImages(array $params): array
{
    return (new Catalog(Module::api($params)))->images();
}

function hetznercloud_TestConnection(array $params): array
{
    try {
        Module::api($params)->get('/locations', ['per_page' => 1]);

        return ['success' => true, 'error' => ''];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => Module::fail(__FUNCTION__, $params, $e)];
    }
}

function hetznercloud_CreateAccount(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->create());
}

function hetznercloud_SuspendAccount(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->suspend());
}

function hetznercloud_UnsuspendAccount(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->unsuspend());
}

function hetznercloud_TerminateAccount(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->terminate());
}

function hetznercloud_ChangePackage(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->changePackage());
}

function hetznercloud_AdminCustomButtonArray(): array
{
    return [
        'Power On' => 'adminPowerOn',
        'Power Off' => 'adminPowerOff',
        'Reboot' => 'adminReboot',
        'Shut Down' => 'adminShutdown',
    ];
}

function hetznercloud_adminPowerOn(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->power('poweron'));
}

function hetznercloud_adminPowerOff(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->power('poweroff'));
}

function hetznercloud_adminReboot(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->power('reboot'));
}

function hetznercloud_adminShutdown(array $params): string
{
    return Module::run(__FUNCTION__, $params, static fn (Provisioner $p) => $p->power('shutdown'));
}

function hetznercloud_ClientArea(array $params): array
{
    return (new ClientArea($params))->overview();
}

/** Allowed but not listed as sidebar links, because those would lack the module's request token. */
function hetznercloud_ClientAreaAllowedFunctions(): array
{
    return [
        'Power On' => 'clientPowerOn',
        'Power Off' => 'clientPowerOff',
        'Reboot' => 'clientReboot',
        'Shut Down' => 'clientShutdown',
        'Reset Root Password' => 'clientResetPassword',
        'Reinstall' => 'clientRebuild',
        'Console' => 'clientConsole',
    ];
}

function hetznercloud_clientPowerOn(array $params): string
{
    return (new ClientArea($params))->power('poweron');
}

function hetznercloud_clientPowerOff(array $params): string
{
    return (new ClientArea($params))->power('poweroff');
}

function hetznercloud_clientReboot(array $params): string
{
    return (new ClientArea($params))->power('reboot');
}

function hetznercloud_clientShutdown(array $params): string
{
    return (new ClientArea($params))->power('shutdown');
}

function hetznercloud_clientResetPassword(array $params): array|string
{
    return (new ClientArea($params))->resetPassword();
}

function hetznercloud_clientRebuild(array $params): array|string
{
    return (new ClientArea($params))->rebuild();
}

function hetznercloud_clientConsole(array $params): array|string
{
    return (new ClientArea($params))->console();
}
