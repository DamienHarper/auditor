<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * Puts the deletions and the creations of a plan in an order that the foreign keys of the database allow. When objects
 * refer to each other, no order does: the reference that may be empty is written apart, before the deletions or after the
 * creations.
 *
 * @see OperationSorterTest
 */
final readonly class OperationSorter
{
    public function __construct(private RevertStoreInterface $store) {}

    /**
     * An object is deleted before the ones it refers to. A soft deleted one keeps its row: its references to the objects
     * really deleted are emptied too.
     *
     * @param list<RevertOperation> $deletions
     *
     * @return array{list<RevertOperation>, list<RevertOperation>} the deletions, and the updates to write before them
     */
    public function deletions(array $deletions): array
    {
        $deleted = [];
        foreach ($deletions as $deletion) {
            $deleted[(string) $deletion->object] = !$this->isSoftDeleted($deletion->object);
        }

        // nothing prevents the soft deletion of an object that another one refers to
        $isFree = static fn (Reference $target): bool => !$deleted[(string) $target];
        [$sorted, $emptied] = $this->sort($deletions, static fn (RevertOperation $operation): array => $operation->previous, $isFree);
        $updates = [];
        foreach ($deletions as $deletion) {
            $fields = $emptied[(string) $deletion->object] ?? [];
            foreach ($this->isSoftDeleted($deletion->object) ? $deletion->previous : [] as $name => $value) {
                // what is not audited would be lost without a trace
                if ($value instanceof Reference && ($deleted[(string) $value] ?? false) && FieldKind::Association === $this->field($deletion, $name)?->kind && $this->isOptional($deletion, $name)) {
                    $fields[$name] = $value;
                }
            }

            if ([] !== $fields) {
                $updates[] = new RevertOperation(OperationKind::Update, $deletion->object, $deletion->label, array_fill_keys(array_keys($fields), null), $fields);
            }
        }

        return [array_reverse($sorted), $updates];
    }

    /**
     * An object is created after the ones it refers to.
     *
     * @param list<RevertOperation> $creations
     *
     * @return array{list<RevertOperation>, list<RevertOperation>} the creations, and the updates to write after them
     */
    public function creations(array $creations): array
    {
        [$sorted, $emptied] = $this->sort($creations, static fn (RevertOperation $operation): array => $operation->values, static fn (): bool => false);
        $updates = [];
        foreach ($sorted as $i => $creation) {
            $fields = $emptied[(string) $creation->object] ?? [];
            if ([] !== $fields) {
                $empty = array_fill_keys(array_keys($fields), null);
                $sorted[$i] = new RevertOperation($creation->kind, $creation->object, $creation->label, array_replace($creation->values, $empty), $creation->previous);
                $updates[] = new RevertOperation(OperationKind::Update, $creation->object, $creation->label, $fields, $empty);
            }
        }

        return [$sorted, $updates];
    }

    /**
     * The operations, each after the ones on the objects that its values refer to, and the references to empty for that,
     * by object and field.
     *
     * @param list<RevertOperation>                           $operations
     * @param \Closure(RevertOperation): array<string, mixed> $values
     * @param \Closure(Reference): bool                       $isFree     whether a reference to the object may be left out of the order
     *
     * @return array{list<RevertOperation>, array<string, array<string, Reference>>}
     */
    private function sort(array $operations, \Closure $values, \Closure $isFree): array
    {
        $remaining = [];
        $references = [];
        foreach ($operations as $operation) {
            $remaining[(string) $operation->object] = $operation;
        }

        foreach ($remaining as $key => $operation) {
            $references[$key] = array_filter($values($operation), static fn (mixed $value): bool => $value instanceof Reference && isset($remaining[(string) $value]) && $key !== (string) $value);
        }

        $sorted = [];
        $emptied = [];
        while ([] !== $remaining) {
            $count = \count($remaining);
            foreach ($remaining as $key => $operation) {
                if (!array_any($references[$key], static fn (Reference $target): bool => isset($remaining[(string) $target]))) {
                    $sorted[] = $operation;
                    unset($remaining[$key]);
                }
            }

            if ($count > \count($remaining)) {
                continue;
            }

            $cycle = self::cycle($remaining, $references);
            $key = array_find_key($cycle, static fn (string $name, string $key): bool => $isFree($references[$key][$name]));
            if (null === $key) {
                $key = array_find_key($cycle, fn (string $name, string $key): bool => $this->isOptional($remaining[$key], $name));
                if (null !== $key) {
                    $emptied[$key][$cycle[$key]] = $references[$key][$cycle[$key]];
                }
            }

            // without any that may be empty, the database checks them at the end of the transaction
            $key ??= array_key_first($cycle);
            unset($references[$key][$cycle[$key]]);
        }

        return [$sorted, $emptied];
    }

    /**
     * Objects that refer to each other, with the field that refers to the next one.
     *
     * @param non-empty-array<string, RevertOperation> $remaining  each refers to another one
     * @param array<string, array<string, Reference>>  $references
     *
     * @return non-empty-array<string, string>
     */
    private static function cycle(array $remaining, array $references): array
    {
        $path = [];
        $key = array_key_first($remaining);
        while (!isset($path[$key])) {
            $name = array_find_key($references[$key], static fn (Reference $target): bool => isset($remaining[(string) $target]));
            \assert(null !== $name);
            $path[$key] = $name;
            $key = (string) $references[$key][$name];
        }

        $cycle = \array_slice($path, (int) array_search($key, array_keys($path), true));
        \assert([] !== $cycle);

        return $cycle;
    }

    private function isSoftDeleted(Reference $object): bool
    {
        return null !== $this->store->softDeleteField($object->class);
    }

    private function isOptional(RevertOperation $operation, string $name): bool
    {
        return true === $this->field($operation, $name)?->nullable;
    }

    private function field(RevertOperation $operation, string $name): ?Field
    {
        return $this->store->field($operation->object->class, $name);
    }
}
