<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Base class for every error whose message is safe to show to an admin. */
class ModuleException extends \RuntimeException
{
}
