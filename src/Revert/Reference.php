<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * An object, by its class and its identifier as the audit entries write it.
 */
final readonly class Reference implements \Stringable
{
    public function __construct(public string $class, public string $id) {}

    public function __toString(): string
    {
        return $this->class.'#'.$this->id;
    }

    /**
     * Reads the summary of an object in the diffs of an entry (its source, its target, the value of an association);
     * null when it is not one.
     */
    public static function fromSummary(mixed $summary): ?self
    {
        if (!\is_array($summary) || !\is_string($summary['class'] ?? null)) {
            return null;
        }

        $key = \is_string($summary['pkName'] ?? null) ? $summary['pkName'] : 'id';
        $id = $summary[$key] ?? null;

        return \is_scalar($id) && '' !== (string) $id ? new self($summary['class'], (string) $id) : null;
    }
}
