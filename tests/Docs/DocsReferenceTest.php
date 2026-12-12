<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs;

use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DocsReferenceTest extends TestCase
{
    public function testGeneratedBlocksAreUpToDate(): void
    {
        $outdated = Reference::create()->outdated(\dirname(__DIR__, 2).'/docs', false);

        $this->assertSame([], $outdated, 'Run "composer docs:reference" and commit the changes.');
    }

    public function testBlocksAreRewritten(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind.' of '.$argument);

        $this->assertSame(
            "Intro\n<!-- reference:thing A -->\nthing of A\n<!-- /reference -->\nOutro",
            $reference->update("Intro\n<!-- reference:thing A -->\nold\nlines\n<!-- /reference -->\nOutro"),
        );
    }
}
