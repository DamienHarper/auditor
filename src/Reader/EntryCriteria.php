<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Tests\Reader\EntryCriteriaTest;

/**
 * Criteria of AuditReaderInterface::find(). Every criterion narrows the result; an empty list means "any".
 *
 * - entities: FQCNs of the audited entities to read (null: all those the current user can read)
 * - objectId: id of one object, with exactly one entity
 * - rootClass and rootId: the history of an audit root (#[AuditRoot]): the entries of the root itself and of the
 *   entities indexed under it; entities then narrows the entities read (the root's own included), rootPaths the
 *   root paths (the root's own entries are then left out)
 * - types: operations (TransactionType values: "insert", "update"…)
 * - blameIds: ids of the users who made the changes
 * - changedFields: fields changed by the entries (storage support may be needed)
 * - transactionId: entries written by one transaction
 * - since (inclusive) and until (exclusive): bounds of the creation date of the entries
 *
 * @see EntryCriteriaTest
 */
final readonly class EntryCriteria
{
    /**
     * @param null|list<string> $entities
     * @param list<string>      $rootPaths
     * @param list<string>      $types
     * @param list<int|string>  $blameIds
     * @param list<string>      $changedFields
     */
    public function __construct(
        public ?array $entities = null,
        public ?string $objectId = null,
        public ?string $rootClass = null,
        public ?string $rootId = null,
        public array $rootPaths = [],
        public array $types = [],
        public array $blameIds = [],
        public array $changedFields = [],
        public ?string $transactionId = null,
        public ?\DateTimeImmutable $since = null,
        public ?\DateTimeImmutable $until = null,
    ) {
        if (null !== $entities && [] === $entities) {
            throw new InvalidArgumentException('The list of entities cannot be empty: pass null to read all entities.');
        }

        foreach (['objectId' => $objectId, 'rootClass' => $rootClass, 'rootId' => $rootId, 'transactionId' => $transactionId] as $name => $value) {
            if ('' === $value) {
                throw new InvalidArgumentException(\sprintf('The "%s" criterion cannot be an empty string: pass null to leave it out.', $name));
            }
        }

        foreach (['entities' => $entities ?? [], 'rootPaths' => $rootPaths] as $name => $values) {
            if (\in_array('', $values, true)) {
                throw new InvalidArgumentException(\sprintf('The "%s" criterion cannot hold an empty string.', $name));
            }
        }

        if (null !== $objectId && (null === $entities || 1 !== \count(array_unique($entities)))) {
            throw new InvalidArgumentException('An object id needs exactly one entity.');
        }

        if ((null === $rootClass) !== (null === $rootId)) {
            throw new InvalidArgumentException('An audit root needs both a class and an id.');
        }

        if (null !== $rootClass && null !== $objectId) {
            throw new InvalidArgumentException('An object id and an audit root cannot be combined.');
        }

        if ([] !== $rootPaths && null === $rootClass) {
            throw new InvalidArgumentException('Root paths need an audit root.');
        }

        if ([] !== $rootPaths && null !== $entities && [$rootClass] === array_values(array_unique($entities))) {
            throw new InvalidArgumentException('Root paths leave out the entries of the root itself: the entities cannot be the root class alone.');
        }

        foreach ($types as $type) {
            if (null === TransactionType::tryFrom($type)) {
                throw new InvalidArgumentException(\sprintf('Unknown operation type "%s".', $type));
            }
        }

        if ($since instanceof \DateTimeImmutable && $until instanceof \DateTimeImmutable && $since >= $until) {
            throw new InvalidArgumentException('The "since" date must be before the "until" date.');
        }
    }

    public function isRootHistory(): bool
    {
        return null !== $this->rootClass;
    }
}
