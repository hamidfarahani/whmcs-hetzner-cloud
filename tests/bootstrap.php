<?php

declare(strict_types=1);

define('WHMCS', true);

require __DIR__ . '/../vendor/autoload.php';

/** Stands in for the WHMCS function and records what would reach the Module Log. */
function logModuleCall(
    string $module,
    string $action,
    mixed $request,
    mixed $response,
    mixed $processed = '',
    array $secrets = []
): void {
    $GLOBALS['moduleLog'][] = compact('module', 'action', 'request', 'response', 'processed', 'secrets');
}

require __DIR__ . '/../modules/servers/hetznercloud/hetznercloud.php';
