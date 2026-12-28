<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Model\Entry;

/**
 * What RevertPlanner reads from a provider: the current state of the objects, and their audit entries.
 */
interface RevertStoreInterface
{
    /**
     * The current state of an object, soft deleted ones included; null when it does not exist.
     */
    public function load(Reference $object): ?ObjectState;

    /**
     * Null when the class has no such field (any more).
     */
    public function field(string $class, string $field): ?Field;

    /**
     * Whether two objects are linked by a many-to-many relation; null when the class has no such relation (any more).
     */
    public function isLinked(Reference $object, string $field, Reference $target): ?bool;

    public function isAudited(string $class): bool;

    /**
     * The audit entries of an object, oldest first.
     *
     * @return iterable<Entry>
     */
    public function history(Reference $object): iterable;
}
