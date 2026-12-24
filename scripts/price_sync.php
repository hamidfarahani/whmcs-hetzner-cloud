<?php

/**
 * Shows what price sync would change. Changes nothing unless --apply is given.
 *
 * Usage: php price_sync.php /path/to/whmcs [--apply]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = rtrim((string) ($argv[1] ?? ''), '/');
if (!is_file("$root/init.php")) {
    fwrite(STDERR, "Usage: php price_sync.php /path/to/whmcs [--apply]\n");
    exit(2);
}
$apply = in_array('--apply', $argv, true);

require "$root/init.php";
require_once "$root/modules/servers/hetznercloud/lib/autoload.php";

try {
    $config = \HetznerCloud\PriceSyncJob::config("$root/modules/servers/hetznercloud/pricing.php");
    $report = \HetznerCloud\PriceSyncJob::run($config, $apply);
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL  ' . $e->getMessage() . "\n");
    exit(1);
}
printf("Margin %s%%, limit %s%%, %s\n", $config['margin'], $config['max_change'], $apply ? 'APPLIED' : 'dry run');
foreach ($report['changes'] as $line) {
    echo "CHANGE  $line\n";
}
foreach ($report['alerts'] as $line) {
    echo "ALERT   $line\n";
}
printf("RESULT: PASS (%d changes, %d alerts)\n", count($report['changes']), count($report['alerts']));
