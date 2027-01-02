<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Integrity\ChainVerifier;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Tests\Fixtures\Integrity\TestTsa;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ChainVerifierTest extends TestCase
{
    private const string TABLE = 'post_audit';

    public function testAnIntactChainIsValid(): void
    {
        $entries = self::chain(5);

        $report = new ChainVerifier()->verify(self::TABLE, $entries, head: $entries[4]['hash']);

        $this->assertTrue($report->isValid());
        $this->assertSame(5, $report->entries);
        $this->assertSame(5, $report->lastEntryId);
        $this->assertSame(1, $report->firstEntryId);
        $this->assertSame($entries[4]['hash'], $report->lastHash);
        $this->assertSame([], $report->getNotices());
    }

    public function testAnEmptyChainIsValid(): void
    {
        $report = new ChainVerifier()->verify(self::TABLE, [], head: EntryHasher::GENESIS);

        $this->assertTrue($report->isValid());
        $this->assertSame(0, $report->entries);
        $this->assertNull($report->firstEntryId);
        $this->assertSame(EntryHasher::GENESIS, $report->lastHash);
    }

    public function testAModifiedEntryIsFound(): void
    {
        $entries = self::chain(5);
        $entries[2]['blame_id'] = '666';

        $this->assertFindings([[ViolationKind::ModifiedEntry, 3]], new ChainVerifier()->verify(self::TABLE, $entries));
    }

    public function testAModifiedEntryWithItsHashComputedAgainBreaksTheNextLink(): void
    {
        $entries = self::chain(5);
        $entries[2]['blame_id'] = '666';
        $entries[2]['hash'] = EntryHasher::hash($entries[2], $entries[2]['previous_hash']);

        $this->assertFindings([[ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries));
    }

    public function testADeletedEntryBreaksTheLink(): void
    {
        $entries = self::chain(5);
        unset($entries[2]);

        $this->assertFindings([[ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries));
    }

    public function testReorderedEntriesBreakTheLinks(): void
    {
        $entries = self::chain(4);
        [$entries[1], $entries[2]] = [$entries[2], $entries[1]];

        $this->assertFindings([[ViolationKind::BrokenLink, 3], [ViolationKind::BrokenLink, 2], [ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries));
    }

    public function testDeletedLastEntriesAreFoundByTheHead(): void
    {
        $entries = self::chain(5);
        $head = $entries[4]['hash'];
        unset($entries[4], $entries[3]);

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], new ChainVerifier()->verify(self::TABLE, $entries, head: $head));
    }

    public function testEntriesWrittenAfterTheHeadWasReadAreFine(): void
    {
        $entries = self::chain(5);

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, $entries, head: $entries[2]['hash'])->isValid());
    }

    public function testAHeadOutsideOfTheChainIsFound(): void
    {
        $entries = self::chain(5);

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], new ChainVerifier()->verify(self::TABLE, $entries, head: hash('sha256', 'forged')));
    }

    public function testAnEntryWrittenAroundTheChainIsFound(): void
    {
        $entries = self::chain(3);
        array_splice($entries, 2, 0, [['id' => 10, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row()]);

        $report = new ChainVerifier()->verify(self::TABLE, $entries);

        $this->assertFindings([[ViolationKind::UnchainedEntry, 10]], $report);
    }

    public function testAnUnreadableHashIsFound(): void
    {
        $entries = self::chain(3);
        $entries[1]['hash'] = 'garbage';

        $this->assertFindings([[ViolationKind::UnchainedEntry, 2]], new ChainVerifier()->verify(self::TABLE, $entries));
    }

    public function testAnUnreadableEntryIsReported(): void
    {
        $entries = self::chain(3);
        $entries[1]['diffs'] = '{"broken';

        $report = new ChainVerifier()->verify(self::TABLE, $entries);

        $this->assertFindings([[ViolationKind::ModifiedEntry, 2]], $report);
        $this->assertStringContainsString('cannot be read', $report->getViolations()[0]->message);
    }

    public function testEntriesWrittenBeforeActivationAreANotice(): void
    {
        $before = ['id' => 1, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row();
        $entries = [$before, ['id' => 2, 'hash' => '', 'previous_hash' => ''] + EntryHasherTest::row(), ...self::chain(2, 3)];

        $report = new ChainVerifier()->verify(self::TABLE, $entries);

        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entriesBeforeActivation);
        $this->assertSame(2, $report->entries);
        $this->assertSame(3, $report->firstEntryId);
        $this->assertSame([ViolationKind::EntriesBeforeActivation], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getNotices()));
    }

    public function testAChainThatDoesNotStartAtTheGenesisIsBroken(): void
    {
        $entries = self::chain(5);

        $this->assertFindings([[ViolationKind::BrokenLink, 3]], new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 2)));
    }

    public function testAPruneCheckpointStartsTheChainAgain(): void
    {
        $entries = self::chain(5);
        $prune = self::checkpoint(CheckpointKind::Prune, 3, $entries[1]['hash'], null, ['deleted' => 2]);

        $report = new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 2), [$prune], $entries[4]['hash']);

        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->entries);
    }

    public function testAPruneOfAnotherEntryDoesNotStartTheChain(): void
    {
        $entries = self::chain(5);
        $prune = self::checkpoint(CheckpointKind::Prune, 2, $entries[1]['hash'], null);

        $this->assertFindings([[ViolationKind::BrokenLink, 3]], new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 2), [$prune]));
    }

    public function testAPruneOfEveryEntryKeepsTheHead(): void
    {
        $entries = self::chain(3);
        $prune = self::checkpoint(CheckpointKind::Prune, null, $entries[2]['hash'], null, ['deleted' => 3]);

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, [], [$prune], $entries[2]['hash'])->isValid());

        // the next entries follow the last deleted one
        $next = self::chain(2, 4, $entries[2]['hash']);
        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, $next, [$prune], $next[1]['hash'])->isValid());
    }

    public function testARedactionCheckpointAcceptsTheRewrittenEntry(): void
    {
        $entries = self::chain(3);
        $original = $entries[1]['hash'];
        $entries[1]['blame'] = '{"username":"[erased]"}';
        $redaction = self::checkpoint(CheckpointKind::Redaction, 2, $original, null, ['redacted_hash' => EntryHasher::hash($entries[1], $entries[1]['previous_hash'])]);

        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$redaction], $entries[2]['hash']);

        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->redactedEntries);
    }

    public function testARedactionCheckpointDoesNotCoverAnotherContent(): void
    {
        $entries = self::chain(3);
        $original = $entries[1]['hash'];
        $entries[1]['blame'] = '{"username":"[erased]"}';
        $redaction = self::checkpoint(CheckpointKind::Redaction, 2, $original, null, ['redacted_hash' => EntryHasher::hash($entries[1], $entries[1]['previous_hash'])]);
        $entries[1]['blame'] = '{"username":"someone else"}';

        $this->assertFindings([[ViolationKind::ModifiedEntry, 2]], new ChainVerifier()->verify(self::TABLE, $entries, [$redaction]));
    }

    public function testASealIsCheckedAgainstItsEntry(): void
    {
        $entries = self::chain(5);
        $seal = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], null);

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, $entries, [$seal])->isValid());

        // the whole chain written again from entry 3: only the seal knows
        $rewritten = $entries;
        $rewritten[2]['blame_id'] = '666';
        $rewritten[2]['hash'] = EntryHasher::hash($rewritten[2], $rewritten[2]['previous_hash']);
        for ($i = 3; $i < 5; ++$i) {
            $rewritten[$i]['previous_hash'] = $rewritten[$i - 1]['hash'];
            $rewritten[$i]['hash'] = EntryHasher::hash($rewritten[$i], $rewritten[$i]['previous_hash']);
        }

        $this->assertFindings([[ViolationKind::CheckpointMismatch, 3]], new ChainVerifier()->verify(self::TABLE, $rewritten, [$seal], $rewritten[4]['hash']));
    }

    public function testASealOfADeletedEntryIsFound(): void
    {
        $entries = self::chain(5);
        $seal = self::checkpoint(CheckpointKind::Seal, 5, $entries[4]['hash'], null);

        // the last entries and the head deleted together
        $this->assertFindings([[ViolationKind::CheckpointMismatch, 5]], new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 0, 3), [$seal], $entries[2]['hash']));
    }

    public function testASealOfAPrunedEntryIsFine(): void
    {
        $entries = self::chain(5);
        $seal = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], null);
        $prune = self::checkpoint(CheckpointKind::Prune, 4, $entries[2]['hash'], $seal->hash());

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 3), [$seal->withId(1), $prune->withId(2)])->isValid());
    }

    public function testASealOfAnEmptyChainIsFine(): void
    {
        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, [], [self::checkpoint(CheckpointKind::Seal, null, EntryHasher::GENESIS, null)])->isValid());
    }

    public function testADeletedCheckpointBreaksTheCheckpointChain(): void
    {
        $entries = self::chain(3);
        $first = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)->withId(1);
        $second = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash())->withId(2);
        $third = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $second->hash())->withId(3);

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third])->isValid());
        $this->assertFindings([[ViolationKind::BrokenCheckpointChain, null]], new ChainVerifier()->verify(self::TABLE, $entries, [$first, $third]));
    }

    public function testVerificationFromASeal(): void
    {
        $entries = self::chain(5);
        $seal = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], null);
        $later = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], $seal->hash());

        $report = new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 3), [$seal, $later], $entries[4]['hash'], $seal);

        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entries);
        $this->assertNull($report->firstEntryId, 'the start of the chain is not seen');
        $this->assertTrue($report->fromSeal);
        $this->assertFalse(new ChainVerifier()->verify(self::TABLE, $entries, [$seal, $later], $entries[4]['hash'])->fromSeal);

        $tampered = \array_slice($entries, 3);
        $tampered[0]['previous_hash'] = $entries[1]['hash'];
        $this->assertFindings([[ViolationKind::BrokenLink, 4], [ViolationKind::ModifiedEntry, 4]], new ChainVerifier()->verify(self::TABLE, $tampered, [$seal], from: $seal));
    }

    public function testVerificationFromASealAcceptsAPruneWrittenSince(): void
    {
        $entries = self::chain(8);
        $seal = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], null)->withId(1);
        $prune = self::checkpoint(CheckpointKind::Prune, 6, $entries[4]['hash'], $seal->hash(), ['deleted' => 5])->withId(2);

        $report = new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 5), [$seal, $prune], $entries[7]['hash'], $seal);

        $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame(3, $report->entries);

        // a prune written before the seal does not excuse a gap after it
        $early = self::checkpoint(CheckpointKind::Prune, 6, $entries[4]['hash'], null)->withId(1);
        $later = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $early->hash())->withId(2);
        $this->assertFindings([[ViolationKind::BrokenLink, 6]], new ChainVerifier()->verify(self::TABLE, \array_slice($entries, 5), [$early, $later], from: $later));
    }

    public function testVerificationFromASealAcceptsAPruneThatKeptNoEntry(): void
    {
        $entries = self::chain(8);
        $seal = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], null)->withId(1);
        $prune = self::checkpoint(CheckpointKind::Prune, null, $entries[7]['hash'], $seal->hash(), ['deleted' => 8])->withId(2);

        // the head stays at the last deleted entry
        $report = new ChainVerifier()->verify(self::TABLE, [], [$seal, $prune], $entries[7]['hash'], $seal);
        $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame($entries[7]['hash'], $report->lastHash);

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], new ChainVerifier()->verify(self::TABLE, [], [$seal, $prune], $entries[6]['hash'], $seal), 'The head must still be the end of the pruned chain.');

        // entries written since: the chain ends with them
        $since = self::chain(2, 9, $entries[7]['hash']);
        $report = new ChainVerifier()->verify(self::TABLE, $since, [$seal, $prune], $since[1]['hash'], $seal);
        $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame($since[1]['hash'], $report->lastHash);

        // a prune that kept an entry deleted entries before the seal: the chain still ends at the sealed entry
        $kept = self::checkpoint(CheckpointKind::Prune, 2, $entries[0]['hash'], $seal->hash(), ['deleted' => 1])->withId(2);
        $report = new ChainVerifier()->verify(self::TABLE, [], [$seal, $kept], $entries[2]['hash'], $seal);
        $this->assertTrue($report->isValid());
        $this->assertSame($entries[2]['hash'], $report->lastHash);

        // a prune written before the seal is not the end of the chain verified from it
        $early = self::checkpoint(CheckpointKind::Prune, null, $entries[1]['hash'], null, ['deleted' => 2])->withId(1);
        $later = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $early->hash())->withId(2);
        $report = new ChainVerifier()->verify(self::TABLE, [], [$early, $later], $entries[2]['hash'], $later);
        $this->assertTrue($report->isValid());
        $this->assertSame($entries[2]['hash'], $report->lastHash);

        // nor from a seal that is not stored (no id): the prunes cannot be ordered after it
        $unstored = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $early->hash());
        $report = new ChainVerifier()->verify(self::TABLE, [], [$early, $unstored], $entries[2]['hash'], $unstored);
        $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame($entries[2]['hash'], $report->lastHash);

        // nor a prune that is not stored
        $report = new ChainVerifier()->verify(self::TABLE, [], [$seal, self::checkpoint(CheckpointKind::Prune, null, $entries[7]['hash'], $seal->hash(), ['deleted' => 8])], $entries[2]['hash'], $seal);
        $this->assertSame($entries[2]['hash'], $report->lastHash);
    }

    public function testACheckpointOfAnotherTableIsFound(): void
    {
        $entries = self::chain(3);
        $seal = new Checkpoint('user_audit', CheckpointKind::Seal, 3, $entries[2]['hash'], null, new \DateTimeImmutable('2026-12-17 21:00:00'));

        $this->assertFindings([[ViolationKind::BrokenCheckpointChain, null]], new ChainVerifier()->verify(self::TABLE, $entries, [$seal], $entries[2]['hash']));

        // a copied checkpoint is not used otherwise: neither its seal nor the entry it names
        $before = self::chain(3);
        foreach ($before as $i => $entry) {
            $before[$i]['hash'] = $before[$i]['previous_hash'] = null;
        }

        $copied = new Checkpoint('user_audit', CheckpointKind::Seal, 1, $entries[0]['hash'], null, new \DateTimeImmutable('2026-12-17 21:00:00'));
        $this->assertFindings([[ViolationKind::BrokenCheckpointChain, null]], new ChainVerifier()->verify(self::TABLE, $before, [$copied]));
        $this->assertTrue(new ChainVerifier()->verify(mb_strtoupper(self::TABLE), $entries, [self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], null)])->isValid(), 'Table names are compared without case.');
    }

    public function testAnEntryBlankedAfterACheckpointIsNotAnEntryBeforeActivation(): void
    {
        $entries = self::chain(3);
        $seal = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], null);
        foreach ($entries as $i => $entry) {
            $entries[$i]['hash'] = $entries[$i]['previous_hash'] = null;
        }

        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$seal]);

        $this->assertSame(1, $report->entriesBeforeActivation);
        $this->assertSame([ViolationKind::UnchainedEntry, ViolationKind::UnchainedEntry, ViolationKind::CheckpointMismatch], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getViolations()));
    }

    #[RequiresPhpExtension('sodium')]
    public function testSignaturesAreChecked(): void
    {
        $entries = self::chain(2);
        $keyPair = KeyPair::generate();
        $signer = new CheckpointSigner($keyPair->secretKey);
        $first = $signer->sign(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null))->withId(1);
        $second = $signer->sign(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash()))->withId(2);

        $verifier = new ChainVerifier(new CheckpointSigner(verifyKeys: [$keyPair->publicKey]));
        $this->assertTrue($verifier->verify(self::TABLE, $entries, [$first, $second])->isValid());

        $unsigned = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash())->withId(2);
        $this->assertFindings([[ViolationKind::UnsignedCheckpoint, null]], $verifier->verify(self::TABLE, $entries, [$first, $unsigned]));

        $other = new CheckpointSigner(KeyPair::generate()->secretKey)->sign(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash()))->withId(2);
        $this->assertFindings([[ViolationKind::UnknownKey, null]], $verifier->verify(self::TABLE, $entries, [$first, $other]));

        $newer = $second->withSignature((string) $second->keyId, (string) $second->signature, 'ml-dsa-65');
        $this->assertFindings([[ViolationKind::UnsupportedAlgorithm, null]], $verifier->verify(self::TABLE, $entries, [$first, $newer]));

        $forged = new Checkpoint(self::TABLE, CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), new \DateTimeImmutable('2026-12-18 00:00:00'), [], $second->keyId, $second->signature, 2, $second->algorithm);
        $this->assertFindings([[ViolationKind::InvalidSignature, null]], $verifier->verify(self::TABLE, $entries, [$first, $forged]));
    }

    public function testAnAdoptionInProgressStartsTheChainAgainAfterTheOldEntries(): void
    {
        // entries 1 to 3 written before the activation, 1 and 2 chained by the adoption so far
        $since = self::chain(2, 4);
        $entries = [...self::chain(2), ['id' => 3, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row(), ...$since];
        $report = new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash'], adoption: 3);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->entriesBeforeActivation);
        $this->assertSame(4, $report->entries);
        $this->assertNull($report->firstEntryId, 'the adoption moves the start of the chain');
        $this->assertFindings([[ViolationKind::UnchainedEntry, 3]], new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash']));

        // the adoption chains entry 3 while the entries are read: read after its predecessor was read unchained
        $chained = self::chain(3);
        $entries = [$chained[0], ['id' => 2, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row(), $chained[2], ...$since];
        $report = new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash'], adoption: 3);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(2, $report->entriesBeforeActivation);
        $this->assertSame(3, $report->entries);
        $this->assertFindings([[ViolationKind::UnchainedEntry, 2], [ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash']));
        $this->assertFindings([[ViolationKind::UnchainedEntry, 4]], new ChainVerifier()->verify(self::TABLE, [$chained[0], ['id' => 2, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row(), $chained[2], ['id' => 4, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row(), ...$since], adoption: 3), 'An entry after the old ones is not old.');

        $this->assertFindings([[ViolationKind::UnchainedEntry, 2]], new ChainVerifier()->verify(self::TABLE, [$chained[0], ['hash' => null] + $chained[1], $chained[2], ...$since], adoption: 3), 'An old entry is unchained when both its hashes are empty.');

        // every old entry chained, not linked yet
        $entries = [...self::chain(3), ...$since];
        $report = new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash'], adoption: 3);
        $this->assertTrue($report->isValid());
        $this->assertSame(0, $report->entriesBeforeActivation);
        $this->assertFindings([[ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries, head: $since[1]['hash']));
        $this->assertFindings([[ViolationKind::BrokenLink, 4]], new ChainVerifier()->verify(self::TABLE, $entries, [self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)], $since[1]['hash'], adoption: 3), 'A table with checkpoints has no adoption in progress.');

        $this->assertTrue(new ChainVerifier()->verify(self::TABLE, self::chain(5), adoption: 3)->isValid(), 'Linked after the old entries.');

        // nothing written since the activation: the head is still at the genesis
        foreach ([[...self::chain(2), ['id' => 3, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row()], self::chain(3)] as $old) {
            $report = new ChainVerifier()->verify(self::TABLE, $old, head: EntryHasher::GENESIS, adoption: 3);
            $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
            $this->assertSame(EntryHasher::GENESIS, $report->lastHash);
            $this->assertFindings([[ViolationKind::HeadMismatch, null]], new ChainVerifier()->verify(self::TABLE, $old, head: hash('sha256', 'forged'), adoption: 3));
        }

        // the chain starts again once, at the first entry after the old ones
        $this->assertFindings([[ViolationKind::BrokenLink, 3]], new ChainVerifier()->verify(self::TABLE, [...self::chain(2), ...self::chain(1, 3), ...$since], head: $since[1]['hash'], adoption: 3));
        $this->assertFindings([[ViolationKind::BrokenLink, 5]], new ChainVerifier()->verify(self::TABLE, [...self::chain(3), ...self::chain(1, 4), ...self::chain(1, 5)], adoption: 3));
        $this->assertFindings([[ViolationKind::UnchainedEntry, 6]], new ChainVerifier()->verify(self::TABLE, [...self::chain(3), ...$since, ['id' => 6, 'hash' => null, 'previous_hash' => null] + EntryHasherTest::row()], adoption: 3));
    }

    public function testOnlyTheCheckpointsThatVerifyCanBeTimestamped(): void
    {
        $entries = self::chain(3);
        $keyPair = KeyPair::generate();
        $signer = new CheckpointSigner($keyPair->secretKey);
        $first = $signer->sign(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null))->withId(1);
        $second = $signer->sign(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash()))->withId(2);
        $third = $signer->sign(self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $second->hash()))->withId(3);
        $verifier = new ChainVerifier(new CheckpointSigner(verifyKeys: [$keyPair->publicKey]));

        $this->assertSame([[$first, $second, $third], []], $verifier->timestampable(self::TABLE, [$first, $second, $third]));
        $this->assertSame([[$first, $second, $third], []], $verifier->timestampable(mb_strtoupper(self::TABLE), [$first, $second, $third]));
        $this->assertSame([[$first, $second], ['Checkpoint #3 is not timestamped: it does not follow the checkpoint before it. Run audit:verify.']], $verifier->timestampable(self::TABLE, [$first, $second, $second->withId(3)]));

        $forged = new Checkpoint(self::TABLE, CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), new \DateTimeImmutable('2026-12-18 00:00:00'), [], $second->keyId, $second->signature, 2, $second->algorithm);
        $this->assertSame([[$first], ['Checkpoint #2 is not timestamped: its signature does not verify. Run audit:verify.', 'Checkpoint #3 is not timestamped: it does not follow the checkpoint before it. Run audit:verify.']], $verifier->timestampable(self::TABLE, [$first, $forged, $third]));
        $afterForged = $signer->sign(self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $forged->hash()))->withId(3);
        $this->assertSame([[$first, $afterForged], ['Checkpoint #2 is not timestamped: its signature does not verify. Run audit:verify.']], $verifier->timestampable(self::TABLE, [$first, $forged, $afterForged]), 'Each checkpoint is compared with the one before it.');
        $this->assertSame([[$first, $second], ['Checkpoint #3 is not timestamped: its signature does not verify. Run audit:verify.']], $verifier->timestampable(self::TABLE, [$first, $second, self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $second->hash())->withId(3)]), 'An unsigned checkpoint does not verify.');
        $this->assertSame([[$first, $forged], []], new ChainVerifier()->timestampable(self::TABLE, [$first, $forged]), 'Signatures are not checked without verify key.');

        $copied = new Checkpoint('author_audit', CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), new \DateTimeImmutable('2026-12-17 21:00:00'), [], null, null, 2);
        $this->assertSame([[$first], ['Checkpoint #2 is not timestamped: it belongs to the audit table "author_audit". Run audit:verify.']], new ChainVerifier()->timestampable(self::TABLE, [$first, $copied]));
    }

    public function testWithoutVerifyKeySignaturesAreANotice(): void
    {
        $entries = self::chain(1);

        $report = new ChainVerifier()->verify(self::TABLE, $entries, [self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)]);

        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->checkpoints);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getNotices()));
    }

    public function testTimestampsAreChecked(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }

        $entries = self::chain(2);
        // timestamped right after they were written
        $now = new \DateTimeImmutable();
        $first = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now)->withId(1);
        $first = $first->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($first->hash()))));
        $second = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), createdAt: $now)->withId(2);
        // the token of the first checkpoint, copied to the second
        $copied = $second->withTimestamp($first->timestamps[0]);

        $report = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$first, $second]);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->timestampedCheckpoints);
        $this->assertInstanceOf(\DateTimeImmutable::class, $report->lastTimestamp);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UntimestampedCheckpoints], self::noticeKinds($report));

        $this->assertFindings([[ViolationKind::InvalidTimestamp, null]], new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$first, $copied]));
        $this->assertFindings([[ViolationKind::UntrustedTimestamp, null]], new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/other-root.crt']))->verify(self::TABLE, $entries, [$first, $second]));

        // a second authority proves the checkpoint once the certificate of the first is no longer trusted: a notice
        $untrusted = new Timestamp(Timestamp::RFC3161, 'expired', base64_encode(TestTsa::token($first->hash(), 'chained-tsa')));
        $both = $first->withTimestamp($untrusted);
        $report = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$both, $second]);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->timestampedCheckpoints);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::SupersededTimestamps, ViolationKind::UntimestampedCheckpoints], self::noticeKinds($report));
        // alone, it fails the verification
        $alone = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now)->withId(1)->withTimestamp($untrusted);
        $this->assertFindings([[ViolationKind::UntrustedTimestamp, null]], new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$alone]));
        // an invalid token is a violation, whatever the others
        $this->assertFindings([[ViolationKind::InvalidTimestamp, null]], new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$first, $copied->withTimestamp($second->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($second->hash()))))->timestamps[0])]));

        // without trusted certificate, or without timestamp verifier: a notice
        foreach ([new ChainVerifier(timestampVerifier: new TimestampVerifier()), new ChainVerifier()] as $verifier) {
            $report = $verifier->verify(self::TABLE, $entries, [$first, $second]);
            $this->assertTrue($report->isValid());
            $this->assertSame(0, $report->timestampedCheckpoints);
            $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UntimestampedCheckpoints, ViolationKind::UnverifiedTimestamps], self::noticeKinds($report));
        }

        // the date of the latest token, whatever the order of the checkpoints; the timestamps of another table are not
        // checked
        $earlier = $second->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($second->hash()))));
        usleep(5_000);
        $unstamped = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now)->withId(1);
        $later = $unstamped->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($unstamped->hash()))));
        $ofAnotherTable = new Checkpoint('comment_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 9)->withTimestamp($first->timestamps[0]);
        $report = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$later, $earlier, $ofAnotherTable]);
        // copied from another table, and not linked to the checkpoint before it
        $this->assertSame([ViolationKind::BrokenCheckpointChain, ViolationKind::BrokenCheckpointChain], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getViolations()));
        $this->assertSame(2, $report->timestampedCheckpoints);
        $latest = TimestampVerifier::read($later->timestamps[0])?->genTime->format('Y-m-d H:i:s.u');
        $this->assertNotSame(TimestampVerifier::read($earlier->timestamps[0])?->genTime->format('Y-m-d H:i:s.u'), $latest);
        $this->assertSame($latest, $report->lastTimestamp?->format('Y-m-d H:i:s.u'));

        // another kind of proof: a notice
        $other = $second->withTimestamp(new Timestamp('opentimestamps', 'calendar', 'AAAA'));
        $report = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']))->verify(self::TABLE, $entries, [$first, $other]);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UnverifiedTimestamps], self::noticeKinds($report));
    }

    public function testACheckpointTimestampedLongAfterItsDateIsReported(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }

        $entries = self::chain(2);
        $verifier = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']));
        $now = new \DateTimeImmutable();
        $stamp = static fn (Checkpoint $checkpoint): Checkpoint => $checkpoint->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($checkpoint->hash()))));
        // a day after its date: not late yet (a seal schedule, an authority down for a while)
        $first = $stamp(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now->sub(new \DateInterval('PT23H50M')))->withId(1));
        $report = $verifier->verify(self::TABLE, $entries, [$first]);
        $this->assertNotContains(ViolationKind::LateTimestamps, self::noticeKinds($report));

        // two days after, before any checkpoint timestamped on time: an authority configured since (or a rewrite of
        // every checkpoint), told apart
        $afterwards = $stamp(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now->sub(new \DateInterval('P2D')))->withId(1));
        $report = $verifier->verify(self::TABLE, $entries, [$afterwards]);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::TimestampedAfterwards], self::noticeKinds($report));
        $this->assertSame(\sprintf('1 checkpoints written before the first one timestamped on time were timestamped more than a day after their date (the first, #1, on %s UTC): they are proven at the date of their timestamp only. Timestamps added to existing checkpoints give it (an authority configured since, or added once the certificate of another one expired), and so does a rewrite of every checkpoint from the first one (compare with the anchored copy).', $afterwards->createdAt->format('Y-m-d H:i:s')), $report->getNotices()[1]->message);

        // two days after, once a checkpoint was timestamped on time (signed again with its date, and timestamped anew,
        // or an authority that was down); dated before the one it follows too, as the token of the test is of now
        $late = $stamp(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), createdAt: $now->sub(new \DateInterval('P2D')))->withId(2));
        $report = $verifier->verify(self::TABLE, $entries, [$first, $late]);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::LateTimestamps, ViolationKind::MisdatedCheckpoints], self::noticeKinds($report));
        $this->assertSame(\sprintf('1 checkpoints were timestamped more than a day after their date (the first, #2, on %s UTC): they are proven at the date of their timestamp only. An authority that was down gives it; otherwise they were signed again (compare with the anchored copy).', $late->createdAt->format('Y-m-d H:i:s')), $report->getNotices()[1]->message);

        // an untimestamped checkpoint is not on time
        $unstamped = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now->sub(new \DateInterval('P3D')))->withId(1);
        $after = $stamp(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $unstamped->hash(), createdAt: $now->sub(new \DateInterval('P2D')))->withId(2));
        $this->assertContains(ViolationKind::TimestampedAfterwards, self::noticeKinds($verifier->verify(self::TABLE, $entries, [$unstamped, $after])));
    }

    public function testACheckpointDatedAfterItsTimestampOrBeforeTheCheckpointItFollowsIsReported(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }

        $entries = self::chain(2);
        $verifier = new ChainVerifier(timestampVerifier: new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']));
        $now = new \DateTimeImmutable();
        $stamp = static fn (Checkpoint $checkpoint): Checkpoint => $checkpoint->withTimestamp(new Timestamp(Timestamp::RFC3161, 'tsa', base64_encode(TestTsa::token($checkpoint->hash()))));
        $kinds = static fn (array $checkpoints): array => self::noticeKinds($verifier->verify(self::TABLE, $entries, $checkpoints));

        // within the skew of the clocks: dated a little after its timestamp, or a little before the one it follows
        $first = $stamp(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now->add(new \DateInterval('PT4M')))->withId(1));
        $second = $stamp(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), createdAt: $now->sub(new \DateInterval('PT1M')))->withId(2));
        $this->assertSame([ViolationKind::UnverifiedCheckpoints], $kinds([$first, $second]));

        // signed again with a later date (escaping the late timestamps), then timestamped anew
        $redated = $stamp(self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null, createdAt: $now->add(new \DateInterval('PT1H')))->withId(1));
        $report = $verifier->verify(self::TABLE, $entries, [$redated]);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::MisdatedCheckpoints], self::noticeKinds($report));
        $this->assertSame(\sprintf('1 checkpoints are dated after their timestamp, or before the checkpoint they follow (the first, #1, on %s UTC): a clock was wrong, or they were signed again with another date (compare with the anchored copy).', $redated->createdAt->format('Y-m-d H:i:s')), $report->getNotices()[1]->message);

        // dated before the checkpoint it follows, whatever the order in which they are given; untimestamped too
        $earlier = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), createdAt: $now->sub(new \DateInterval('PT10M')))->withId(2);
        $report = $verifier->verify(self::TABLE, $entries, [$earlier, $first]);
        $this->assertContains(ViolationKind::MisdatedCheckpoints, self::noticeKinds($report));
        $this->assertStringContainsString('(the first, #2, ', $report->getNotices()[array_search(ViolationKind::MisdatedCheckpoints, self::noticeKinds($report), true)]->message);

        // both: reported once
        $both = $stamp(self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $redated->hash(), createdAt: $now->add(new \DateInterval('PT50M')))->withId(2));
        $report = $verifier->verify(self::TABLE, $entries, [$redated, $both]);
        $this->assertStringStartsWith('2 checkpoints are dated', $report->getNotices()[1]->message);
    }

    public function testTheCheckpointsAfterTheFirstTimestampedOneAreExpectedToBeTimestamped(): void
    {
        $entries = self::chain(3);
        $first = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)->withId(1);
        $second = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash())->withId(2);
        $stamped = $second->withTimestamp(new Timestamp('opentimestamps', 'calendar', 'AAAA'));
        $third = new Checkpoint(self::TABLE, CheckpointKind::Seal, 3, $entries[2]['hash'], $stamped->hash(), new \DateTimeImmutable('2026-12-18 09:30:00', new \DateTimeZone('Europe/Paris')), id: 3);
        $ofAnotherTable = new Checkpoint('comment_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 9);

        // timestamped from the second one: the first is not expected to be
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $stamped, $ofAnotherTable]);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UnverifiedTimestamps], self::noticeKinds($report));

        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $stamped, $third]);
        $this->assertSame([], \array_map(static fn (Violation $violation): string => $violation->message, $report->getViolations()), 'A notice: the next seal timestamps it.');
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UntimestampedCheckpoints, ViolationKind::UnverifiedTimestamps], self::noticeKinds($report));
        $this->assertSame('1 checkpoints written after the first timestamped one have no timestamp (the first, #3, on 2026-12-18 08:30:00 UTC): an authority failed (the next seal timestamps them), or they were signed again.', $report->getNotices()[1]->message);
    }

    public function testAnUnreadableTimestampIsInvalid(): void
    {
        $entries = self::chain(1);
        $row = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)->withId(4)->toRow();
        $checkpoint = Checkpoint::fromRow(['id' => 4, 'timestamps' => '[{"type":"opentimestamps","authority":"calendar","token":"AAAA"},{"type":"rfc3161"}]'] + $row);

        foreach ([new ChainVerifier(), new ChainVerifier(timestampVerifier: new TimestampVerifier())] as $verifier) {
            $report = $verifier->verify(self::TABLE, $entries, [$checkpoint]);
            $this->assertSame([[ViolationKind::InvalidTimestamp, 4, 'A timestamp of checkpoint #4 cannot be read: the timestamps of the checkpoint were modified.']], \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->checkpointId, $violation->message], $report->getViolations()));
            $this->assertStringStartsWith('1 timestamps were not verified', $report->getNotices()[1]->message, 'The other timestamps are checked.');
        }
    }

    public function testTheAnchoredCopyIsComparedWithTheCheckpoints(): void
    {
        $entries = self::chain(3);
        $first = self::checkpoint(CheckpointKind::Seal, 1, $entries[0]['hash'], null)->withId(1);
        $second = self::checkpoint(CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash())->withId(2);
        $third = self::checkpoint(CheckpointKind::Seal, 3, $entries[2]['hash'], $second->hash())->withId(3);
        $ofAnotherTable = new Checkpoint('comment_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 9);

        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third], anchored: [$first, $ofAnotherTable, $second, $third]);
        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->anchoredCheckpoints);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints], self::noticeKinds($report));

        // the last checkpoint not published yet: a notice
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third], anchored: [$first, $second]);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UnanchoredCheckpoints], self::noticeKinds($report));

        // a checkpoint whose publication failed, before one that was published: a notice
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third], anchored: [$first, $third]);
        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->anchoredCheckpoints);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UnanchoredCheckpoints], self::noticeKinds($report));
        $this->assertStringStartsWith('1 checkpoints', $report->getNotices()[1]->message);

        // a checkpoint published twice is counted once
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third], anchored: [$first, $second, $second, $third]);
        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->anchoredCheckpoints);
        $this->assertSame([ViolationKind::UnverifiedCheckpoints], self::noticeKinds($report));

        // the last checkpoints deleted from the database, and the chain rewritten after the first: only the copy knows
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first], anchored: [$first, $second, $third]);
        $this->assertSame([[ViolationKind::AnchorMismatch, 2], [ViolationKind::AnchorMismatch, 3]], \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->checkpointId], $report->getViolations()));
        $this->assertSame(1, $report->anchoredCheckpoints);

        // a checkpoint rewritten in the database (signed again with the same key, say)
        $rewritten = new Checkpoint(self::TABLE, CheckpointKind::Seal, 2, $entries[1]['hash'], $first->hash(), new \DateTimeImmutable('2026-12-17 21:00:00'), ['rewritten' => true], id: 2);
        $this->assertFindings([[ViolationKind::AnchorMismatch, null]], new ChainVerifier()->verify(self::TABLE, $entries, [$first, $rewritten], anchored: [$first, $second]));

        // the signature differs, with the same key
        $signed = $second->withSignature('abcdef0123456789', 'c2lnbmF0dXJl');
        $this->assertFindings([[ViolationKind::AnchorMismatch, null]], new ChainVerifier()->verify(self::TABLE, $entries, [$first, $signed], anchored: [$first, $signed->withSignature('abcdef0123456789', 'b3RoZXI=')]));

        // a checkpoint of another table among those of the table is reported once, not as unanchored
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first, $second, $third, $ofAnotherTable], anchored: [$first, $second, $third]);
        // copied from another table, and not linked to the checkpoint before it
        $this->assertSame([ViolationKind::BrokenCheckpointChain, ViolationKind::BrokenCheckpointChain], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getViolations()));
        $this->assertSame([ViolationKind::UnverifiedCheckpoints], self::noticeKinds($report));

        // an empty copy: every checkpoint is unanchored
        $report = new ChainVerifier()->verify(self::TABLE, $entries, [$first], anchored: []);
        $this->assertTrue($report->isValid());
        $this->assertSame([ViolationKind::UnverifiedCheckpoints, ViolationKind::UnanchoredCheckpoints], self::noticeKinds($report));
    }

    public function testTheReportKeepsAThousandFindings(): void
    {
        $report = new IntegrityReport(self::TABLE);
        for ($i = 0; $i < IntegrityReport::MAX_FINDINGS + 5; ++$i) {
            $report->add(new Violation(ViolationKind::ModifiedEntry, 'x', $i));
            $report->add(new Violation(ViolationKind::EntriesBeforeActivation, 'x'));
        }

        $this->assertFalse($report->isValid());
        $this->assertSame(IntegrityReport::MAX_FINDINGS + 5, $report->violationCount());
        $this->assertCount(IntegrityReport::MAX_FINDINGS, $report->getViolations());
        $this->assertCount(IntegrityReport::MAX_FINDINGS, $report->getNotices());

        $array = $report->toArray();
        $this->assertFalse($array['valid']);
        $this->assertSame(['kind' => 'modified_entry', 'message' => 'x', 'entry_id' => 0, 'checkpoint_id' => null], $array['violations'][0]);
        $this->assertSame(self::TABLE, $array['table']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function chain(int $count, int $firstId = 1, string $previousHash = EntryHasher::GENESIS): array
    {
        $entries = [];
        for ($id = $firstId; $id < $firstId + $count; ++$id) {
            $entry = EntryHasherTest::row();
            $entry['id'] = $id;
            $entry['object_id'] = (string) $id;
            $entry['previous_hash'] = $previousHash;
            $entry['hash'] = $previousHash = EntryHasher::hash($entry, $previousHash);
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function checkpoint(CheckpointKind $kind, ?int $entryId, string $entryHash, ?string $previousHash, array $data = [], ?\DateTimeImmutable $createdAt = null): Checkpoint
    {
        return new Checkpoint(self::TABLE, $kind, $entryId, $entryHash, $previousHash, $createdAt ?? new \DateTimeImmutable('2026-12-17 21:00:00'), $data);
    }

    /**
     * @return list<ViolationKind>
     */
    private static function noticeKinds(IntegrityReport $report): array
    {
        return \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getNotices());
    }

    /**
     * @param list<array{ViolationKind, ?int}> $expected kind and entry id of each violation, in order
     */
    private function assertFindings(array $expected, IntegrityReport $report, string $message = ''): void
    {
        $this->assertFalse($report->isValid(), $message);
        $this->assertSame($expected, \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->entryId], $report->getViolations()), $message);
    }
}
