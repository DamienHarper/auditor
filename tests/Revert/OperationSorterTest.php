<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\OperationSorter;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class OperationSorterTest extends TestCase
{
    public function testTheObjectsThatReferToOthersAreDeletedFirst(): void
    {
        $this->assertSame([['Tag#3', 'Tag#2', 'Tag#1'], []], $this->deletions([
            'Tag#2' => ['owner' => 'Tag#1'],
            'Tag#1' => ['author' => 'Author#9'],
            'Tag#3' => ['owner' => 'Tag#2', 'author' => 'Tag#1'],
        ]));
    }

    public function testAnObjectMayReferToItself(): void
    {
        $this->assertSame([['Tag#1'], []], $this->deletions(['Tag#1' => ['author' => 'Tag#1']]));
        $this->assertSame([[['Tag#1', ['author' => 'Tag#1']]], []], $this->creations(['Tag#1' => ['author' => 'Tag#1']]));
    }

    public function testTheObjectsThatReferToEachOther(): void
    {
        $objects = [
            // refers to the cycle, without being in it
            'Tag#0' => ['author' => 'Tag#1'],
            'Tag#1' => ['owner' => 'Author#2', 'author' => 'Author#9'],
            'Author#2' => ['title' => 'A', 'author' => 'Tag#1'],
        ];

        $this->assertSame([['Tag#0', 'Tag#1', 'Author#2'], [['Author#2', ['author' => null], ['author' => 'Tag#1']]]], $this->deletions($objects));
        $this->assertSame([
            [
                ['Author#2', ['title' => 'A', 'author' => null]],
                ['Tag#1', ['owner' => 'Author#2', 'author' => 'Author#9']],
                ['Tag#0', ['author' => 'Tag#1']],
            ],
            [['Author#2', ['author' => 'Tag#1'], ['author' => null]]],
        ], $this->creations($objects));
    }

    /**
     * The database checks them at the end of the transaction, it accepted them once.
     */
    public function testNoReferenceMayBeEmpty(): void
    {
        [$deletions, , $locked] = new OperationSorter(new InMemoryRevertStore())->deletions($this->operations(OperationKind::Delete, ['Tag#1' => ['owner' => 'Tag#2'], 'Tag#2' => ['owner' => 'Tag#1']]));
        $this->assertSame([[[$deletions[1], 'owner'], [$deletions[0], 'owner']]], $locked);
        $this->assertSame([['Tag#2', 'Tag#1'], []], $this->deletions(['Tag#1' => ['owner' => 'Tag#2'], 'Tag#2' => ['owner' => 'Tag#1']]));
    }

    /**
     * Its row stays, with its references.
     */
    public function testASoftDeletedObjectNoLongerRefersToADeletedOne(): void
    {
        $this->assertSame([['Post#1', 'Author#1'], [['Post#1', ['author' => null], ['author' => 'Author#1']]]], $this->deletions([
            'Post#1' => ['author' => 'Author#1', 'owner' => 'Author#1', 'picture' => 'Author#1'],
            'Author#1' => [],
        ]));
        $this->assertSame([['Post#1', 'Post#2'], []], $this->deletions(['Post#2' => ['author' => 'Author#1'], 'Post#1' => ['author' => 'Post#2']]));
    }

    public function testAReferenceThatCannotBeEmptied(): void
    {
        $operations = $this->operations(OperationKind::Delete, ['Tag#1' => ['author' => 'Tag#2'], 'Tag#2' => ['author' => 'Tag#1']]);
        $sorter = new OperationSorter(new InMemoryRevertStore());
        $isFirst = static fn (Reference $object): bool => '1' === $object->id;

        $this->assertSame('Tag#1', (string) $sorter->deletions($operations)[1][0]->object);
        $this->assertSame('Tag#2', (string) $sorter->deletions($operations, static fn (Reference $object): ?int => $isFirst($object) ? null : 1)[1][0]->object);

        $this->assertSame('Tag#2', (string) $sorter->deletions($operations, static fn (Reference $object): int => $isFirst($object) ? 1 : 0)[1][0]->object);

        // the database empties it by itself
        [$deletions, $updates] = $sorter->deletions($operations, null, $isFirst);
        $this->assertSame(['Tag#2', 'Tag#1'], \array_map(static fn (RevertOperation $operation): string => (string) $operation->object, $deletions));
        $this->assertSame([], $updates);
    }

    public function testAMaskedReferenceIsNotShown(): void
    {
        $this->assertSame([['Tag#2', ['author' => null], ['author' => 'Tag#1']]], $this->deletions(['Tag#1' => ['secret' => 'Tag#2'], 'Tag#2' => ['author' => 'Tag#1']])[1]);
        $this->assertSame([['Tag#1', ['secret' => null], ['secret' => '***']]], $this->deletions(['Tag#1' => ['secret' => 'Tag#2'], 'Tag#2' => ['owner' => 'Tag#1']])[1]);
    }

    public function testAReferenceToASoftDeletedObjectIsKept(): void
    {
        $this->assertSame([['Post#1', 'Tag#1'], [['Post#1', ['author' => null], ['author' => 'Tag#1']]]], $this->deletions([
            'Tag#1' => ['author' => 'Post#1'],
            'Post#1' => ['author' => 'Tag#1'],
        ]));
    }

    /**
     * @param array<string, array<string, string>> $objects
     *
     * @return array{list<string>, list<array{string, array<string, mixed>, array<string, mixed>}>}
     */
    private function deletions(array $objects): array
    {
        [$deletions, $updates] = new OperationSorter(new InMemoryRevertStore())->deletions($this->operations(OperationKind::Delete, $objects));

        return [
            \array_map(static fn (RevertOperation $operation): string => (string) $operation->object, $deletions),
            \array_map(fn (RevertOperation $operation): array => [(string) $operation->object, $this->texts($operation->values), $this->texts($operation->previous)], $updates),
        ];
    }

    /**
     * @param array<string, array<string, string>> $objects
     *
     * @return array{list<array{string, array<string, mixed>}>, list<array{string, array<string, mixed>, array<string, mixed>}>}
     */
    private function creations(array $objects): array
    {
        [$creations, $updates] = new OperationSorter(new InMemoryRevertStore())->creations($this->operations(OperationKind::Create, $objects));

        return [
            \array_map(fn (RevertOperation $operation): array => [(string) $operation->object, $this->texts($operation->values)], $creations),
            \array_map(fn (RevertOperation $operation): array => [(string) $operation->object, $this->texts($operation->values), $this->texts($operation->previous)], $updates),
        ];
    }

    /**
     * @param array<string, array<string, string>> $objects
     *
     * @return list<RevertOperation>
     */
    private function operations(OperationKind $kind, array $objects): array
    {
        $operations = [];
        foreach ($objects as $object => $values) {
            $values = \array_map(static fn (string $value): Reference|string => str_contains($value, '#') ? new Reference(...explode('#', $value)) : $value, $values);
            $operations[] = new RevertOperation($kind, new Reference(...explode('#', $object)), $object, OperationKind::Create === $kind ? $values : [], OperationKind::Delete === $kind ? $values : []);
        }

        return $operations;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function texts(array $values): array
    {
        return \array_map(static fn (mixed $value): mixed => $value instanceof Reference ? (string) $value : $value, $values);
    }
}
