<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Authenticates a request and returns the normalized principal for downstream checks.
 */
interface AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult;
}
