<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\ValueSide;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryCriteriaTest extends TestCase
{
    public function testDefaultsMatchEverything(): void
    {
        $criteria = new EntryCriteria();

        $this->assertNull($criteria->entities);
        $this->assertNull($criteria->objectId);
        $this->assertSame([], $criteria->types);
        $this->assertSame([], $criteria->blameIds);
        $this->assertSame([], $criteria->changedFields);
        $this->assertSame([], $criteria->origins);
        $this->assertFalse($criteria->anonymous);
        $this->assertFalse($criteria->isImpersonation());
        $this->assertSame([], $criteria->fieldValues);
        $this->assertSame([], $criteria->extraData);
        $this->assertFalse($criteria->isRootHistory());
    }

    public function testBlameCriteria(): void
    {
        $this->assertSame(['console', 'messenger'], new EntryCriteria(origins: ['console', 'messenger'])->origins);
        $this->assertTrue(new EntryCriteria(anonymous: true)->anonymous);
        $this->assertTrue(new EntryCriteria(impersonated: true)->isImpersonation());

        $criteria = new EntryCriteria(blameIds: ['7'], impersonatorId: '1');
        $this->assertTrue($criteria->isImpersonation(), 'An impersonator id alone reads the entries of that impersonator.');
        $this->assertFalse($criteria->impersonated);
    }

    public function testValueCriteria(): void
    {
        $value = new FieldValue('status', 'cancelled');
        $criteria = new EntryCriteria(fieldValues: [$value, new FieldValue('total', 42, ValueSide::Old)], extraData: ['route' => 'app_order', 'user.role' => 'admin', 'count' => 3, 'flag' => true]);

        $this->assertSame($value, $criteria->fieldValues[0]);
        $this->assertSame(ValueSide::New, $criteria->fieldValues[0]->side);
        $this->assertSame(ValueSide::Old, $criteria->fieldValues[1]->side);
        $this->assertSame(['route' => 'app_order', 'user.role' => 'admin', 'count' => 3, 'flag' => true], $criteria->extraData);
    }

    public function testObjectHistory(): void
    {
        $criteria = new EntryCriteria(entities: ['App\Post'], objectId: '12', types: ['update', 'remove']);

        $this->assertSame(['App\Post'], $criteria->entities);
        $this->assertSame('12', $criteria->objectId);
        $this->assertSame(['update', 'remove'], $criteria->types);
    }

    public function testRootHistory(): void
    {
        $criteria = new EntryCriteria(entities: ['App\Comment'], rootClass: 'App\Post', rootId: '12', rootPaths: ['post']);

        $this->assertTrue($criteria->isRootHistory());
        $this->assertSame(['post'], $criteria->rootPaths);
    }

    public function testObjectHistoryWithTheSameEntityTwice(): void
    {
        $criteria = new EntryCriteria(entities: ['App\Post', 'App\Post'], objectId: '42');

        $this->assertSame('42', $criteria->objectId);
    }

    public function testRootPathsWithTheRootClassAndAnotherEntity(): void
    {
        $criteria = new EntryCriteria(entities: ['App\Post', 'App\Comment'], rootClass: 'App\Post', rootId: '1', rootPaths: ['post']);

        $this->assertSame(['post'], $criteria->rootPaths);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideInvalidCriteriaCases')]
    public function testInvalidCriteria(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new EntryCriteria(...$arguments);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function provideInvalidCriteriaCases(): iterable
    {
        yield 'empty entities' => [['entities' => []], 'cannot be empty'];

        yield 'object id without entity' => [['objectId' => '1'], 'exactly one entity'];

        yield 'object id with two entities' => [['entities' => ['A', 'B'], 'objectId' => '1'], 'exactly one entity'];

        yield 'empty object id' => [['entities' => ['A'], 'objectId' => ''], 'The "objectId" criterion cannot be an empty string'];

        yield 'empty root class' => [['rootClass' => '', 'rootId' => '1'], 'The "rootClass" criterion cannot be an empty string'];

        yield 'empty root id' => [['rootClass' => 'App\Post', 'rootId' => ''], 'The "rootId" criterion cannot be an empty string'];

        yield 'empty transaction id' => [['transactionId' => ''], 'The "transactionId" criterion cannot be an empty string'];

        yield 'empty entity' => [['entities' => ['A', '']], 'The "entities" criterion cannot hold an empty string'];

        yield 'empty root path' => [['rootClass' => 'App\Post', 'rootId' => '1', 'rootPaths' => ['']], 'The "rootPaths" criterion cannot hold an empty string'];

        yield 'root class without id' => [['rootClass' => 'App\Post'], 'both a class and an id'];

        yield 'root id without class' => [['rootId' => '1'], 'both a class and an id'];

        yield 'root and object id' => [['entities' => ['A'], 'objectId' => '1', 'rootClass' => 'B', 'rootId' => '2'], 'cannot be combined'];

        yield 'paths without root' => [['rootPaths' => ['post']], 'need an audit root'];

        yield 'paths with the root class alone' => [['entities' => ['App\Post', 'App\Post'], 'rootClass' => 'App\Post', 'rootId' => '1', 'rootPaths' => ['post']], 'cannot be the root class alone'];

        yield 'unknown type' => [['types' => ['delete']], 'Unknown operation type "delete"'];

        yield 'since after until' => [['since' => new \DateTimeImmutable('2026-12-02'), 'until' => new \DateTimeImmutable('2026-12-01')], '"since" date must be before'];

        yield 'unknown origin' => [['origins' => ['http', 'cron']], 'Unknown blame origin "cron", allowed values: http, console, messenger, agent, system'];

        yield 'anonymous with user ids' => [['anonymous' => true, 'blameIds' => ['1']], 'cannot be combined with user ids'];

        yield 'anonymous impersonated' => [['anonymous' => true, 'impersonated' => true], 'have no impersonator'];

        yield 'anonymous with an impersonator' => [['anonymous' => true, 'impersonatorId' => '1'], 'have no impersonator'];

        yield 'empty impersonator id' => [['impersonatorId' => ''], 'The "impersonatorId" criterion cannot be an empty string'];

        yield 'field value of another class' => [['fieldValues' => ['status']], 'A field value criterion must be a'];

        yield 'extra data list' => [['extraData' => ['admin']], 'Invalid extra data key "0"'];

        yield 'extra data empty key' => [['extraData' => ['user..role' => 'admin']], 'Invalid extra data key "user..role"'];

        yield 'origin not a string' => [['origins' => [1]], 'Unknown blame origin "1"'];

        yield 'extra data key with a quote' => [['extraData' => ['a"b' => 'x']], 'Invalid extra data key "a"b"'];

        yield 'extra data key with a bracket' => [['extraData' => ['roles[0]' => 'x']], 'Invalid extra data key "roles[0]"'];

        yield 'extra data INF' => [['extraData' => ['total' => INF]], 'must be a scalar, not NAN nor INF'];

        yield 'extra data key of digits' => [['extraData' => ['roles.0' => 'admin']], 'Invalid extra data key "roles.0"'];

        yield 'extra data null value' => [['extraData' => ['route' => null]], 'The extra data value of "route" must be a scalar'];

        yield 'since equals until' => [['since' => new \DateTimeImmutable('2026-12-01'), 'until' => new \DateTimeImmutable('2026-12-01')], '"since" date must be before'];
    }
}
