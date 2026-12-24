<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Customer-facing pages and actions. */
final class ClientArea
{
    private const TOKEN = 'hetznercloud_token';

    /** @param array<string, mixed> $params */
    public function __construct(private readonly array $params)
    {
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $vars = $this->baseVars() + ['server' => null, 'error' => ''];
        if ((new Service($this->params))->isActive()) {
            try {
                $vars['server'] = $this->describe(Module::provisioner($this->params)->server());
            } catch (\Throwable $e) {
                $vars['error'] = $this->message('ClientArea', $e);
            }
        } else {
            $vars['error'] = 'Server management is available while the service is active.';
        }

        return ['templatefile' => 'clientarea', 'vars' => $vars];
    }

    public function power(string $action): string
    {
        try {
            $this->authorize();
            Module::provisioner($this->params)->power($action);

            return 'success';
        } catch (\Throwable $e) {
            return $this->message($action, $e);
        }
    }

    /** @return array<string, mixed>|string */
    public function resetPassword(): array|string
    {
        try {
            $this->authorize();
            $password = Module::provisioner($this->params)->resetPassword();

            return $this->page('password', 'Root password', ['password' => $password, 'rebuilt' => false]);
        } catch (\Throwable $e) {
            return $this->message('resetPassword', $e);
        }
    }

    /**
     * Shows the image picker, or reinstalls once an image has been chosen and confirmed.
     *
     * @return array<string, mixed>|string
     */
    public function rebuild(): array|string
    {
        try {
            $this->authorize();
            $provisioner = Module::provisioner($this->params);
            $images = (new Catalog(Module::api($this->params)))->rebuildImages($provisioner->server());
            $image = $_POST['image'] ?? '';
            if ($image === '') {
                return $this->page('rebuild', 'Reinstall', ['images' => $images]);
            }
            if (!is_string($image) || !isset($images[$image])) {
                throw new ModuleException('Choose one of the listed operating systems.');
            }
            if (($_POST['confirm'] ?? '') !== '1') {
                throw new ModuleException('Confirm that all data on the server will be erased.');
            }

            return $this->page('password', 'Reinstall', [
                'password' => $provisioner->rebuild($image),
                'rebuilt' => true,
            ]);
        } catch (\Throwable $e) {
            return $this->message('rebuild', $e);
        }
    }

    /** @return array<string, mixed>|string */
    public function console(): array|string
    {
        try {
            $this->authorize();
            $console = Module::provisioner($this->params)->console();

            return $this->page('console', 'Console', [
                'consoleUrl' => $console['url'],
                'consolePassword' => $console['password'],
                'hasNoVnc' => is_file(dirname(__DIR__) . '/novnc/core/rfb.js'),
            ]);
        } catch (\Throwable $e) {
            return $this->message('console', $e);
        }
    }

    /**
     * Every customer action must come from our own form and target an active service. Without the
     * status check, a customer could turn a server suspended for non-payment back on.
     */
    private function authorize(): void
    {
        $sent = $_POST[self::TOKEN] ?? '';
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !is_string($sent)
            || !hash_equals($this->token(), $sent)
        ) {
            throw new ModuleException('Your session has expired. Reload the page and try again.');
        }
        if (!(new Service($this->params))->isActive()) {
            throw new ModuleException('Server management is available while the service is active.');
        }
    }

    private function token(): string
    {
        if (!is_string($_SESSION[self::TOKEN] ?? null)) {
            $_SESSION[self::TOKEN] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::TOKEN];
    }

    /** Customers get the reason for ordinary refusals, but not account or infrastructure details. */
    private function message(string $action, \Throwable $e): string
    {
        $message = Module::fail('client:' . $action, $this->params, $e);
        if ($e instanceof ApiException) {
            return match ($e->errorCode) {
                'locked', 'conflict' => 'The server is busy with another task. Try again in a minute.',
                'protected' => 'This action is disabled for your server. Contact support.',
                default => 'The request could not be completed. Try again later or contact support.',
            };
        }
        if ($e instanceof TransportException || !$e instanceof ModuleException) {
            return 'The server is temporarily unreachable for management. Try again later.';
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $vars
     *
     * @return array<string, mixed>
     */
    private function page(string $template, string $title, array $vars): array
    {
        return [
            'templatefile' => $template,
            'breadcrumb' => [
                'clientarea.php?action=productdetails&id=' . (int) ($this->params['serviceid'] ?? 0) => $title,
            ],
            'vars' => $vars + $this->baseVars(),
        ];
    }

    /** @return array<string, mixed> */
    private function baseVars(): array
    {
        return [
            'hcServiceId' => (int) ($this->params['serviceid'] ?? 0),
            'hcAddonId' => (int) ($this->params['addonId'] ?? 0),
            'hcToken' => $this->token(),
        ];
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    private function describe(array $server): array
    {
        $type = $server['server_type'];
        $used = (int) ($server['outgoing_traffic'] ?? 0);
        $included = (int) ($server['included_traffic'] ?? 0);

        return [
            'name' => (string) $server['name'],
            'status' => (string) $server['status'],
            'type' => strtoupper((string) $type['name']),
            'cores' => $type['cores'],
            'memory' => $type['memory'],
            'disk' => $server['primary_disk_size'] ?? $type['disk'],
            'architecture' => (string) $type['architecture'],
            'location' => $server['location']['city'] . ', ' . $server['location']['country'],
            'image' => (string) ($server['image']['description'] ?? 'Unknown'),
            'ipv4' => (string) ($server['public_net']['ipv4']['ip'] ?? ''),
            'ipv6' => (string) ($server['public_net']['ipv6']['ip'] ?? ''),
            'trafficOut' => self::bytes($used),
            'trafficIn' => self::bytes((int) ($server['ingoing_traffic'] ?? 0)),
            'trafficIncluded' => $included > 0 ? self::bytes($included) : '',
            'trafficPercent' => $included > 0 ? (int) round($used / $included * 100) : 0,
        ];
    }

    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $value = (float) $bytes;
        for ($unit = 0; $value >= 1024 && $unit < count($units) - 1; $unit++) {
            $value /= 1024;
        }

        return round($value, 2) . ' ' . $units[$unit];
    }
}
