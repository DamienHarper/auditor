<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs;

/**
 * The generated blocks of the documentation of this package.
 */
final class Reference
{
    public static function create(): MarkdownReference
    {
        return new MarkdownReference(static fn (string $kind, string $argument): string => match ($kind) {
            'attribute' => AttributeReference::render(self::className($argument)),
            default => throw new \InvalidArgumentException(\sprintf('Unknown reference block "%s".', $kind)),
        });
    }

    /**
     * @return class-string
     */
    private static function className(string $name): string
    {
        if (!class_exists($name)) {
            throw new \InvalidArgumentException(\sprintf('Unknown class "%s" in a reference block.', $name));
        }

        return $name;
    }
}
