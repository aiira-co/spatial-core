<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

/**
 * Implements contextual access checks which cannot be expressed as a role or permission.
 */
interface AuthorizationPolicyInterface
{
    public function isAuthorized(AuthorizationContext $context): bool;
}
