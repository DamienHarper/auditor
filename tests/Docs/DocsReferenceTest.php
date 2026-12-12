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

    public function testABlockWithoutClosingLineIsRefused(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);

        $this->expectException(\UnexpectedValueException::class);
        $reference->update("<!-- reference:thing A -->\nkept\n<!-- reference:thing B -->\nold\n<!-- /reference -->\n");
    }

    public function testAClosingLineWithoutBlockIsRefused(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);

        $this->expectException(\UnexpectedValueException::class);
        $reference->update("<!-- reference: thing A -->\nold\n<!-- /reference -->\n");
    }

    public function testCodeSamplesAreLeftAlone(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);
        $markdown = "````md\n```\n<!-- reference:thing A -->\nkept\n```\n<!-- /reference -->\n````\n";

        $this->assertSame($markdown, $reference->update($markdown));
    }

    public function testWindowsLineEndingsAreRewritten(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind.' of '.$argument);

        $this->assertSame(
            "Intro\n<!-- reference:thing A -->\nthing of A\n<!-- /reference -->\n",
            $reference->update("Intro\r\n<!-- reference:thing A -->\r\nold\r\n<!-- /reference -->\r\n"),
        );
    }

    public function testAttributeReference(): void
    {
        $this->assertSame(
            <<<'MD'
                `#[Fixture]` · `DH\Auditor\Tests\Docs\Fixture\Fixture` · on a property or a class constant · repeatable

                | Parameter | Type | Default | Description |
                |---|---|---|---|
                | `map` | `array<string, int\|string>` | `['a' => 1]` | Values of the keys, written over two lines |
                | `strategy` | `DH\Auditor\Masking\MaskStrategy` | `MaskStrategy::Hidden` | What is stored |

                | Constant / method | Description |
                |---|---|
                | `SCOPE = 'x'` | A constant |
                | `names(): list<string>` | The names |
                MD,
            AttributeReference::render(Fixture\Fixture::class),
        );
    }

    public function testAParameterWithoutDescriptionIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('parameter $value');

        AttributeReference::render(Fixture\Undescribed::class);
    }
}
