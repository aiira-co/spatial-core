<?php

declare(strict_types=1);

namespace Spatial\Core\Attributes;

use Attribute;

/**
 * Explicitly marks a controller or action as publicly accessible.
 *
 * This overrides controller-level authentication and authorization metadata.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class AllowAnonymous
{
}
