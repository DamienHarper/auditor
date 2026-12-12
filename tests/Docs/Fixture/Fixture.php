<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs\Fixture;

use DH\Auditor\Masking\MaskStrategy;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT | \Attribute::IS_REPEATABLE)]
final readonly class Fixture
{
    /**
     * A constant.
     */
    public const string SCOPE = 'x';

    /**
     * @param array<string, int|string> $map      values of the keys,
     *                                            written over two lines
     * @param MaskStrategy              $strategy what is stored
     */
    public function __construct(public array $map = ['a' => 1], public MaskStrategy $strategy = MaskStrategy::Hidden) {}

    /**
     * The names.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->map);
    }
}
