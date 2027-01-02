<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Tests\Revert\RevertPlannerTest;

/**
 * Turns the audit entries of an action into what puts the objects back as they were before it.
 *
 * The entries of each object are walked from the last one to the first one, from its current state: each step must find
 * the values its entry left, otherwise something else changed the object since. What differs in the end between the
 * current state and the one reached is the plan.
 *
 * @see RevertPlannerTest
 */
final class RevertPlanner
{
    /**
     * Seconds between a change and its audit entry, for a date that the application writes at each change.
     */
    private const int CLOCK_TOLERANCE = 60;

    private const string UNKNOWN_OBJECT = 'its audit entry does not tell which object it referred to';

    /** @var array<string, ?ObjectState> states once reverted, by object */
    private array $states = [];

    /** @var array<string, ?ObjectState> current states, by object */
    private array $initial = [];

    /** @var array<string, true> objects created by what is reverted, which are in the trash once reverted */
    private array $leftInTrash = [];

    /** @var list<Obstacle> */
    private array $obstacles = [];

    /** @var list<Obstacle> */
    private array $notices = [];

    private ConflictStrategy $strategy = ConflictStrategy::Refuse;

    public function __construct(private readonly RevertStoreInterface $store) {}

    /**
     * @param iterable<Entry> $entries        all the entries of the transactions, in any order
     * @param list<string>    $transactionIds
     */
    public function plan(iterable $entries, array $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse): RevertPlan
    {
        $this->states = [];
        $this->initial = [];
        $this->leftInTrash = [];
        $this->obstacles = [];
        $this->notices = [];
        $this->strategy = $strategy;
        $links = [];
        $labels = [];
        $objects = [];
        foreach ($this->byObject($entries) as $key => [$object, $objectEntries]) {
            $objects[$key] = $object;
            $labels[$key] = $this->label($objectEntries[0], $object);
            $this->initial[$key] = $this->store->load($object);
            $links[$key] = [];
            $this->states[$key] = $this->walk($object, $objectEntries, $this->initial[$key], $links[$key]);
        }

        $operations = [];
        foreach ($objects as $key => $object) {
            $operation = $this->operation($object, $labels[$key], $this->initial[$key]);
            if ($operation instanceof RevertOperation) {
                $operations[] = $operation;
            }

            array_push($operations, ...$this->linkOperations($object, $labels[$key], $links[$key]));
        }

        return new RevertPlan($transactionIds, $operations, $this->obstacles, $this->notices);
    }

    /**
     * The entries of each object, most recent first; the objects changed last come first.
     *
     * @param iterable<Entry> $entries
     *
     * @return array<string, array{Reference, non-empty-list<Entry>}>
     */
    private function byObject(iterable $entries): array
    {
        $objects = [];
        foreach ($entries as $entry) {
            $source = $entry->getDiffSource() ?? [];
            $class = \is_string($source['class'] ?? null) ? $source['class'] : (string) $entry->entity;
            $object = new Reference($class, $entry->objectId);
            $objects[(string) $object][0] ??= $object;
            $objects[(string) $object][1][] = $entry;
        }

        foreach ($objects as &$object) {
            usort($object[1], static fn (Entry $a, Entry $b): int => $b->id <=> $a->id);
        }

        unset($object);
        uasort($objects, static fn (array $a, array $b): int => strcmp($b[1][0]->getSortKey(), $a[1][0]->getSortKey()));

        return $objects;
    }

    private function label(Entry $entry, Reference $object): string
    {
        $label = $entry->getDiffSource()['label'] ?? null;

        return \is_string($label) && '' !== $label ? $label : (string) $object;
    }

