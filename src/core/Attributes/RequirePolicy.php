<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Requires an application policy resolved through the DI container.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class RequirePolicy
{
    /** @param class-string $policy */
    public function __construct(public readonly string $policy)
    {
        if (trim($policy) === '') {
            throw new InvalidArgumentException('A policy class name is required.');
        }
    }
}
