<?php

declare(strict_types=1);

namespace DH\Auditor\Attribute;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Tests\Attribute\AuditableTest;

/**
 * Marks an entity as auditable.
 *
 * $maxAge (ISO 8601 duration, e.g. "P1Y") and $maxEntries (positive integer) define an optional
 * per-entity retention policy, applied by providers that support pruning audit entries.
 * Both default to null: no retention policy, nothing is ever deleted on account of this attribute.
 *
 * @see AuditableTest
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Auditable
{
    /**
     * @param bool        $enabled    with false, the entity stays configured but no audit entry is written for it
     * @param null|string $maxAge     ISO 8601 duration after which the entries can be pruned, e.g. "P1Y"
     * @param null|int    $maxEntries number of most recent entries of the entity kept when pruning (all its objects
     *                                together, not per object)
     * @param null|bool   $integrity  with true, each entry carries the hash of its content and of the entry before it
     *                                (see the integrity page); null leaves the choice to the integrity option of the
     *                                provider. Entities sharing an audit table must agree, and a chained table should
     *                                stay chained: entries written while it is off are reported as unchained
     *
     * @throws InvalidArgumentException when the retention values are invalid
     */
    public function __construct(
        public bool $enabled = true,
        public ?string $maxAge = null,
        public ?int $maxEntries = null,
        public ?bool $integrity = null,
    ) {
        // Fail fast on an invalid retention policy.
        new RetentionPolicy($maxAge, $maxEntries);
    }

    /**
     * The retention policy of maxAge and maxEntries.
     */
    public function getRetentionPolicy(): RetentionPolicy
    {
        return new RetentionPolicy($this->maxAge, $this->maxEntries);
    }
}
