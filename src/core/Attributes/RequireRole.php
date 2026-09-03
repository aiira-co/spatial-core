<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Requires one role. Repeated attributes are evaluated with AND semantics.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class RequireRole
{
    public readonly string $role;

    public function __construct(string $role)
    {
        $role = trim($role);

        if ($role === '' || str_contains($role, ',') || preg_match('/\s/', $role) === 1) {
            throw new InvalidArgumentException(
                'A role must be a non-empty identifier without commas or whitespace.'
            );
        }

        $this->role = $role;
    }
}