    /**
     * @param non-empty-list<Entry>                                                         $entries
     * @param array<string, array{field: string, target: Reference, from: int, count: int}> $links
     */
    private function walk(Reference $object, array $entries, ?ObjectState $state, array &$links): ?ObjectState
    {
        $initial = $state;
        $reverted = \array_map(static fn (Entry $entry): ?int => $entry->id, $entries);
        $softDeleteField = $this->store->softDeleteField($object->class);
        $transactions = [];
        foreach ($entries as $entry) {
            $transactions[(string) $entry->transactionId][] = $entry;
        }

        foreach ($transactions as $transaction) {
            $isTrashed = !$state instanceof ObjectState || $state->trashed;
            $isRecreated = $this->isRecreated($object, $transaction, $state, $softDeleteField);
            foreach ($isRecreated ? self::removalsLast($transaction) : self::inOrder($transaction, $isTrashed, $softDeleteField) as $entry) {
                if ($entry->schemaVersion < 2) {
                    $this->report(ObstacleKind::Unsupported, $object, 'its audit entry has the format of an older version');

                    continue;
                }

                switch (TransactionType::tryFrom($entry->type)) {
                    case TransactionType::Insert:
                        if ($entry->isSnapshot()) {
                            break;
                        }

                        if ($state?->trashed && $initial instanceof ObjectState) {
                            // it stays there, or goes back there when the action restored it
                            $state = $initial->trashed ? $initial : new ObjectState([...$initial->values, (string) $softDeleteField => $state->values[$softDeleteField] ?? null], true);
                            $this->leftInTrash[(string) $object] = true;
                        } elseif ($state instanceof ObjectState && !$state->trashed) {
                            if ($this->isReplaced($object, $entry, $reverted)) {
                                // whatever the strategy: the object of today is not the one of the action
                                $this->report(ObstacleKind::Replaced, $object, 'the object that the action created was deleted since, this one was created later with the same identifier');
                                $links = [];

                                return $initial;
                            }

                            if ($this->isChangedSince($object, $entry, $state, $reverted)) {
                                $this->report(ObstacleKind::Conflict, $object, 'it was changed since its creation');
                                if (ConflictStrategy::Skip === $this->strategy) {
                                    // left as it is: neither its links nor its later changes are undone
                                    $links = [];

                                    return $initial;
                                }
                            }

                            $state = null;
                        }

                        if (!$state instanceof ObjectState || $initial instanceof ObjectState) {
                            $this->forget($object, $state === $initial);
                        }

                        break;

                    case TransactionType::Update:
                        if (!$state instanceof ObjectState) {
                            if (array_any($entries, static fn (Entry $other): bool => self::isCreation($other) && $other->id < $entry->id)) {
                                // created by what is reverted, and deleted since: there is nothing left to put back
                                break;
                            }

                            $this->report(ObstacleKind::ObjectMissing, $object, 'it does not exist any more');

                            return null;
                        }

                        $isCreated = array_any($entries, static fn (Entry $other): bool => self::isCreation($other) && $other->id < $entry->id);
                        $state = $this->undoUpdate($object, $entry, $state, $isCreated);
                        if (null !== $softDeleteField && \array_key_exists($softDeleteField, $entry->getDiffs())) {
                            // back in the trash, or out of it, unless the date it was given is a conflict
                            $state = new ObjectState($state->values, null !== ($state->values[$softDeleteField] ?? null));
                        }

                        break;

                    case TransactionType::Remove:
                        if ((!$state instanceof ObjectState || $state->trashed) && $this->isDeletedAgain($object, $entry, $softDeleteField, $reverted)) {
                            $this->report(ObstacleKind::Conflict, $object, 'it was put back since, then deleted again');
                            if (ConflictStrategy::Skip === $this->strategy) {
                                // left as it is, and so are its links
                                return $initial;
                            }
                        }

                        if (!$state instanceof ObjectState) {
                            $state = $this->stateBeforeRemoval($object, $entry, $softDeleteField, $reverted, $isRecreated);
                        } elseif ($state->trashed) {
                            $state = new ObjectState(null === $softDeleteField ? $state->values : [...$state->values, $softDeleteField => null]);
                        }

                        break;

                    case TransactionType::Associate:
                    case TransactionType::Dissociate:
                        $this->undoLink($object, $entry, $links);

                        break;

                    default:
                        $this->report(ObstacleKind::Unsupported, $object, \sprintf('the operation "%s" is unknown', $entry->type));
                }
            }
        }

        if (!$state instanceof ObjectState && $initial?->trashed) {
            // created, then soft deleted, by what is reverted
            $this->leftInTrash[(string) $object] = true;

            return $initial;
        }

        return $state;
    }

    private static function isCreation(Entry $entry): bool
    {
        return TransactionType::Insert->value === $entry->type && !$entry->isSnapshot();
    }

    /**
     * Whether a transaction deleted an object, then created it again with the same identifier. Its entries are the ones
     * of an object created, then deleted: what came before them tells one from the other, or else the current state.
     *
     * @param non-empty-list<Entry> $entries most recent first
     */
    private function isRecreated(Reference $object, array $entries, ?ObjectState $state, ?string $softDeleteField): bool
    {
        if (!array_any($entries, self::isCreation(...)) || !array_any($entries, static fn (Entry $entry): bool => TransactionType::Remove->value === $entry->type)) {
            return false;
        }

        $existed = null;
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $entries[\count($entries) - 1]->id) {
                break;
            }

