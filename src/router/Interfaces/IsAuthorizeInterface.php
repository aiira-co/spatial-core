<?php

namespace Spatial\Router\Interfaces;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Legacy boolean authentication/guard contract.
 *
 * New authentication services should implement
 * Spatial\Core\Security\AuthenticationGuardInterface so downstream
 * authorization receives a normalized Principal.
 */
interface IsAuthorizeInterface
{
    /**
     * @param ServerRequestInterface $request
     */
    public function isAuthorized(ServerRequestInterface $request): bool;
}
