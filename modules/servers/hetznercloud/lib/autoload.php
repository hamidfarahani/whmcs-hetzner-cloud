<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'HetznerCloud\\')) {
        $file = __DIR__ . '/' . substr($class, strlen('HetznerCloud\\')) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
