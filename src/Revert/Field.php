<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * A field of an audited class, as RevertStoreInterface describes it.
 */
final readonly class Field
{
    /**
     * @param bool $numeric whether its texts are numbers, for which "1.5" and "1.50" are the same value
     */
    public function __construct(public FieldKind $kind, public bool $nullable = true, public bool $numeric = false) {}
}
