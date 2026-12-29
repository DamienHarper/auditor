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
     * A value of a field as load() gives it, from the one an audit entry holds (without its label): a Reference for an
     * association, a date in the format of its column….
     */
    public function readValue(string $class, string $field, mixed $value): mixed;

    /**
     * The instant that a value of a date and time field stands for; null for any other field.
     */
    public function instant(string $class, string $field, mixed $value): ?\DateTimeInterface;

    /**
     * The field that holds the date of the soft deletion; null when the objects of the class are really deleted.
     */
    public function softDeleteField(string $class): ?string;

    /**
     * How many times two objects are linked by a many-to-many relation: a table without unique key may hold a link twice.
     * Null when the class has no such relation (any more).
     */
    public function countLinks(Reference $object, string $field, Reference $target): ?int;

    public function isAudited(string $class): bool;

    /**
     * The audit entries of an object, oldest first.
     *
     * @return iterable<Entry>
     */
    public function history(Reference $object): iterable;
}
