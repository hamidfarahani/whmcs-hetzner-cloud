<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Not hetznercloud.php: WHMCS includes that itself, and declaring its functions twice is fatal.
require_once __DIR__ . '/lib/autoload.php';

add_hook('DailyCronJob', 1, static function (): void {
    \HetznerCloud\PriceSyncJob::daily();
});
