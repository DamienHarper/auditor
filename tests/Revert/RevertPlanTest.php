<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RevertPlanTest extends TestCase
{
    public function testTheStorageAddsWhatItFinds(): void
    {
        $post = new Reference('Post', '1');
        $operation = new RevertOperation(OperationKind::Delete, $post, 'My post');
        $conflict = new Obstacle(ObstacleKind::Conflict, $post, 'changed since', 'title');
        $masked = new Obstacle(ObstacleKind::MaskedValue, $post, 'masked', 'token');
        $referenced = new Obstacle(ObstacleKind::Referenced, $post, 'referenced');
        $gone = new Obstacle(ObstacleKind::MissingValue, $post, 'gone', 'author');

        $plan = new RevertPlan(['T1'], [$operation], [], [$masked]);
        $refused = $plan->with([$conflict], [$gone])->with([$referenced]);

        $this->assertTrue($plan->isExecutable());
        $this->assertFalse($refused->isExecutable());
        $this->assertSame(['T1'], $refused->transactionIds);
        $this->assertSame([$operation], $refused->operations);
        $this->assertSame([$conflict, $referenced], $refused->obstacles);
        $this->assertSame([$masked, $gone], $refused->notices);
        $this->assertNotSame($plan->fingerprint(), $refused->fingerprint());
    }
}
