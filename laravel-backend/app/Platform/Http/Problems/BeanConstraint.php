<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/**
 * A custom validation rule that stands for a Bean Validation constraint: its failures are
 * reported with this code (e.g. `ValidPhone`) instead of the rule's class name.
 * The message is the rule's own.
 */
interface BeanConstraint
{
    public static function beanCode(): string;
}
