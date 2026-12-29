<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Exception\RevertException;

/**
 * Reverts whole actions: everything the transactions wrote, together. Implemented by the providers.
 */
interface ReverterInterface
{
    /**
     * Tells what the revert would do, without writing anything.
     *
     * @param list<string>|string $transactionIds
     */
    public function plan(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse): RevertPlan;

    /**
     * Reverts the transactions, in one database transaction. The revert is audited as any other change, in a "revert"
     * blame context: the entries of the reverted transactions stay as they are.
     *
     * @param list<string>|string $transactionIds
     * @param null|string         $fingerprint    RevertPlan::fingerprint() of the plan that was confirmed: another one is
     *                                            refused
     *
     * @return RevertPlan what was done; nothing when isEmpty()
     *
     * @throws RevertException when an obstacle prevents it, or when the plan is not the confirmed one any more: nothing is
     *                         written
     */
    public function revert(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse, ?string $fingerprint = null): RevertPlan;

    /**
     * The transactions written by the run of an AI agent (the "run" of its blame context), oldest first.
     *
     * @return list<string>
     */
    public function findAgentRun(string $run): array;
}
