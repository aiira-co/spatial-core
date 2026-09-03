<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Input for resource- and tenant-aware authorization policies.
 */
final readonly class AuthorizationContext
{
    /**
     * @param array<string, mixed> $route
     * @param array<string, mixed> $routeParameters
     */
    public function __construct(
        public Principal $principal,
        public ServerRequestInterface $request,
        public array $route,
        public array $routeParameters = []
    ) {
    }
}
