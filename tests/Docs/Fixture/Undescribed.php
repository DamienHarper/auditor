<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Docs\Fixture;

#[\Attribute(\Attribute::TARGET_ALL)]
final readonly class Undescribed
{
    public function __construct(public string $value) {}
}
