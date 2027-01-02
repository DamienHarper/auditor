<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\Revert\RevertPlanner;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RevertPlannerTest extends TestCase
{
    private InMemoryRevertStore $store;

    private int $lastId = 0;

    private string $transaction = 'tx';

    protected function setUp(): void
    {
        $this->store = new InMemoryRevertStore();
    }

    public function testAnUpdateIsUndone(): void
    {
        $this->post(['title' => 'New', 'status' => 'draft']);
        $plan = $this->plan([$this->update(['title' => ['old' => 'Old', 'new' => 'New']])]);

        $this->assertTrue($plan->isExecutable());
        $this->assertSame([['update', 'Post#1', ['title' => 'Old']]], $this->summary($plan));
        $this->assertSame(['title' => 'New'], $plan->operations[0]->previous);
        $this->assertSame('My post', $plan->operations[0]->label);
        $this->assertSame(['tx'], $plan->transactionIds);
    }

    public function testSeveralEntriesOfAnObjectMakeOneOperation(): void
    {
        $this->post(['title' => 'C', 'price' => 2]);
        $plan = $this->plan([
            $this->update(['title' => ['old' => 'A', 'new' => 'B'], 'price' => ['old' => 1, 'new' => 2]]),
            $this->update(['title' => ['old' => 'B', 'new' => 'C']]),
        ]);

        $this->assertSame([['update', 'Post#1', ['title' => 'A', 'price' => 1]]], $this->summary($plan));
    }

    public function testALabelledValueLosesItsLabel(): void
    {
        $this->post(['status' => 2]);
        $plan = $this->plan([$this->update(['status' => ['old' => ['value' => 1, 'label' => 'Draft'], 'new' => ['value' => 2, 'label' => 'Published']]])]);

        $this->assertSame([['update', 'Post#1', ['status' => 1]]], $this->summary($plan));
    }

    public function testAnAssociationIsAReference(): void
    {
        $this->store->objects['Author#7'] = new ObjectState([]);
        $this->post(['author' => new Reference('Author', '8')]);
        $plan = $this->plan([$this->update(['author' => [
            'old' => ['uuid' => 7, 'pkName' => 'uuid', 'class' => 'Author', 'label' => 'Ann'],
            'new' => ['id' => 8, 'class' => 'Author', 'label' => 'Bob'],
        ]])]);

        $this->assertSame(['author'], array_keys($plan->operations[0]->values));
        $this->assertSame('Author#7', (string) $plan->operations[0]->values['author']);
    }

    public function testAReferenceThatTheEntryDoesNotIdentifyIsAnObstacle(): void
    {
        $this->post(['author' => new Reference('Author', '8')]);
        $change = ['old' => ['id' => null, 'class' => 'Author', 'label' => 'Ann'], 'new' => ['id' => 8, 'class' => 'Author', 'label' => 'Bob']];
        $plan = $this->plan([$this->update(['author' => $change])]);
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($plan->obstacles));
        $this->assertSame('author', $plan->obstacles[0]->field);
        $this->assertTrue($plan->isEmpty());

        $this->store->objects = [];
        $plan = $this->plan([$this->entry('remove', ['author' => ['new' => null] + $change])], ConflictStrategy::Skip);
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($plan->notices));
        $this->assertSame([['create', 'Post#1', []]], $this->summary($plan));
    }

    public function testAMissingReferenceIsAnObstacle(): void
    {
        $this->post(['title' => 'New', 'author' => null]);
        $entry = $this->update(['title' => ['old' => 'Old', 'new' => 'New'], 'author' => ['old' => ['id' => 7, 'class' => 'Author'], 'new' => null]]);

        $plan = $this->plan([$entry]);
        $this->assertSame([ObstacleKind::ReferenceMissing], $this->kinds($plan->obstacles));
        $this->assertSame('author', $plan->obstacles[0]->field);

        $plan = $this->plan([$entry], ConflictStrategy::Skip);
        $this->assertSame([['update', 'Post#1', ['title' => 'Old']]], $this->summary($plan));
        $this->assertSame([ObstacleKind::ReferenceMissing], $this->kinds($plan->notices));
    }

    public function testAJsonColumnKeepsWhatChangedSinceElsewhereInIt(): void
    {
        $this->post(['meta' => ['size' => 'L', 'added' => 'since']]);
        $plan = $this->plan([$this->update(['meta' => ['size' => ['old' => 'M', 'new' => 'L']]], ['meta'])]);

        $this->assertSame([['update', 'Post#1', ['meta' => ['size' => 'M', 'added' => 'since']]]], $this->summary($plan));
    }

    public function testAJsonColumnThatWasEmptyIsEmptyAgain(): void
    {
        $this->post(['meta' => ['size' => 'L'], 'options' => ['size' => 'L']]);
        $change = ['size' => ['new' => 'L']];
        $plan = $this->plan([$this->update(['meta' => $change, 'options' => $change], ['meta', 'options'])]);

        $this->assertSame([['update', 'Post#1', ['meta' => null, 'options' => []]]], $this->summary($plan));
    }

    /**
     * @param array<string, mixed> $created
     * @param list<string>         $deepDiffs
     * @param null|array{}         $before
     */
    #[TestWith([['title' => ['old' => null, 'new' => 'A']], [], null])]
    #[TestWith([['meta' => []], ['meta'], []])]
    #[TestWith([['meta' => ['old' => null, 'new' => null]], [], null])]
    public function testTheCreationTellsAnEmptyDocumentFromNull(array $created, array $deepDiffs, ?array $before): void
    {
        $this->post(['meta' => ['size' => 'L']]);
        $this->entry('insert', $created, ['deep_diffs' => $deepDiffs]);
        $this->update(['title' => ['old' => 'A', 'new' => 'B']]);
        $change = $this->update(['meta' => ['size' => ['new' => 'L']]], ['meta']);
        $this->update(['meta' => ['size' => ['old' => 'L']]], ['meta']);
        $plan = $this->plan([$change]);

        $this->assertSame([['update', 'Post#1', ['meta' => $before]]], $this->summary($plan));
        $this->assertSame([], $plan->notices);
    }

    /**
     * The entry is the same for a document replaced by null and for null replaced by an empty document.
     */
    public function testAnEmptyChangeOfAJsonColumn(): void
    {
        $change = fn (): Entry => $this->update(['meta' => []], ['meta']);
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $this->update(['meta' => ['b' => ['new' => 2]]], ['meta']);
        $toNull = $change();
        $toEmpty = $change();
        $this->update(['title' => ['old' => 'A', 'new' => 'B']]);

        $this->post(['meta' => null]);
        $plan = $this->plan([$toNull]);
        $this->assertSame([['update', 'Post#1', ['meta' => ['a' => 1, 'b' => 2]]]], $this->summary($plan));
        $this->assertSame([], [...$plan->obstacles, ...$plan->notices]);

        $this->post(['meta' => []]);
        $this->assertSame([['update', 'Post#1', ['meta' => null]]], $this->summary($this->plan([$toEmpty])));

        $this->post(['meta' => ['since' => 1]]);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$toNull])->obstacles));

        // the history of a deleted object is read in the same way
        $this->store->objects = [];
        $this->assertSame([['create', 'Post#1', ['meta' => [], 'title' => 'B']]], $this->summary($this->plan([$this->entry('remove', [])])));
        $change();
        $this->entry('insert', ['meta' => ['c' => ['new' => 3]]], ['deep_diffs' => ['meta']]);
        $change();
        $this->assertSame([['create', 'Post#1', ['meta' => null]]], $this->summary($this->plan([$this->entry('remove', [])])));
    }

    /**
     * The current empty document does not come from the change, which led to null.
     */
    public function testADocumentReplacedByNullThenByAnEmptyOne(): void
    {
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $change = $this->update(['meta' => []], ['meta']);
        $this->update(['meta' => []], ['meta']);
        $this->post(['meta' => []]);

        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$change])->obstacles));
        $this->assertSame([['update', 'Post#1', ['meta' => ['a' => 1]]]], $this->summary($this->plan([$change], ConflictStrategy::Overwrite)));

        // an empty document replaced by null, then empty again
        $this->entry('insert', ['meta' => []], ['deep_diffs' => ['meta']]);
        $change = $this->update(['meta' => []], ['meta']);
        $this->update(['meta' => []], ['meta']);
        $plan = $this->plan([$change]);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([], $plan->obstacles);

        // null or an empty document before: the change led to the current one
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $this->update(['meta' => ['a' => ['old' => 1]]], ['meta']);
        $change = $this->update(['meta' => []], ['meta']);
        $plan = $this->plan([$change]);
        $this->assertSame([['update', 'Post#1', ['meta' => null]]], $this->summary($plan));
        $this->assertStringEndsWith('it is null once reverted.', $plan->notices[0]->message);

        $this->post(['meta' => null]);
        $plan = $this->plan([$change]);
        $this->assertSame([['update', 'Post#1', ['meta' => []]]], $this->summary($plan));
        $this->assertStringEndsWith('it is an empty document once reverted.', $plan->notices[0]->message);

        // changed again: null may be what it was before the change
        $this->update(['meta' => []], ['meta']);
        $plan = $this->plan([$change]);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([ObstacleKind::UnknownState], $this->kinds($plan->notices));

        $this->post(['meta' => ['b' => 1]]);
        $plan = $this->plan([$change], ConflictStrategy::Overwrite);
        $this->assertTrue($plan->isEmpty());
        $this->assertStringEndsWith('it is left as it is.', $plan->notices[0]->message);
    }

    public function testADocumentReplacedByNullThatTheHistoryDoesNotTell(): void
    {
        $this->post(['meta' => null, 'title' => 'B']);
        $this->update(['meta' => ['a' => ['new' => 1]]], ['meta']);
        $change = $this->update(['meta' => [], 'title' => ['old' => 'A', 'new' => 'B']], ['meta']);

        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($this->plan([$change])->obstacles));
        $plan = $this->plan([$change], ConflictStrategy::Skip);
        $this->assertSame([['update', 'Post#1', ['title' => 'A']]], $this->summary($plan));
        $this->assertSame('meta', $plan->notices[0]->field);

        $this->post(['meta' => []]);
        foreach ([$change, $this->update(['meta' => []], ['meta'])] as $toEmpty) {
            $plan = $this->plan([$toEmpty], ConflictStrategy::Skip);
            $this->assertSame(['meta' => null], array_diff_key($plan->operations[0]->values, ['title' => 1]), 'Only null leads to an empty document.');
            $this->assertNotContains('meta', array_column($plan->notices, 'field'));
        }
    }

    public function testAnEmptiedDocumentReplacedByNull(): void
    {
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $this->update(['meta' => ['a' => ['old' => 1]]], ['meta']);
        $this->post(['meta' => null]);
        $change = $this->update(['meta' => []], ['meta']);

        $this->assertSame([['update', 'Post#1', ['meta' => []]]], $this->summary($this->plan([$change])));

        $this->entry('insert', ['title' => ['old' => null, 'new' => 'Another object of the same id']]);
        $this->assertTrue($this->plan([$this->update(['meta' => []], ['meta'])])->isEmpty(), 'Null became an empty document, then null again.');

        // an entry of an older format, which nobody reads
        array_splice($this->store->entries, 1, 1, [Entry::fromArray(['id' => 2, 'entity' => 'Post', 'schema_version' => 1, 'type' => 'update', 'object_id' => '1', 'diffs' => json_encode(['source' => ['id' => 1, 'class' => 'Post'], 'meta' => ['b' => ['new' => 1]]], JSON_THROW_ON_ERROR)])]);
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($this->plan([$change])->obstacles));
    }

    public function testADocumentEmptiedBeforeTheDeletionIsNoticed(): void
    {
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]], 'options' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta', 'options']]);
        $this->update(['meta' => ['a' => ['old' => 1]], 'options' => ['a' => ['old' => 1]]], ['meta', 'options']);
        $plan = $this->plan([$this->entry('remove', [])]);

        $this->assertSame([['create', 'Post#1', ['meta' => null, 'options' => []]]], $this->summary($plan));
        $this->assertSame([ObstacleKind::UnknownState], $this->kinds($plan->notices));
        $this->assertSame('meta', $plan->notices[0]->field);

        $this->update(['meta' => ['b' => ['new' => 2]]], ['meta']);
        $plan = $this->plan([$this->entry('remove', [])]);
        $this->assertSame([], $plan->notices, 'Filled again since.');

        $this->update(['meta' => ['a' => ['old' => 1], 'b' => ['old' => 2]]], ['meta']);
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'Another object of the same id']]);
        $plan = $this->plan([$this->entry('remove', [])]);
        $this->assertSame([], $plan->notices, 'Its document was never filled.');
    }

    public function testAnEmptyDocumentThatNoEntryTellsIsNoticed(): void
    {
        $this->post(['meta' => ['size' => 'L']]);
        $this->entry('insert', ['meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $this->update(['meta' => ['a' => ['old' => 1]]], ['meta']);
        $plan = $this->plan([$this->update(['meta' => ['size' => ['new' => 'L']]], ['meta'])]);

        $this->assertTrue($plan->isExecutable());
        $this->assertSame([['update', 'Post#1', ['meta' => null]]], $this->summary($plan));
        $this->assertSame([ObstacleKind::UnknownState], $this->kinds($plan->notices));
        $this->assertSame('meta', $plan->notices[0]->field);
    }

    public function testTheTextsOfANumericFieldAreNumbers(): void
    {
        $this->post(['price' => '1.50', 'title' => '1.10']);
        $change = ['old' => '1.0', 'new' => '1.5'];
        $this->assertTrue($this->plan([$this->update(['price' => $change])])->isExecutable());

        $plan = $this->plan([$this->update(['title' => ['old' => '1.0', 'new' => '1.1']])]);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->obstacles), 'Two versions.');

        $plan = $this->plan([$this->update(['price' => ['old' => '1.5', 'new' => '1.50'], 'title' => ['old' => '1.1', 'new' => '1.10']])]);
        $this->assertSame([['update', 'Post#1', ['title' => '1.1']]], $this->summary($plan));

        $insert = $this->entry('insert', ['price' => ['old' => null, 'new' => '1.5'], 'title' => ['old' => null, 'new' => '1.10']]);
        $this->assertTrue($this->plan([$insert])->isExecutable());
    }

    /**
     * The entry holds the value that the application gave, the database the one it rounded.
     */
    public function testADecimalThatTheDatabaseRoundedIsNoConflict(): void
    {
        $this->post(['amount' => '33.33']);

        $plan = $this->plan([$this->update(['amount' => ['old' => 66.666_666_666_667, 'new' => 33.333_333_333_333_336]])]);
        $this->assertSame([['update', 'Post#1', ['amount' => 66.666_666_666_667]]], $this->summary($plan));
        $this->assertTrue($this->plan([$this->entry('insert', ['amount' => ['old' => null, 'new' => 33.333_333_333_333_336]])])->isExecutable());
        $this->assertTrue($this->plan([$this->update(['amount' => ['old' => 33.333_333_333_333_336, 'new' => '33.33']])])->isEmpty());

        $plan = $this->plan([$this->update(['amount' => ['old' => 1, 'new' => 33.34]])]);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->obstacles));
    }

    /**
     * Created without them, then changed without being read again: their entry holds null.
     */
    public function testTheDefaultValueOfTheDatabaseIsNotNull(): void
    {
        $this->post(['points' => 9, 'state' => 'paid', 'title' => 'B']);
        $title = ['title' => ['old' => null, 'new' => 'B']];
        $points = ['points' => ['old' => null, 'new' => 9]];
        $state = ['state' => ['old' => null, 'new' => 'paid']];
        $this->assertSame([['update', 'Post#1', ['points' => null, 'title' => null]]], $this->summary($this->plan([$this->update($points + $title)])), 'Created before the audit: it was read.');
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($this->plan([$this->update($state)])->obstacles), 'It is never null.');

        $this->entry('insert', []);
        $change = $this->update($points + $title);
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($this->plan([$change])->obstacles));
        $plan = $this->plan([$change], ConflictStrategy::Skip);
        $this->assertSame([['update', 'Post#1', ['title' => null]]], $this->summary($plan));
        $this->assertSame(['points'], array_column($plan->notices, 'field'));

        $this->assertTrue($this->plan([$this->update(['state' => ['old' => 'new', 'new' => 'paid']])])->isExecutable(), 'It was read since.');

        $this->update(['points' => ['old' => 9, 'new' => null]]);
        $this->assertTrue($this->plan([$this->update($points)])->isExecutable(), 'An entry tells it.');
    }

    public function testAnUnknownDefaultValueIsLeftAsItIs(): void
    {
        $this->post(['points' => 9, 'title' => 'B']);
        $this->entry('insert', []);
        $first = $this->update(['points' => ['old' => null, 'new' => 7], 'title' => ['old' => 'A', 'new' => 'B']]);
        $second = $this->update(['points' => ['old' => 7, 'new' => 9]]);

        $this->assertSame([['update', 'Post#1', ['title' => 'A']]], $this->summary($this->plan([$first, $second], ConflictStrategy::Skip)));
    }

    public function testAnUnknownDefaultValueDoesNotPreventADeletion(): void
    {
        $this->post(['points' => 9]);
        $creation = $this->entry('insert', []);

        $plan = $this->plan([$creation, $this->update(['points' => ['old' => null, 'new' => 9]])]);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame([['delete', 'Post#1', []]], $this->summary($plan));
    }

    /**
     * It is left as it is, but its reference is emptied: the author may be deleted.
     */
    public function testAnObjectCreatedThenPutInTheTrashStaysThere(): void
    {
        $author = ['class' => 'Author', 'id' => 1];
        $this->store->objects['Author#1'] = new ObjectState(['title' => 'x']);
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'changed since', 'points' => 9, 'author' => new Reference('Author', '1'), 'secret' => null, 'deleted' => '2026-01-01 00:00:00'], true);
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'x']], source: $author),
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'a']]),
            $this->update(['title' => ['old' => 'a', 'new' => 'b'], 'secret' => ['old' => '***', 'new' => '***'], 'author' => ['old' => ['class' => 'Author', 'label' => 'gone'], 'new' => $author]]),
        ];

        foreach (ConflictStrategy::cases() as $strategy) {
            $plan = $this->plan($entries, $strategy);
            $this->assertSame([[], []], [$plan->obstacles, $plan->notices]);
            $this->assertEqualsCanonicalizing([['update', 'Post#1', ['author' => null]], ['delete', 'Author#1', []]], $this->summary($plan));
        }

        // put in the trash by what is reverted, or by something else
        $this->assertCount(2, $this->plan([...$entries, $this->entry('remove', [])])->operations);

        // nothing to empty when the author stays
        $this->assertSame([], $this->plan(\array_slice($entries, 1))->operations);
    }

    /**
     * What its entries do not tell does not matter: it is deleted.
     */
    public function testAnObjectCreatedThenChanged(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'a', 'author' => new Reference('Author', '2'), 'secret' => null]);
        $this->store->objects['Author#2'] = new ObjectState([]);

        $plan = $this->plan([
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'a'], 'author' => ['old' => null, 'new' => ['class' => 'Author', 'label' => 'gone']]]),
            $this->update(['secret' => ['old' => '***', 'new' => '***'], 'author' => ['old' => ['class' => 'Author', 'label' => 'gone'], 'new' => ['class' => 'Author', 'id' => 2]]]),
        ]);

        $this->assertSame([[], []], [$plan->obstacles, $plan->notices]);
        $this->assertSame([['delete', 'Post#1', []]], $this->summary($plan));
    }

    /**
     * A reference is emptied only when it can be, and when the row of its object goes away.
     */
    public function testTheReferencesOfAnObjectLeftInTheTrash(): void
    {
        $author = new Reference('Author', '1');
        $trashed = ['deleted' => '2026-01-01 00:00:00'];
        $this->store->objects = [
            'Author#1' => new ObjectState([]),
            'Post#1' => new ObjectState(['author' => $author] + $trashed, true, ['author' => true]),
            'Post#2' => new ObjectState(['owner' => $author] + $trashed, true),
            'Post#3' => new ObjectState(['author' => new Reference('Author', '9')] + $trashed, true),
            'Post#4' => new ObjectState(['author' => new Reference('Post', '5')] + $trashed, true),
            'Post#5' => new ObjectState([]),
            'Post#6' => new ObjectState(['secret' => null]),
        ];

        $entries = [
            $this->entry('insert', [], source: ['class' => 'Author', 'id' => 1]),
        ];
        foreach ([1, 2, 3, 4, 5] as $id) {
            $entries[] = $this->entry('insert', [], source: ['class' => 'Post', 'id' => $id]);
        }

        $entries[] = $this->entry('update', ['secret' => ['old' => '***', 'new' => '***']], source: ['class' => 'Post', 'id' => 6]);

        $plan = $this->plan($entries);

        $this->assertEqualsCanonicalizing([['delete', 'Author#1', []], ['delete', 'Post#5', []]], $this->summary($plan));
        $this->assertSame([ObstacleKind::MaskedValue], array_column($plan->obstacles, 'kind'), 'The one of another object.');
    }

    /**
     * The action purged it: it goes back in the trash, with what its entries tell.
     */
    public function testAnObjectCreatedThenPurged(): void
    {
        $creation = $this->entry('insert', ['title' => ['old' => null, 'new' => 'a']]);
        $purge = $this->entry('remove', ['title' => ['old' => 'a', 'new' => null], 'secret' => ['old' => '***', 'new' => null], 'deleted' => ['old' => '2026-01-01 00:00:00', 'new' => null]]);

        $plan = $this->plan([$creation, $purge]);

        $this->assertSame([['create', 'Post#1', ['deleted' => '2026-01-01 00:00:00', 'title' => 'a']]], $this->summary($plan));
        $this->assertSame([ObstacleKind::MaskedValue], array_column($plan->obstacles, 'kind'));
    }

    /**
     * The action restored it: it goes back where it was.
     */
    public function testAnObjectCreatedThenRestored(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'b', 'author' => new Reference('Author', '1'), 'secret' => null, 'deleted' => null]);
        $this->store->objects['Author#1'] = new ObjectState([]);

        $plan = $this->plan([
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'a']]),
            $this->update(['title' => ['old' => 'a', 'new' => 'b'], 'secret' => ['old' => '***', 'new' => '***'], 'author' => ['old' => ['class' => 'Author', 'label' => 'gone'], 'new' => ['class' => 'Author', 'id' => 1]]]),
            $this->update(['deleted' => ['old' => '2026-01-01 00:00:00', 'new' => null]]),
        ]);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame([['update', 'Post#1', ['deleted' => '2026-01-01 00:00:00']]], $this->summary($plan));
    }

    public function testAnObjectChangedInTheTrash(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'deleted-a', 'deleted' => '2026-01-01 00:00:00'], true);

        $plan = $this->plan([
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'a']]),
            $this->entry('remove', []),
            $this->update(['title' => ['old' => 'a', 'new' => 'deleted-a']]),
        ]);

        $this->assertSame([[], []], [$plan->obstacles, $plan->operations]);
    }

    /**
     * It was read in the database, where the column was null.
     */
    public function testASnapshotTellsTheEmptyFields(): void
    {
        $this->post(['points' => 9]);
        $this->entry('insert', [], ['snapshot' => true]);

        $this->assertSame([['update', 'Post#1', ['points' => null]]], $this->summary($this->plan([$this->update(['points' => ['old' => null, 'new' => 9]])])));
    }

    public function testADateWrittenInAnotherFormatIsNotAConflict(): void
    {
        $this->post(['date' => '2026-02-01 00:00:00']);
        $this->assertSame([], $this->plan([$this->update(['date' => ['old' => '2026-01-01 00:00:00.000', 'new' => '2026-02-01 00:00:00.000']])])->obstacles);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$this->update(['date' => ['old' => null, 'new' => '2026-02-01 00:00:01.000']])])->obstacles));
    }

    public function testAChangeOfTypeInADocumentIsReverted(): void
    {
        $this->post(['meta' => ['code' => 5]]);

        $plan = $this->plan([$this->update(['meta' => ['code' => ['old' => '5', 'new' => 5]]], ['meta'])]);

        $this->assertSame([['update', 'Post#1', ['meta' => ['code' => '5']]]], $this->summary($plan));

        // changed since
        $plan = $this->plan([$this->update(['meta' => ['code' => ['old' => '4', 'new' => '5']]], ['meta'])]);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->obstacles));
    }

    public function testTheFingerprintTellsAPlanFromAnother(): void
    {
        $this->post(['title' => 'B']);
        $entry = $this->update(['title' => ['old' => 'A', 'new' => 'B']]);
        $fingerprint = $this->plan([$entry])->fingerprint();
        $this->assertSame($fingerprint, $this->plan([$entry])->fingerprint());

        $this->post(['title' => 'C']);
        $this->assertNotSame($fingerprint, $this->plan([$entry], ConflictStrategy::Overwrite)->fingerprint());
        $this->assertStringContainsString('has changed since it was confirmed', new RevertException(new RevertPlan(['tx']))->getMessage());
    }

    public function testAJsonColumnReplacedByAScalarIsAConflict(): void
    {
        $this->post(['meta' => 'text']);
        $plan = $this->plan([$this->update(['meta' => ['size' => ['old' => 'M', 'new' => 'L']]], ['meta'])]);

        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->obstacles));
    }

    public function testAFieldChangedSinceIsAConflict(): void
    {
        $this->post(['title' => 'Since', 'price' => 2]);
        $entry = $this->update(['title' => ['old' => 'Old', 'new' => 'New'], 'price' => ['old' => 1, 'new' => 2]]);

        $plan = $this->plan([$entry]);
        $this->assertFalse($plan->isExecutable());
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->obstacles));
        $this->assertSame('Post#1 (title): it was changed since.', $plan->obstacles[0]->message);
        $this->assertSame('The action cannot be reverted: Post#1 (title): it was changed since.', new RevertException($plan)->getMessage());

        $plan = $this->plan([$entry], ConflictStrategy::Skip);
        $this->assertTrue($plan->isExecutable());
        $this->assertSame([['update', 'Post#1', ['price' => 1]]], $this->summary($plan));
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->notices));

        $plan = $this->plan([$entry], ConflictStrategy::Overwrite);
        $this->assertTrue($plan->isExecutable());
        $this->assertSame([['update', 'Post#1', ['title' => 'Old', 'price' => 1]]], $this->summary($plan));
        $this->assertStringEndsWith('(title): it was changed since, and this change is lost.', $plan->notices[0]->message);
    }

    /**
     * "updated at" follows every change: written by the ORM, or by the application at the time of the change.
     */
    public function testTheDateOfTheLastUpdateIsNoConflict(): void
    {
        $this->post(['title' => 'B', 'updated' => '2026-02-01 00:00:00', 'date' => '2026-02-01 00:00:00']);
        $change = ['updated' => ['old' => '2025-01-01 00:00:00', 'new' => '2026-01-01 00:00:01'], 'date' => ['old' => '2025-01-01 00:00:00', 'new' => '2026-01-01 00:00:59']];
        $entry = $this->update(['title' => ['old' => 'A', 'new' => 'B']] + $change);

        $plan = $this->plan([$entry]);
        $this->assertSame([], $plan->obstacles);
        $this->assertSame([['update', 'Post#1', ['title' => 'A']]], $this->summary($plan));

        // still the one of the action: a date like another ("published at"), except the one of the ORM
        $this->post(['title' => 'B', 'updated' => '2026-01-01 00:00:01', 'date' => '2026-01-01 00:00:59']);
        $this->assertSame([['update', 'Post#1', ['title' => 'A', 'date' => '2025-01-01 00:00:00']]], $this->summary($this->plan([$entry])));

        // chosen by the user, or first filled by the action
        $this->post(['title' => 'B', 'date' => '2026-02-01 00:00:00']);
        foreach ([['old' => '2025-01-01 00:00:00', 'new' => '2026-01-01 00:02:00'], ['old' => null, 'new' => '2026-01-01 00:00:03']] as $date) {
            $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$this->update(['date' => $date])])->obstacles));
        }
    }

    public function testTheDateOfTheLastUpdateIsNoChangeSinceTheCreation(): void
    {
        $this->post(['title' => 'A', 'updated' => '2026-02-01 00:00:00']);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'A'], 'updated' => ['old' => null, 'new' => '2026-01-01 00:00:01']]);
        $this->update(['updated' => ['old' => '2026-01-01 00:00:01', 'new' => '2026-02-01 00:00:00']]);

        $this->assertSame([['delete', 'Post#1', []]], $this->summary($this->plan([$insert])));
    }

    public function testAnActionAlreadyRevertedLeavesNothingToDo(): void
    {
        $this->post(['title' => 'Old']);
        $plan = $this->plan([$this->update(['title' => ['old' => 'Old', 'new' => 'New']])]);

        $this->assertTrue($plan->isEmpty());
        $this->assertFalse($plan->isExecutable());
        $this->assertSame([], $plan->obstacles);
    }

    public function testAnObjectDeletedSinceIsAnObstacle(): void
    {
        $entry = $this->update(['title' => ['old' => 'Old', 'new' => 'New']]);

        $this->assertSame([ObstacleKind::ObjectMissing], $this->kinds($this->plan([$entry])->obstacles));
        $this->assertSame([ObstacleKind::ObjectMissing], $this->kinds($this->plan([$entry], ConflictStrategy::Overwrite)->obstacles), 'Nothing to overwrite.');
        $plan = $this->plan([$entry], ConflictStrategy::Skip);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([], $plan->obstacles);
    }

    #[TestWith(['secret', ObstacleKind::MaskedValue])]
    #[TestWith(['picture', ObstacleKind::UnreadableValue])]
    #[TestWith(['gone', ObstacleKind::UnknownField])]
    public function testAValueTheEntriesDoNotHold(string $field, ObstacleKind $kind): void
    {
        $this->post(['title' => 'New', $field => 'x']);
        $entry = $this->update(['title' => ['old' => 'Old', 'new' => 'New'], $field => ['old' => '***', 'new' => '***']]);

        $this->assertSame([$kind], $this->kinds($this->plan([$entry])->obstacles));
        $this->assertSame([$kind], $this->kinds($this->plan([$entry], ConflictStrategy::Overwrite)->obstacles));
        $plan = $this->plan([$entry], ConflictStrategy::Skip);
        $this->assertSame([['update', 'Post#1', ['title' => 'Old']]], $this->summary($plan));
        $this->assertSame([$kind], $this->kinds($plan->notices));
    }

    public function testACreationIsUndoneByADeletion(): void
    {
        $this->post(['title' => 'New', 'meta' => ['a' => 1], 'status' => null]);
        $plan = $this->plan([
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'Draft'], 'meta' => ['a' => ['new' => 1]], 'secret' => ['old' => null, 'new' => '***']], ['deep_diffs' => ['meta']]),
            $this->update(['title' => ['old' => 'Draft', 'new' => 'New']]),
        ]);

        $this->assertSame([['delete', 'Post#1', []]], $this->summary($plan));
        $this->assertSame('New', $plan->operations[0]->previous['title']);
    }

    public function testAnObjectChangedSinceItsCreationIsNotDeleted(): void
    {
        $this->post(['title' => 'Since']);
        $entry = $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']]);

        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$entry])->obstacles));
        $this->assertTrue($this->plan([$entry], ConflictStrategy::Skip)->isEmpty());
        $this->assertSame([['delete', 'Post#1', []]], $this->summary($this->plan([$entry], ConflictStrategy::Overwrite)));
    }

    public function testAFieldFilledSinceTheCreationIsAConflict(): void
    {
        $this->post(['title' => 'New', 'status' => 'since']);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']]);
        $this->update(['status' => ['old' => null, 'new' => 'since']]);

        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$insert])->obstacles));
    }

    public function testALinkMadeSinceTheCreationIsAConflict(): void
    {
        $this->post(['title' => 'New']);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']]);
        $this->link('associate', 2);

        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$insert])->obstacles));
    }

    public function testWhatWasUndoneSinceTheCreationIsNoConflict(): void
    {
        $this->post(['title' => 'New', 'status' => null]);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']]);
        $this->update(['title' => ['old' => 'New', 'new' => 'B'], 'status' => ['old' => null, 'new' => 'since']]);
        $this->update(['title' => ['old' => 'B', 'new' => 'New'], 'status' => ['old' => 'since', 'new' => null]]);
        $this->entry('remove', []);
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']], via: BlameContext::revert(['tx']));
        $plan = $this->plan([$insert]);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame([['delete', 'Post#1', []]], $this->summary($plan));
    }

    /**
     * An object is known by its identifier only: the one of today is not the one that the action created.
     */
    public function testAnObjectCreatedAgainBySomethingElseIsLeftAsItIs(): void
    {
        $this->post(['title' => 'New']);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']]);
        $this->entry('insert', [], ['snapshot' => true]);
        $this->assertTrue($this->plan([$insert])->isExecutable(), 'A snapshot creates nothing.');

        $this->entry('remove', []);
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'New']], via: new BlameContext('import'));
        foreach ([ConflictStrategy::Refuse, ConflictStrategy::Overwrite] as $strategy) {
            $plan = $this->plan([$insert], $strategy);
            $this->assertSame([ObstacleKind::Replaced], $this->kinds($plan->obstacles));
            $this->assertTrue($plan->isEmpty());
        }

        $plan = $this->plan([$insert], ConflictStrategy::Skip);
        $this->assertSame([ObstacleKind::Replaced], $this->kinds($plan->notices));
        $this->assertTrue($plan->isEmpty());

        // both creations are reverted
        $this->assertSame([['delete', 'Post#1', []]], $this->summary($this->plan(array_values(array_filter($this->store->entries, static fn (Entry $entry): bool => !$entry->isSnapshot())))));
    }

    /**
     * The plan that is confirmed does not depend on what the entries do not tell, such as the date of the last visit.
     */
    public function testTheValuesOfADeletedObject(): void
    {
        $values = ['title' => 'A', 'secret' => 'x', 'picture' => 'x', 'updated' => 1, 'unknown' => 1, 'status' => 'x', 'author' => new Reference('Author', '7')];
        $this->store->objects['Post#1'] = new ObjectState($values, unreadable: ['status' => true, 'author' => true]);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]);

        $this->assertSame(['title', 'author'], array_keys($this->plan([$insert])->operations[0]->previous));
    }

    /**
     * The "ignored_columns_resolver" decides for each object.
     */
    public function testAFieldThatTheEntriesOfOneObjectDoNotTell(): void
    {
        $unreadable = ['title' => true, 'secret' => true, 'updated' => true];
        $this->store->objects['Post#1'] = new ObjectState([], unreadable: $unreadable);
        $this->store->objects['Post#2'] = new ObjectState(['title' => 'B']);
        $change = ['title' => ['old' => 'A', 'new' => 'B']];
        $entries = [$this->update($change + ['updated' => ['old' => 1, 'new' => 2]]), $this->entry('update', $change, source: ['id' => 2, 'class' => 'Post'])];

        $plan = $this->plan($entries);
        $this->assertSame([ObstacleKind::UnreadableValue], $this->kinds($plan->obstacles));
        $this->assertSame('Post#1', (string) $plan->obstacles[0]->object);
        $this->assertSame([['update', 'Post#2', ['title' => 'A']]], $this->summary($plan));

        $masked = $this->update(['secret' => ['old' => '***', 'new' => '***']]);
        $this->assertSame([ObstacleKind::MaskedValue], $this->kinds($this->plan([$masked])->obstacles));
    }

    /**
     * Its value is not in the entries: nobody can tell that it is the one of the creation again.
     */
    #[TestWith(['secret', '***'])]
    #[TestWith(['picture', 'resource'])]
    public function testAFieldThatCannotBeReadChangedSinceTheCreationIsAConflict(string $field, string $value): void
    {
        $this->post(['title' => 'A']);
        $insert = $this->entry('insert', ['title' => ['old' => null, 'new' => 'A'], $field => ['old' => null, 'new' => $value]]);
        $this->assertTrue($this->plan([$insert])->isExecutable());

        $update = $this->update([$field => ['old' => $value, 'new' => $value]]);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$insert])->obstacles));
        $this->assertTrue($this->plan([$insert, $update], ConflictStrategy::Skip)->isExecutable(), 'Unless the action changed it itself.');
    }

    public function testAnObjectLeftAsItIsKeepsItsLinks(): void
    {
        $this->post(['title' => 'Since', 'status' => 'published']);
        $this->store->links = ['Post#1.tags.Tag#2'];
        $this->store->objects['Tag#2'] = new ObjectState([]);
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'New'], 'status' => ['old' => null, 'new' => 'draft']]),
            $this->link('associate', 2),
            $this->update(['status' => ['old' => 'draft', 'new' => 'published']]),
        ];

        $plan = $this->plan($entries, ConflictStrategy::Skip);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($plan->notices));
        $this->assertTrue($plan->isEmpty());
    }

    public function testAnObjectDeletedThenCreatedAgainByTheSameTransactionHasItsFormerValues(): void
    {
        $this->transaction = 'before';
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'A'], 'price' => ['old' => null, 'new' => 1]]);
        $this->transaction = 'tx';
        // the providers write the insertions first
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'B'], 'price' => ['old' => null, 'new' => 2]]),
            $this->entry('remove', []),
        ];
        $this->post(['title' => 'B', 'price' => 2]);

        $plan = $this->plan($entries);
        $this->assertSame([['update', 'Post#1', ['price' => 1, 'title' => 'A']]], $this->summary($plan));
        $this->assertSame([], $plan->obstacles);

        $this->store->objects = [];
        $this->assertSame([['create', 'Post#1', ['price' => 1, 'title' => 'A']]], $this->summary($this->plan($entries)), 'It was deleted since.');
    }

    /**
     * Without entry before the transaction, the object that exists now was created last.
     */
    public function testAnObjectReplacedWithoutHistory(): void
    {
        $source = ['id' => 7, 'class' => 'Author'];
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'B']], [], $source),
            $this->entry('remove', ['title' => ['old' => 'A', 'new' => null]], [], $source),
        ];
        $this->store->objects['Author#7'] = new ObjectState(['title' => 'B']);
        $this->assertSame([['update', 'Author#7', ['title' => 'A']]], $this->summary($this->plan($entries)));

        $this->store->objects = [];
        $this->assertTrue($this->plan($entries)->isEmpty(), 'Created, then deleted.');
    }

    public function testAnObjectCreatedThenDeletedByTheSameTransactionIsNotCreated(): void
    {
        $this->transaction = 'before';
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'Former object of the same id']]);
        $this->entry('remove', []);
        $this->link('dissociate', 2);
        $this->transaction = 'tx';
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]),
            $this->entry('remove', []),
        ];

        $plan = $this->plan($entries);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([], $plan->obstacles);
    }

    public function testWhatWasCreatedByTheActionAndDeletedSinceIsNoObstacle(): void
    {
        $entries = [
            $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]),
            $this->update(['title' => ['old' => 'A', 'new' => 'B']]),
        ];
        $plan = $this->plan($entries);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([], [...$plan->obstacles, ...$plan->notices]);

        $snapshot = [$this->entry('insert', [], ['snapshot' => true]), $this->update(['title' => ['old' => 'A', 'new' => 'B']])];
        $this->assertSame([ObstacleKind::ObjectMissing], $this->kinds($this->plan($snapshot)->obstacles), 'A snapshot creates nothing.');
    }

    public function testASnapshotIsNoCreation(): void
    {
        $this->post(['title' => 'A']);
        $plan = $this->plan([$this->entry('insert', ['title' => ['old' => null, 'new' => 'A']], ['snapshot' => true])]);

        $this->assertTrue($plan->isEmpty());
    }

    public function testADeletedObjectIsCreatedAgainFromItsSnapshot(): void
    {
        $plan = $this->plan([$this->entry('remove', ['title' => ['old' => 'A', 'new' => null], 'status' => ['old' => null, 'new' => null], 'picture' => ['old' => null, 'new' => null], 'gone' => ['old' => null, 'new' => null]])], ConflictStrategy::Skip);

        $this->assertSame([ObstacleKind::UnknownField], $this->kinds($plan->notices), 'An empty picture is known.');
        $this->assertSame([['create', 'Post#1', ['picture' => null, 'status' => null, 'title' => 'A']]], $this->summary($plan));
    }

    public function testADeletedObjectIsCreatedAgainFromItsHistory(): void
    {
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'Former object of the same id'], 'price' => ['old' => null, 'new' => 9]]);
        $this->entry('remove', []);
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'A'], 'meta' => ['a' => ['new' => 1]]], ['deep_diffs' => ['meta']]);
        $this->update(['title' => ['old' => 'A', 'new' => 'B'], 'meta' => ['b' => ['new' => 2]]], ['meta']);
        $update = $this->update(['title' => ['old' => 'B', 'new' => 'C']]);
        $removal = $this->entry('remove', []);
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'Later']]);

        $this->assertSame([['create', 'Post#1', ['meta' => ['a' => 1, 'b' => 2], 'title' => 'C']]], $this->summary($this->plan([$removal])));
        $this->assertSame([['create', 'Post#1', ['meta' => ['a' => 1, 'b' => 2], 'title' => 'B']]], $this->summary($this->plan([$update, $removal])), 'Its last update is undone too.');
    }

    public function testAMaskedValueOfTheHistoryIsReported(): void
    {
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'A'], 'secret' => ['old' => null, 'new' => '***']]);
        $removal = $this->entry('remove', []);

        $this->assertSame([ObstacleKind::MaskedValue], $this->kinds($this->plan([$removal])->obstacles));
        $this->assertSame([['create', 'Post#1', ['title' => 'A']]], $this->summary($this->plan([$removal], ConflictStrategy::Skip)));
    }

    public function testADeletedObjectWithoutKnownStateIsAnObstacle(): void
    {
        $this->update(['title' => ['old' => 'A', 'new' => 'B']]);
        $removal = $this->entry('remove', []);

        $this->assertSame([ObstacleKind::UnknownState], $this->kinds($this->plan([$removal])->obstacles));
        $this->assertTrue($this->plan([$removal], ConflictStrategy::Skip)->isEmpty());
    }

    public function testAnObjectDeletedAndRestoredTwiceByTheSameTransactionIsNotDeleted(): void
    {
        $this->post(['title' => 'C', 'deleted' => null]);
        $entries = [
            $this->update(['deleted' => ['old' => '2026-01-01', 'new' => null], 'title' => ['old' => 'A', 'new' => 'B']]),
            $this->update(['deleted' => ['old' => '2026-01-02', 'new' => null], 'title' => ['old' => 'B', 'new' => 'C']]),
            $this->entry('remove', []),
            $this->entry('remove', []),
        ];

        $plan = $this->plan($entries);
        $this->assertSame([['update', 'Post#1', ['title' => 'A']]], $this->summary($plan));
        $this->assertSame([], $plan->obstacles);
    }

    public function testASoftDeletedObjectIsRestored(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'A'], true);

        $this->assertSame([['restore', 'Post#1', []]], $this->summary($this->plan([$this->entry('remove', [])])));
    }

    /**
     * Both transactions write the same types of entries, updates first: only the current state tells their order.
     */
    public function testAnObjectDeletedAndRestoredByTheSameTransactionIsNotDeleted(): void
    {
        $this->post(['title' => 'B', 'deleted' => null]);
        $entries = [
            $this->update(['deleted' => ['old' => '2026-01-01', 'new' => null], 'title' => ['old' => 'A', 'new' => 'B']]),
            $this->entry('remove', []),
        ];

        $this->assertSame([['update', 'Post#1', ['title' => 'A']]], $this->summary($this->plan($entries)));
    }

    public function testAnObjectRestoredAndDeletedByTheSameTransactionIsDeletedAsBefore(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'A', 'deleted' => '2026-01-02'], true);
        $entries = [
            $this->update(['deleted' => ['old' => '2025-01-01', 'new' => null]]),
            $this->entry('remove', []),
        ];

        $this->assertSame([['update', 'Post#1', ['deleted' => '2025-01-01']]], $this->summary($this->plan($entries)));
    }

    public function testAnObjectDeletedTwiceByTheSameTransactionIsRestored(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'C', 'deleted' => '2026-01-02'], true);
        $entries = [
            $this->update(['title' => ['old' => 'A', 'new' => 'B']]),
            $this->update(['deleted' => ['old' => '2025-01-01', 'new' => null], 'title' => ['old' => 'B', 'new' => 'C']]),
            $this->entry('remove', []),
            $this->entry('remove', []),
        ];

        $this->assertSame([['restore', 'Post#1', ['title' => 'A']]], $this->summary($this->plan($entries)));
    }

    /**
     * The deletion of today is not the one of the action.
     */
    public function testAnObjectDeletedAgainSinceIsAConflict(): void
    {
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]);
        $removal = $this->entry('remove', []);
        $this->assertSame(['create'], array_column($this->summary($this->plan([$removal])), 0));

        $this->transaction = 'T2';
        $creation = $this->entry('insert', ['title' => ['old' => null, 'new' => 'B']]);
        $this->transaction = 'T3';
        $again = $this->entry('remove', []);
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$removal])->obstacles));
        $this->transaction = 'tx';
        $skipped = $this->plan([$removal, $this->link('dissociate', 5)], ConflictStrategy::Skip);
        $this->assertSame([[], [ObstacleKind::Conflict]], [$skipped->operations, $this->kinds($skipped->notices)]);
        $this->assertSame([['create', 'Post#1', ['title' => 'A']]], $this->summary($this->plan([$removal], ConflictStrategy::Overwrite)));
        $this->assertSame([['create', 'Post#1', ['title' => 'A']]], $this->summary($this->plan([$removal, $creation, $again])), 'All of it is reverted.');
    }

    public function testAnObjectTrashedAgainSinceIsAConflict(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'B', 'deleted' => '2026-01-02'], true);
        $removal = $this->entry('remove', []);
        $this->assertSame([['restore', 'Post#1', []]], $this->summary($this->plan([$removal])));

        $this->transaction = 'T2';
        $restoration = $this->update(['deleted' => ['old' => '2026-01-01', 'new' => null]]);
        $this->transaction = 'T3';
        $again = $this->entry('remove', []);
        $this->transaction = 'tx';
        $this->assertSame([ObstacleKind::Conflict], $this->kinds($this->plan([$removal])->obstacles));
        $this->assertTrue($this->plan([$removal], ConflictStrategy::Skip)->isEmpty());
        $this->assertSame([['restore', 'Post#1', []]], $this->summary($this->plan([$removal, $again])), 'Both deletions are undone.');
        $plan = $this->plan([$removal, $restoration, $again]);
        $this->assertSame([[['restore', 'Post#1', []]], []], [$this->summary($plan), $plan->obstacles], 'All of it is reverted.');

        $this->store->objects['Tag#5'] = new ObjectState([]);
        $this->store->links = ['Post#1.tags.Tag#5'];
        $skipped = $this->plan([$removal, $this->link('associate', 5)], ConflictStrategy::Skip);
        $this->assertSame([], $skipped->operations, 'Nor its links.');

        $this->post(['title' => 'B', 'deleted' => null]);
        $plan = $this->plan([$removal]);
        $this->assertSame([[], []], [$plan->operations, $plan->obstacles], 'It is not deleted any more.');
    }

    public function testARestorationIsUndoneWithTheLinksMadeWithIt(): void
    {
        $this->post(['title' => 'A', 'deleted' => null]);
        $this->store->objects['Tag#5'] = new ObjectState([]);
        $this->store->links = ['Post#1.tags.Tag#5'];
        $plan = $this->plan([$this->update(['deleted' => ['old' => '2025-01-01', 'new' => null]]), $this->link('associate', 5)]);

        $this->assertSame([['update', 'Post#1', ['deleted' => '2025-01-01']], ['unlink', 'Post#1', []]], $this->summary($plan));
    }

    /**
     * Without snapshot, the entry of the first deletion does not hold its date.
     */
    /**
     * The revert of a restoration, or an application that writes the date itself.
     */
    public function testAnUpdateThatPutAnObjectInTheTrash(): void
    {
        $this->store->objects['Post#1'] = new ObjectState(['title' => 'A', 'deleted' => '2025-01-01'], true);
        $this->store->objects['Comment#1'] = new ObjectState(['author' => null]);
        $creation = $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]);
        $trashed = $this->update(['deleted' => ['old' => null, 'new' => '2025-01-01']]);
        $comment = $this->entry('update', ['author' => ['old' => ['id' => 1, 'class' => 'Post', 'label' => 'My post'], 'new' => null]], [], ['id' => 1, 'class' => 'Comment', 'label' => 'My comment']);

        $plan = $this->plan([$trashed, $comment]);
        $this->assertSame([], $plan->obstacles);
        $this->assertSame([['update', 'Comment#1'], ['restore', 'Post#1']], \array_map(static fn (array $operation): array => \array_slice($operation, 0, 2), $this->summary($plan)));

        $this->assertTrue($this->plan([$creation, $trashed])->isEmpty(), 'Created by what is reverted, it stays deleted.');
    }

    public function testAnObjectDeletedForGoodOnceInTheTrashIsNotCreatedAgain(): void
    {
        $this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]);
        $this->entry('remove', []);
        $restoration = $this->update(['deleted' => ['old' => '2025-01-01', 'new' => null]]);
        $removal = $this->entry('remove', []);
        $this->assertSame([['create', 'Post#1', ['title' => 'A', 'deleted' => null]]], $this->summary($this->plan([$removal])), 'It was restored in between.');

        $this->store->entries = array_values(array_filter($this->store->entries, static fn (Entry $entry): bool => $entry !== $restoration));
        $plan = $this->plan([$removal]);
        $this->assertSame([ObstacleKind::UnknownState], $this->kinds($plan->obstacles));
        $this->assertStringContainsString('already soft deleted', $plan->obstacles[0]->message);
        $this->assertTrue($this->plan([$removal], ConflictStrategy::Skip)->isEmpty());

        $this->assertSame([['create', 'Post#1', ['title' => 'A', 'deleted' => null]]], $this->summary($this->plan([$this->store->entries[1], $removal])), 'Both deletions are undone.');
    }

    public function testTheSnapshotOfAnObjectInTheTrashTellsItsDate(): void
    {
        $removal = $this->entry('remove', ['title' => ['old' => 'A', 'new' => null], 'deleted' => ['old' => '2025-01-01', 'new' => null]]);

        $this->assertSame([['create', 'Post#1', ['deleted' => '2025-01-01', 'title' => 'A']]], $this->summary($this->plan([$removal])));
    }

    public function testAnObjectThatExistsAgainIsLeftAsItIs(): void
    {
        $this->post(['title' => 'Again']);

        $this->assertTrue($this->plan([$this->entry('remove', ['title' => ['old' => 'A', 'new' => null]])])->isEmpty());
    }

    public function testObjectsDeletedTogetherAreCreatedTogether(): void
    {
        $plan = $this->plan([
            $this->entry('remove', ['author' => ['old' => ['id' => 7, 'class' => 'Author'], 'new' => null]]),
            $this->entry('remove', ['title' => ['old' => 'Ann', 'new' => null]], source: ['id' => 7, 'class' => 'Author', 'label' => 'Ann']),
        ]);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame(['Author#7', 'Post#1'], array_column($this->summary($plan), 1), 'The objects changed last come first.');
    }

    public function testLinksAreUndone(): void
    {
        $this->post([]);
        $this->store->objects['Tag#2'] = $this->store->objects['Tag#3'] = new ObjectState([]);
        $this->store->links = ['Post#1.tags.Tag#2'];
        $plan = $this->plan([$this->link('associate', 2), $this->link('dissociate', 3)]);

        $this->assertSame([['link', 'Post#1', 'tags', 'Tag#3'], ['unlink', 'Post#1', 'tags', 'Tag#2']], \array_map(
            static fn (RevertOperation $operation): array => [$operation->kind->value, (string) $operation->object, $operation->field, (string) $operation->target],
            $plan->operations,
        ));
    }

    /**
     * A table without unique key.
     */
    public function testALinkMadeTwice(): void
    {
        $this->post([]);
        $this->store->objects['Tag#2'] = new ObjectState([]);
        $this->store->links = ['Post#1.tags.Tag#2', 'Post#1.tags.Tag#2'];
        $entry = $this->link('associate', 2);

        $plan = $this->plan([$entry], ConflictStrategy::Skip);
        $this->assertTrue($plan->isEmpty());
        $this->assertSame([[ObstacleKind::Unsupported, 'tags']], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $plan->notices));

        $plan = $this->plan([$entry, $this->link('associate', 2)]);
        $this->assertSame([], $plan->obstacles);
        $this->assertSame([OperationKind::Unlink], array_column($plan->operations, 'kind'));
    }

    public function testALinkMadeAndRemovedIsNotTouched(): void
    {
        $this->post([]);
        $this->store->objects['Tag#2'] = new ObjectState([]);

        $this->assertTrue($this->plan([$this->link('associate', 2), $this->link('dissociate', 2)])->isEmpty());
        $this->assertTrue($this->plan([$this->link('associate', 2)])->isEmpty(), 'Already removed.');
    }

    public function testALinkRemovedThenMadeAgainIsNotTouched(): void
    {
        // the providers write the links made before the links removed
        $this->post([]);
        $this->store->links = ['Post#1.tags.Tag#2'];
        $this->store->objects['Tag#2'] = new ObjectState([]);

        $this->assertTrue($this->plan([$this->link('associate', 2), $this->link('dissociate', 2)])->isEmpty());
    }

    public function testALinkToAMissingObjectIsAnObstacle(): void
    {
        $this->post([]);

        $this->assertSame([ObstacleKind::ReferenceMissing], $this->kinds($this->plan([$this->link('dissociate', 2)])->obstacles));
    }

    public function testTheLinksOfADeletedObjectGoWithIt(): void
    {
        $this->post(['title' => 'A']);
        $this->store->links = ['Post#1.tags.Tag#2'];
        $plan = $this->plan([$this->entry('insert', ['title' => ['old' => null, 'new' => 'A']]), $this->link('associate', 2)]);

        $this->assertSame([['delete', 'Post#1', []]], $this->summary($plan));
    }

    public function testALinkThatCannotBeRead(): void
    {
        $this->post([]);

        $this->assertSame([ObstacleKind::Unsupported], $this->kinds($this->plan([$this->link('dissociate', 2, null)])->obstacles));
        $this->assertSame([ObstacleKind::UnknownField], $this->kinds($this->plan([$this->link('dissociate', 2, 'gone')])->obstacles));
        $this->assertSame([], $this->plan([$this->link('dissociate', 2, 'gone', ['is_owning_side' => false])])->obstacles, 'The entry of the owning side tells it.');
    }

    public function testTheOtherSideOfAToOneAssociation(): void
    {
        $this->post([]);
        $entry = fn (string $class): Entry => $this->entry('associate', null, ['target' => ['id' => 5, 'class' => $class], 'is_owning_side' => false], ['id' => 1, 'class' => 'Post', 'field' => 'items']);

        $this->assertSame([], $this->plan([$entry('Tag')])->obstacles, 'The entry of the target tells it.');
        $this->assertSame([ObstacleKind::NotAudited], $this->kinds($this->plan([$entry('Comment')])->obstacles));
    }

    public function testAnEntryOfAnOlderFormatIsRefused(): void
    {
        $this->post(['title' => 'New']);
        $entry = Entry::fromArray(['id' => 1, 'entity' => 'Post', 'type' => 'update', 'object_id' => '1', 'diffs' => '{"title":{"old":"A","new":"New"}}']);

        $this->assertSame([ObstacleKind::Unsupported], $this->kinds($this->plan([$entry])->obstacles));
    }

    public function testAnUnknownOperationIsRefused(): void
    {
        $this->post([]);

        $this->assertSame([ObstacleKind::Unsupported], $this->kinds($this->plan([$this->entry('merge', [])])->obstacles));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function post(array $values): void
    {
        $this->store->objects['Post#1'] = new ObjectState($values);
    }

    /**
     * @param array<string, mixed> $changes
     * @param list<string>         $deepDiffs
     */
    private function update(array $changes, array $deepDiffs = []): Entry
    {
        return $this->entry('update', $changes, ['deep_diffs' => $deepDiffs]);
    }

    /**
     * @param array<string, mixed> $diffs
     */
    private function link(string $type, int $tag, ?string $field = 'tags', array $diffs = []): Entry
    {
        return $this->entry($type, null, $diffs + ['target' => ['id' => $tag, 'class' => 'Tag'], 'is_owning_side' => true, 'join_table' => 'post_tag'], ['id' => 1, 'class' => 'Post', 'label' => 'My post', 'field' => $field]);
    }

    /**
     * @param null|array<string, mixed> $changes
     * @param array<string, mixed>      $diffs
     * @param array<string, mixed>      $source
     */
    private function entry(string $type, ?array $changes, array $diffs = [], array $source = ['id' => 1, 'class' => 'Post', 'label' => 'My post'], ?BlameContext $via = null): Entry
    {
        return $this->store->entries[] = Entry::fromArray([
            'id' => ++$this->lastId,
            'schema_version' => 2,
            'type' => $type,
            'object_id' => (string) $source['id'],
            'transaction_id' => $this->transaction,
            'diffs' => json_encode(['source' => $source] + (null === $changes ? [] : ['changes' => $changes]) + $diffs, JSON_THROW_ON_ERROR),
            'blame' => $via instanceof BlameContext ? json_encode(['via' => $via->toArray()], JSON_THROW_ON_ERROR) : null,
            'created_at' => new \DateTimeImmutable('2026-01-01 00:00:'.$this->lastId),
        ]);
    }

    /**
     * @param list<Entry> $entries
     */
    private function plan(array $entries, ConflictStrategy $strategy = ConflictStrategy::Refuse): RevertPlan
    {
        return new RevertPlanner($this->store)->plan($entries, ['tx'], $strategy);
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function summary(RevertPlan $plan): array
    {
        return \array_map(static fn (RevertOperation $operation): array => [$operation->kind->value, (string) $operation->object, $operation->values], $plan->operations);
    }

    /**
     * @param list<Obstacle> $obstacles
     *
     * @return list<ObstacleKind>
     */
    private function kinds(array $obstacles): array
    {
        return array_column($obstacles, 'kind');
    }
}
