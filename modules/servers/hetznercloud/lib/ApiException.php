<?php

declare(strict_types=1);

namespace HetznerCloud;

/** An error reported by the Hetzner API, either as a response or by a failed action. */
final class ApiException extends ModuleException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message
    ) {
        parent::__construct(sprintf('Hetzner API error (%s): %s', $errorCode, $message));
    }
}
