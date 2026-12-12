<?php

declare(strict_types=1);

/*
 * Rewrites the generated blocks of docs/ ("composer docs:reference"); with --check, lists the outdated files and
 * fails instead.
 */

use DH\Auditor\Tests\Docs\Reference;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$check = in_array('--check', $argv, true);
$outdated = Reference::create()->outdated(dirname(__DIR__, 2).'/docs', !$check);

foreach ($outdated as $file) {
    echo ($check ? 'Outdated: ' : 'Updated: ').$file.\PHP_EOL;
}

exit($check && [] !== $outdated ? 1 : 0);
