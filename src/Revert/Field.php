<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * A field of an audited class, as RevertStoreInterface describes it.
 */
final readonly class Field
{
    public function __construct(public FieldKind $kind, public bool $nullable = true) {}
}
