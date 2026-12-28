<?php

declare(strict_types=1);

namespace DH\Auditor\Exception;

use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\RevertPlan;

/**
 * An action cannot be reverted: nothing was written. The plan tells why.
 */
final class RevertException extends \RuntimeException
{
    public function __construct(public readonly RevertPlan $plan, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf(
            'The action cannot be reverted: %s',
            implode(' ', array_map(static fn (Obstacle $obstacle): string => $obstacle->message, $plan->obstacles)),
        ), 0, $previous);
    }
}
