<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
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
 * - origins: where the changes came from (BlameOrigin values: "http", "console", "messenger", "agent",
 *   "system")
 * - anonymous: only the entries made without user (no blame id); cannot be combined with blameIds nor impersonation
 * - impersonated and impersonatorId: only the entries made while a user impersonated another one (switch user), by
 *   any impersonator, or by the one of that id
 * - fieldValues: entries that changed a field from or to a value (see FieldValue), all of them
 * - extraData: entries whose extra data hold these scalar values, by key (nested keys separated by dots)
 *
 * Criteria on the content of the JSON columns (changedFields, impersonation, fieldValues, extraData, and origins for
 * some of their values) need a storage that supports JSON search.
 *
 * @see EntryCriteriaTest
 */
final readonly class EntryCriteria
{
    /**
     * @param null|list<string>                    $entities
     * @param list<string>                         $rootPaths
     * @param list<string>                         $types
     * @param list<int|string>                     $blameIds
     * @param list<string>                         $changedFields
     * @param list<string>                         $origins
     * @param list<FieldValue>                     $fieldValues
     * @param array<string, bool|float|int|string> $extraData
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
        public array $origins = [],
        public bool $anonymous = false,
        public bool $impersonated = false,
        public ?string $impersonatorId = null,
        public array $fieldValues = [],
        public array $extraData = [],
    ) {
        if (null !== $entities && [] === $entities) {
            throw new InvalidArgumentException('The list of entities cannot be empty: pass null to read all entities.');
        }

        foreach (['objectId' => $objectId, 'rootClass' => $rootClass, 'rootId' => $rootId, 'transactionId' => $transactionId, 'impersonatorId' => $impersonatorId] as $name => $value) {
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

        foreach ($origins as $origin) {
            if (!\is_string($origin) || null === BlameOrigin::tryFrom($origin)) {
                throw new InvalidArgumentException(\sprintf('Unknown blame origin "%s", allowed values: %s.', $origin, implode(', ', \array_map(static fn (BlameOrigin $case): string => $case->value, BlameOrigin::cases()))));
            }
        }

        if ($anonymous && [] !== $blameIds) {
            throw new InvalidArgumentException('The entries made without user cannot be combined with user ids.');
        }

        if ($anonymous && $this->isImpersonation()) {
            throw new InvalidArgumentException('The entries made without user have no impersonator.');
        }

        foreach ($fieldValues as $fieldValue) {
            if (!$fieldValue instanceof FieldValue) {
                throw new InvalidArgumentException(\sprintf('A field value criterion must be a %s.', FieldValue::class));
            }
        }

        foreach ($extraData as $path => $value) {
            // a key of digits would read an element of an array on some databases (PostgreSQL), a member on others;
            // quotes, backslashes and brackets belong to the syntax of the JSON paths
            if (!\is_string($path) || 1 !== preg_match('/^[^."\\\\\[\]]+(?:\.[^."\\\\\[\]]+)*$/', $path) || array_any(explode('.', $path), static fn (string $key): bool => ctype_digit($key))) {
                throw new InvalidArgumentException(\sprintf('Invalid extra data key "%s": keys separated by dots, none empty, made of digits only, nor holding double quotes, backslashes or brackets.', $path));
            }

            if (!\is_scalar($value) || (\is_float($value) && !is_finite($value))) {
                throw new InvalidArgumentException(\sprintf('The extra data value of "%s" must be a scalar, not NAN nor INF.', $path));
            }
        }
    }

    public function isRootHistory(): bool
    {
        return null !== $this->rootClass;
    }

    /**
     * Whether only the entries made while a user impersonated another one are read.
     */
    public function isImpersonation(): bool
    {
        return $this->impersonated || null !== $this->impersonatorId;
    }
}
