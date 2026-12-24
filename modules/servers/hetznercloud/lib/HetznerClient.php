<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Minimal Hetzner Cloud API client. Every HTTP attempt is passed to the logger, with secrets removed. */
final class HetznerClient
{
    private const BASE_URL = 'https://api.hetzner.cloud/v1';
    private const MAX_ATTEMPTS = 3;
    private const REDACTED = '[redacted]';
    private const SECRET_KEYS = ['root_password', 'password', 'wss_url', 'user_data'];

    /** The API rejected these without executing anything, so any method may be retried. */
    private const REJECTED_CODES = ['locked', 'conflict', 'rate_limit_exceeded'];

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(string, mixed, mixed, mixed, array<int, string>): void */
    private \Closure $log;

    public function __construct(
        private readonly Transport $transport,
        private readonly string $token,
        callable $sleep,
        callable $log
    ) {
        if ($token === '') {
            throw new ModuleException(
                'No Hetzner API token found. Enter it in the Password field of the WHMCS server '
                . 'and assign that server to the product or service.'
            );
        }
        $this->sleep = \Closure::fromCallable($sleep);
        $this->log = \Closure::fromCallable($log);
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query, null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, [], $body);
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path, [], null);
    }

    /** Deletes a resource, treating "already gone" as success. */
    public function deleteIfExists(string $path): void
    {
        try {
            $this->delete($path);
        } catch (ApiException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }
    }

    /**
     * Fetches every page of a collection.
     *
     * @param array<string, scalar> $query
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(string $path, string $key, array $query = []): array
    {
        $items = [];
        $page = 1;
        do {
            $data = $this->get($path, $query + ['page' => $page, 'per_page' => 50]);
            array_push($items, ...array_values($data[$key] ?? []));
            $next = $data['meta']['pagination']['next_page'] ?? null;
            $more = is_int($next) && $next > $page;
            $page = $more ? $next : $page;
        } while ($more);

        return $items;
    }

    /**
     * Polls an action until it finishes.
     *
     * @param array<string, mixed> $action
     *
     * @return bool false when it is still running after $timeout seconds
     *
     * @throws ApiException when the action failed
     */
    public function wait(array $action, int $timeout): bool
    {
        $waited = 0;
        while (true) {
            $status = $action['status'] ?? '';
            if ($status === 'success') {
                return true;
            }
            if ($status === 'error') {
                throw new ApiException(
                    200,
                    (string) ($action['error']['code'] ?? 'action_failed'),
                    (string) ($action['error']['message'] ?? 'The action failed.')
                );
            }
            if ($waited >= $timeout) {
                return false;
            }
            $delay = $waited < 10 ? 1 : 3;
            ($this->sleep)($delay);
            $waited += $delay;
            $action = $this->get('/actions/' . (int) ($action['id'] ?? 0))['action'] ?? [];
        }
    }

    public function sleep(int $seconds): void
    {
        ($this->sleep)($seconds);
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query, ?array $body): array
    {
        $url = self::BASE_URL . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
            'User-Agent' => 'whmcs-hetzner-cloud',
        ];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->attempt($method, $path, $url, $headers, $payload, $query, $body);
            } catch (ModuleException $e) {
                if ($attempt >= self::MAX_ATTEMPTS || !$this->isRetryable($method, $e)) {
                    throw $e;
                }
                ($this->sleep)($attempt * 2);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function attempt(
        string $method,
        string $path,
        string $url,
        array $headers,
        ?string $payload,
        array $query,
        ?array $body
    ): array {
        $action = $method . ' ' . $path;
        $logRequest = ['url' => $url, 'query' => $query, 'body' => $this->redact($body ?? [])];

        try {
            $response = $this->transport->send($method, $url, $headers, $payload);
        } catch (TransportException $e) {
            ($this->log)($action, $logRequest, $e->getMessage(), '', [$this->token]);
            throw $e;
        }

        $data = $response->body === '' ? [] : json_decode($response->body, true);
        $loggable = is_array($data)
            ? json_encode($this->redact($data), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : '(response was not valid JSON)';
        ($this->log)($action, $logRequest, $loggable, 'HTTP ' . $response->status, [$this->token]);

        if ($response->status < 200 || $response->status >= 300) {
            $error = is_array($data) ? ($data['error'] ?? []) : [];
            throw new ApiException(
                $response->status,
                (string) ($error['code'] ?? 'http_' . $response->status),
                (string) ($error['message'] ?? 'Unexpected response from the API.')
            );
        }
        if (!is_array($data)) {
            throw new ApiException($response->status, 'invalid_response', 'The API returned invalid JSON.');
        }

        return $data;
    }

    private function isRetryable(string $method, ModuleException $e): bool
    {
        if ($e instanceof ApiException && in_array($e->errorCode, self::REJECTED_CODES, true)) {
            return true;
        }

        // After a timeout or gateway error a write may have been executed, so only reads are repeated.
        return $method === 'GET'
            && ($e instanceof TransportException
                || ($e instanceof ApiException && in_array($e->status, [429, 500, 502, 503, 504], true)));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, self::SECRET_KEYS, true) && $value !== null) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
