---
description: "Tamper-evident audit tables: each entry carries the hash of its content and of the entry before it, signed Ed25519 checkpoints, RFC 3161 timestamps, an anchored copy, audit:verify, what is and is not detected, and the canonical form for third-party verification."
---

# Integrity

An audit table is only evidence if nobody can quietly change it. With integrity enabled on an entity, every audit
entry carries the hash of its content **and** of the entry written before it in the same table: modifying, deleting,
inserting or reordering an entry breaks the chain, and `audit:verify` reports it. Signed checkpoints anchor the chain,
so that rewriting it entirely is detected too; timestamps of an outside authority and a copy of the checkpoints kept
outside the database protect the checkpoints themselves.

Each layer is optional and can be added later, without changing what was written before:

| Layer | Protects against | Needs |
|---|---|---|
| Hash chain | A change made by hand, without recomputing the hashes | Nothing (on by entity) |
| Signed checkpoints | A chain rewritten with its hashes, before the last seal | A signing key, a schedule |
| [Timestamps](#-timestamps) | A checkpoint forged with the signing key, or dated falsely | A timestamp authority (RFC 3161) |
| [Anchored copy](#-anchored-copy) | The last checkpoints deleted, and the entries after them rewritten | A storage outside the database |
| [Scheduled verification](#-scheduled-verification) | A change nobody looks for | A schedule, an alert |

Integrity is off by default, entity by entity. It is provided by the Doctrine and Eloquent providers, configured
through auditor-bundle and auditor-laravel; this page describes what is common to all of them. To roll it out, follow
[Integrity in production](../guides/integrity-in-production.md); short answers are in the
[Integrity FAQ](../guides/integrity-faq.md).

The chain is kept per audit table: entities that share one (single table inheritance, two classes of the same table)
must have the same setting, and the providers refuse a configuration where they differ. Keep a chained table chained:
the entries written while integrity is off carry no hash, and once it is on again `audit:verify` reports each of them
as an unchained entry, since nothing protects them.

## 🎯 When to use it

Integrity answers one question: *can you show that nobody changed the history after it was written?* It is worth its
cost on the tables whose history is **evidence**, the ones an auditor, a regulator, a court or an incident review
may ask you to prove:

- money: payments, invoices, refunds, balances, prices;
- access: users, roles, permissions, API keys, who granted what;
- consent and legal records: terms accepted, contracts, approvals, signatures;
- sensitive records: medical, HR, the configuration of a regulated system.

It is the requirement of most logging texts (PCI DSS 10.3, ISO 27001 A.5.28, NIST AU-9, DORA, the CNIL logging
recommendation; see [Compliance](../compliance.md)). The threat is someone who can write to the database (an
administrator, a compromised application account, a manual fix gone wrong) changing an entry afterwards: integrity
does not prevent it, it makes it detectable, and the database permissions remain the first barrier.

It is less useful on high-volume tables whose history is not evidence (sessions, counters, technical logs, an
activity feed for the users), and it has a cost:

- one lock and two statements per database transaction that writes chained entries (three on SQLite), whatever the
  number of entries: about 0.5 to 0.8 ms per transaction on a database server, 0.05 to 0.1 ms on SQLite;
- 10 to 50 µs per entry (the hash and two more columns);
- the transactions that write to the same chained table write their entries one after the other, between the lock of
  its head and the commit.

The providers document their measurements (Doctrine: *Performance*, Eloquent: *Integrity*, *Cost*). Enable it entity
by entity (`#[Auditable(integrity: true)]`) rather than for everything.

Integrity needs MySQL, MariaDB, PostgreSQL or SQLite, the `READ COMMITTED` isolation level on PostgreSQL and on
MariaDB 11.6 and later, and `ext-sodium` for the checkpoints.

### Integrity and a dedicated storage

The providers can store the audit tables in another database than the audited data (a storage mapper). That
answers other needs: separating who can read or write the audit from who administers the application database,
moving the audit writes off the main database, giving the audit its own backups and retention. The CNIL logging
recommendation asks for it, for instance.

A chained audit table cannot be stored elsewhere: its chain is written in the transaction of the change, with the
lock of its head, and a second database would commit the data and the chain separately. The providers refuse it.
When you need both on the same entity:

- keep its audit table in the application database, and give it its own permissions (a schema or a database user
  for the audit; the application role needs `INSERT` and `SELECT` on the audit tables, `DELETE` only for the
  retention, no `UPDATE`, which only the heads of the chains need);
- send the checkpoints outside the database (`CheckpointCreatedEvent`, below): the evidence then no longer depends on
  the database alone, which is what a separate storage was for.

The entities that are not chained can still be stored in a dedicated database.

Several storages are fine as long as each chained table stays on the connection of the entities it audits: an
application with two databases, each audited in itself, chains the audit tables of each one there, with its own chain
heads and checkpoints, and the integrity commands verify and seal each table on its connection. Two storages cannot
have a chained audit table of the same name, though: the integrity commands, the checkpoints and their anchored copy
name a chained table by its name alone, so the providers refuse it: the schema update fails, and so does each
integrity command (verify, seal, adoption, retention) that reaches such a table; the other tables are still served.
Rename the table of one of the two entities before turning integrity on (the refusal comes before anything is
chained). Two connections count as two storages, even to one database: entities sharing a chained audit table share
one connection.

## 🔗 How it works

```text
 entry 1                entry 2                entry 3
 previous: 000…000      previous: h1           previous: h2
 hash: h1 ───────────▶  hash: h2 ───────────▶  hash: h3 ◀── chain head (h3)
                                     ▲
                       checkpoint: "entry 2 had hash h2", signed with Ed25519
```

- **At write time**, in the database transaction of the change, the provider locks the chain head of the audit table,
  hashes each new entry with the hash before it, and moves the head. Entries are only ever inserted: the database role
  of the application needs no `UPDATE` on the audit tables.
- **A checkpoint** (`audit:checkpoint`, scheduled) records the current end of each chain and is signed with an Ed25519
  key. Each checkpoint also carries the hash of the previous checkpoint of its table.
- **`audit:verify`** reads every entry in id order, recomputes the hashes, follows the links, compares the end of the
  chain with its head and with the checkpoints, and checks the signatures with the public keys only. It exits with a
  non-zero code when it finds a violation, so that it can run on a schedule and raise an alert.

## 🛡️ What is detected, and what is not

| Tampering | Detected? |
|---|---|
| An entry modified, deleted or inserted by hand, without recomputing the hashes | Yes, from the moment it is written |
| The same, with the hashes recomputed, before the last signed checkpoint | Yes, as long as the signing key is not on the compromised machine |
| The same, after the last signed checkpoint | No: the exposure window is the checkpoint frequency |
| The last checkpoints deleted, then the entries after the last one left rewritten | Only with an [anchored copy](#-anchored-copy) |
| Compromise of the machine that holds the signing key | Only for what was [timestamped](#-timestamps) or [anchored](#-anchored-copy) before |
| A change that was never audited (raw SQL, auditing disabled) | No: integrity does not prove completeness |

A hash chain without a secret only protects what a signed checkpoint, or a copy kept elsewhere, anchors. Schedule the
checkpoints often (every 5 minutes is a good default), keep the signing key out of the database, and publish the
checkpoints outside it if the threat includes the application servers: providers dispatch a
`DH\Auditor\Event\CheckpointCreatedEvent` after storing each checkpoint, which the [anchored copy](#-anchored-copy)
uses, as can any listener. It cannot be stopped (it has no `stopPropagation()`): every listener hears it, so that
one of the application cannot keep a checkpoint from a copy, nor hide that a copy failed; `ChainVerifiedEvent` neither.
The event is dispatched once the checkpoint is committed: when a listener fails, the provider throws a `DH\Auditor\Exception\CheckpointDispatchException`, which holds
the stored checkpoint (`$checkpoint`) and the listener's exception (`getPrevious()`), so that the checkpoint can be
published again. A prune deletes its entries all the same: its statements are in `$statements`.

## 🔑 Keys

```bash
bin/console audit:integrity:keygen     # Symfony
php artisan audit:integrity:keygen     # Laravel
```

The command prints a new Ed25519 key pair, base64 encoded, and stores nothing:

- the **signing key** (secret) goes into the environment of the machine that writes the checkpoints;
- the **verify keys** (public) can be given to anyone who has to check the audit tables. Keep the public keys of
  former signing keys in the verify keys: checkpoints they signed stay valid after a rotation.

Signing and verifying need `ext-sodium`, bundled with PHP but not always enabled. The chain itself needs no key and no
extension.

Ed25519, like every signature based on elliptic curves or RSA, would be broken by a large quantum computer (Shor's
algorithm): its owner could forge checkpoints, old ones included. None exists today. SHA-256, which builds the chain,
is not threatened in practice. Copies of the checkpoints kept outside the database (a write-once storage, a
timestamping authority) keep their value: forging a checkpoint would also mean rewriting them.

The algorithm is stored with each checkpoint and covered by its signature, so that a post-quantum or hybrid signature
(Ed25519 with ML-DSA, as the French ANSSI recommends) can be added later without changing the format. A checkpoint
signed with an algorithm the installed version does not know is reported as `unsupported_algorithm`: it was written by
a newer version, or tampered with, and the verification fails until a version that knows it reads it.

## 🧹 Retention and erasure

- **Retention**: on a chained table, the pruning removes only the **start** of the chain (the entries before the
  oldest entry the policy keeps), then writes a signed `prune` checkpoint that becomes the new start. It may keep a few
  more entries than the policy asks (an old entry written by a long transaction after newer ones, for instance); the
  command says so.
- **Erasure**: an entry rewritten to erase personal data no longer gives its hash. A signed `redaction` checkpoint
  states the hash of its new content, and `audit:verify` accepts it; the chain is not recomputed. See
  [Compliance](../compliance.md) for the GDPR side.
- **Entries written before integrity was enabled** are not part of the chain. `audit:verify` counts them as a notice,
  unless a checkpoint names an entry at or before them: their hashes were then removed, and each is reported. They can
  be [adopted](#-adopting-existing-entries).

## ⏰ Timestamps

A signed checkpoint proves what the holder of the signing key stated, at the date of the application clock. A
timestamp authority (TSA) outside the application can prove that the checkpoint existed at a date, the date of the
timestamp: neither a stolen key nor a wrong clock can backdate a timestamp. A checkpoint signed again with a stolen key
either loses its timestamps (`untimestamped_checkpoints`, once a later checkpoint is timestamped) or gets new ones,
dated from the rewrite: with its date kept, it is timestamped more than a day after it (`late_timestamps`, once a
checkpoint before it was timestamped on time); dated again, it is dated after its timestamp or before the checkpoint it
follows (`misdated_checkpoints`, beyond five minutes of clock skew), unless every later checkpoint is dated again too.
They are notices, because an authority that was down, or a wrong clock, gives them too: alert on them, and compare
with the
[anchored copy](#-anchored-copy), which is what proves a rewrite by someone holding the key and the database (removing
every timestamp of a table leaves no trace in the table itself). The providers ask each configured authority for an RFC 3161 timestamp token of each checkpoint,
right after sealing (`audit:checkpoint`):

- the token covers the SHA-256 of the signed payload of the checkpoint (`Checkpoint::hash()`), with a nonce; an answer
  for another request, under another policy than the one asked for, or whose signature is broken, is refused (the next
  run asks again);
- it is stored in the `timestamps` column of the checkpoint, a JSON list of `{type, authority, token}`, **outside**
  the signed payload: a checkpoint can be timestamped later, by several authorities, without being signed again;
- the authorities are called outside any database transaction; one that fails is reported and called again by the
  next run, for every checkpoint it has not timestamped yet (the `prune` checkpoints of the retention included);
- only the checkpoints that verify are timestamped: each must follow the checkpoint before it and, when verify keys
  are set, carry a valid signature (`ChainVerifier::timestampable()`). The others are reported (run `audit:verify`): a
  timestamp would date a checkpoint modified since it was written. A timestamp is stored only while the checkpoint is
  the one that was timestamped;
- `audit:verify` checks each token: its CMS signature, the certificate chain up to the trusted root certificates (built
  with the certificates the token carries, then the untrusted certificates configured: intermediate certificates, or
  the certificate of an authority that does not send it), the certificate that signed the token against the one its
  signed `signingCertificate` attribute names (RFC 3161 § 2.4.1: another certificate of the same key cannot stand
  for it), the time-stamping usage of that certificate (an extended key usage marked critical, time stamping its only
  usage: RFC 3161 § 2.3) and the message imprint. It counts the timestamped checkpoints and gives the date of the latest. A token that does not match is
  `invalid_timestamp`; one whose chain cannot be verified (or whose certificate cannot be found) is
  `untrusted_timestamp`, unless another timestamp of the checkpoint is valid: then it is the `superseded_timestamps`
  notice; without trusted certificates, the tokens are reported as `unverified_timestamps`, a notice (without
  `ext-openssl` too, unless trusted certificates are configured: the providers then refuse to verify). A `timestamps` column that cannot be read is `invalid_timestamp` too (the other checkpoints are verified);
- once a checkpoint of a table is timestamped, the next ones are expected to be: those without timestamp are the
  `untimestamped_checkpoints` notice, with the first of them. An authority that failed gives it until the next run;
  checkpoints signed again with a stolen key give it for good: alert on it when it outlasts your seal schedule;
- a checkpoint timestamped more than a day after its date is proven at the date of its timestamp only: after the first
  checkpoint of the table timestamped on time, it is the `late_timestamps` notice (an authority that was down, or a
  checkpoint signed again and timestamped anew); before it, the `timestamped_afterwards` notice, which an authority
  configured on a table already sealed gives for good, and so does one added once the certificate of another has
  expired. A rewrite of every checkpoint from the first one gives it too: once the authorities are in place, record
  its count (the anchored copy tells the two apart).

Any RFC 3161 authority works: a free one (FreeTSA, the authorities of some certificate vendors) for a proof against
the application itself, a **qualified** one (eIDAS, listed on the EU Trust List) when the date must have a legal
presumption of accuracy. The certificate chain is checked at the date of the verification (OpenSSL, through PHP,
checks a chain at the current date only, and a validation written by hand at the date of the token would be weaker):
once the certificate of an authority has expired, its old tokens are no longer trusted. Timestamping with a second
authority, whose certificate expires later, keeps the checkpoints provable: the tokens of the first are then the
`superseded_timestamps` notice, not a violation. An authority added later timestamps, at the next run, the checkpoints
sealed before it: add one before the certificate of the current one expires. Another kind of proof (a blockchain anchor, an
OpenTimestamps proof) is a `TimestampAuthorityInterface` with another `type`: verification reports it as unverified
until a version knows how to check it.

```php
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;

// any PSR-18 client and PSR-17 factories (Symfony HttpClient, Guzzle, Nyholm)
$authority = new Rfc3161TimestampAuthority('https://freetsa.org/tsr', $client, $requestFactory, $streamFactory);
```

The credentials of a URL (`https://user:password@…`, a query string holding a key) are left out of the name stored
with each timestamp and of the error messages, which end up in the logs: a query string is named by a digest of it (two
accounts of one authority are two authorities), a URL that cannot be read by a digest of the whole. Give a `name` to
keep a readable one.

## 📌 Anchored copy

Everything else lives in the database: someone who can write to it can delete the last checkpoints, then rewrite the
entries they sealed (with the signing key, rewrite everything). A copy of the checkpoints kept outside the database,
where that person cannot write, finds it. `DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog` appends each checkpoint,
once committed, to a file (one JSON object per line, under an exclusive lock, never rewritten): put it on a write-once
storage (a WORM volume, an S3 bucket with Object Lock), or commit it to a Git repository. Any other store implements
`CheckpointPublisherInterface`. Create the file once, empty, when you set the copy up (`touch`): a checkpoint is never
appended to a file that does not exist, so that a copy that was deleted fails the next publication, instead of
being started again.

`audit:verify --anchor=<file>` compares the checkpoints of the database with the copy: each checkpoint of the copy
must be in the database, unchanged (`anchor_mismatch` otherwise); the checkpoints of the database missing from the
copy are reported as `unanchored_checkpoints`, a notice (not published yet, or the publisher failed). A write to the
file that fails (a full disk) fails the publication, and the part written is taken back where the storage allows it;
a line left half written (on an append-only storage) makes the copy unreadable: keep the file as evidence and publish
to a new one.

A checkpoint whose publication failed is appended to the file by the next scheduled seal of auditor-bundle and
auditor-laravel (`NdjsonCheckpointLog::publishMissing()`, which reads the whole file at its first call and only the
lines appended since at the next ones, so that a run reads it once for every table), never to a file that does not
exist: a copy that was
deleted is not written again from the database, whose checkpoints may have been deleted too (the checkpoints of
tables sealed before the copy was set up are appended by the next seal, once the file is created). A
verification against a copy that does not exist yet passes for the tables without checkpoint, and reports
`anchor_unavailable` for the others; one against a copy that cannot be read still verifies the tables, without the
copy, and reports `anchor_unavailable` for each of them. Both fail the verification.

## 📥 Adopting existing entries

An application that turns integrity on keeps the entries it wrote before, out of the chain. `audit:integrity:adopt`
chains them, in id order, then links the entries chained since the activation after them, so that the table is one
chain from its first entry:

- it **freezes** those entries as they are when it runs: it proves that they did not change afterwards, not that they
  were not changed before;
- it is refused once the table has a checkpoint: the hashes it changes would no longer match;
- the entries chained since the activation are checked first: a broken chain is refused, not laundered;
- the adoption is recorded with the head of the table (the last old entry) before anything is chained: until it is
  finished, no checkpoint can be written, and a verification checks the old entries chained so far as a chain from the
  genesis, counts the others as written before the activation (all those from the first one it reads unchained: the
  adoption may chain more while they are read), and the chain since the activation as starting again from the genesis,
  with the `adoption_in_progress` notice. A verification during which an adoption starts, finishes or is abandoned is
  run again by the providers, from the start. A table with checkpoints has no adoption in progress: its
  chain is verified as a whole;
- the old entries are chained by batches, one transaction each, while the application keeps writing; an interrupted
  run goes on where it stopped, once it has checked the old entries chained so far. The entries chained since the activation are then checked again and linked with the
  head of the table locked, and the adoption is cleared. An adoption that cannot finish is abandoned: the old entries
  it chained are unchained again;
- entries in a legacy format that a provider would still convert are refused: convert them first.

Run it right after enabling integrity, then seal (`--seal`, or the next scheduled `audit:checkpoint`). Until the first
checkpoint, the chain does not resist someone who can write the database: its hashes have no key, so the entries,
adopted or not, can be rewritten with their hashes recomputed, and an adoption in progress cannot be sealed. The
first seal is what fixes them.

## 🩺 Scheduled verification

A chain nobody verifies proves nothing until someone looks. auditor-bundle (`integrity.verify.schedule`) and
auditor-laravel (`integrity.verify.schedule`) run the verification on a schedule, against the anchored copy when there
is one, and dispatch a `DH\Auditor\Event\ChainVerifiedEvent` with the report of each table: listen to it to alert (a
message, a ticket, a page). A table that cannot be verified (a read failed) gets a report holding an `unverifiable`
violation, so that the same listener alerts on it, and does not stop the others. A violation is never repaired automatically: see
[What to do with a violation](../guides/integrity-faq.md#what-should-i-do-when-auditverify-reports-a-violation).

## 🗂️ Verification records

Each verification run by `audit:verify` or on a schedule is stored as a `DH\Auditor\Integrity\VerificationRecord`, one
row per table in the `{prefix}audit_verification` table of its storage: when it ran, whether it was valid, the number of
violations and notices of each kind, the last entry verified, whether it started from the last seal and compared an
anchored copy (`--no-record` runs a verification without storing it). The rows are the history of the checks, which
security guides ask to keep: the ANSSI logging guide (R12) asks for a regular control of the logs.

A viewer or an agent reads the state of a table from them, without verifying it again (a verification reads the whole
table): see [Integrity status](../querying/index.md#integrity-status-integritystatusreaderinterface). A record follows the
verification, it proves nothing by itself:

- it is **signed** with the signing key when the verification runs where the key is, so that writing to the database
  cannot forge a valid result; a reader that holds a key (the signing key, or verify keys) reads the signed records
  only, and reports a record whose signature is invalid, or made with a key it does not know, as `untrusted`: run the
  verifications where the signing key is: a host with verify keys only cannot record them;
- it is **not chained**: deleting the most recent records (a failed result) brings back an older one, which nothing shows
  but its date. Alert on `ChainVerifiedEvent` rather than on the records, and keep the date of the last verification in
  sight;
- it names its **table, not its database**: a signed record copied from another database signed with the same key
  (a copy of production, another tenant) passes there. Give each database its own signing key;
- it is dated when its verification **started**, and the last record is the latest by that date (runs started in the
  same second: a failure wins, as their order is not known; a record dated more than five minutes in the future, by a
  host whose clock is ahead, is not read): a long run that read the table before a change does not hide a later run
  that found it. A verification from the last seal, which does not read the entries the seal covers, does not
  clear a failure: after a verification that found the table broken (even one of the whole table that was still
  running when it began), the state stays *failed* until a verification of the whole table passes. A record that
  cannot be read is skipped;
- the proof is a new verification, with the verify keys and the anchored copy.

An entry is shown as **sealed** when its id is between the first entry of the chain (as the last verification of the
whole table saw it) and the entry of the last seal: a change of it breaks the signed hash of that seal. Nothing is
shown as sealed unless the last record is trusted and found the table intact (after a violation, the entry may be the
one changed), nor while an adoption is unfinished. A verification from the last seal does not see the start of the
chain: its record keeps the one of the last record (when that record verifies and found the table intact; a run that
could not read the table is passed over); after a failed verification, or one made during an adoption, which moves the
start, it keeps none: nothing is shown as sealed until the next verification of the whole table passes. So the sealed
marks need a verification of the whole table recorded once, and again after a failure; the entries an adoption chains
before the start a record knew are shown as sealed once a verification of the whole table ran after the adoption. A seal covers the entries as they were when it was made: one
changed before (its chain rewritten too) and not verified since is sealed in its changed form, which only a
verification of the whole table, or a previous seal, shows. The last seal is told *timestamped* when it carries a
timestamp token, which the status does not check (`audit:verify` does).

## 📐 Canonical form

The hashes are computed from the values a database returns, not from the text written: MySQL and MariaDB reorder the
keys of JSON columns, PostgreSQL rewrites them, SQLite and MariaDB keep the escapes of `json_encode()`, PostgreSQL drops
the trailing zeros of the microseconds. The canonical form absorbs all of these, so that anyone can recompute a hash
from a row, in any language. Version `1`:

1. Take the columns `schema_version`, `type`, `object_id`, `discriminator`, `transaction_id`, `diffs`, `extra_data`,
   `blame_id`, `blame`, `created_at` (a missing column is `null`), plus `"v": 1`. The columns of the schema v1
   (`transaction_hash`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall`, `ip`), which `Entry::fromArray()`
   reads whenever a row has them, are added as strings when they hold a value, and left out otherwise: an entry of the
   schema v2 leaves them out, and a column of them added to a table later cannot give an entry an author, an IP or a
   transaction unnoticed.
2. `schema_version` is an integer; `type`, `object_id`, `discriminator`, `transaction_id` and `blame_id` are strings.
3. `diffs`, `extra_data` and `blame` are decoded from JSON; the keys of every object are sorted (byte order), at every
   level; lists keep their order. An object stays an object, even empty (`{}` is not `[]`) or with keys `"0"`, `"1"`…
   (except in a value holding a key that starts with a NUL byte, read as PHP arrays: its objects are still sorted
   by key, but `{}` and an object of keys `"0"`, `"1"`… there become lists); an integer beyond 64 bits is a float,
   as JSON columns store it.
4. `created_at` is written `Y-m-d H:i:s.u` (six digits of microseconds), without time zone conversion: a value with an
   offset is refused (the column must not hold a time zone). `T` may separate the date and the time, and digits beyond
   the microsecond must be zeros.
5. Encode the whole as a JSON object, keys sorted, without escaping slashes, non-ASCII characters nor U+2028 / U+2029
   (other control characters are escaped as JSON requires: `\n`, `\u0001`), floats in their shortest form that reads
   back the same and keeping their fractional part (`1.0`, `0.1`).
6. `hash = sha256_hex(previous_hash + "\n" + canonical_form)`, where `previous_hash` is the hash of the previous entry
   of the table, or 64 zeros for the first one.

`DH\Auditor\Integrity\EntryHasher` implements it; its tests hold reference vectors.

A checkpoint is signed over the same kind of canonical JSON: `v`, `table`, `kind` (`seal`, `prune`, `redaction`),
`entry_id`, `entry_hash`, `previous_hash` (the SHA-256 of the previous checkpoint payload of the table), `data`,
`created_at` (`Y-m-d H:i:s`), `key_id` (the first 16 hexadecimal characters of the SHA-256 of the raw public key) and
`algorithm` (`ed25519`). The signature is an Ed25519 detached signature of that payload, base64 encoded. The
timestamps are not part of the payload: an RFC 3161 token covers `sha256_hex(payload)`.

A verification record is signed the same way, over `v`, `record` (`verification`, so that the signature of a checkpoint
cannot be taken for one of a record), `table`, `verified_at` (`Y-m-d H:i:s`), `valid`, `violation_count`,
`last_entry_id`, `last_hash`, `data` (`entries`, `violations` and `notices` by kind, `from_last_seal`, `anchored`,
`first_entry_id`), `key_id` and `algorithm`.

## 🧩 API

| Class | Role |
|---|---|
| `DH\Auditor\Integrity\EntryHasher` | Canonical form and hash of an entry |
| `DH\Auditor\Integrity\Checkpoint`, `CheckpointKind` | A checkpoint, its payload, its hash, its row |
| `DH\Auditor\Integrity\KeyPair`, `CheckpointSigner`, `SignatureStatus` | Ed25519 keys, signing and verification |
| `DH\Auditor\Integrity\ChainVerifier`, `IntegrityReport`, `Violation`, `ViolationKind` | Verification of a table, whatever the provider |
| `DH\Auditor\Integrity\VerificationRecord` | The stored result of a verification, its payload, its row |
| `DH\Auditor\Integrity\IntegrityStatus`, `IntegrityState` | What a reader tells of a table without verifying it |
| `DH\Auditor\Reader\IntegrityStatusReaderInterface` | The integrity status of the readable entities, implemented by the provider readers |
| `DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface`, `Rfc3161TimestampAuthority`, `Timestamp`, `TimestampToken`, `TimestampVerifier`, `TimestampStatus` | Timestamps of the checkpoints |
| `DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface`, `NdjsonCheckpointLog` | A copy of the checkpoints outside the database |
| `DH\Auditor\Event\CheckpointCreatedEvent` | Dispatched after a checkpoint is stored |
| `DH\Auditor\Event\ChainVerifiedEvent` | Dispatched by the integrations after a scheduled verification, with its record when it was stored |
| `DH\Auditor\Exception\TimestampException` | An authority could not timestamp a checkpoint |
| `DH\Auditor\Exception\CheckpointDispatchException` | A listener of `CheckpointCreatedEvent` failed; the checkpoint is stored |

`#[Auditable(integrity: true)]` enables integrity on an entity; `null` (the default) leaves the choice to the
`integrity` option of the provider.
