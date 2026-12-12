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
    private const string BLOCK = '/^(<!-- reference:(\S+)(?: (.+?))? -->\n).*?^(<!-- \/reference -->)$/ms';

    /**
     * @param \Closure(string, string): string $render renders a block from its kind and its argument
     */
    public function __construct(private \Closure $render) {}

    public function update(string $markdown): string
    {
        return (string) preg_replace_callback(
            self::BLOCK,
            fn (array $match): string => $match[1].mb_rtrim(($this->render)($match[2], $match[3]))."\n".$match[4],
            $markdown,
        );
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
            $updated = $this->update($markdown);
            if ($updated === $markdown) {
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
}
