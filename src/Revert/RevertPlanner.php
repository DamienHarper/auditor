<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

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

    /** @var array<string, ?ObjectState> states once reverted, by object */
    private array $states = [];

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
        $this->obstacles = [];
        $this->notices = [];
        $this->strategy = $strategy;
        $initial = [];
        $links = [];
        $labels = [];
        $objects = [];
        foreach ($this->byObject($entries) as $key => [$object, $objectEntries]) {
            $objects[$key] = $object;
            $labels[$key] = $this->label($objectEntries[0], $object);
            $initial[$key] = $this->store->load($object);
            $links[$key] = [];
            $this->states[$key] = $this->walk($object, $objectEntries, $initial[$key], $links[$key]);
        }

        $operations = [];
        foreach ($objects as $key => $object) {
            $operation = $this->operation($object, $labels[$key], $initial[$key]);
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
     * @param non-empty-list<Entry>                                                          $entries
     * @param array<string, array{field: string, target: Reference, from: bool, count: int}> $links
     */
    private function walk(Reference $object, array $entries, ?ObjectState $state, array &$links): ?ObjectState
    {
        $reverted = array_map(static fn (Entry $entry): ?int => $entry->id, $entries);
        foreach ($entries as $entry) {
            if ($entry->schemaVersion < 2) {
                $this->report(ObstacleKind::Unsupported, $object, 'its audit entry has the format of an older version');

                continue;
            }

            switch (TransactionType::tryFrom($entry->type)) {
                case TransactionType::Insert:
                    if (!$entry->isSnapshot() && $state instanceof ObjectState && !$state->trashed) {
                        if ($this->isChangedSince($object, $entry, $state, $reverted)) {
                            $this->report(ObstacleKind::Conflict, $object, 'it was changed since its creation');
                            if (ConflictStrategy::Skip === $this->strategy) {
                                return $state;
                            }
                        }

                        $state = null;
                    }

                    break;

                case TransactionType::Update:
                    if (!$state instanceof ObjectState) {
                        $this->report(ObstacleKind::ObjectMissing, $object, 'it does not exist any more');

                        return null;
                    }

                    $state = $this->undoUpdate($object, $entry, $state);

                    break;

                case TransactionType::Remove:
                    if (!$state instanceof ObjectState) {
                        $state = $this->stateBeforeRemoval($object, $entry);
                    } elseif ($state->trashed) {
                        $state = new ObjectState($state->values);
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

        return $state;
    }

    /**
     * @param list<null|int> $reverted ids of the entries of the object that are reverted
     */
    private function isChangedSince(Reference $object, Entry $entry, ObjectState $state, array $reverted): bool
    {
        foreach ($entry->getDiffs() as $name => $change) {
            $field = $this->store->field($object->class, (string) $name);
            if (!$field instanceof Field || !self::isReadable($field) || !\is_array($change)) {
                continue;
            }

            if (FieldKind::Automatic === $field->kind) {
                continue;
            }

            $created = $entry->isDeepDiff((string) $name) ? JsonDiff::apply($change, null) : $this->value($object, (string) $name, $change['new'] ?? null);
            if (!ValueComparator::same($state->values[$name] ?? null, $created)) {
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
                array_keys(array_diff_key($other->getDiffs(), $created)),
                fn (int|string $name): bool => null !== ($state->values[$name] ?? null) && FieldKind::Automatic !== $this->store->field($object->class, (string) $name)?->kind,
            )) {
                return true;
            }
        }

        return false;
    }

    private function undoUpdate(Reference $object, Entry $entry, ObjectState $state): ObjectState
    {
        $values = $state->values;
        foreach ($entry->getDiffs() as $name => $change) {
            $name = (string) $name;
            $field = $this->readableField($object, $name);
            if (!$field instanceof Field || FieldKind::Automatic === $field->kind || !\is_array($change)) {
                continue;
            }

            $current = $values[$name] ?? null;
            if ($entry->isDeepDiff($name)) {
                $conflict = null !== $current && !\is_array($current);
                $before = JsonDiff::revert($change, \is_array($current) ? $current : null, $conflict);
                // nothing before: the column was empty
                if ([] === $before && $field->nullable && JsonDiff::hasOnly($change, 'new')) {
                    $before = null;
                }
            } else {
                $before = $this->value($object, $name, $change['old'] ?? null);
                $after = $this->value($object, $name, $change['new'] ?? null);
                $conflict = !ValueComparator::same($current, $after) && !ValueComparator::same($current, $before);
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
     * The state of an object before its removal: the one its entry recorded (full_snapshot_on_remove), or else the one
     * its previous entries lead to.
     */
    private function stateBeforeRemoval(Reference $object, Entry $removal): ?ObjectState
    {
        $values = [];
        if ([] !== $removal->getDiffs()) {
            foreach ($removal->getDiffs() as $name => $change) {
                $name = (string) $name;
                if (\is_array($change) && \array_key_exists('old', $change) && null === $change['old'] && null === ($change['new'] ?? null) && $this->store->field($object->class, $name) instanceof Field) {
                    // an empty field, whatever its kind
                    $values[$name] = null;

                    continue;
                }

                $field = $this->readableField($object, $name);
                if (!$field instanceof Field || !\is_array($change)) {
                    continue;
                }

                $values[$name] = $removal->isDeepDiff($name) ? JsonDiff::revert($change, null) : $this->value($object, $name, $change['old'] ?? null);
            }

            return new ObjectState($values);
        }

        $isKnown = false;
        $names = [];
        foreach ($this->store->history($object) as $entry) {
            if ($entry->id >= $removal->id) {
                break;
            }

            $type = TransactionType::tryFrom($entry->type);
            if ($entry->schemaVersion < 2 || !\in_array($type, [TransactionType::Insert, TransactionType::Update], true)) {
                continue;
            }

            if (TransactionType::Insert === $type) {
                $isKnown = true;
                $values = [];
                $names = [];
            }

            foreach ($entry->getDiffs() as $name => $change) {
                $name = (string) $name;
                $names[$name] = true;
                $field = $this->store->field($object->class, $name);
                if (!$field instanceof Field || !self::isReadable($field) || !\is_array($change)) {
                    continue;
                }

                $current = $values[$name] ?? null;
                $values[$name] = $entry->isDeepDiff($name)
                    ? JsonDiff::apply($change, \is_array($current) ? $current : null)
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

        return new ObjectState($values);
    }

    /**
     * @param array<string, array{field: string, target: Reference, from: bool, count: int}> $links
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
            $isLinked = $this->store->isLinked($object, $field, $target);
            if (null === $isLinked) {
                $this->report(ObstacleKind::UnknownField, $object, 'there is no such relation any more', $field);

                return;
            }

            $links[$key] = ['field' => $field, 'target' => $target, 'from' => $isLinked, 'count' => 0];
        }

        // each entry made or removed the link: their number tells the state before them, whatever their order
        $links[$key]['count'] += TransactionType::Associate->value === $entry->type ? 1 : -1;
    }

    private function operation(Reference $object, string $label, ?ObjectState $initial): ?RevertOperation
    {
        $state = $this->states[(string) $object];
        if (!$state instanceof ObjectState) {
            return $initial instanceof ObjectState && !$initial->trashed ? new RevertOperation(OperationKind::Delete, $object, $label, [], $initial->values) : null;
        }

        $values = $state->values;
        $previous = [];
        if ($initial instanceof ObjectState) {
            $values = array_filter(
                $values,
                static fn (mixed $value, string $name): bool => !ValueComparator::same($value, $initial->values[$name] ?? null),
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

        return match (true) {
            !$initial instanceof ObjectState => new RevertOperation(OperationKind::Create, $object, $label, $values),
            $initial->trashed && !$state->trashed => new RevertOperation(OperationKind::Restore, $object, $label, $values, $previous),
            [] !== $values => new RevertOperation(OperationKind::Update, $object, $label, $values, $previous),
            default => null,
        };
    }

    /**
     * @param array<string, array{field: string, target: Reference, from: bool, count: int}> $links
     *
     * @return list<RevertOperation>
     */
    private function linkOperations(Reference $object, string $label, array $links): array
    {
        $operations = [];
        foreach ($links as $link) {
            $before = 0 === $link['count'] ? $link['from'] : $link['count'] < 0;
            // the links of an object go with it
            if ($link['from'] === $before || !$this->exists($object)) {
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
     * Whether an object exists once the action is reverted.
     */
    private function exists(Reference $object): bool
    {
        $key = (string) $object;
        if (!\array_key_exists($key, $this->states)) {
            $this->states[$key] = $this->store->load($object);
        }

        return $this->states[$key] instanceof ObjectState && !$this->states[$key]->trashed;
    }

    /**
     * The field, or null when its value cannot be read from the entries, which is reported.
     */
    private function readableField(Reference $object, string $name): ?Field
    {
        $field = $this->store->field($object->class, $name);
        if (!$field instanceof Field) {
            $this->report(ObstacleKind::UnknownField, $object, 'there is no such field any more', $name);

            return null;
        }

        if (self::isReadable($field)) {
            return $field;
        }

        FieldKind::Masked === $field->kind
            ? $this->report(ObstacleKind::MaskedValue, $object, 'its value is masked in the audit entries', $name)
            : $this->report(ObstacleKind::UnreadableValue, $object, 'its value is not in the audit entries', $name);

        return null;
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
        if (FieldKind::Json !== $this->store->field($object->class, $name)?->kind && \is_array($value) && 2 === \count($value) && \array_key_exists('value', $value) && \array_key_exists('label', $value)) {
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
}
