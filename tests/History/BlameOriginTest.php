<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\History;

use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\Entry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class BlameOriginTest extends TestCase
{
    /**
     * @param null|array<string, mixed> $blame
     */
    #[DataProvider('provideFromEntryCases')]
    public function testFromEntry(?array $blame, BlameOrigin $expected): void
    {
        $entry = Entry::fromArray(['blame' => null === $blame ? null : json_encode($blame, JSON_THROW_ON_ERROR)]);

        $this->assertSame($expected, BlameOrigin::fromEntry($entry));
    }

    /**
     * @return iterable<string, array{0: null|array<string, mixed>, 1: BlameOrigin}>
     */
    public static function provideFromEntryCases(): iterable
    {
        yield 'no blame' => [null, BlameOrigin::System];

        yield 'anonymous' => [['username' => null], BlameOrigin::System];

        yield 'firewall' => [['username' => 'alice', 'user_firewall' => 'main'], BlameOrigin::Http];

        yield 'console' => [['username' => null, 'via' => ['type' => 'console', 'label' => 'app:import']], BlameOrigin::Console];

        yield 'messenger wins over firewall' => [['username' => 'alice', 'user_firewall' => 'main', 'via' => ['type' => 'messenger']], BlameOrigin::Messenger];

        yield 'agent wins over firewall' => [['username' => 'alice', 'user_firewall' => 'main', 'via' => ['type' => 'agent', 'label' => 'support']], BlameOrigin::Agent];

        yield 'other context with firewall' => [['username' => 'alice', 'user_firewall' => 'main', 'via' => ['type' => 'api_token']], BlameOrigin::Http];

        yield 'revert of a user' => [['username' => 'alice', 'user_firewall' => 'main', 'via' => ['type' => 'revert', 'label' => 'T1', 'data' => ['transactions' => ['T1']]]], BlameOrigin::Http];

        yield 'revert run by a command' => [['via' => ['type' => 'revert', 'label' => 'T1', 'data' => ['origin' => 'console']]], BlameOrigin::Console];

        yield 'revert asked by an agent' => [['username' => 'alice', 'user_firewall' => 'main', 'via' => ['type' => 'revert', 'label' => 'T1', 'data' => ['origin' => 'agent', 'agent' => 'support']]], BlameOrigin::Agent];

        yield 'origin of another context' => [['via' => ['type' => 'import', 'data' => ['origin' => 'console']]], BlameOrigin::System];

        yield 'other context' => [['via' => ['type' => 'import']], BlameOrigin::System];
    }
}
