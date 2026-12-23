<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Server lifecycle for one WHMCS service. */
final class Provisioner
{
    public const SSH_KEY_FIELD = 'SSH Public Key';

    private const LABEL_SERVICE = 'whmcs-service';
    private const LABEL_INSTANCE = 'whmcs-instance';
    private const ACTION_TIMEOUT = 60;
    private const SHUTDOWN_GRACE = 30;
    private const RESCALE_TIMEOUT = 600;

    /** @param string $instance identifies this WHMCS installation within the Hetzner project */
    public function __construct(
        private readonly HetznerClient $api,
        private readonly Service $service,
        private readonly string $instance
    ) {
    }

    public function create(): void
    {
        if ($this->service->serverId() > 0 && $this->find() !== null) {
            throw new ModuleException(
                'Hetzner server ' . $this->service->serverId() . ' already exists for this service.'
            );
        }

        // A server without a stored ID means an earlier create timed out after Hetzner accepted it.
        $orphan = $this->findByLabel();
        if ($orphan !== null) {
            $this->remember($orphan);

            return;
        }

        $serverType = $this->service->choice(1, 'Server Type');
        $image = $this->service->choice(3, 'Image');
        if ($serverType === '' || $image === '') {
            throw new ModuleException('Select a server type and an image in the product\'s Module Settings.');
        }

        $body = [
            'name' => $this->hostname(false),
            'server_type' => $serverType,
            'image' => $image,
            'start_after_create' => true,
            'labels' => $this->labels(),
            'public_net' => [
                'enable_ipv4' => $this->service->setting(6) !== 'on',
                'enable_ipv6' => $this->service->setting(7) !== 'on',
            ],
        ];
        $location = $this->service->choice(2, 'Location');
        if ($location !== '') {
            $body['location'] = $location;
        }
        $sshKeys = $this->sshKeys();
        if ($sshKeys !== []) {
            $body['ssh_keys'] = $sshKeys;
        }
        if ($this->service->setting(5) !== '') {
            $body['user_data'] = $this->service->setting(5);
        }

        try {
            $result = $this->api->post('/servers', $body);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'uniqueness_error') {
                throw $e;
            }
            $body['name'] = $this->hostname(true);
            $result = $this->api->post('/servers', $body);
        }

        $this->remember($result['server']);
        $this->service->save([
            'Username' => 'root',
            // Null when SSH keys are used; this then clears the unused password WHMCS generated.
            'Password' => (string) ($result['root_password'] ?? ''),
        ]);

