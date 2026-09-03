<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

use LogicException;

/**
 * Result returned by a modern authentication guard.
 */
final readonly class AuthenticationResult
{
    private function __construct(
        public bool $authenticated,
        public ?Principal $principal,
        public ?string $reason = null
    ) {
        if ($this->authenticated && $this->principal === null) {
            throw new LogicException('A successful authentication result requires a principal.');
        }

        if (!$this->authenticated && $this->principal !== null) {
            throw new LogicException('A failed authentication result cannot contain a principal.');
        }
    }

    public static function success(Principal $principal): self
    {
        return new self(true, $principal);
    }

    public static function failure(?string $reason = null): self
    {
        return new self(false, null, $reason);
    }
}
