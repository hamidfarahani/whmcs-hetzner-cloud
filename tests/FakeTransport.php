<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

use HetznerCloud\HttpResponse;
use HetznerCloud\Transport;
use HetznerCloud\TransportException;
use PHPUnit\Framework\Assert;

/** Replays scripted responses in order and fails on any request that was not expected. */
final class FakeTransport implements Transport
{
    /** @var array<int, array{string, string, HttpResponse|TransportException}> */
    private array $script = [];

    /** @var array<int, array{method: string, path: string, query: array<mixed>, body: mixed, headers: array<string, string>}> */
    public array $requests = [];

    /** @param array<string, mixed>|null $json */
    public function expect(string $method, string $path, int $status = 200, ?array $json = []): self
    {
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        $this->script[] = [$method, $path, new HttpResponse($status, $body)];

        return $this;
    }

    public function expectError(string $method, string $path, int $status, string $code): self
    {
        return $this->expect($method, $path, $status, ['error' => ['code' => $code, 'message' => 'reason ' . $code]]);
    }

    public function expectTimeout(string $method, string $path): self
    {
        $this->script[] = [$method, $path, new TransportException('Could not reach the Hetzner API: timed out')];

        return $this;
    }

    public function expectRaw(string $method, string $path, int $status, string $body): self
    {
        $this->script[] = [$method, $path, new HttpResponse($status, $body)];

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        Assert::assertStringStartsWith('https://api.hetzner.cloud/v1/', $url);
        $path = substr((string) parse_url($url, PHP_URL_PATH), strlen('/v1'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->requests[] = [
            'method' => $method,
            'path' => $path,
            'query' => $query,
            'body' => $body === null ? null : json_decode($body, true),
            'headers' => $headers,
        ];

        $next = array_shift($this->script);
        Assert::assertNotNull($next, "Unexpected request: $method $path");
        Assert::assertSame($next[0] . ' ' . $next[1], "$method $path");
        if ($next[2] instanceof TransportException) {
            throw $next[2];
        }

        return $next[2];
    }

    public function assertDone(): void
    {
        Assert::assertSame([], array_map(static fn (array $s) => "$s[0] $s[1]", $this->script), 'Requests not made');
    }

    public function body(string $method, string $path): mixed
    {
        foreach ($this->requests as $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                return $request['body'];
            }
        }
        Assert::fail("No request $method $path");
    }
}
