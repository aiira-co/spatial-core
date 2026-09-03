<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Requires one permission. Repeated attributes are evaluated with AND semantics.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class RequirePermission
{
    public readonly string $permission;

    public function __construct(string $permission)
    {
        $this->permission = self::validate($permission);
    }

    private static function validate(string $permission): string
    {
        $permission = trim($permission);

        if ($permission === '' || str_contains($permission, ',') || preg_match('/\s/', $permission) === 1) {
            throw new InvalidArgumentException(
                'A permission must be a non-empty identifier without commas or whitespace.'
            );
        }

        return $permission;
    }
}
