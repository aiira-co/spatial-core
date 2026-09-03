<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Requires at least one permission from this explicit OR group.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class RequireAnyPermission
{
    /** @var list<string> */
    public readonly array $permissions;

    public function __construct(string ...$permissions)
    {
        if ($permissions === []) {
            throw new InvalidArgumentException('RequireAnyPermission needs at least one permission.');
        }

        $validated = [];
        foreach ($permissions as $permission) {
            $attribute = new RequirePermission($permission);
            $validated[$attribute->permission] = true;
        }

        $this->permissions = array_keys($validated);
    }
}
