<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * What a revert does to one object, or to one link between two objects.
 */
final readonly class RevertOperation
{
    /**
     * @param string               $label    how the audit entry named the object
     * @param array<string, mixed> $values   the values to write, by field
     * @param array<string, mixed> $previous the values they replace, by field
     * @param null|string          $field    field of the link (Link, Unlink)
     * @param null|Reference       $target   other end of the link (Link, Unlink)
     */
    public function __construct(
        public OperationKind $kind,
        public Reference $object,
        public string $label,
        public array $values = [],
        public array $previous = [],
        public ?string $field = null,
        public ?Reference $target = null,
    ) {}
}
