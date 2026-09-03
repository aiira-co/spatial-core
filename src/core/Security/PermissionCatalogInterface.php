<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

/**
 * Application-owned catalogue used to validate route permissions during startup.
 */
interface PermissionCatalogInterface
{
    /** @return list<string> */
    public static function permissions(): array;
}
