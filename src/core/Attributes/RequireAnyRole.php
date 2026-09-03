<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Requires at least one role from this explicit OR group.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class RequireAnyRole
{
    /** @var list<string> */
    public readonly array $roles;

    public function __construct(string ...$roles)
    {
        if ($roles === []) {
            throw new InvalidArgumentException('RequireAnyRole needs at least one role.');
        }

        $validated = [];
        foreach ($roles as $role) {
            $attribute = new RequireRole($role);
            $validated[$attribute->role] = true;
        }

        $this->roles = array_keys($validated);
    }
}
