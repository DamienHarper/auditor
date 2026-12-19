<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Integrity\ViolationKind;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ViolationKindTest extends TestCase
{
    public function testOnlyTheNoticesDoNotMakeTheVerificationFail(): void
    {
        $notices = array_values(array_filter(ViolationKind::cases(), static fn (ViolationKind $kind): bool => $kind->isNotice()));

        $this->assertSame([
            ViolationKind::UnverifiedCheckpoints,
            ViolationKind::EntriesBeforeActivation,
            ViolationKind::UnverifiedTimestamps,
            ViolationKind::UnanchoredCheckpoints,
            ViolationKind::SupersededTimestamps,
            ViolationKind::AdoptionInProgress,
            ViolationKind::UntimestampedCheckpoints,
            ViolationKind::LateTimestamps,
            ViolationKind::TimestampedAfterwards,
            ViolationKind::MisdatedCheckpoints,
        ], $notices);
    }
}
