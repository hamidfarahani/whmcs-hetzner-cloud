<?php

declare(strict_types=1);

namespace HetznerCloud;

/** The only place the module touches the network; tests replace it with a fake. */
interface Transport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws TransportException when no HTTP response was received
     */
    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse;
}
