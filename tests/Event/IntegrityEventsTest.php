<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Event;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\IntegrityReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Small]
#[CoversClass(CheckpointCreatedEvent::class)]
#[CoversClass(ChainVerifiedEvent::class)]
final class IntegrityEventsTest extends TestCase
{
    public function testTheIntegrityEventsCannotBeStopped(): void
    {
        $dispatcher = new EventDispatcher();
        $heard = [];
        foreach ([CheckpointCreatedEvent::class, ChainVerifiedEvent::class] as $class) {
            $dispatcher->addListener($class, static function (object $event): void {
                // a listener of the application that tries to keep the others from it
                if (method_exists($event, 'stopPropagation')) {
                    $event->stopPropagation();
                }
            }, 10);
            $dispatcher->addListener($class, static function (object $event) use (&$heard): void {
                $heard[] = $event::class;
            });
        }

        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 3, str_repeat('a', 64), null, new \DateTimeImmutable('2026-12-18 10:00:00'));
        $created = new CheckpointCreatedEvent($checkpoint);
        $verified = new ChainVerifiedEvent(new IntegrityReport('post_audit'));
        $this->assertNotInstanceOf(StoppableEventInterface::class, $created);
        $this->assertNotInstanceOf(StoppableEventInterface::class, $verified);

        $dispatcher->dispatch($created);
        $dispatcher->dispatch($verified);

        $this->assertSame([CheckpointCreatedEvent::class, ChainVerifiedEvent::class], $heard);
        $this->assertSame($checkpoint, $created->checkpoint);
    }
}
