<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Event;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Traits\AuditorTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class LifecycleEventTest extends TestCase
{
    use AuditorTrait;

    /**
     * @var array<string, class-string<AuditEventSubscriber>|int|string>
     */
    private const array PAYLOAD = [
        'entity' => AuditEventSubscriber::class,
        'table' => '',
        'schema_version' => 2,
        'type' => '',
        'object_id' => '',
        'discriminator' => '',
        'transaction_id' => '',
        'diffs' => '',
        'blame_id' => '',
        'blame' => '',
        'extra_data' => '',
        'created_at' => '',
    ];

    public function testLifecycleEvent(): void
    {
        $event = new LifecycleEvent(self::PAYLOAD);
        $this->assertSame(self::PAYLOAD, $event->getPayload());
    }

    public function testLifecycleEventWithEntity(): void
    {
        $entity = new \stdClass();
        $event = new LifecycleEvent(self::PAYLOAD, $entity);
        $this->assertSame($entity, $event->entity);
    }

    public function testLifecycleEventWithoutEntity(): void
    {
        $event = new LifecycleEvent(self::PAYLOAD);
        $this->assertNull($event->entity);
    }

    public function testLifecycleEventWithInvalidPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LifecycleEvent(['invalid payload']);
    }

    #[DataProvider('provideRequiredKeyCases')]
    public function testPayloadWithoutARequiredKeyIsRejected(string $key): void
    {
        $payload = self::PAYLOAD;
        unset($payload[$key]);

        $this->expectException(InvalidArgumentException::class);
        new LifecycleEvent($payload);
    }

    #[DataProvider('provideRequiredKeyCases')]
    public function testSetPayloadWithoutARequiredKeyIsRejected(string $key): void
    {
        $event = new LifecycleEvent(self::PAYLOAD);
        $payload = self::PAYLOAD;
        unset($payload[$key]);

        $this->expectException(InvalidArgumentException::class);
        $event->setPayload($payload);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRequiredKeyCases(): iterable
    {
        // extra_data, blame and schema_version are given a default by the normalization
        foreach (['type', 'object_id', 'discriminator', 'transaction_id', 'diffs', 'blame_id', 'created_at'] as $key) {
            yield $key => [$key];
        }
    }

    public function testRequiredKeysMayHoldNull(): void
    {
        $payload = \array_map(static fn (mixed $value): null => null, self::PAYLOAD);

        $event = new LifecycleEvent($payload);

        $this->assertSame($payload, $event->getPayload());
    }

    public function testSetValidPayload(): void
    {
        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'schema_version' => 2,
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'extra_data' => '',
            'blame_id' => '',
            'blame' => '',
            'created_at' => '',
        ];

        $event = new LifecycleEvent($payload);

        $payload['entity'] = 'new entity';
        $event->setPayload($payload);
        $this->assertSame($payload, $event->getPayload());
    }

    public function testSetInvalidPayload(): void
    {
        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'schema_version' => 2,
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'extra_data' => '',
            'blame_id' => '',
            'blame' => '',
            'created_at' => '',
        ];

        $event = new LifecycleEvent($payload);

        $this->expectException(InvalidArgumentException::class);
        $payload = ['invalid payload'];
        $event->setPayload($payload);
    }

    public function testPayloadWithoutExtraDataIsNormalized(): void
    {
        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'schema_version' => 2,
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'blame_id' => '',
            'blame' => '',
            'created_at' => '',
        ];

        $event = new LifecycleEvent($payload);
        $resultPayload = $event->getPayload();

        $this->assertArrayHasKey('extra_data', $resultPayload);
        $this->assertNull($resultPayload['extra_data']);
    }

    public function testSetPayloadWithoutExtraDataIsNormalized(): void
    {
        $event = new LifecycleEvent(self::PAYLOAD);

        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'schema_version' => 2,
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'blame_id' => '',
            'blame' => '',
            'created_at' => '',
        ];

        $event->setPayload($payload);
        $resultPayload = $event->getPayload();

        $this->assertArrayHasKey('extra_data', $resultPayload);
        $this->assertNull($resultPayload['extra_data']);
    }

    public function testPayloadWithoutBlameIsNormalized(): void
    {
        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'schema_version' => 2,
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'blame_id' => '',
            'created_at' => '',
        ];

        $event = new LifecycleEvent($payload);
        $resultPayload = $event->getPayload();

        $this->assertArrayHasKey('blame', $resultPayload);
        $this->assertNull($resultPayload['blame']);
    }

    public function testPayloadWithoutSchemaVersionIsNormalized(): void
    {
        $payload = [
            'entity' => AuditEventSubscriber::class,
            'table' => '',
            'type' => '',
            'object_id' => '',
            'discriminator' => '',
            'transaction_id' => '',
            'diffs' => '',
            'blame_id' => '',
            'created_at' => '',
        ];

        $event = new LifecycleEvent($payload);
        $resultPayload = $event->getPayload();

        $this->assertArrayHasKey('schema_version', $resultPayload);
        $this->assertSame(2, $resultPayload['schema_version']);
    }
}