        // Still building after the timeout is fine: the client area shows the live status.
        $this->api->wait($result['action'], self::ACTION_TIMEOUT);
    }

    public function suspend(): void
    {
        if ($this->server()['status'] !== 'off') {
            $this->mustFinish($this->power('poweroff'), 'power off');
        }
    }

    public function unsuspend(): void
    {
        if ($this->server()['status'] !== 'running') {
            $this->mustFinish($this->power('poweron'), 'power on');
        }
    }

    /**
     * Deletes the server, then its volumes and primary IPv4. Hetzner refuses to delete either while
     * attached, so their IDs are stored first; a retry can then finish after a partial failure.
     */
    public function terminate(): void
    {
        $server = $this->service->serverId() > 0 ? $this->find() : $this->findByLabel();
        if ($server === null && $this->service->serverId() === 0) {
            throw new ModuleException('No Hetzner server is linked to this service.');
        }

        $state = $this->service->state();
        $volumes = $state['volumes'] ?? [];
        $ipv4 = $state['ipv4'] ?? null;

        if ($server !== null) {
            $volumes = array_values(array_unique(array_merge($volumes, $server['volumes'] ?? [])));
            $ipv4 = $server['public_net']['ipv4']['id'] ?? $ipv4;
            $this->service->save([
                Service::SERVER_ID => (string) $server['id'],
                Service::STATE => (string) json_encode(['volumes' => $volumes, 'ipv4' => $ipv4]),
            ]);

            $action = $this->api->delete('/servers/' . $server['id'])['action'];
            $this->mustFinish($this->api->wait($action, self::ACTION_TIMEOUT), 'delete');
        }

        $errors = [];
        $remaining = ['volumes' => [], 'ipv4' => null];
        foreach ($volumes as $volume) {
            try {
                $this->api->deleteIfExists('/volumes/' . (int) $volume);
            } catch (ModuleException $e) {
                $remaining['volumes'][] = $volume;
                $errors[] = 'volume ' . $volume . ': ' . $e->getMessage();
            }
        }
        if ($ipv4 !== null) {
            try {
                $this->api->deleteIfExists('/primary_ips/' . (int) $ipv4);
            } catch (ModuleException $e) {
                $remaining['ipv4'] = $ipv4;
                $errors[] = 'primary IPv4 ' . $ipv4 . ': ' . $e->getMessage();
            }
        }

        if ($errors !== []) {
            $this->service->saveState($remaining);
            throw new ModuleException(
                'The server was deleted, but some resources were not. Run Terminate again. ' . implode('; ', $errors)
            );
        }

        $this->service->save([Service::SERVER_ID => '', Service::STATE => '', 'Dedicated IP' => '']);
    }

    /** Rescales the server, which Hetzner only allows while it is off, then restores its power state. */
    public function changePackage(): void
    {
        $target = $this->service->choice(1, 'Server Type');
        if ($target === '') {
            throw new ModuleException('Select a server type in the product\'s Module Settings.');
        }

        $server = $this->server();
        $state = $this->service->state();
        $powerOn = $server['status'] !== 'off' || ($state['power_on'] ?? false) === true;

        if (!$this->isType($server, $target)) {
            if ($powerOn) {
                // Remembered so that a retry after a timeout still turns the server back on.
                $this->service->saveState(['power_on' => true] + $state);
            }
            try {
                $this->stop($server);
                $action = $this->api->post($this->path('/actions/change_type'), [
                    'server_type' => $target,
                    'upgrade_disk' => $this->service->setting(8) === 'on',
                ])['action'];
                $finished = $this->api->wait($action, self::RESCALE_TIMEOUT);
            } catch (ModuleException $e) {
                $this->restoreAfterFailure($powerOn, $state);
                throw $e;
            }
            if (!$finished) {
                throw new ModuleException(
                    'The rescale is still running at Hetzner. Run Change Package again once it has finished.'
                );
            }
        } elseif (($state['power_on'] ?? false) !== true) {
            return;
        }

        $status = $this->server()['status'];
        if ($powerOn && $status === 'off') {
            $this->mustFinish($this->power('poweron'), 'power on');
        } elseif (!$powerOn && $status !== 'off') {
            $this->mustFinish($this->power('poweroff'), 'power off');
        }
        unset($state['power_on']);
        $this->service->saveState($state);
    }

    /** @return bool false when the action was accepted but has not finished yet */
    public function power(string $action): bool
    {
        if (!in_array($action, ['poweron', 'poweroff', 'reboot', 'shutdown'], true)) {
            throw new ModuleException('Unknown power action.');
        }
        $result = $this->api->post($this->path('/actions/' . $action));

        return $this->api->wait($result['action'], self::ACTION_TIMEOUT);
    }

    /** @return string|null the new root password, or null when the server uses SSH keys */
    public function rebuild(string $image): ?string
    {
        $result = $this->api->post($this->path('/actions/rebuild'), ['image' => $image]);

        return $this->storePassword($result);
    }

    public function resetPassword(): string
    {
        return (string) $this->storePassword($this->api->post($this->path('/actions/reset_password')));
    }

    /** @return array{url: string, password: string} */
    public function console(): array
    {
        $result = $this->api->post($this->path('/actions/request_console'));

        return ['url' => (string) $result['wss_url'], 'password' => (string) $result['password']];
    }

    /**
     * The linked server, verified to belong to this service.
     *
     * @return array<string, mixed>
     */
    public function server(): array
    {
        if ($this->service->serverId() <= 0) {
            throw new ModuleException('No Hetzner server is linked to this service.');
        }

        return $this->find() ?? throw new ModuleException(
            'Hetzner server ' . $this->service->serverId() . ' was not found in this project.'
        );
    }

    /** @return array<string, mixed>|null null when the server no longer exists */
    private function find(): ?array
    {
        try {
            $server = $this->api->get($this->path())['server'];
        } catch (ApiException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        // The ID sits in an editable custom field; the label stops it pointing at someone else's server.
        if (($server['labels'][self::LABEL_SERVICE] ?? null) !== $this->service->key()) {
            throw new ModuleException(sprintf(
                'Hetzner server %d is not labelled %s=%s, so it was left untouched.',
                $server['id'],
                self::LABEL_SERVICE,
                $this->service->key()
            ));
        }

        return $server;
    }

    /** @return array<string, mixed>|null */
    private function findByLabel(): ?array
    {
        $selector = [];
        foreach ($this->labels() as $label => $value) {
            $selector[] = $label . '==' . $value;
        }
        $servers = $this->api->all('/servers', 'servers', ['label_selector' => implode(',', $selector)]);

        return $servers[0] ?? null;
    }

    /** @param array<string, mixed> $server */
    private function remember(array $server): void
    {
        // The ID goes first and alone: losing it would orphan a billed server.
        $this->service->save([Service::SERVER_ID => (string) $server['id'], Service::STATE => '']);
        $this->service->save([
            'Dedicated IP' => (string) ($server['public_net']['ipv4']['ip']
                ?? $server['public_net']['ipv6']['ip'] ?? ''),
        ]);
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        return [self::LABEL_SERVICE => $this->service->key(), self::LABEL_INSTANCE => $this->instance];
    }

    private function hostname(bool $unique): string
    {
        $name = strtolower($this->service->domain());
        $label = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';
        if (strlen($name) > 253 || preg_match('/^' . $label . '(\.' . $label . ')*$/D', $name) !== 1) {
            return 'whmcs-' . $this->service->key();
        }
        if (!$unique) {
            return $name;
        }

        [$host, $rest] = array_pad(explode('.', $name, 2), 2, '');
        $host = rtrim(substr($host, 0, 40), '-') . '-' . $this->service->key();

        return $rest === '' ? $host : $host . '.' . $rest;
    }

    /** @return array<int, int|string> */
    private function sshKeys(): array
    {
        $keys = [];
        foreach (explode(',', $this->service->setting(4)) as $key) {
            $key = trim($key);
            if ($key !== '') {
                $keys[] = ctype_digit($key) ? (int) $key : $key;
            }
        }
        $publicKey = $this->service->customField(self::SSH_KEY_FIELD);
        if ($publicKey !== '') {
            $keys[] = $this->uploadSshKey($publicKey);
        }

        return $keys;
    }

    /** Hetzner rejects duplicate keys, so a key that is already in the project is reused. */
    private function uploadSshKey(string $publicKey): int
    {
        if (preg_match('~^((?:ssh|ecdsa|sk)-\S+)\s+([A-Za-z0-9+/]+=*)(\s|$)~', $publicKey, $match) !== 1) {
            throw new ModuleException('The customer\'s SSH public key is not valid.');
        }
        $material = $match[1] . ' ' . $match[2];

        foreach ($this->api->all('/ssh_keys', 'ssh_keys') as $existing) {
            if (str_starts_with($existing['public_key'] . ' ', $material . ' ')) {
                return (int) $existing['id'];
            }
        }

        return (int) $this->api->post('/ssh_keys', [
            'name' => 'whmcs-' . $this->service->key() . '-' . substr(sha1($material), 0, 8),
            'public_key' => $material,
            'labels' => $this->labels(),
        ])['ssh_key']['id'];
    }

    /** @param array<string, mixed> $server */
    private function stop(array $server): void
    {
        if ($server['status'] === 'off') {
            return;
        }
        if ($server['status'] === 'running') {
            // The shutdown action only confirms the ACPI signal, so watch the server itself.
            $this->power('shutdown');
            for ($waited = 0; $waited < self::SHUTDOWN_GRACE; $waited += 3) {
                if ($this->server()['status'] === 'off') {
                    return;
                }
                $this->api->sleep(3);
            }
        }
        $this->mustFinish($this->power('poweroff'), 'power off');
    }

    /** @param array<string, mixed> $state */
    private function restoreAfterFailure(bool $powerOn, array $state): void
    {
        if (!$powerOn) {
            return;
        }
        try {
            $status = $this->server()['status'];
            if ($status === 'off') {
                $this->mustFinish($this->power('poweron'), 'power on');
            } elseif ($status !== 'running') {
                return;
            }
            unset($state['power_on']);
            $this->service->saveState($state);
        } catch (ModuleException) {
            // Already logged; the caller reports the original error and the saved state allows a retry.
        }
    }

    /** @param array<string, mixed> $server */
    private function isType(array $server, string $type): bool
    {
        return strcasecmp($server['server_type']['name'], $type) === 0
            || (string) $server['server_type']['id'] === $type;
    }

    /** @param array<string, mixed> $result */
    private function storePassword(array $result): ?string
    {
        // Throws if the action failed, in which case the old password still applies.
        $this->api->wait($result['action'], self::ACTION_TIMEOUT);
        $password = $result['root_password'] ?? null;
        if ($password !== null) {
            $this->service->save(['Password' => $password]);
        }

        return $password;
    }

    private function mustFinish(bool $finished, string $what): void
    {
        if (!$finished) {
            throw new ModuleException(
                'Hetzner accepted the ' . $what . ' request but has not finished it. Try again in a minute.'
            );
        }
    }

    private function path(string $suffix = ''): string
    {
        return '/servers/' . $this->service->serverId() . $suffix;
    }
}