            $existed = match ($entry->type) {
                TransactionType::Insert->value, TransactionType::Update->value => true,
                TransactionType::Remove->value => false,
                default => $existed,
            };
        }

        return $existed ?? (null === $softDeleteField && $state instanceof ObjectState);
    }

    /**
     * @param non-empty-list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function removalsLast(array $entries): array
    {
        $isRemoval = static fn (Entry $entry): bool => TransactionType::Remove->value === $entry->type;

        return [...array_filter($entries, static fn (Entry $entry): bool => !$isRemoval($entry)), ...array_filter($entries, $isRemoval)];
    }

    /**
     * The entries of a transaction on an object, most recent first. The providers write the updates before the removals,
     * whatever their order: soft deletions and restorations are put back in turn, from the state they lead to.
     *
     * @param non-empty-list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function inOrder(array $entries, bool $isTrashed, ?string $softDeleteField): array
    {
        $removals = array_values(array_filter($entries, static fn (Entry $entry): bool => TransactionType::Remove->value === $entry->type));
        if (null === $softDeleteField || [] === $removals || !array_any($entries, static fn (Entry $entry): bool => self::isRestoration($entry, $softDeleteField))) {
            return $entries;
        }

        $ordered = [];
        foreach ($entries as $entry) {
            if (TransactionType::Remove->value === $entry->type) {
                continue;
            }

            if ($isTrashed && [] !== $removals) {
                $ordered[] = array_shift($removals);
                $isTrashed = false;
            }

            $ordered[] = $entry;
            $isTrashed = $isTrashed || self::isRestoration($entry, $softDeleteField);
        }

        return [...$ordered, ...$removals];
    }

    private static function isRestoration(Entry $entry, string $softDeleteField): bool
    {
        $change = TransactionType::Update->value === $entry->type ? $entry->getDiffs()[$softDeleteField] ?? null : null;

        return \is_array($change) && null !== ($change['old'] ?? null) && null === ($change['new'] ?? null);
    }

    /**
     * Whether another object took the identifier of the one that an entry created, unless a revert put that one back.
     *
     * @param list<null|int> $reverted ids of the entries of the object that are reverted
     */
    private function isReplaced(Reference $object, Entry $creation, array $reverted): bool
    {
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id > $creation->id
                && self::isCreation($entry)
                && BlameContext::REVERT !== ($entry->via['type'] ?? null)
                && !\in_array($entry->id, $reverted, true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object was created again or restored after a removal, by something else than what is reverted: it is not
     * this removal that left it deleted.
     *
     * @param list<null|int> $reverted ids of the entries of the object that are reverted
     */
    private function isDeletedAgain(Reference $object, Entry $removal, ?string $softDeleteField, array $reverted): bool
    {
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id > $removal->id
                && !\in_array($entry->id, $reverted, true)
                && (self::isCreation($entry) || null !== $softDeleteField && self::isRestoration($entry, $softDeleteField))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<null|int> $reverted ids of the entries of the object that are reverted
     */
    private function isChangedSince(Reference $object, Entry $entry, ObjectState $state, array $reverted): bool
    {
        foreach ($entry->getDiffs() as $name => $change) {
            $field = $this->field($object, (string) $name);
            if (!$field instanceof Field || !self::isReadable($field) || !\is_array($change)) {
                continue;
            }

            if (FieldKind::Automatic === $field->kind) {
                continue;
            }

            $created = $entry->isDeepDiff((string) $name) ? JsonDiff::apply($change, null) : $this->value($object, (string) $name, $change['new'] ?? null);
            if (!$this->isSame($object, $field, (string) $name, $state->values[$name] ?? null, $created)) {
                return true;
            }
        }

        // a field empty at the creation is not in its entry, nor are the links
        $created = $entry->getDiffs();
        foreach ($this->store->history($object) as $other) {
            if ($other->id <= $entry->id || \in_array($other->id, $reverted, true)) {
                continue;
            }

            if (\in_array($other->type, [TransactionType::Associate->value, TransactionType::Dissociate->value], true)) {
                return true;
            }

            if (TransactionType::Update->value === $other->type && array_any(
                array_keys($other->getDiffs()),
                fn (int|string $name): bool => $this->isFieldChangedSince($this->field($object, (string) $name), \array_key_exists($name, $created), $state->values[$name] ?? null),
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a field that an entry changed after the creation of its object is not as it was created.
     *
     * @param bool $isCompared whether the entry of the creation holds its value, compared with the current one
     */
    private function isFieldChangedSince(?Field $field, bool $isCompared, mixed $value): bool
    {
        return match (true) {
            !$field instanceof Field, FieldKind::Automatic === $field->kind => false,
            // its values are not in the entries: it was changed, no matter to what
            !self::isReadable($field) => true,
            default => !$isCompared && null !== $value,
        };
    }

    /**
     * @param bool $isCreated whether the creation of the object is undone too: what its entries do not tell does not matter
     */
    private function undoUpdate(Reference $object, Entry $entry, ObjectState $state, bool $isCreated): ObjectState
    {
        $values = $state->values;
        foreach ($entry->getDiffs() as $name => $change) {
            $name = (string) $name;
            $field = $this->readableField($object, $name);
            if (!$field instanceof Field || FieldKind::Automatic === $field->kind || !\is_array($change)) {
                continue;
            }

            $current = $values[$name] ?? null;
            if ($entry->isDeepDiff($name) && [] === $change) {
                // null to an empty document or the other way round, or a document replaced by null (Doctrine provider
                // before 2.4)
                $before = null;
                if (!$this->documentBefore($object, $entry, $name, $current, $before)) {
                    if ([] !== $current) {
                        $this->report(ObstacleKind::UnreadableValue, $object, 'its value is not in the audit entries', $name);

                        continue;
                    }

                    // an empty document, as null to an empty document left it
                    $before = null;
                }

                $conflict = null !== $current && ([] !== $current || null !== $before && [] !== $before);
            } elseif ($entry->isDeepDiff($name)) {
                $conflict = null !== $current && !\is_array($current);
                $before = JsonDiff::revert($change, \is_array($current) ? $current : null, $conflict);
                if ([] === $before && $field->nullable && JsonDiff::hasOnly($change, 'new')) {
                    $before = $this->emptyDocument($object, $entry, $name);
                }
            } else {
                $before = $this->value($object, $name, $change['old'] ?? null);
                if (!$isCreated && $this->isUnknown($object, $field, $name, $entry, $change['old'] ?? null, $before)) {
                    // left as it is, not as another change of the action left it
                    $initial = $this->initial[(string) $object]->values ?? [];
                    unset($values[$name]);
                    $values += array_intersect_key($initial, [$name => true]);

                    continue;
                }

                $after = $this->value($object, $name, $change['new'] ?? null);
                $conflict = !$this->isSame($object, $field, $name, $current, $after) && !$this->isSame($object, $field, $name, $current, $before);
                if ($conflict && null !== $before && $this->isDateOfTheChange($object, $name, $after, $entry)) {
                    // the date of the last update, which the changes made since moved forward
                    continue;
                }
            }

            if ($conflict) {
                $this->report(ObstacleKind::Conflict, $object, 'it was changed since', $name);
                if (ConflictStrategy::Overwrite !== $this->strategy) {
                    continue;
                }
            }

            $values[$name] = $before;
        }

        return new ObjectState($values, $state->trashed);
    }

    /**
     * Whether two values are the same, or two texts of the same instant.
     */
    private function isSame(Reference $object, Field $field, string $name, mixed $a, mixed $b): bool
    {
        if (ValueComparator::same($a, $b, $field)) {
            return true;
        }

        if (!\is_string($a) || !\is_string($b)) {
            return false;
        }

        [$a, $b] = [$this->store->instant($object->class, $name, $a), $this->store->instant($object->class, $name, $b)];

        return $a instanceof \DateTimeInterface && $a->format('U.u') === $b?->format('U.u');
    }

    /**
     * Whether an entry does not tell the former value of a field, which is reported.
     */
    private function isUnknown(Reference $object, Field $field, string $name, Entry $entry, mixed $audited, mixed $before): bool
    {
        $reason = match (true) {
            null !== $before => null,
            FieldKind::Association === $field->kind && null !== $audited => self::UNKNOWN_OBJECT,
            $field->hasDefault && $this->isDefaultValue($object, $field, $name, $entry) => 'its audit entry does not tell the default value that the database gave it',
            default => null,
        };
        if (null === $reason) {
            return false;
        }

        $this->report(ObstacleKind::UnreadableValue, $object, $reason, $name);

        return true;
    }

    /**
     * Whether the null that an entry holds for a former value may be the default value of the database: the application
     * created the object without this field, then changed it without reading it again.
     */
    private function isDefaultValue(Reference $object, Field $field, string $name, Entry $change): bool
    {
        $isUntold = false;
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $change->id) {
                break;
            }

            if (TransactionType::Insert->value === $entry->type) {
                $isUntold = true;
            }

            // a snapshot was read in the database: what it leaves out was null
            if ($entry->isSnapshot() || \array_key_exists($name, $entry->getDiffs())) {
                $isUntold = false;
            }
        }

        return $isUntold || !$field->nullable;
    }

    /**
     * What a nullable JSON column held before its first keys: null, or an empty document. The change is written the same
     * way, only the entry of the creation tells one from the other.
     *
     * @return null|array{}
     */
    private function emptyDocument(Reference $object, Entry $change, string $name): ?array
    {
        $last = null;
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $change->id) {
                break;
            }

            if (TransactionType::Insert->value === $entry->type || TransactionType::Update->value === $entry->type && \array_key_exists($name, $entry->getDiffs())) {
                $last = $entry;
            }
        }

        if ($last instanceof Entry && TransactionType::Insert->value === $last->type) {
            return $last->isDeepDiff($name) && [] === ($last->getDiffs()[$name] ?? null) ? [] : null;
        }

        $this->noticeEmptyDocument($object, $name, null);

        return null;
    }

    private function noticeEmptyDocument(Reference $object, string $name, mixed $document): void
    {
        $this->notices[] = new Obstacle(ObstacleKind::UnknownState, $object, \sprintf(
            '%s (%s): it was empty, its audit entries do not tell whether it was null or an empty document: %s.',
            $object,
            $name,
            match ($document) {
                null => 'it is null once reverted',
                [] => 'it is an empty document once reverted',
                default => 'it is left as it is',
            },
        ), $name);
    }

    /**
     * Whether an entry changed a field after another one.
     */
    private function isWrittenSince(Reference $object, Entry $change, string $name): bool
    {
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id > $change->id && TransactionType::Update->value === $entry->type && \array_key_exists($name, $entry->getDiffs())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the document that a JSON field held before a change written as an empty deep diff, from the previous entries.
     * Returns false when they do not tell it.
     */
    private function documentBefore(Reference $object, Entry $change, string $name, mixed $current, mixed &$document): bool
    {
        $field = $this->field($object, $name);
        $isKnown = false;
        $isUncertain = false;
        $document = null;
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $change->id) {
                break;
            }

            if (TransactionType::Insert->value === $entry->type) {
                $isKnown = true;
                $isUncertain = false;
                $document = null;
            }

            $diff = $entry->getDiffs()[$name] ?? null;
            if (!$field instanceof Field || !\is_array($diff) || !\in_array($entry->type, [TransactionType::Insert->value, TransactionType::Update->value], true)) {
                continue;
            }

            if ($entry->schemaVersion < 2) {
                $isKnown = false;

                continue;
            }

            $isUncertain = false;
            $document = $entry->isDeepDiff($name) ? self::documentAfter($diff, $field, $document, $isUncertain) : $this->value($object, $name, $diff['new'] ?? null);
        }

        if ($isUncertain) {
            // null or an empty document: the change led to the other one, the current value unless it changed since
            $document = $this->isWrittenSince($object, $change, $name) ? $current : (null === $current ? [] : null);
            $this->noticeEmptyDocument($object, $name, $document);
        }

        return $isKnown;
    }

    /**
     * The document that a deep diff leads to, from the one before it.
     *
     * @param array<array-key, mixed> $diff
     * @param bool                    $isUncertain set to true when a nullable field was emptied: the entry is the same
     *                                             for null and for an empty document
     */
    private static function documentAfter(array $diff, Field $field, mixed $document, bool &$isUncertain): mixed
    {
        if ([] === $diff) {
            // null to an empty document, or a document to null
            return null === $document ? [] : null;
        }

        $after = JsonDiff::apply($diff, \is_array($document) ? $document : null);
        if ([] === $after && $field->nullable && JsonDiff::hasOnly($diff, 'old')) {
            $isUncertain = true;

            return null;
        }

        return $after;
    }

    /**
     * The state of an object before its removal: the one its entry recorded (full_snapshot_on_remove), or else the one
     * its previous entries lead to.
     *
     * @param list<null|int> $reverted    ids of the entries of the object that are reverted
     * @param bool           $isRecreated whether the transaction created the object again after its removal
     */
    private function stateBeforeRemoval(Reference $object, Entry $removal, ?string $softDeleteField, array $reverted, bool $isRecreated): ?ObjectState
    {
        $values = [];
        if ([] !== $removal->getDiffs()) {
            foreach ($removal->getDiffs() as $name => $change) {
                $name = (string) $name;
                if (\is_array($change) && \array_key_exists('old', $change) && null === $change['old'] && null === ($change['new'] ?? null) && $this->field($object, $name) instanceof Field) {
                    // an empty field, whatever its kind
                    $values[$name] = null;

                    continue;
                }

                $field = $this->readableField($object, $name);
                if (!$field instanceof Field || !\is_array($change)) {
                    continue;
                }

                $value = $removal->isDeepDiff($name) ? JsonDiff::revert($change, null) : $this->value($object, $name, $change['old'] ?? null);
                if (!$this->isUnknownObject($object, $field, $name, $change['old'] ?? null, $value)) {
                    $values[$name] = $value;
                }
            }

            return new ObjectState($values, null !== $softDeleteField && null !== ($values[$softDeleteField] ?? null));
        }

        $isKnown = false;
        $softDeletions = [];
        $restorations = 0;
        $names = [];
        $uncertain = [];
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $removal->id || $isRecreated && $entry->transactionId === $removal->transactionId) {
                break;
            }

            $type = TransactionType::tryFrom($entry->type);
            if (TransactionType::Remove === $type) {
                $softDeletions[] = $entry->id;
            } elseif (null !== $softDeleteField && self::isRestoration($entry, $softDeleteField)) {
                ++$restorations;
            }

            if ($entry->schemaVersion < 2 || !\in_array($type, [TransactionType::Insert, TransactionType::Update], true)) {
                continue;
            }

            if (TransactionType::Insert === $type) {
                $isKnown = true;
                $softDeletions = [];
                $restorations = 0;
                $values = [];
                $names = [];
                $uncertain = [];
            }

            foreach ($entry->getDiffs() as $name => $change) {
                $name = (string) $name;
                $names[$name] = true;
                $field = $this->field($object, $name);
                if (!$field instanceof Field || !self::isReadable($field) || !\is_array($change)) {
                    continue;
                }

                $uncertain[$name] = false;
                $values[$name] = $entry->isDeepDiff($name)
                    ? self::documentAfter($change, $field, $values[$name] ?? null, $uncertain[$name])
                    : $this->value($object, $name, $change['new'] ?? null);
            }
        }

        if (!$isKnown) {
            $this->report(ObstacleKind::UnknownState, $object, 'its audit entries do not tell its values before its deletion (see the full_snapshot_on_remove option)');

            return null;
        }

        foreach (array_keys($names) as $name) {
            $this->readableField($object, (string) $name);
        }

        foreach (array_keys(array_filter($uncertain)) as $name) {
            $this->noticeEmptyDocument($object, (string) $name, null);
        }

        if (null === $softDeleteField || \count($softDeletions) <= $restorations) {
            return new ObjectState($values);
        }

        // already soft deleted: the entry of a removal does not hold its date, unless it is reverted too
        if (!\in_array($softDeletions[\count($softDeletions) - 1], $reverted, true)) {
            $this->report(ObstacleKind::UnknownState, $object, 'it was already soft deleted, its audit entries do not tell when (see the full_snapshot_on_remove option)');

            return null;
        }

        return new ObjectState($values, true);
    }

    /**
     * @param array<string, array{field: string, target: Reference, from: int, count: int}> $links
     */
    private function undoLink(Reference $object, Entry $entry, array &$links): void
    {
        $diffs = $entry->getDiffs();
        $target = Reference::fromSummary($entry->getDiffTarget());
        $field = $entry->getDiffSource()['field'] ?? null;
        if (!isset($diffs['join_table'])) {
            // the other side of a to-one association: the entry of the target tells it, when the target is audited
            if ($target instanceof Reference && !$this->store->isAudited($target->class)) {
                $this->report(ObstacleKind::NotAudited, $object, \sprintf('%s, linked to it, is not audited', $target), \is_string($field) ? $field : null);
            }

            return;
        }

        if (false === ($diffs['is_owning_side'] ?? true)) {
            return;
        }

        if (!$target instanceof Reference || !\is_string($field)) {
            $this->report(ObstacleKind::Unsupported, $object, 'its audit entry does not tell the relation of a link');

            return;
        }

        $key = $field."\0".$target;
        if (!isset($links[$key])) {
            $current = $this->store->countLinks($object, $field, $target);
            if (null === $current) {
                $this->report(ObstacleKind::UnknownField, $object, 'there is no such relation any more', $field);

                return;
            }

            $links[$key] = ['field' => $field, 'target' => $target, 'from' => $current, 'count' => 0];
        }

        // each entry made or removed the link: their number tells the state before them, whatever their order
        $links[$key]['count'] += TransactionType::Associate->value === $entry->type ? 1 : -1;
    }

    private function operation(Reference $object, string $label, ?ObjectState $initial): ?RevertOperation
    {
        $state = $this->states[(string) $object];
        if (!$state instanceof ObjectState) {
            return $initial instanceof ObjectState && !$initial->trashed ? new RevertOperation(OperationKind::Delete, $object, $label, [], $this->deletedValues($object, $initial)) : null;
        }

        $values = $state->values;
        $previous = [];
        if (isset($this->leftInTrash[(string) $object])) {
            // its row must not prevent the deletion of the objects it refers to
            $values = [...$values, ...\array_map(static fn (): null => null, array_filter($values, fn (mixed $value, string $name): bool => $this->isEmptied($object, $name, $value), ARRAY_FILTER_USE_BOTH))];
        }

        if ($initial instanceof ObjectState) {
            $values = array_filter(
                $values,
                fn (mixed $value, string $name): bool => !ValueComparator::same($value, $initial->values[$name] ?? null, $this->field($object, $name)),
                ARRAY_FILTER_USE_BOTH,
            );
            $previous = array_intersect_key($initial->values, $values);
        }

        foreach ($values as $name => $value) {
            if ($value instanceof Reference && !$this->exists($value)) {
                $this->report(ObstacleKind::ReferenceMissing, $object, \sprintf('%s does not exist any more', $value), $name);
                unset($values[$name], $previous[$name]);
            }
        }

        $isRestored = $initial instanceof ObjectState && $initial->trashed && !$state->trashed;
        if ($isRestored) {
            // its date of deletion goes with the restoration
            $softDeleteField = (string) $this->store->softDeleteField($object->class);
            unset($values[$softDeleteField], $previous[$softDeleteField]);
        }

        return match (true) {
            !$initial instanceof ObjectState => new RevertOperation(OperationKind::Create, $object, $label, $values),
            $isRestored => new RevertOperation(OperationKind::Restore, $object, $label, $values, $previous),
            [] !== $values => new RevertOperation(OperationKind::Update, $object, $label, $values, $previous),
            default => null,
        };
    }

    /**
     * Whether a reference to an object whose row is deleted by the plan can be emptied.
     */
    private function isEmptied(Reference $object, string $name, mixed $value): bool
    {
        if (!$value instanceof Reference || $this->exists($value) || !$this->initial[(string) $value] instanceof ObjectState) {
            return false;
        }

        $field = $this->field($object, $name);

        return $field instanceof Field && self::isReadable($field) && $field->nullable && null === $this->store->softDeleteField($value->class);
    }

    /**
     * The values that a deletion loses, for the plan: not the ones that the entries do not tell, which may change while
     * the plan is read. The objects referred to are kept: they tell what is deleted first.
     *
     * @return array<string, mixed>
     */
    private function deletedValues(Reference $object, ObjectState $state): array
    {
        return array_filter($state->values, function (mixed $value, string $name) use ($object): bool {
            $field = $this->field($object, $name);

            return $value instanceof Reference || $field instanceof Field && self::isReadable($field) && FieldKind::Automatic !== $field->kind;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array<string, array{field: string, target: Reference, from: int, count: int}> $links
     *
     * @return list<RevertOperation>
     */
    private function linkOperations(Reference $object, string $label, array $links): array
    {
        $operations = [];
        foreach ($links as $link) {
            $isLinked = $link['from'] > 0;
            $before = 0 === $link['count'] ? $isLinked : $link['count'] < 0;
            // the links of an object go with it
            if ($isLinked === $before || !$this->exists($object)) {
                continue;
            }

            if (!$before && $link['from'] > $link['count']) {
                $this->report(ObstacleKind::Unsupported, $object, \sprintf('it is linked to %s several times, nothing tells which link the action made', $link['target']), $link['field']);

                continue;
            }

            if ($before && !$this->exists($link['target'])) {
                $this->report(ObstacleKind::ReferenceMissing, $object, \sprintf('%s does not exist any more', $link['target']), $link['field']);

                continue;
            }

            $operations[] = new RevertOperation($before ? OperationKind::Link : OperationKind::Unlink, $object, $label, field: $link['field'], target: $link['target']);
        }

        return $operations;
    }

    /**
     * Whether an object exists once the action is reverted. One that is in the trash already does not, one that the
     * revert puts back there was in the trash when what refers to it was written.
     */
    private function exists(Reference $object): bool
    {
        $key = (string) $object;
        if (!\array_key_exists($key, $this->states)) {
            $this->states[$key] = $this->initial[$key] = $this->store->load($object);
        }

        return $this->states[$key] instanceof ObjectState && (!$this->states[$key]->trashed || true !== $this->initial[$key]?->trashed);
    }

    /**
     * A field of the class of an object, unreadable when the entries of this very object do not tell it.
     */
    private function field(Reference $object, string $name): ?Field
    {
        $field = $this->store->field($object->class, $name);
        if ($field instanceof Field
            && isset($this->initial[(string) $object]->unreadable[$name])
            && !\in_array($field->kind, [FieldKind::Masked, FieldKind::Automatic], true)
        ) {
            return new Field(FieldKind::Unreadable, $field->nullable, $field->numeric, $field->scale, $field->hasDefault);
        }

        return $field;
    }

    /**
     * The field, or null when its value cannot be read from the entries, which is reported.
     */
    private function readableField(Reference $object, string $name): ?Field
    {
        $field = $this->field($object, $name);
        if (!$field instanceof Field) {
            $this->report(ObstacleKind::UnknownField, $object, 'there is no such field any more', $name);

            return null;
        }

        if (self::isReadable($field)) {
            return $field;
        }

        FieldKind::Masked === $field->kind
            ? $this->report(ObstacleKind::MaskedValue, $object, 'its value is masked in the audit entries', $name)
            : $this->report(ObstacleKind::UnreadableValue, $object, 'its value is not in the audit entries, or its field is not audited any more', $name);

        return null;
    }

    /**
     * Whether an association held an object that its entry does not identify, which is reported: the providers may write
     * the entry once the object is deleted.
     */
    private function isUnknownObject(Reference $object, Field $field, string $name, mixed $audited, mixed $value): bool
    {
        if (FieldKind::Association !== $field->kind || null === $audited || null !== $value) {
            return false;
        }

        $this->report(ObstacleKind::UnreadableValue, $object, self::UNKNOWN_OBJECT, $name);

        return true;
    }

    private static function isReadable(Field $field): bool
    {
        return !\in_array($field->kind, [FieldKind::Masked, FieldKind::Unreadable], true);
    }

    /**
     * Whether a value is a date written at the time of the change ("updated at").
     */
    private function isDateOfTheChange(Reference $object, string $name, mixed $value, Entry $entry): bool
    {
        $instant = null === $value ? null : $this->store->instant($object->class, $name, $value);

        return $instant instanceof \DateTimeInterface
            && $entry->createdAt instanceof \DateTimeInterface
            && abs($instant->getTimestamp() - $entry->createdAt->getTimestamp()) <= self::CLOCK_TOLERANCE;
    }

    /**
     * A value of a change as the store gives it, without the label of a labelled one (#[DiffLabel]).
     */
    private function value(Reference $object, string $name, mixed $value): mixed
    {
        if (FieldKind::Json !== $this->field($object, $name)?->kind && \is_array($value) && 2 === \count($value) && \array_key_exists('value', $value) && \array_key_exists('label', $value)) {
            $value = $value['value'];
        }

        return $this->store->readValue($object->class, $name, $value);
    }

    /**
     * An obstacle, once per object and field, unless the strategy goes on without: a notice then.
     */
    private function report(ObstacleKind $kind, Reference $object, string $reason, ?string $field = null): void
    {
        if (ObstacleKind::Conflict === $kind && ConflictStrategy::Overwrite === $this->strategy) {
            $reason .= ', and this change is lost';
        }

        $obstacle = new Obstacle($kind, $object, \sprintf('%s%s: %s.', $object, null === $field ? '' : ' ('.$field.')', $reason), $field);
        $isLifted = match ($this->strategy) {
            ConflictStrategy::Refuse => false,
            ConflictStrategy::Skip => true,
            ConflictStrategy::Overwrite => ObstacleKind::Conflict === $kind,
        };

        if ($isLifted) {
            if (!\in_array($obstacle, $this->notices, false)) {
                $this->notices[] = $obstacle;
            }
        } elseif (!\in_array($obstacle, $this->obstacles, false)) {
            $this->obstacles[] = $obstacle;
        }
    }

    /**
     * Forgets what the entries do not tell of an object whose creation is undone: nothing is put back in it.
     *
     * @param bool $isLeft whether it is left as it is (deleted, or in the trash), whatever changed it since
     */
    private function forget(Reference $object, bool $isLeft): void
    {
        $kinds = [ObstacleKind::MaskedValue, ObstacleKind::UnreadableValue, ObstacleKind::UnknownField, ObstacleKind::UnknownState, ...$isLeft ? [ObstacleKind::Conflict] : []];
        $isKept = static fn (Obstacle $obstacle): bool => (string) $obstacle->object !== (string) $object || !\in_array($obstacle->kind, $kinds, true);
        $this->obstacles = array_values(array_filter($this->obstacles, $isKept));
        $this->notices = array_values(array_filter($this->notices, $isKept));
    }
}
