<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs;

/**
 * Reference of a PHP attribute read from its class: targets, constructor parameters (with the descriptions of the
 * "@param" tags of the constructor), public constants and public methods (with the summaries of their docblocks).
 */
final class AttributeReference
{
    private const array TARGETS = [
        \Attribute::TARGET_CLASS => 'class',
        \Attribute::TARGET_FUNCTION => 'function',
        \Attribute::TARGET_METHOD => 'method',
        \Attribute::TARGET_PROPERTY => 'property',
        \Attribute::TARGET_CLASS_CONSTANT => 'class constant',
        \Attribute::TARGET_PARAMETER => 'parameter',
    ];

    // A type may hold spaces between angle brackets (array<string, int>)
    private const string TYPE = '(?<type>(?:[^\s<]|(?<generic><(?:[^<>]|(?&generic))*>))+)';

    /**
     * @param class-string $class
     *
     * @throws \LogicException when a parameter, a constant or a method has no description
     */
    public static function render(string $class): string
    {
        $reflection = new \ReflectionClass($class);
        $flags = ($reflection->getAttributes(\Attribute::class)[0] ?? null)?->newInstance()->flags ?? \Attribute::TARGET_ALL;

        $lines = [
            \sprintf('`#[%s]` · `%s` · %s%s', $reflection->getShortName(), $reflection->getName(), self::targets($flags), 0 !== ($flags & \Attribute::IS_REPEATABLE) ? ' · repeatable' : ''),
            '',
            '| Parameter | Type | Default | Description |',
            '|---|---|---|---|',
        ];

        $constructor = $reflection->getConstructor();
        $tags = self::paramTags((string) $constructor?->getDocComment());
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $lines[] = self::row(
                '`'.$name.'`',
                '`'.self::type($tags[$name]['type'] ?? null, $parameter->getType()).'`',
                $parameter->isDefaultValueAvailable() ? '`'.self::value($parameter->getDefaultValue()).'`' : 'required',
                self::described($tags[$name]['description'] ?? '', \sprintf('parameter $%s of %s::__construct()', $name, $class)),
            );
        }

        $members = [];
        foreach ($reflection->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
            $members[] = self::row(
                '`'.$constant->getName().' = '.self::value($constant->getValue()).'`',
                self::described(self::summary((string) $constant->getDocComment()), \sprintf('constant %s::%s', $class, $constant->getName())),
            );
        }

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $reflection->getName()) {
                continue;
            }

            $members[] = self::row(
                \sprintf('`%s(): %s`', $method->getName(), self::type(self::returnTag((string) $method->getDocComment()), $method->getReturnType())),
                self::described(self::summary((string) $method->getDocComment()), \sprintf('method %s::%s()', $class, $method->getName())),
            );
        }

        if ([] !== $members) {
            array_push($lines, '', '| Constant / method | Description |', '|---|---|', ...$members);
        }

        return implode("\n", $lines);
    }

    private static function targets(int $flags): string
    {
        if (\Attribute::TARGET_ALL === ($flags & \Attribute::TARGET_ALL)) {
            return 'anywhere';
        }

        $targets = array_filter(self::TARGETS, static fn (int $target): bool => 0 !== ($flags & $target), ARRAY_FILTER_USE_KEY);

        return 'on a '.implode(' or a ', $targets);
    }

    /**
     * A table row, its cells on one line and their pipes escaped.
     */
    private static function row(string ...$cells): string
    {
        return '| '.implode(' | ', \array_map(
            static fn (string $cell): string => str_replace('|', '\|', (string) preg_replace('/\s+/', ' ', $cell)),
            $cells,
        )).' |';
    }

    private static function described(string $description, string $element): string
    {
        if ('' === $description) {
            throw new \LogicException(\sprintf('The %s has no description: the reference of the documentation is built from it.', $element));
        }

        return ucfirst($description);
    }

    /**
     * The lines of a docblock, without its delimiters and leading stars.
     *
     * @return list<string>
     */
    private static function docLines(string $docComment): array
    {
        $docComment = (string) preg_replace(['#^\s*/\*\*#', '#\*/\s*$#'], '', $docComment);

        return \array_map(static fn (string $line): string => mb_trim((string) preg_replace('/^\s*\*\s?/', '', $line)), explode("\n", $docComment));
    }

    /**
     * The tags of a docblock, each on one line (continuation lines joined).
     *
     * @return list<string>
     */
    private static function tags(string $docComment): array
    {
        $tags = [];
        foreach (self::docLines($docComment) as $line) {
            if (str_starts_with($line, '@')) {
                $tags[] = $line;
            } elseif ([] !== $tags && '' !== $line) {
                $tags[array_key_last($tags)] .= ' '.$line;
            }
        }

        return $tags;
    }

    /**
     * The text before the tags of a docblock, on one line.
     */
    private static function summary(string $docComment): string
    {
        $summary = [];
        foreach (self::docLines($docComment) as $line) {
            if (str_starts_with($line, '@')) {
                break;
            }

            $summary[] = $line;
        }

        return mb_rtrim(mb_trim(implode(' ', $summary)), '.');
    }

    /**
     * @return array<string, array{type: string, description: string}>
     */
    private static function paramTags(string $docComment): array
    {
        $tags = [];
        foreach (self::tags($docComment) as $tag) {
            if (1 === preg_match('/^@param\s+'.self::TYPE.'\s+\$(?<name>\w+)(?:\s+(?<description>.*))?$/', $tag, $match)) {
                $tags[$match['name']] = ['type' => $match['type'], 'description' => mb_trim($match['description'] ?? '')];
            }
        }

        return $tags;
    }

    private static function returnTag(string $docComment): ?string
    {
        foreach (self::tags($docComment) as $tag) {
            if (1 === preg_match('/^@return\s+'.self::TYPE.'/', $tag, $match)) {
                return $match['type'];
            }
        }

        return null;
    }

    /**
     * The documented type when it says more than the declared one (array<string> for array).
     */
    private static function type(?string $documented, ?\ReflectionType $declared): string
    {
        return null !== $documented && str_contains($documented, '<') ? $documented : (string) $declared;
    }

    private static function value(mixed $value): string
    {
        if (\is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = (array_is_list($value) ? '' : self::value($key).' => ').self::value($item);
            }

            return '['.implode(', ', $items).']';
        }

        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            $value instanceof \UnitEnum => new \ReflectionClass($value)->getShortName().'::'.$value->name,
            \is_string($value) => "'".$value."'",
            default => var_export($value, true),
        };
    }
}
