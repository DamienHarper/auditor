<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs;

/**
 * Rewrites the generated blocks of the documentation.
 *
 * A block starts with a "<!-- reference:<kind> <argument> -->" line and ends with "<!-- /reference -->": everything
 * between the two lines is replaced by what the renderer returns for the kind and the argument.
 */
final readonly class MarkdownReference
{
    private const string OPENING = '/^<!-- reference:(\S+)(?: (.+?))? -->$/';

    private const string CLOSING = '<!-- /reference -->';

    /**
     * @param \Closure(string, string): string $render renders a block from its kind and its argument
     */
    public function __construct(private \Closure $render) {}

    /**
     * The Markdown with its blocks rewritten, its line endings as "\n". Lines in fenced code blocks are left alone.
     *
     * @throws \UnexpectedValueException when a block has no opening or no closing line
     */
    public function update(string $markdown): string
    {
        $lines = [];
        $block = null;
        $fence = null;
        foreach (explode("\n", self::normalize($markdown)) as $number => $line) {
            if (null === $block && 1 === preg_match('/^(`{3,}|~{3,})/', $line, $marker)) {
                if (null === $fence) {
                    $fence = $marker[1];
                } elseif (str_starts_with($line, $fence)) {
                    $fence = null;
                }
            }

            $opening = null === $fence && 1 === preg_match(self::OPENING, $line, $match);
            $closing = null === $fence && self::CLOSING === $line;
            if ($opening && null !== $block) {
                throw new \UnexpectedValueException(\sprintf('The block opened on line %d has no "%s" line.', $block, self::CLOSING));
            }

            if ($closing) {
                if (null === $block) {
                    throw new \UnexpectedValueException(\sprintf('The "%s" line %d closes no block.', self::CLOSING, $number + 1));
                }

                $block = null;
            }

            if (null === $block) {
                $lines[] = $line;
            }

            if ($opening) {
                $block = $number + 1;
                $lines[] = mb_rtrim(($this->render)($match[1], $match[2] ?? ''));
            }
        }

        if (null !== $block) {
            throw new \UnexpectedValueException(\sprintf('The block opened on line %d has no "%s" line.', $block, self::CLOSING));
        }

        return implode("\n", $lines);
    }

    /**
     * Files whose generated blocks are not up to date, rewritten when $write is true.
     *
     * @return list<string>
     */
    public function outdated(string $directory, bool $write): array
    {
        $outdated = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ('md' !== $file->getExtension()) {
                continue;
            }

            $markdown = (string) file_get_contents($file->getPathname());

            try {
                $updated = $this->update($markdown);
            } catch (\Throwable $throwable) {
                throw new \RuntimeException($file->getPathname().': '.$throwable->getMessage(), 0, $throwable);
            }

            // Line endings alone do not make a file outdated
            if ($updated === self::normalize($markdown)) {
                continue;
            }

            $outdated[] = $file->getPathname();
            if ($write) {
                file_put_contents($file->getPathname(), $updated);
            }
        }

        sort($outdated);

        return $outdated;
    }

    private static function normalize(string $markdown): string
    {
        return str_replace("\r\n", "\n", $markdown);
    }
}
