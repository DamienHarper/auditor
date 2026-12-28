<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * The fields of an object, in the form the audit entries write them; an association is a Reference.
 */
final readonly class ObjectState
{
    /**
     * @param array<string, mixed> $values
     * @param bool                 $trashed whether the object is soft deleted
     */
    public function __construct(public array $values, public bool $trashed = false) {}
}
