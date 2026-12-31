# AGENTS.md — yii3-filestorage-db

Guidance for AI agents working on this package. Read before changing code.

## What this is

The metadata backend for `rasuvaeff/yii3-filestorage`: file records in a
database table, optional tenant scoping, and the transactional blob ledger that
makes deduplicated bytes safe to delete. Namespace
`Rasuvaeff\Yii3FilestorageDb`.

Public API: `DbRepository` (core's `RepositoryInterface` +
`MaintenanceRepositoryInterface` + `BatchRepositoryInterface`),
`DbScopedFileResolver` (`ScopedFileResolverInterface`), `DbBlobLedger`
(`BlobLedgerBatchLookupInterface`, which extends `BlobLedgerInterface`),
`DeduplicatingStorage` (core's `ProxyUrlAwareStorageInterface`) /
`DeduplicatingStorageFactory` / `DedupScope` / `DedupSettings`,
`Command\DeduplicateCommand` (its name, options and exit codes — the
constructor is `@internal`, the container builds it), the table-name value
objects `FileTableName` / `BlobTableName` / `BlobReservationTableName`, the
migrations under `src/Migration/`, and `Exception\InvalidFileRowException`,
`Exception\MissingScopeException`, `Exception\FileIdConflictException`.
`FileRowMapper`, `Timestamps`, `BlobRowId`, `PositiveInterval`,
`ContentKeyCheck`, `ExactCollation`, `ExactId` and `DuplicateId` are
`@internal` classes. `@internal` at method level, and out of the docs: the
ledger's plumbing — `DbRepository::findBlobRowId()`, `::hasTenantRows()`,
`::repoint()`, `save()`'s `$blob` parameter,
`DbBlobLedger::sharesConnectionWith()`, `::repoint()`.
`findMany()` and `usesConnection()` are public API.

DI wiring: `config/di.php` binds the four contracts above, the three table
names, `DbRepository`/`DbBlobLedger` by class (the scoped hot-path pair the
factory and the command take), `DeduplicatingStorageFactory` and
`Command\DeduplicateCommand`; `config/params.php` names the command under `yiisoft/yii-console`. It must
**not** bind `StorageInterface` (core's), `StoreInterface` (a store backend's) or `FileScopeProviderInterface` (the application's) —
`yiisoft/config` allows exactly one vendor package per key, and two packages
claiming one is a `Duplicate key` error by design.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `make build` *and* `make test-integration`. `composer build` runs the Unit
   suite only, and the Integration suite is the one that executes the migration
   recipe the README hands the user.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **The tenant predicate has no bypass.** Every statement against the file
   table goes through `DbRepository`, which adds it whenever a
   `FileScopeProviderInterface` is bound. `DbBlobLedger` writes file rows
   *through the repository* rather than issuing its own SQL, precisely because
   its own `DELETE ... WHERE id = :id` would be a cross-tenant delete. A signed
   download uses `DbScopedFileResolver`; turning the filter off for downloads
   reads any file whose id leaks. A bound provider returning null is refused
   (`MissingScopeException`), never read as "no predicate"; the one global
   path is the explicit maintenance opt-in: the `globalMaintenanceAccess`
   param, which `config/di.php` applies only to the
   `MaintenanceRepositoryInterface` and `BlobLedgerInterface` bindings.
   Console params are shared with queue workers, so it must never reach
   `RepositoryInterface`, `DbRepository` or the deduplicating storage.
4. **Preserve the public contract.** Update `README.md` **and `README.ru.md`**,
   `llms.txt` and the tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
make build
make test-integration
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

`tests/Integration/CrossDatabaseMigrationTest` runs only when
`FILESTORAGE_TEST_DB=mysql|mariadb|pgsql` names a live server (database
`filestorage`, password `filestorage`; ports via `FILESTORAGE_TEST_MYSQL_PORT` /
`FILESTORAGE_TEST_MARIADB_PORT` (default 3307) / `FILESTORAGE_TEST_PGSQL_PORT`). `composer:2` has neither `pdo_mysql` nor
`pdo_pgsql` — use an image with them (`FROM composer:2` +
`docker-php-ext-install pdo_mysql pdo_pgsql`) and `--network host`:

```bash
docker run -d --name fsdb-mysql -p 127.0.0.1:13306:3306 \
  -e MYSQL_DATABASE=filestorage -e MYSQL_ROOT_PASSWORD=filestorage mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=13306 \
  <php-with-pdo-image> vendor/bin/testo --suite=Integration
```

`composer.lock` is gitignored (library).

## Mutation testing

`minMsi` is **89**, run with `--with-uncovered`. The only ignores are the
template's: `PublicVisibility`/`ProtectedVisibility` off and the regex for
`type $name = default,` signature lines. Measured as CI runs it
(`zend.assertions=-1`, 2026-11-28): 891 mutants, 82 undetected (43 Escaped,
39 Not Covered), 7 ignored, MSI 90.72%, covered MSI 94.91%; locally the same
way on 2026-12-26, with `ExactId` and the widening migration in: 903 mutants,
80 undetected (41 Escaped, 39 Not Covered), 7 timed out, 7 ignored, MSI
91.07%; after the stalled-read and default-group fixes: 916 mutants, the same
80 undetected, 11 timed out (the four new ones are the hashing loops spinning
on a stalled stream once the `throw` is mutated away), MSI 91.20%; after the
API freeze (0.5.0, against core's `feat/api-freeze`): 991 mutants, 75
undetected (40 Escaped, 35 Not Covered), 11 timed out, 5 ignored, MSI 92.39% —
none of the undetected is in `DedupSettings`, `DuplicateId` or the reworked
command options. The undetected fall into these groups, none of which a test can kill
without inventing a scenario the schema or the driver rules out:

| Group | Example | Why no test kills it |
|---|---|---|
| Guards the schema already enforces | `isset($row['state']) && \is_string(...)` in the ledger's row readers | The columns are `NOT NULL`, and `yiisoft/db` typecasts numeric columns on read — so the null and wrong-type branches cannot be produced through any driver. They stay because a hand-edited row is not impossible, only unreachable from here |
| Predicates a single process cannot weaken observably | dropping `['id' => $id]` from `completeDeletion()` beside a unique `lease_token`; the `state = 'deleting'` half of the lease-steal arm, where only `deleting` rows have a non-null `lease_expires_at` | Both halves select the same row. Weakening one is visible only to a second process holding a colliding claim, which random 128-bit tokens make unreachable |
| Ordering and floors | `orderBy(['id' => SORT_ASC])` on the candidate scan; `max(0, …)` around a decrement | Fairness and defence, not correctness: the scan returns the same set unordered, and the floors guard an underflow the callers already make impossible |
| Page-size constants and paged-walk `continue` | the `500` in `files($after, 500)` and the `262_144` read size in `DeduplicateCommand`; the `continue` in each of its "skip this row" branches | Killing the page sizes needs 500-row fixtures, and even then a different boundary is not a different result. The `continue`s are equivalent to `break` because the cursor advances *before* the branch and the outer `while` re-pages from it |
| Diagnostics on a path a second fault opens | the `$io->text()` naming a reservation that could not be released, in `DeduplicateCommand`'s failure arm | Reaching it needs the store to fail *and* the ledger to fail right after — the double would have to be broken in two coordinated ways, which asserts the double rather than the command. The arm itself is covered; only the message inside it is not |
| Redundant rewinds | `$stream->rewind()` on the over-the-cap exit of `DeduplicatingStorage`'s digest pass and after `DeduplicateCommand`'s | `Upload::stream()` rewinds on every access and every consumer goes through it, so a missing rewind is invisible |
| Lines with no opcode | the continuation lines of multi-line messages built from literals and `::class` constants (`DeduplicatingStorageFactory`, `reclaimAdvice()`, the two tenant refusals in `DeduplicateCommand`, `DbRepository::missingScope()`, the snapshot-conflict message, `withProxyUrls()`) — the compiler folds them into one constant; the unreachable `return 0` of `maxBytesOption()` (the option always has a default) | pcov records no executable opcode there, so the mutant is Not Covered whatever the tests assert; the messages themselves are asserted in full |
| MySQL rowcount fallbacks | `$activated === 0 && $this->blobRow($id) === null` in `commit()`, `$updated > 0 \|\| $this->row($id) !== null` in `updateContentHash()` | They exist for MySQL, which counts *changed* rows. SQLite counts matched rows, so the re-read half is invisible to every unit test; `CrossDatabaseMigrationTest` covers it on MySQL, but mutation runs on SQLite only |
| Server-only branches | the `SELECT VERSION()`/`information_schema.COLLATIONS` reads in `M261128…`'s `exactCollation()` and its `modify()` calls; the `mysql`/`pgsql` match arms of `M261127…` | They run only on the MySQL driver; the decision itself lives in `ExactCollation` and is unit-tested, the queries are proven by the `mysql`/`mariadb` integration legs |
| Array shaping the result does not depend on | `array_values()` before `array_chunk()` (which reindexes anyway); `array_unique()` over directories in `referencedPaths()` (the `$seen` set dedups across batches); `where(['b.id' => $ids])` in `findMany()` and the `store_name`/`LIKE` narrowing in `referencedPaths()` (PHP filters every row again); `$seen[$path] = true` → `false` (`isset()` is true for `false`); `preserve_keys` on the command's page | Each is narrowing or tidying in front of an exact check that decides the answer; dropping it changes the cost, not the result |
| SQLite-only degenerate cases | `$seen < $limit` → `<=` and `$limit + $seen` in the command's paging (`LIMIT 0` and an exhausted page end the walk the same way); `$slash === 0` in `directoryOf()` (`File` refuses a leading slash); the registry-before-own-store `??` in `DeduplicatingStorage::remove()` (the registry's store of that name is the deduplicating store); the `return` after `joinExpiredDeletion()` (the next guard returns for `deleting` too); `(int)` before `< 1` in `ExactCollation` | Equivalent on every input the tests can produce through the schema |
| Console option casts and guards | `(bool) $input->getOption('apply')` and the `isset() && is_string() && !== ''` chain in `stringOption()` | Symfony already guarantees the type, so only the `!== ''` half is reachable — and that half is tested. The rest exists so psalm can narrow without a suppression |

Two shapes are worth knowing before adding tests here.

**`['and', [], $x]` is not a contradiction in `yiisoft/db` — the empty clause is
dropped and only `$x` is applied.** So a mutant that deletes `['id' => $id]`
from a conditional update produces a statement that hits *every* row the rest of
the predicate matches. Only a test with two blobs in play catches that; a
single-blob test passes happily. That is why the multi-blob isolation tests
exist, and why deleting one is a real loss of coverage rather than tidying.

**Benchmarks inflate "covered".** `composer mutation` runs every suite, so code
`LedgerBench` executes counts as covered while `--type=!bench` stops benchmarks
from ever killing anything. Adding a benchmark over an under-tested class lowers
MSI without any test getting worse.

## Invariants & gotchas

- **The factory takes core's `Storage::class`, not `StorageInterface`.** The
  documented way to turn deduplication on rebinds `StorageInterface` to this
  factory's product; a factory asking for that interface is handed the object
  being built, and the container answers `CircularReferenceException` naming an
  interface the recipe never mentions. Core binds `Storage::class` alongside the
  interface for exactly this (since core 0.1.1), and
  `ConfigWiringTest::theDocumentedApplicationOverrideResolves` is the only test
  in the family that loads *both* packages' `config/di.php` and executes the
  recipe. Every other wiring test here sees one package and would pass with the
  cycle in place — which is how it shipped.
- **Guards live in the statement that acts.** `claimForDeletion()`,
  `completeDeletion()` and `scheduleIfUnused()` put the collectable test and
  both `NOT EXISTS` emptiness checks into the same `UPDATE`/`DELETE`, and read
  the answer off the affected-row count. A `SELECT` followed by an `UPDATE` is
  two moments with a gap, and the gap is where a committed file row ends up
  pointing at bytes another process already removed.
- **Everything here must run on MySQL and PostgreSQL, not only SQLite.**
  SQLite accepts two things the others do not, and both shipped: a string
  select (`select('1')` is quoted as a column named `1` — use
  `new Expression('1')`), and MySQL's affected-row count is *changed* rows, not
  matched rows (`CLIENT_FOUND_ROWS` is off, and the connection is the
  application's). An `UPDATE` whose decision is its affected count must either
  always change a column (a state or a fresh token) or re-read the row on 0.
  `CrossDatabaseMigrationTest` drives every ledger statement on MySQL, MariaDB
  and PostgreSQL in the `database-integration` CI job; a new statement belongs
  there too (#12).
- **The ledger's transactions run at READ COMMITTED on the MySQL driver**
  (`DbBlobLedger::transaction()`). MariaDB 11.6.2+ (`innodb_snapshot_isolation`
  on) fails a REPEATABLE READ read-then-update with error 1020 when another
  connection changed the row after the snapshot; MySQL never does, so only the
  `mariadb` CI leg sees it. Inside an application transaction the level cannot
  be set, and 1020 there becomes a `LedgerException`.
  `LedgerConcurrencyTest` commits a second writer inside the ledger's
  transaction through `InterleavingScope` (the repository asks for the scope
  once per statement).
- **`scheduleIfUnused()` locks the blob row before its guard.** The guard alone
  is not enough: two transactions dropping the last two holders do not see each
  other's delete, and the blob leaks for good (#30). Any new way to drop a holder
  goes through it; a loop over several blobs takes them in `blob_id` order.
- **`findMany()` is one statement per chunk, with the counts in it.** Correlated
  `COUNT(*)` subqueries over aliased tables; a new form of it belongs in
  `CrossDatabaseMigrationTest` and `LedgerBatchLookupTest` (MySQL under
  `ANSI_QUOTES`). `DeduplicatingStorage::withProxyUrls()` forwards every
  constructor argument — a new one added there must be added to the copy too —
  and asks the wrapped facade for core's `ProxyUrlAwareStorageInterface`, never
  for the concrete `Storage`: an application's decorator in between must work.
- **There is no `reference_count` column, and adding one would be a
  regression.** A reference *is* a `filestorage_file` row carrying the blob's
  id. A denormalised counter is a second source of truth that can drift from
  the first, and every underflow guard only detects drift after it happened.
- **Shared bytes are never deleted inside a request.** `releaseFile()` and
  `release()` only *schedule*. Only a collector holding a lease deletes.
- **`filestorage:deduplicate` writes through `DbBlobLedger::repoint()`, never
  `commit()`.** The command holds a copy of the row for as long as a page of
  objects takes to copy, and `commit()` saves the whole row and inserts a
  missing one: an edit was reverted and a removed file came back. `repoint()`
  is one guarded `UPDATE` of `DbRepository::CONTENT_COLUMNS` with the old
  `store_name` and `relative_path` in the `WHERE`.
- **`filestorage:deduplicate` leaves the old object behind, deliberately.** The
  row is repointed and the object it used to point at becomes an orphan for
  `filestorage:gc --orphans`. Deleting it inside the migration would race the
  readers still holding the old path.
- **The closing line's reclaim advice is scope-dependent, and must stay that
  way.** This command runs under the ambient tenant scope; `gc --orphans`
  *refuses* under a bound scope provider. Printing the short recipe to a
  multi-tenant operator sends them to a command that will not run, with nothing
  connecting the refusal back here — so with a provider bound the line names the
  unscoped maintenance entry point instead.
- **Sizes are counted, never read off the row.** Both `DeduplicatingStorage` and
  `DeduplicateCommand` count bytes during the hashing pass. `Upload::size()` is
  null for a body that never declares its length, and a row's recorded size can
  have drifted — that is what `filestorage:verify --deep` exists to find.
  Reserving one number while committing another makes every later add of the
  same content fail on the ledger's size check.
- **An empty read is the end only at EOF.** Both hashing loops throw on `''`
  while `eof()` is false — the rule of core's `Storage::hashWithinLimit()`,
  written without its `break`: at EOF the loop condition ends the pass, and a
  `break` there is a mutant no test can tell from `continue`. *What* they
  throw differs on purpose. `DeduplicatingStorage::digestWithinLimit()` reads
  the client's upload: `UploadFailedException`, which `add()` lets through as
  it is, like core — not an `AddException`, and nothing is written.
  `DeduplicateCommand::digest()` reads an object back from a store:
  `StoreException`, and the row is counted as failed *before* anything is
  reserved, so it keeps its object, hash and size and the run reaches the
  summary and the cursor. The command's `try` also covers
  `Upload::fromStream()`: a body that cannot seek is spooled there, and that
  copy meets the same stall. `StallingStream` in `tests/Support` is a copy of
  core's double — core's test namespace is not a dependency.
- **One source for the deduplication settings: `DedupSettings`.**
  `config/di.php` builds it from `params[...]['deduplication']` (scope,
  maxBytes, reservationTtl, deleteGracePeriod) and hands the same object to
  `DeduplicatingStorageFactory` and `DeduplicateCommand`. The live path and
  the migration must agree on every one of them, so neither has defaults of
  its own: the command's `--scope` and `--max-bytes` default to the settings,
  and `create()` has no size or delay arguments at all — only
  `(?DedupScope $scope, ?string $storeName, ?string $defaultGroup)`, each null
  for "what the factory was built with". "No limit" is `maxBytes => null`,
  nowhere `0`. `DbBlobLedger` has no grace period: `commit()` is handed the
  date (core's contract), and both callers compute it from the settings.
  `fromArray()` refuses unknown keys — a misspelt one would silently be the
  default.
- **The factory's default group is core's, read from core's params.**
  `config/di.php` passes `params['rasuvaeff/yii3-filestorage']['defaultGroup']`
  to `DeduplicatingStorageFactory` (`?? null`: read alone, as
  `ConfigWiringTest` reads it, core's key is absent and the factory keeps
  `common`).
  `ConfigWiringTest::aGroupLessAddThroughTheDocumentedOverrideLandsInCoresDefaultGroup`
  runs the recipe with both packages' params in one array.
- **`--limit` and `--max-bytes` are positive whole numbers**, as in core's
  commands: zero, a negative number and a non-number are an
  `InvalidOptionException` before a row is read. The rule is a private copy of
  core's `Command\Numbers`, which is core-internal — do not import it, and do
  not import `Command\Json` either.
- **An id that is taken is `FileIdConflictException`, and nothing else is.**
  `save()`'s fall-through insert catches `IntegrityException` and asks
  `DuplicateId::caused()`, which reads the driver's own answer: MySQL/MariaDB
  code 1062 naming `PRIMARY`, PostgreSQL SQLSTATE 23505 naming a `…_pkey`
  constraint, SQLite code 19 with `UNIQUE constraint failed: <table>.id`. Only
  identifiers are matched in the message — MySQL and PostgreSQL translate the
  sentence, never the names. It must not query the database again: on
  PostgreSQL the failed insert has aborted the surrounding transaction (the
  ledger's `commit()` runs `save()` inside one). An unknown driver, or
  anything the class does not recognise, passes through unchanged.
  `CrossDatabaseMigrationTest::onlyADuplicateIdIsAnIdConflict` feeds it live
  exceptions on all three servers, inside a transaction too.
- **`files()` with groups compares the group as bytes, in SQL.** MySQL's and
  MariaDB's default collations ignore case, and unlike `findMany()` this one
  cannot be decided in PHP afterwards: a page whose rows were all dropped
  would look like the end of the table to a caller paging by cursor. So
  `CAST(group_name AS BINARY) IN (...)` rides beside the plain `IN` on the
  MySQL driver. An empty list returns before any statement — never every row.
- **The tenant segment of a content key is 32 hex characters of SHA-256**
  (`DedupScope::keyFor()`), pinned by value in
  `theTenantSegmentIsThirtyTwoHexCharactersOfSha256`. Changing it repartitions
  every pool of every installation: the 0.5.0 change from 16 characters of
  xxh128 needed an UPGRADE.md step and a second `filestorage:deduplicate` run.
- **`remove()` names two different outcomes.** A release that fails removed
  nothing: `FileNotRemovedException`. The row released and the unique object
  left behind: `RemoveException`. Do not merge them back. A failed release or
  commit may have landed (the reply to COMMIT was lost), so `remove()` and
  `undoCommit()` read the row again before they decide (#32).
- **`DeduplicateCommand` lives here, not in core.** It must produce
  byte-identical content keys to the `DeduplicatingStorage` the application
  configured — same `DedupScope`, same scope provider — and it commits through a
  ledger that shares the repository's connection. A second copy of that decision
  in core is how the two drift.
- **A deletion lease is exclusive and expiring.** Expiry is not a detail: it is
  the entire recovery story for a worker that dies mid-delete. `reserve()`
  refuses a `deleting` blob whose lease is live with `BlobBusyException`, and
  joins one whose lease has expired (the stale collector's `completeDeletion()`
  then fails on its token).
- **Timestamps are text, UTC, with microseconds.** The ledger compares
  deadlines with `<=` against a stored string, and lexicographic order only
  agrees with chronological order when every row carries the same offset.
  Microseconds stay because `File`'s round-trip contract needs them.
- **`save()` is a scoped update falling through to an insert, not an upsert.**
  An upsert matches on the primary key alone, so another tenant's row would be
  silently taken over. Ids are unguessable; "unguessable" is not a boundary.
- **A file row is looked up by id through `ExactId::condition()`, never a bare
  `['id' => $id]`.** `filestorage_file.id` has the table's default collation,
  which on MySQL and MariaDB ignores case and accents (MariaDB's also trailing
  spaces): `find('ABC')` returned `abc`, `delete('ABC')` removed it, `save()`
  of `ABC` overwrote it. On the MySQL driver the condition is
  `id = :id AND CAST(id AS BINARY) = :id` — the first half is what resolves
  through the primary key (`CrossDatabaseMigrationTest` asserts `PRIMARY` in
  `EXPLAIN` for the select, update and delete), the second only filters that
  row; a cast alone scans the table. `findMany()` narrows with `IN` and decides
  in PHP instead. No migration, deliberately: `filestorage_attachment.file_id`
  references the column and a foreign key needs both sides in one collation.
  The price is documented: on those servers two ids differing only in case
  cannot both exist — the insert in `save()` fails on the primary key with
  `FileIdConflictException`, which is the contract, not an accident. Blob ids,
  tokens and hashes are lowercase hex and need none of this.
- **`description` and `metadata` are `LONGTEXT` on MySQL and MariaDB**
  (`M261226000000WidenFilestorageFileTextColumns`, one `ALTER TABLE` for both,
  only columns still `text`, never narrowed). The code must keep working on an
  unmigrated table. MariaDB refuses an over-long value with 1406 only when the
  part that does not fit is single-byte, and with 1366 otherwise — a test that
  expects 1406 has to overflow with ASCII. `StatementRecorder` and
  `InterceptingConnection::$driverName` are how the MySQL-only statements are
  pinned under mutation, which runs on SQLite.
- **The blob primary key is `sha256(store:path)`.** A unique index over the
  pair would say the same thing but needs the whole 512-character path in the
  key — a prefix cannot enforce uniqueness — which MySQL refuses under the
  `COMPACT` row format (767 bytes per column, `utf8mb4` is four a character).
  The derived key also makes two writers racing to create one blob collide on
  the primary key instead of producing two rows.
- **`referencedPaths()` narrows in SQL and decides in PHP.** `LIKE '<dir>/%'`
  also matches subdirectories, and MySQL's default `utf8mb4_0900_ai_ci`
  compares `LIKE` *and* `=` case- and accent-insensitively — so every row is
  checked against the exact store name and the exact `File::directory()`.
  There is no `DISTINCT`: under that collation it folds `A/x` and `a/x` into
  one row before the check, and if the survivor is the one the check drops,
  `gc --orphans` deletes referenced bytes. The result is a list beside a set,
  because a numeric path used as an array key becomes an int.
- **The store/path index differs per engine, deliberately.**
  `M261127000000AddFilestorageFileStorePathIndex` indexes `relative_path(191)`
  on MySQL (the 767-byte *per-column prefix* limit of `COMPACT`; the composite
  key may exceed it — verified on MySQL 8.4 `ROW_FORMAT=COMPACT`) and uses
  `varchar_pattern_ops` on PostgreSQL — under any non-`C` collation a plain
  btree is not used for `LIKE 'x%'`. Verified with `EXPLAIN` on MySQL 8.4 and
  PostgreSQL 17 (`en_US.utf8`): both answer the lookup by range scans on this
  index. Only the default branch runs under mutation (SQLite);
  `CrossDatabaseMigrationTest` covers the other two.
- **The content key's extension comes from one place.** `DeduplicatingStorage`
  passes `ExtensionMap::extensionFor()` of the detected type,
  `DeduplicateCommand` of the row's recorded `mimeType` — the same value, since
  the row records what was detected. Both take core's DI-bound `ExtensionMap`
  so `extensionOverrides` apply to both; `aFileTheLivePathSharedIsAlreadyWhereTheCommandWouldPutIt`
  pins the parity with `FlatSha256KeyGenerator`.
- **The factory and the command refuse the same key generators, through one
  class.** `ContentKeyCheck` runs core's `LayoutCompatibility::assertContentKeys()`
  (flat keys under `DirectoryLayout` delete their `ab/cd/` neighbours) and, with
  a provider bound and a scope other than `Global`, core's
  `LayoutCompatibility::tenantProblem()` with the scope strings this package
  really generates (`DedupScope::keyFor('probe', 'tenant-a'|'tenant-b')`) — one
  digest, equal keys mean the generator drops the tenant and the scope's
  separation is fake. Do not grow a local copy of the probe; only the
  `Global` exemption and the hint are this package's. Without a provider the command also refuses a table with
  tenant rows (`DbRepository::hasTenantRows()`): it cannot see `scope_id`, and
  would pool every tenant. Tests that use flat keys need a `FlatSiblingLayout`
  store.
- **A malformed row is `InvalidFileRowException`, never a coerced `File`.**
  Coercing until `File::create()` stops refusing turns a corrupted row into a
  plausible record pointing at the wrong object.
- **`yiisoft/db-migration` ^2.1 is a hard floor.** On 2.0.x
  `setSourceNamespaces()` resolved a namespace *neighbour* as a parent, landed
  in the core package's directory, found nothing, and `migrate:up` exited 0
  having created no tables (`docs/evolved-rules.md` ER-044). Nine packages
  documented that recipe without a test executing it;
  `tests/Integration/SqliteIntegrationTest` is this package's version of that
  test and must keep running in CI.
- **Unit tests run against real in-memory SQLite**, not a fake connection, and
  they build the schema from the migrations. What they are testing *is* the
  SQL; a fake that reimplemented the guards would prove the fake works.
- **Two packages contributing `params['yiisoft/yii-console']['commands']` is
  only safe because the runner merges `params` recursively.** This package names
  `filestorage:deduplicate` there and core names its five; without recursion
  `yiisoft/config` refuses the *top-level* key, not the leaf. Every Yii3
  application gets the recursion — `ApplicationRunner` constructs `Config` with
  `RecursiveMerge::groups(...$paramsGroups, ...)` — so this holds in practice,
  but a harness that builds `Config` by hand must pass the same modifier or it
  will report a `Duplicate key` that no application would ever see. Verified
  against real `yiisoft/config` with a fake vendor layout, 2026-08-07.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types, named arguments, trailing commas.
- Every validation regex ends with `\z`, never `$` (`docs/evolved-rules.md`
  ER-001).
- `config/di.php` is covered by neither cs, nor psalm, nor `src`-scoped tests.
  `ConfigWiringTest` exercises it through a real container instead.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` references a 40-char commit
  SHA with a `# vN` trailing comment. Never revert to floating `@vN` tags;
  updates go through Dependabot. Workflows carry
  `permissions: { contents: read }` and `persist-credentials: false` on every
  checkout. Verify with `zizmor --persona=auditor .github/`.
- **The property-testing corpus uses `actions/cache/restore` + an explicit
  `actions/cache/save` with `if: ${{ !cancelled() }}`.** The combined
  `actions/cache` declares `post-if: "success()"`, and the run that records a
  counterexample is the failing one.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit), plus
  `llms.txt`, `resources/skills/*/SKILL.md` and `examples/` if usage changed;
  update `CHANGELOG.md` when releasing.
- Re-run `make build` and `make test-integration`; if the change affects public
  API or release safety, also run `make release-check`. Paste the output.
