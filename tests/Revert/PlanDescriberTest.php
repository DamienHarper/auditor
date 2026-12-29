<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\PlanDescriber;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class PlanDescriberTest extends TestCase
{
    public function testEveryKindOfOperation(): void
    {
        $post = new Reference('Post', '1');
        $author = new Reference('Author', '7');
        $plan = new RevertPlan(['T1'], [
            new RevertOperation(OperationKind::Create, $post, 'My post', ['title' => 'A', 'rank' => 0, 'draft' => false, 'price' => 1.0, 'author' => $author, 'options' => ['a' => 'é/'], 'note' => null]),
            new RevertOperation(OperationKind::Update, $post, 'Post#1', ['title' => 'A', 'note' => null], ['title' => 'B', 'note' => 'n']),
            new RevertOperation(OperationKind::Delete, $author, ''),
            new RevertOperation(OperationKind::Link, $post, 'My post', field: 'tags', target: new Reference('Tag', '2')),
        ]);

        $this->assertSame([
            ['create', 'Post#1 (My post)', "title: \"A\"\nrank: 0\ndraft: false\nprice: 1.0\nauthor: Author#7\noptions: {\"a\":\"é/\"}\nnote: null"],
            ['update', 'Post#1', "title: \"B\" => \"A\"\nnote: \"n\" => null"],
            ['delete', 'Author#7', ''],
            ['link', 'Post#1 (My post)', 'tags: Tag#2'],
        ], new PlanDescriber()->rows($plan));
    }

    public function testValuesAreCutAndHoldNoControlCharacter(): void
    {
        $plan = new RevertPlan(['T1'], [
            new RevertOperation(OperationKind::Create, new Reference('Post', '1'), "My\e[31m post", ['body' => "one\ntwo three four"]),
        ]);

        $this->assertSame([['create', 'Post#1 (My [31m p…)', 'body: "one two …']], new PlanDescriber(10)->rows($plan));
    }
}
