<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\User\User;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class BlameContextTest extends TestCase
{
    public function testToArrayWithTypeOnly(): void
    {
        $context = new BlameContext('console');

        $this->assertSame(['type' => 'console'], $context->toArray(), 'Only the type is exported when nothing else is set.');
        $this->assertNull($context->user, 'No user by default.');
    }

    public function testToArrayWithLabelAndData(): void
    {
        $context = new BlameContext('import', 'Import batch #42', ['file' => 'products.csv', 'rows' => 120]);

        $this->assertSame([
            'type' => 'import',
            'label' => 'Import batch #42',
            'data' => ['file' => 'products.csv', 'rows' => 120],
        ], $context->toArray());
    }

    public function testUserIsNotExported(): void
    {
        $user = new User('1', 'alice');
        $context = new BlameContext('messenger', 'App\Message\ImportProducts', user: $user);

        $this->assertSame($user, $context->user);
        $this->assertSame(['type' => 'messenger', 'label' => 'App\Message\ImportProducts'], $context->toArray(), 'The user is blamed, not written in via.');
    }

    public function testAgent(): void
    {
        $context = BlameContext::agent('support', 'refund_order', 'call_8f2', 'run-1');

        $this->assertSame([
            'type' => 'agent',
            'label' => 'support',
            'data' => ['tool' => 'refund_order', 'call' => 'call_8f2', 'run' => 'run-1'],
        ], $context->toArray());
        $this->assertNull($context->user, 'The user of the user provider is blamed.');
        $this->assertSame(['type' => 'agent', 'label' => 'support'], BlameContext::agent('support', call: '')->toArray(), 'Nothing is written for what is not known.');
    }

    public function testAgentActsForTheUserOfTheEnclosingContext(): void
    {
        $julie = new User('1', 'julie');
        $worker = new BlameContext('messenger', 'App\Message\Ask', ['run' => 'not an agent run'], $julie);

        $context = BlameContext::agent('support', run: 'run-1', within: $worker);
        $this->assertSame($julie, $context->user);
        $this->assertSame(['run' => 'run-1'], $context->data, 'Only the run of an agent is taken over.');

        $paul = new User('2', 'paul');
        $this->assertSame($paul, BlameContext::agent('support', within: $worker, user: $paul)->user, 'The given user wins.');
    }

    public function testAnAgentCalledByAnotherOneKeepsItsRun(): void
    {
        $support = BlameContext::agent('support', 'ask_billing', 'call_1', 'run-1');
        $billing = BlameContext::agent('billing', 'refund_order', 'call_2', 'run-2', $support);

        $this->assertSame('billing', $billing->label);
        $this->assertSame(['tool' => 'refund_order', 'call' => 'call_2', 'run' => 'run-1'], $billing->data);

        $noRun = BlameContext::agent('billing', run: 'run-2', within: BlameContext::agent('support'));
        $this->assertSame(['run' => 'run-2'], $noRun->data, 'Its own run when the first agent has none.');
    }

    public function testEmptyTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BlameContext(' ');
    }

    public function testRevertKeepsTheUserItRunsAs(): void
    {
        $user = new User('7', 'julie');

        $context = BlameContext::revert(['T1', 'T2'], new BlameContext('console', 'audit:revert', user: $user));

        $this->assertSame($user, $context->user);
        $this->assertSame(['type' => 'revert', 'label' => 'T1', 'data' => ['transactions' => ['T1', 'T2'], 'origin' => 'console']], $context->toArray());

        $alone = BlameContext::revert(['T1']);
        $this->assertNull($alone->user);
        $this->assertSame(['transactions' => ['T1']], $alone->data);
    }

    public function testRevertKeepsTheAgentThatAskedForIt(): void
    {
        $context = BlameContext::revert(['T1'], BlameContext::agent('support', 'undo', 'call_1', 'run-1'));

        $this->assertSame(['transactions' => ['T1'], 'origin' => 'agent', 'agent' => 'support', 'tool' => 'undo', 'call' => 'call_1', 'run' => 'run-1'], $context->data);
        $this->assertSame(['transactions' => ['T2']] + $context->data, BlameContext::revert(['T2'], $context)->data, 'Within another revert, the origin of that one.');
    }
}
