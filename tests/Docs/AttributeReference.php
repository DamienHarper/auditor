<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs;

/**
 * Reference of a PHP attribute read from its class: targets and constructor parameters, with the descriptions of the
 * "@param" tags of the constructor.
 */
final class AttributeReference
{
    private const array TARGETS = [
        \Attribute::TARGET_CLASS => 'class',
        \Attribute::TARGET_PROPERTY => 'property',
        \Attribute::TARGET_METHOD => 'method',
        \Attribute::TARGET_PARAMETER => 'parameter',
    ];

    /**
     * @param class-string $class
     */
    public static function render(string $class): string
    {
        $reflection = new \ReflectionClass($class);
        $flags = ($reflection->getAttributes(\Attribute::class)[0] ?? null)?->newInstance()->flags ?? \Attribute::TARGET_ALL;
        $targets = array_values(array_filter(self::TARGETS, static fn (int $target): bool => 0 !== ($flags & $target), ARRAY_FILTER_USE_KEY));

        $lines = [
            \sprintf('`#[%s]` · on a %s%s', $reflection->getShortName(), implode(' or a ', $targets), 0 !== ($flags & \Attribute::IS_REPEATABLE) ? ' · repeatable' : ''),
            '',
            '| Parameter | Type | Default | Description |',
            '|---|---|---|---|',
        ];

        $constructor = $reflection->getConstructor();
        $tags = self::paramTags((string) $constructor?->getDocComment());
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $lines[] = \sprintf(
                '| `%s` | `%s` | %s | %s |',
                $parameter->getName(),
                self::type($tags[$parameter->getName()]['type'] ?? null, $parameter->getType()),
                $parameter->isDefaultValueAvailable() ? '`'.self::value($parameter->getDefaultValue()).'`' : 'required',
                str_replace('|', '\|', ucfirst($tags[$parameter->getName()]['description'] ?? '')),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, array{type: string, description: string}>
     */
    private static function paramTags(string $docComment): array
    {
        preg_match_all('/@param\s+(\S+)\s+\$(\w+)\s+([^\n]*)/', $docComment, $matches, PREG_SET_ORDER);

        $tags = [];
        foreach ($matches as [, $type, $name, $description]) {
            $tags[$name] = ['type' => $type, 'description' => mb_trim($description)];
        }

        return $tags;
    }

    /**
     * The type of the "@param" tag when it says more than the declared one (array<string> for array).
     */
    private static function type(?string $documented, ?\ReflectionType $declared): string
    {
        $name = null !== $documented && str_contains($documented, '<') ? $documented : (string) $declared;

        // Short class names: the namespaces are given by the "use" statements of the examples.
        return (string) preg_replace('/(?:\w+\\\)+(\w+)/', '$1', $name);
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            $value instanceof \UnitEnum => new \ReflectionClass($value)->getShortName().'::'.$value->name,
            \is_string($value) => "'".$value."'",
            default => var_export($value, true),
        };
    }
}
