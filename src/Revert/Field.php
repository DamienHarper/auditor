<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * A field of an audited class, as RevertStoreInterface describes it.
 */
final readonly class Field
{
    /**
     * @param bool     $numeric    whether its texts are numbers, for which "1.5" and "1.50" are the same value
     * @param null|int $scale      how many decimals the database keeps, null when it does not round: an entry holds the
     *                             value that the application gave
     * @param bool     $hasDefault whether the database may have filled it without the ORM knowing: an entry then holds
     *                             null for the former value
     */
    public function __construct(public FieldKind $kind, public bool $nullable = true, public bool $numeric = false, public ?int $scale = null, public bool $hasDefault = false) {}
}
