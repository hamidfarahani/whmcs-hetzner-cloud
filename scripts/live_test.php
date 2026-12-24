<?php

/** Started by live_test.sh, which holds the safety checks. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('RUN_LIVE') !== '1' || getenv('CI')) {
    exit(1);
}

define('WHMCS', true);

function logModuleCall(string $module, string $action, mixed $request, mixed $response, mixed $processed): void
{
    echo '  ', $action, ' ', $processed !== '' ? $processed : json_encode($response), PHP_EOL;
}

require __DIR__ . '/../modules/servers/hetznercloud/hetznercloud.php';

$properties = new class {
    /** @var array<string, string> */
    public array $values = [];

    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function save(array $values): void
    {
        $this->values = $values + $this->values;
    }
};

$params = [
    // Unique per run, so the module never picks up a server from another run or a real service.
    'serviceid' => random_int(1_000_000_000, 2_000_000_000),
    'serverpassword' => (string) getenv('HCLOUD_TOKEN'),
    'configoption1' => getenv('LIVE_SERVER_TYPE') ?: 'cax11',
    'configoption2' => getenv('LIVE_LOCATION') ?: '',
    'configoption3' => getenv('LIVE_IMAGE') ?: 'debian-12',
    'model' => (object) ['domainStatus' => 'Active', 'serviceProperties' => $properties],
];

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $interrupt = static fn () => throw new RuntimeException('Interrupted');
    pcntl_signal(SIGINT, $interrupt);
    pcntl_signal(SIGTERM, $interrupt);
}

$error = null;
try {
    echo 'Creating ', $params['configoption1'], PHP_EOL;
    $result = hetznercloud_CreateAccount($params);
    if ($result !== 'success') {
        throw new RuntimeException($result);
    }
    $deadline = time() + 180;
    while (($status = HetznerCloud\Module::provisioner($params)->server()['status']) !== 'running') {
        if (time() > $deadline) {
            throw new RuntimeException('Not running after 180 seconds; last status: ' . $status);
        }
        sleep(3);
    }
    echo 'Server ', $properties->get('Hetzner Server ID'), ' is running', PHP_EOL;
} catch (Throwable $e) {
    $error = $e->getMessage();
}

// Also runs when no ID was stored: the module then looks the server up by its label.
echo 'Deleting', PHP_EOL;
$hadServer = $properties->get('Hetzner Server ID') !== '';
$deleted = hetznercloud_TerminateAccount($params);
$nothingCreated = !$hadServer && $deleted === 'No Hetzner server is linked to this service.';
if ($deleted !== 'success' && !$nothingCreated) {
    $error = trim($error . PHP_EOL . 'CLEANUP FAILED, check the Hetzner Console for a server labelled whmcs-service=s'
        . $params['serviceid'] . ': ' . $deleted);
}

echo $error === null ? 'RESULT: PASS' : 'RESULT: FAIL' . PHP_EOL . $error, PHP_EOL;
exit($error === null ? 0 : 1);
