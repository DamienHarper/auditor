<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Tests\Revert\RevertPlannerTest;

/**
 * What the revert of one or several transactions does, and what prevents it.
 *
 * @see RevertPlannerTest
 */
final readonly class RevertPlan
{
    /**
     * @param list<string>          $transactionIds
     * @param list<RevertOperation> $operations
     * @param list<Obstacle>        $obstacles      any of them prevents the revert
     * @param list<Obstacle>        $notices        what is not put back as it was, without preventing the revert
     */
    public function __construct(
        public array $transactionIds,
        public array $operations = [],
        public array $obstacles = [],
        public array $notices = [],
    ) {}

    /**
     * Whether everything is already as it was before the action.
     */
    public function isEmpty(): bool
    {
        return [] === $this->operations;
    }

    public function isExecutable(): bool
    {
        return [] !== $this->operations && [] === $this->obstacles;
    }

    /**
     * Tells this plan from another one: what a user confirms is the plan they saw (ReverterInterface::revert()).
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize($this));
    }

    /**
     * The same plan with the obstacles and the notices the storage finds.
     *
     * @param list<Obstacle> $obstacles
     * @param list<Obstacle> $notices
     */
    public function with(array $obstacles, array $notices = []): self
    {
        return new self($this->transactionIds, $this->operations, [...$this->obstacles, ...$obstacles], [...$this->notices, ...$notices]);
    }
}
