<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Declares authentication guards for a controller or action.
 *
 * Existing IsAuthorizeInterface guards remain supported. New guards should
 * implement AuthenticationGuardInterface so they can return a normalized
 * Principal for permission, role, and policy evaluation.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class Authorize
{
    public array $authGuards;

    public function __construct(object|string ...$authGuards)
    {
        if ($authGuards === []) {
            throw new InvalidArgumentException('Authorize needs at least one authentication guard.');
        }

        foreach ($authGuards as $guard) {
            if (is_string($guard) && trim($guard) === '') {
                throw new InvalidArgumentException('Authorize guard class names cannot be empty.');
            }
        }

        $this->authGuards = $authGuards;
    }
}
