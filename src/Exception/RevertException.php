<?php

declare(strict_types=1);

namespace DH\Auditor\Exception;

use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\RevertPlan;

/**
 * An action cannot be reverted: nothing was written. The plan tells why; without obstacle, it is not the one that was
 * confirmed any more.
 */
final class RevertException extends \RuntimeException
{
    public function __construct(public readonly RevertPlan $plan, ?\Throwable $previous = null)
    {
        parent::__construct([] === $plan->obstacles ? 'The action was not reverted: what the revert would do has changed since it was confirmed.' : \sprintf(
            'The action cannot be reverted: %s',
            implode(' ', \array_map(static fn (Obstacle $obstacle): string => $obstacle->message, $plan->obstacles)),
        ), 0, $previous);
    }
}
