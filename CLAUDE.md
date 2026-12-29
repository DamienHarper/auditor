# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`auditor` is a provider-agnostic PHP library (namespace `DH\Auditor`) that provides the core infrastructure for audit logging. It defines the contracts (`ProviderInterface`, `AuditingServiceInterface`, `StorageServiceInterface`) and core models (`Entry`, `TransactionType`, `LifecycleEvent`) that concrete provider packages implement. Active development targets **5.x** (PHP ≥ 8.4, Symfony 7.4 or ≥ 8.1).

The Doctrine ORM provider lives in the separate [`damienharper/auditor-doctrine-provider`](https://github.com/DamienHarper/auditor-doctrine-provider) package.

## auditor family

| Package | Repository | Default branch | Role |
|---|---|---|---|
| `damienharper/auditor` | `DamienHarper/auditor` | `master` | Core: contracts, models, events |
| `damienharper/auditor-doctrine-provider` | `DamienHarper/auditor-doctrine-provider` | `main` | Doctrine ORM provider: change detection, storage, reader, schema |
| `damienharper/auditor-bundle` | `DamienHarper/auditor-bundle` | `master` | Symfony bundle: configuration, viewer, export |

- Dependency order: core → provider → bundle. Downstream packages require the upstream ones at `@dev`, so their CI runs against the upstream default branch.
- A change spanning several packages lands as one PR per repository, in that order; a downstream PR goes green once the upstream one is merged.
- Each repository has its own `CLAUDE.md`, `Makefile` (`wt-*` worktree targets, Docker matrix) and `composer agent-*` scripts.

## Commands

### Run tests locally
```bash
composer test                          # all tests, no coverage
composer test:coverage                 # with Xdebug coverage
composer testdox                       # testdox format
composer docs:reference                # rewrite the generated blocks of docs/ (attribute tables)
vendor/bin/phpunit --filter=AuditorTest # single test class
```

### Code quality
```bash
composer cs-fix      # fix style (php-cs-fixer)
composer cs-check    # dry-run style check
composer phpstan     # static analysis (level max)
composer qa          # rector + cs-fix + phpstan
```

### Agent commands (token-efficient, silent output)
When running as an AI agent, use these variants instead — they suppress progress bars and
verbose output while still surfacing errors:
```bash
composer agent-cs-fix      # php-cs-fixer --quiet
composer agent-phpstan     # phpstan --no-progress
composer agent-rector      # rector --no-progress-bar
composer agent-test        # phpunit --no-progress
composer agent-qa          # agent-rector + agent-cs-fix + agent-phpstan
```

### Tool dependency updates
```bash
composer update-tools  # updates php-cs-fixer, phpstan, rector independently
```

### Docker matrix (Makefile)
```bash
make tests php=8.5 sf=8.2               # PHPUnit in Docker (core tests use no database)
make tests args='--filter=EntryTest'
make qa                                 # rector + cs-fix + phpstan in Docker
make help                               # all targets and options
```

### Git worktrees (Makefile)
Parallel work happens in worktrees under `.claude/worktrees/<name>/` (git-ignored), each with its
own `vendor/` and `tools/`. The `wt-*` targets run the `composer agent-*` scripts with the host
PHP; `wt=<name>` can be omitted when `make` runs from inside the worktree.
```bash
make wt-create branch=feature/my-feature   # new branch from the freshly fetched origin/HEAD, then install
make wt-qa wt=feature-my-feature           # composer agent-qa
make wt-test wt=feature-my-feature args='--filter=EntryTest'
make wt-clean wt=feature-my-feature confirm=yes   # refused while the worktree has uncommitted changes
```
Other targets: `wt-init`, `wt-list`, `wt-exec args=<cmd>`, `wt-phpstan`. The Docker targets also
work from a worktree (`make -C .claude/worktrees/<name> tests`).

### GitHub Actions
In `.github/workflows/`, every action is pinned to a full commit SHA with its version in a comment (`@<sha> # v7.0.1`),
updated by Dependabot after a cooldown of 7 days (security fixes too: GitHub raises no alert for a SHA, update the pin by
hand when one is announced): never a tag nor a branch. The reusable workflow of auditor-docs is pinned the same way and
updated by hand.

## Architecture

### Core design

The library provides the event bus and contracts; providers implement the actual auditing and storage logic.

```
Auditor (src/Auditor.php)
  └─ registers ProviderInterface implementations
       └─ (e.g. DoctrineProvider from auditor-doctrine-provider)
```

`Auditor` wires a single `AuditEventSubscriber` (priority -1,000,000) onto Symfony's `EventDispatcherInterface` to catch `LifecycleEvent` and fan it out to registered providers.

### Key classes

| Class | Path | Purpose |
|---|---|---|
| `Auditor` | `src/Auditor.php` | Main entry point; manages providers |
| `ProviderInterface` | `src/Provider/ProviderInterface.php` | Contract all providers must implement |
| `AbstractProvider` | `src/Provider/AbstractProvider.php` | Base provider implementation |
| `Entry` | `src/Model/Entry.php` | Hydrated audit log row (read model) |
| `TransactionType` | `src/Model/TransactionType.php` | Backed string enum for operation types |
| `LifecycleEvent` | `src/Event/LifecycleEvent.php` | Event dispatched per audit entry |
| `AuditEventSubscriber` | `src/EventSubscriber/AuditEventSubscriber.php` | Fans `LifecycleEvent` out to providers |
| `AuditReaderInterface` / `EntryCriteria` / `EntryPage` | `src/Reader/` | Provider-agnostic read contract: entries by criteria (`FieldValue` / `ValueSide` for value search), cursor pages (implemented by the provider readers) |
| `AuditStatisticsInterface` / `EntryCount` | `src/Reader/` | Optional counts for the same criteria: entries and actions, per entity, actions by day |

### PHP Attributes for entity configuration

Their constructor `@param` descriptions and the docblock summaries of their public constants and methods feed the generated tables of `docs/api/index.md` (`tests/Docs/`, blocks between `<!-- reference:attribute FQCN -->` and `<!-- /reference -->`): run `composer docs:reference` after changing an attribute, `DocsReferenceTest` fails otherwise; the generator refuses an element without description.

Attributes live in `src/Attribute/`:
- `#[Auditable]` — marks an entity class as auditable
- `#[Ignore]` — marks a field to skip
- `#[Security]` — restricts who can view audit entries for an entity
- `#[DiffLabel]` — readable value of a field in the diffs
- `#[Mask]` — change of a field recorded without its values (`MaskStrategy::Hidden` = `"***"`, `MaskStrategy::KeyedHash` = keyed HMAC); providers mask through `Masking\Masker`
- `#[AuditRoot('path')]` — repeatable: the entries of the entity belong to the history of the entity at the end of the path (providers index them)

### Integrity (`src/Integrity/`)

`EntryHasher` hashes the canonical form of an audit row (columns of the schema v2 row, plus the `LEGACY_COLUMNS` that hold a value, which `Entry::fromArray()` reads; keys sorted, `created_at` without time zone conversion) linked to the previous hash (`GENESIS`: 64 zeros), SHA-256 hex. `ChainVerifier` walks a table's entries and checkpoints into an `IntegrityReport` (`Violation`s of a `ViolationKind`, notices for the entries written before the chain). `Checkpoint` (`CheckpointKind`: `seal`, `prune`, `redaction`) is signed by `CheckpointSigner` (Ed25519, ext-sodium; `KeyPair::generate()`, `keyId()`), checked against the verify keys (`SignatureStatus`); its `algorithm` (`CheckpointSigner::ALGORITHM`) is part of the signed payload and of the row, so that another signature (post-quantum, hybrid) can come without a new format: an unknown one is `UnsupportedAlgorithm`. `CheckpointCreatedEvent` is dispatched by the providers once a checkpoint is committed; a listener that fails becomes a `CheckpointDispatchException` (`src/Exception/`) holding the stored checkpoint. `#[Auditable(integrity:)]` opts an entity in or out. `Timestamp/`: `TimestampAuthorityInterface` (`Rfc3161TimestampAuthority` on PSR-18/PSR-17, with a nonce), `TimestampToken` (minimal DER reader), `TimestampVerifier` (CMS signature, chain to the trusted certificates, time-stamping usage, imprint); tokens cover `Checkpoint::hash()` and live in the `timestamps` list of the checkpoint, outside its signed payload. `Anchor/`: `CheckpointPublisherInterface`, `NdjsonCheckpointLog` (append-only file, compared by `ChainVerifier`: `AnchorMismatch`, notice `UnanchoredCheckpoints`). `ChainVerifiedEvent` is dispatched by the integrations after a scheduled verification. The chaining itself (head lock, columns, tables) and the adoption of existing entries live in the providers. See `docs/concepts/integrity.md`, `docs/guides/integrity-in-production.md`, `docs/guides/integrity-faq.md` and `docs/compliance.md` (keep them in step).

### Histories (`src/History/`)

`HistoryGrouper` groups entries into `HistoryItem`s (one per transaction, or a custom key), `ChangeExtractor` turns entries into `Change`s (`ChangeKind`), `BlameOrigin` tells a web request from a command, a worker, an AI agent (`BlameContext::agent()`, `HistoryItem::$agent`) or the system. A new case of `BlameOrigin` (or a change of `fromEntry()`) needs a condition in the `BlameOriginFilter` of both providers and texts in both viewers. `BlameContextStack` keeps the contexts of each fiber apart. `Entry::$entity`, `Entry::$rootPath` and `Entry::getSortKey()` support readers that merge several audit tables. See `docs/history.md`.

### Reverts (`src/Revert/`)

`RevertPlanner` turns the entries of transactions into a `RevertPlan` (`RevertOperation`s, `Obstacle`s, notices): it walks the entries of each object backward from its current state, read through `RevertStoreInterface`, and compares the result with that state. A field unreadable for a class comes from `RevertStoreInterface::field()`, for one object (`ignored_columns_resolver`) from `ObjectState::$unreadable`. `ConflictStrategy::Skip` turns the obstacles of the planner into notices, `Overwrite` lifts the conflicts only (not `Replaced`: another object has the identifier of the one created); the obstacles a provider adds while it prepares the writes (`RevertPlan::with()`: `MissingValue`, `Referenced`, `Rejected`, and `Altered`: an entry of a chained table that no longer gives its hash, `EntryHasher::isAltered()`, read by the revert) always prevent the revert. `RevertPlan::fingerprint()` given to `revert()` writes the plan that was shown, or nothing. `OperationSorter` gives the providers the order of the deletions and of the creations, and the updates that empty or fill the nullable references of objects that refer to each other (or of a soft deleted one to a deleted one). `ReverterInterface` is implemented by the providers, which write the plan through the ORM in a `BlameContext::revert()` context, which keeps the type of the enclosing context as `data.origin` (plus the name and run of an agent), read by `BlameOrigin::fromEntry()`. `ValueComparator` compares the value of an entry (as the application gave it) with the one of the database: `Field::$scale` for the decimals it rounds, strict types inside a JSON document. `Obstacle::$object` is null when nothing tells which object was refused. `PlanDescriber` renders a plan for the commands; the messages of the obstacles are in English, the viewers translate by `ObstacleKind` (a new case needs texts in both viewers). See `docs/concepts/revert.md`.

### Provider contracts

`src/Provider/Service/` defines the service interfaces. Both are empty marker interfaces extending `ServiceInterface` (`getName()` only; `AbstractService` implements it):
- `AuditingServiceInterface` — marks a service a provider registers to detect changes (`registerAuditingService()`); the detection logic and the dispatch of `LifecycleEvent`s live in the provider
- `StorageServiceInterface` — marks a service a provider registers to store entries (`registerStorageService()`); persistence goes through `ProviderInterface::persist()`

## Testing conventions

### Test structure
- Tests mirror `src/` structure under `tests/`
- Core tests cover `Auditor`, `Configuration`, `LifecycleEvent`, `Entry`, `TransactionType`, and the event subscriber

### `Entry` model gotchas
- `$entry->type` is a plain `string` (`'insert'`, `'update'`, etc.)
- `$entry->schemaVersion` is `2` for entries written in the current format, `1` for legacy rows
- `$entry->extraData` is a virtual property that returns `?array` (already `json_decode`'d) — do not call `json_decode()` on it
- `$entry->objectId`, `$entry->transactionId` (a ULID in schema v2), `$entry->userId` are virtual properties backed by snake_case private fields
- `$entry->blame` is the decoded `blame` JSON column (`username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator` `{id, username, fqdn}` when the user was impersonated and `via` in a blame context); `$entry->username`, `$entry->userFqdn`, `$entry->userFirewall`, `$entry->ip` and `$entry->impersonator` are shortcuts to it
- There is no `transactionHash` any more: a legacy `transaction_hash` column is read into `transactionId` by `Entry::fromArray()`
- `getDiffs()` returns the `changes` of a v2 diff (`field => ['old' => …, 'new' => …]`), or the whole diff of an association/dissociation (no `changes` key); legacy entries return the raw diff. `getDiffSource()` / `getDiffTarget()` read the `source` / `target` blocks; `isDeepDiff()` and `isDiffLeaf()` tell JSON deep diffs from field diffs

### `LifecycleEvent` payload keys (schema v2)
- Core keys, required by `AuditEvent` (an `InvalidArgumentException` otherwise): `type` (string operation), `object_id`, `discriminator`, `schema_version` (`2`), `transaction_id` (ULID), `diffs` (JSON string), `extra_data`, `blame_id`, `blame` (JSON string: `username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator` when the user is impersonated and `via` when a blame context is set), `created_at` (`Y-m-d H:i:s.u` string). `normalizePayload()` defaults `extra_data` and `blame` to `null` and `schema_version` to `2` when missing; the other keys must be given.
- Keys added by the Doctrine provider (`TransactionProcessor`), not checked by the core: `entity` (FQCN), `table` (audit table name), and `roots` when the entity declares `#[AuditRoot]`. `DoctrineProvider::persist()` strips them before writing the row.
- No `action` key at the `LifecycleEvent` level — use `$payload['type']`.
- The v1 keys `transaction_hash`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall` and `ip` are gone: the blame context lives in `blame`.
- `diffs` envelope: `source` (summary of the audited entity) and `changes`, plus `deep_diffs` (fields whose changeset is a JSON deep diff) when relevant; association/dissociation diffs carry `source`, `target`, `is_owning_side` and `join_table` instead of `changes`.

## Tooling details

- **php-cs-fixer**, **phpstan**, and **rector** each have their own isolated Composer project under `tools/`. Never run them directly via `vendor/bin/` — use the `tools/` paths or the `composer` scripts.
- PHPStan runs at level max; new code must type-hint everything. Current suppressions for PHPStan 2.x stricter checks are tracked in `phpstan.neon`.
- The `rector.php` config controls automated refactoring rules.
