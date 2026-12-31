# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.2 — 2026-12-31

- **Fixed:** `filestorage:deduplicate` wrote each row back from the copy it had read, up to 500 files earlier. A description
  edited meanwhile went back to the old text, and a file removed between the copy and the commit existed again, both with a
  success report. It now changes only the columns that describe the bytes (`relative_path`, `external_id`, `size`,
  `content_hash`, `blob_id`, `updated_at`), and only while the row still points at the object it was read with; otherwise
  the row fails with "was removed or moved while it was being migrated" (#34).

## 1.0.1 — 2026-12-31

- **Fixed:** two transactions that dropped the last two holders of a blob at the same moment — simultaneous `remove()`
  of two files with the same content, a removal and an expiring reservation — each still saw the other's holder, and
  neither scheduled the blob: it stayed in the store forever, without an error. The ledger locks the blob row first
  now, so the second one waits for the first. Blobs left behind before the upgrade are not found by this (#30).
- **Fixed:** `remove()` said "nothing was removed" (`FileNotRemovedException`) when only the reply to COMMIT was lost.
  The row is read again: gone means removed. When it cannot be read either, the failure is passed on as it is (#32).
- **Fixed:** `remove()` of a shared file no longer calls its object an orphan when the ledger cannot be read after the
  release: other rows may use that object. A ledger that cannot be read before it means that nothing is removed (#32).
- **Fixed:** `add()` takes back a row whose COMMIT landed although it failed. The caller got `AddException` and the row
  kept its bytes forever (#32).
- **Fixed:** `add()` throws the exceptions the interface promises: `AddException` when the reservation fails, not the
  driver's own, and `UploadFailedException` when the upload cannot be read, as the core does; it was `AddException`
  (#32).
- **Fixed:** `filestorage:deduplicate` counts a row as failed and goes on when `gc` is deleting its content or the store
  cannot open its object. It used to stop without a summary and without the cursor to resume from (#32).

## 1.0.0 — 2026-12-27

No API change since 0.5.0: this release starts the SemVer promise.

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^1.0`.
- Documentation: `add()` can throw `BlobBusyException`, and retrying is up to
  the application.

## 0.5.0 — 2026-12-26

The API freeze before 1.0. Breaking; every manual step is in `UPGRADE.md`.

- **Changed (breaking):** requires `rasuvaeff/yii3-filestorage` `^0.11` and follows its frozen contracts: `putIfAbsent()` is handed the media type (the detected one by `DeduplicatingStorage`, the row's recorded one by `filestorage:deduplicate`), `BlobLedgerInterface::commit()` takes the end of the grace period, `MaintenanceRepositoryInterface::files()` takes group names.
- **Changed (breaking):** one source for the deduplication settings. New `params['rasuvaeff/yii3-filestorage-db']['deduplication']` — `scope`, `maxBytes`, `reservationTtl`, `deleteGracePeriod`, defaults as before, durations ISO 8601 — becomes the new `DedupSettings`, which `config/di.php` hands to `DeduplicatingStorageFactory` and to `filestorage:deduplicate`. `create()` is now `create(?DedupScope $scope = null, ?string $storeName = null, ?string $defaultGroup = null)`: every argument an optional override, `dedupMaxBytes`/`reservationTtl`/`deleteGracePeriod` gone (params only), and the `func_num_args()` workaround of 0.4.2 with them. `DeduplicatingStorage` takes `DedupSettings` in place of the four separate arguments; `maxBytes` may be `null` for no limit.
- **Changed (breaking):** `DbBlobLedger` has no `deleteGracePeriod` constructor argument; `commit()` schedules the blob a row left for the date it is handed.
- **Changed (breaking):** the tenant segment of a content key is 32 hex characters of SHA-256 of the tenant id instead of 16 of xxh128 — 128 bits of a hash nobody can aim, so two tenants cannot be made to share a pool. In a multi-tenant installation new uploads do not join blobs deduplicated before the upgrade until `filestorage:deduplicate --apply` has run again per tenant; it repoints each row to the new key and schedules the blob it left. Single-tenant installations (`shared`) and the `global` scope are unaffected.
- **Changed (breaking):** `DbRepository::save()` throws the new `Exception\FileIdConflictException` (implements core's `FilestorageException`; previous: the driver's `IntegrityException`) when the id is taken — another tenant's row, or on MySQL/MariaDB an id differing only in case. It used to be the bare `IntegrityException`. Only a duplicate primary key is renamed, recognised by the driver's own answer (MySQL/MariaDB code 1062 on `PRIMARY`, PostgreSQL SQLSTATE 23505 on a `…_pkey` constraint, SQLite `UNIQUE constraint failed: <table>.id`); every other integrity violation and driver failure passes through unchanged.
- **Changed (breaking):** `DeduplicatingStorage::remove()` throws core's `FileNotRemovedException` when the release failed and nothing was removed; `RemoveException` now only means the row is gone and its unique object was left.
- **Changed (breaking):** a stalled upload body in `DeduplicatingStorage::add()` is core's `UploadFailedException`, thrown as it is — it used to be wrapped in `AddException`. `filestorage:deduplicate` reads from a store, so there it stays a `StoreException` and a failed row.
- **Changed (breaking):** `filestorage:deduplicate` — `--limit` and `--max-bytes` are positive whole numbers, as in core's commands; `0` and non-numbers are refused (`--max-bytes=0` used to lift the cap, `--limit=0` meant one row). Left out, `--scope` and `--max-bytes` are the `deduplication` params rather than defaults of the command's own; "no limit" is `maxBytes => null`. The command's constructor is `@internal`.
- **Changed (breaking):** `DeduplicatingStorageFactory`'s `ledger` argument is typed `DbBlobLedger` (the interface was accepted and anything else refused in `create()`).
- **Changed (breaking):** the ledger's plumbing is `@internal` and left the documentation — `DbRepository::findBlobRowId()`, `::hasTenantRows()`, the `$blob` parameter of `::save()`, `DbBlobLedger::sharesConnectionWith()` — and `DbBlobLedger::FIND_MANY_CHUNK` is private. `findMany()` and `usesConnection()` stay public.
- **Added:** `DbRepository` implements core's `BatchRepositoryInterface` (`findMany()`), and `files()` narrows to groups: `group_name IN (...)`, compared as bytes on MySQL and MariaDB too, scoped like every statement; an empty list is no rows and no statement.
- **Added:** `DeduplicatingStorage` implements core's `ProxyUrlAwareStorageInterface`; `withProxyUrls()` hands the call on to any wrapped facade that implements it, not only to core's `Storage` — an application's decorator in between now works.
- Docs: the supported databases are a closed list — SQLite, MySQL 8.0.17+, MariaDB 10.4+, PostgreSQL; a warning that under `globalMaintenanceAccess` the DI ids `MaintenanceRepositoryInterface` and `BlobLedgerInterface` see every tenant, so application code in that container injects `DbRepository` / `DbBlobLedger`; the stale "Status: 0.x" line is gone.

## 0.4.2 — 2026-12-26

- **Fixed:** with deduplication on, an `add()` without a group went to `common` whatever core's `defaultGroup` was — `config/di.php` built `DeduplicatingStorageFactory` without it — so the upload landed in another group, under that group's policy. The wiring now passes `params['rasuvaeff/yii3-filestorage']['defaultGroup']` to the factory (new optional constructor argument `defaultGroup`), and `create()` uses it unless its own `defaultGroup` argument is passed, which still wins. A factory constructed without one keeps `common`. No new params key. See `UPGRADE.md`.
- **Fixed:** a read that returned nothing before the end of the stream — a stalled source — ended the hashing pass, and the part that had arrived was hashed as the complete body. `DeduplicatingStorage::add()` then reserved, stored and committed a truncated object; it now throws `AddException` (previous: `StoreException`) with no object, row or reservation written. `filestorage:deduplicate` repointed the row at the truncated content's key; it now counts the row as failed (`failed <id>: …`) before anything is reserved, leaves its object, hash and size alone and goes on to the summary and the resume cursor. Both loops follow core's `Storage::hashWithinLimit()`: an empty read ends the pass only at EOF.
- **Fixed:** in `filestorage:deduplicate` an exception while opening the upload for hashing (the spool of a body that cannot seek) aborted the run before the summary and the cursor; it is a failed row now.

## 0.4.1 — 2026-12-26

- **Upgrading:** run `migrate:up` on MySQL/MariaDB — see `UPGRADE.md`.
- **Fixed:** on MySQL and MariaDB a file id was compared by the column's default collation, which ignores case and accents (MariaDB's also trailing spaces): `find('ABC')` returned the row `abc`, `delete('ABC')` deleted it, `updateContentHash('ABC')` rewrote its hash, `DbScopedFileResolver::findInScope('ABC')` served it, and `save()` of a file with the id `ABC` overwrote it. Every statement that picks a row by id now adds `CAST(id AS BINARY) = :id` beside `id = :id` on the MySQL driver; the plain predicate still resolves through the primary key (`EXPLAIN` on MySQL 8.4 and MariaDB 11.8). No migration: `filestorage_attachment.file_id` references the column. PostgreSQL and SQLite compared exactly already.
- **Documented limitation:** on MySQL and MariaDB two file ids that differ only in case cannot both exist — the primary key keeps its collation. Saving the second one leaves the first untouched and throws `Yiisoft\Db\Exception\IntegrityException` (`AddException` from `add()`), never a silent overwrite. The bundled id generators produce lowercase UUIDs, so only a custom generator can run into it.
- **Fixed:** `description` and `metadata` are `TEXT` on MySQL and MariaDB, which ends at 65,535 bytes — a longer value was refused with error 1406 in strict mode (MariaDB: 1366 when the part that does not fit is multi-byte) while PostgreSQL and SQLite stored it. New migration `M261226000000WidenFilestorageFileTextColumns` widens both to `LONGTEXT` in one `ALTER TABLE`; it skips a column already widened, never narrows, and does nothing on PostgreSQL and SQLite. It rebuilds the table and blocks writes meanwhile (`UPGRADE.md`). The code works on an unmigrated table.

## 0.4.0 — 2026-11-28

Pre-1.0 review fixes (#16).

- **Upgrading:** see `UPGRADE.md` — run `migrate:up`, and give every console/maintenance entry point of a multi-tenant installation either an unbound scope provider or `globalMaintenanceAccess`, or core's `gc`/`stat`/`verify`/`backfill-hash` now throw `MissingScopeException` where the tenant does not resolve.
- **Changed (security):** a bound `FileScopeProviderInterface` that returns `null` no longer drops the tenant predicate. Every `DbRepository` method throws the new `Exception\MissingScopeException`; before, `find()`, `delete()`, `files()` and `referencedPaths()` reached every tenant's rows and `save()` inserted rows with no scope. Maintenance that must act across tenants with the provider bound sets the new `params['rasuvaeff/yii3-filestorage-db']['globalMaintenanceAccess']` (default `false`), which reaches only the `MaintenanceRepositoryInterface` and `BlobLedgerInterface` bindings — the keys core's `gc`/`stat`/`verify`/`backfill-hash` resolve — while `RepositoryInterface`, `DbRepository`, `DbBlobLedger` and the deduplicating storage keep refusing, so queue workers sharing the console params are not opened up; by hand, `new DbRepository(allowGlobalAccess: true)`. A new row is still refused without a tenant. `DeduplicatingStorageFactory` and `DeduplicateCommand` are now wired with `DbBlobLedger::class` (newly bound, scoped), not `BlobLedgerInterface`. `DeduplicatingStorage::add()` and `filestorage:deduplicate` refuse a null scope too, even under the opt-in, instead of keying content into the `shared` pool. `DbScopedFileResolver` already treated null as `scope_id IS NULL`; the two now agree that null is never a wildcard.
- **Fixed:** `referencedPaths()` (the `gc --orphans` lookup) found nothing for a directory containing `_` or `%` on MySQL with `sql_mode=NO_BACKSLASH_ESCAPES` — yiisoft/db-mysql emits no `ESCAPE` clause — so the sweep quarantined objects live rows point at. The statement now declares `ESCAPE '!'`.
- **Fixed:** MySQL/MariaDB compared `scope_id` case- and accent-insensitively, so tenants `Acme` and `acme` were one. New migration `M261128000000MakeFilestorageFileScopeIdCaseSensitive` switches the column to a binary NO PAD collation — `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB, a `RuntimeException` on older MySQL — so case, accents and trailing spaces count (`utf8mb4_bin` is PAD SPACE and would have made `acme ` and `acme` one tenant). No-op on SQLite/PostgreSQL. Run `migrate:up` after upgrading; on MySQL/MariaDB it rebuilds the table and blocks writes meanwhile (`UPGRADE.md`).
- **Fixed:** `DbBlobLedger::commit()` schedules the blob a row pointed at before when the row moves to another content key (a second `filestorage:deduplicate` with another `--scope`, key generator or extension map). The old blob used to stay `active` with no reference, invisible to every collector. New optional constructor argument `deleteGracePeriod` (default `PT1H`).
- **Fixed:** a writer joins a `deleting` blob whose lease has expired instead of getting `BlobBusyException` until the next `gc` — the retry the exception message promised now works. A stale collector's `completeDeletion()` is refused and core's `gc` restores, keeping the re-published bytes.
- **Fixed:** `commit()` no longer activates a blob a collector claimed after the writer joined it (reachable on PostgreSQL READ COMMITTED with a zero grace period); it throws `LedgerException` and the writer releases. A zero affected count is settled with a locking re-read on MySQL/PostgreSQL. Zero or negative `reservationTtl`/`deleteGracePeriod` are refused (`InvalidArgumentException`) by `DeduplicatingStorage`, `DeduplicatingStorageFactory::create()`, `DeduplicateCommand` and `DbBlobLedger`.
- **Fixed:** `DeduplicatingStorage::remove()` deletes the bytes of a row on the unique path (over `dedupMaxBytes`, or in another store), as the base facade does; shared bytes are still only deleted by the collector. The factory passes its `StoreRegistry` (new optional constructor argument of `DeduplicatingStorage`).
- **Fixed:** an upload too large to hash was stored in the registry's default store rather than the deduplicating one. Hashing now stops at the group's `maxBytes` with `UploadSizeException` instead of reading up to `dedupMaxBytes` first, and a stream failure while hashing is an `AddException`.
- **Fixed:** `filestorage:deduplicate` wrote the store's size of an existing object on the row instead of the counted size the ledger was given.
- **Fixed:** `DeduplicatingStorage::add()` built the file row only after publishing the bytes, so metadata `File::create()` refuses, or a failing id generator or clock, left a reserved and written blob behind. The row is now built before anything is reserved or written (the same ordering core 0.10 adopts); a failure after the write still releases the reservation and throws `AddException`.
- Tests: `save()` is pinned as an upsert by id whose `scope_id` is assigned once on insert (core's `RepositoryInterface::save()` contract).
- Added `DbRepository::findMany(list<string> $ids): list<File>` — scoped batch read.
- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.10`. Core's `FileSystemStore` and `PublicFileSystemStore` are content-addressable there, so `DeduplicatingStorageFactory::create()` accepts them — including a public web-root store with `FlatSiblingLayout` and `new FlatSha256KeyGenerator(prefix: 'blobs')` (tested end to end).
- **Fixed (data loss):** `DeduplicatingStorageFactory::create()` and `filestorage:deduplicate` accepted a content-key generator whose keys the store's layout cannot delete one by one — `FlatSha256KeyGenerator` under the default `DirectoryLayout` made collecting one blob delete every blob in its `ab/cd/` bucket. Both now check the pair with core's `LayoutCompatibility::assertContentKeys()` before anything is written (`InvalidConfigException`; the command fails, in a dry run too).
- **Fixed (security):** with a `FileScopeProviderInterface` bound and a scope other than `Global`, a generator that leaves the tenant out of the key (`FlatSha256KeyGenerator` with a prefix) silently shared bytes across tenants. `create()` and `filestorage:deduplicate` refuse it, probing with core 0.10's `LayoutCompatibility::tenantProblem()` over this package's real scope strings (so `filestorage:check` and `-db` share one probe); a generator that throws on the probe scope is refused with core's "refused a probe scope" message.
- **Fixed (security):** `filestorage:deduplicate` with no scope provider bound read every tenant's rows and keyed them all into the `shared` pool, sharing bytes across tenants under `tenant-group`/`tenant`. It now refuses while any row carries a `scope_id`, unless `--scope=global`. New `DbRepository::hasTenantRows(): bool` (scoped like every statement).
- Docs: the README collection-pass example deleted the object before `completeDeletion()` — the race core 0.9's quarantine closed. It now recommends `filestorage:gc` and shows quarantine → `completeDeletion()` → purge/restore. New "What it does not do" table (the tenant-less key prefix, no `filestorage:adopt` yet, `TenantGroup` keeps groups apart); `FlatSha256KeyGenerator` must be paired with `FlatSiblingLayout`.
- Tests: `LedgerConcurrencyTest` runs on MySQL and PostgreSQL with two connections when `FILESTORAGE_TEST_DB` is set (MySQL under `NO_BACKSLASH_ESCAPES,ANSI_QUOTES`); the cross-database test repeats the orphan lookup under `NO_BACKSLASH_ESCAPES` and checks tenants differing only in case.
- **Fixed:** on MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON`, the default) two simultaneous uploads of the same bytes failed the second with `AddException`, and removing a file while the same bytes were uploaded failed with `RemoveException` — error 1020 "Record has changed since last read", raised as `IntegrityException`, on the ledger's read-then-update under REPEATABLE READ. The ledger's own transactions (`reserve()`, `commit()`, `release()`, `releaseFile()`, `expireReservations()`) now run at `READ COMMITTED` on the MySQL driver, as `yii3-outbox-db` 2.6.1 does. Inside a transaction the application opened the level cannot be set; error 1020 there is a `LedgerException` naming the cause, no longer an `IntegrityException` that `reserve()` mistook for an insert race. `DeduplicatingStorage::add()` no longer lets a failing release (the same conflict, on the same snapshot) replace the commit's `AddException`; the reservation expires and `gc` sweeps it. Writes need `binlog_format` `ROW`/`MIXED` (the defaults).
- `ExactCollation` (`@internal`) picks the collation; the migration only asks the server for `VERSION()` and whether `utf8mb4_0900_bin` exists.
- **Fixed:** `new DeduplicatingStorage(...)` runs the content-key checks itself (generator/layout pair, tenant in the key under a bound provider) — they lived only in `DeduplicatingStorageFactory::create()` and `filestorage:deduplicate`, so building it by hand wrote blobs `gc` could never collect, or pooled tenants without a signal. `InvalidConfigException`.
- **Fixed:** `DeduplicatingStorage::remove()` reported a ledger failure after the row was released as the raw exception instead of `RemoveException`.
- Docs: the README collection-pass example checks `quarantine()`'s nullable result and also catches the layout's `InvalidArgumentException`, as core's `gc` does; `DbRepository`'s docblock no longer claims there is no global path; UPGRADE covers the table rebuild of the collation migration, the `DYNAMIC` row format it needs and MySQL < 8.0.17.
- CI: the `database-integration` matrix gained a `mariadb` leg (`mariadb:11.8`, check name `mariadb integration`); the cross-database test checks tenants differing in a trailing space, and `LedgerConcurrencyTest` commits a second writer inside the ledger's own transactions (`commit()`, `releaseFile()`, and `commit()` inside an application transaction).
- `extra.branch-alias.dev-master` is `0.4.x-dev`.
- **Added (core review 1.0 pass 2, maintenance N7):** `DbBlobLedger` implements core's optional `Store\BlobLedgerBatchLookupInterface`: `findMany(list<BlobId>)` answers what `find()` answers for each blob in one statement per `DbBlobLedger::FIND_MANY_CHUNK` (500) blobs — the blob rows with their reference and reservation counts as correlated subqueries — so `filestorage:gc` no longer issues three statements per quarantined object on every run. Tested on SQLite, MySQL 8.4 (under `ANSI_QUOTES,NO_BACKSLASH_ESCAPES`), MariaDB 11.8 and PostgreSQL 17.
- **Added (review 1.0 pass 2, flysystem-web-images N10):** `DeduplicatingStorage::withProxyUrls(?ProxyUrlGeneratorInterface): self`, delegating to core 0.10's `Storage::withProxyUrls()`, so `$storage->withProxyUrls($urls->forScope($tenantId))->urlFor($file)` works when `StorageInterface` resolves to the decorator. A wrapped facade that is neither core's `Storage` nor another `DeduplicatingStorage` is refused with `InvalidConfigException` instead of minting through the unpinned generator.

## 0.3.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.9`, whose maintenance and key-generator contracts changed (see core's 0.9.0 notes). This release no longer installs with core 0.8; stay on 0.2.1 for that.
- Enh #14: `DbRepository::referencedPaths(string $storeName, array $directories): list<string>` — what `filestorage:gc --orphans` asks per listing page. One parameterized statement per 200 directories (`LIKE '<dir>/%'` with `_`/`%` taken literally, plus root-level paths), the tenant predicate as everywhere, and an exact store and directory comparison in PHP, because MySQL's default collation compares case-insensitively.
- Enh #14: new migration `M261127000000AddFilestorageFileStorePathIndex` — an index on `filestorage_file (store_name, relative_path)` so that lookup is a range scan. MySQL indexes a 191-character prefix of the path; PostgreSQL uses `varchar_pattern_ops`, without which a btree is not used for `LIKE 'x%'`. Run `migrate:up` after upgrading. On PostgreSQL a plain `CREATE INDEX` blocks writes to the table while it builds: for a large, busy table create it beforehand with `CREATE INDEX CONCURRENTLY idx_<table>_store_path ON <table> (store_name, relative_path varchar_pattern_ops)` — the migration uses `IF NOT EXISTS` and then only records itself. On MySQL 8 the index is built online. `DeduplicatingStorage`/`filestorage:deduplicate` call the key generator positionally, so an implementation with different parameter names works.
- Enh #14: `DeduplicatingStorage` and `filestorage:deduplicate` pass the extension of the detected media type (core's `ExtensionMap`, `bin` for an unknown type) to `ContentAddressedKeyGeneratorInterface::generate()`, so core's `FlatSha256KeyGenerator` works with deduplication. The command takes it from the row's recorded `mimeType`, so a migrated row lands where a live add of the same bytes would. `DeduplicatingStorage`, `DeduplicatingStorageFactory` and `DeduplicateCommand` take an optional `ExtensionMap` (last parameter); `config/di.php` injects core's binding. With the default `Sha256KeyGenerator` keys do not move.
- CI: the backward-compatibility step tolerates a report across a pre-1.0 minor declared in `CHANGELOG.md`, as the template does.
- `extra.branch-alias.dev-master` is `0.3.x-dev` (was a stale `0.1.x-dev`).

## 0.2.1 — 2026-11-27

- **Fixed:** removing a deduplicated file failed on MySQL (`1054 Unknown column '1'`) and PostgreSQL (`42703 column "1" does not exist`). The ledger's `NOT EXISTS` guards selected the string `'1'`, which `yiisoft/db` quotes as a column name; SQLite accepts it. Every statement carrying the guard was affected: `releaseFile()`, `release()`, `expireReservations()`, `claimForDeletion()`, `completeDeletion()` (#12).
- **Fixed:** on MySQL, a second `add()` of identical content could fail with `AddException` ("Blob ... disappeared while its reservation was being committed"). MySQL reports changed rows rather than matched ones, so `commit()`'s activation update read 0 when it wrote only values the row already held (a frozen clock, or the same microsecond). `commit()` now re-reads the blob row before concluding it is gone; `DbRepository::updateContentHash()` likewise returns `true` when the row already holds that hash (#12).
- CI: an ungated `database-integration` matrix job runs the Integration suite against MySQL 8.4 and PostgreSQL 17; the new `CrossDatabaseMigrationTest` applies both migrations up and down and drives the whole ledger lifecycle there. `MigrationTest` asserts that no column carries a `DEFAULT` (MySQL rejects one on TEXT).

## 0.2.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.8.2`, so the whole family installs on one line of the core. This release no longer installs with core 0.1; stay on 0.1.1 for those.

## 0.1.1 — 2026-11-27

- `composer mutation` now runs Infection with `--with-uncovered`, so code the tests execute without naming it in `#[Covers]` is mutated and counted (overall MSI was 83% when measured this way, now 93% against `minMsi` 89). Added tests for the add failure path (`AddException`, release of the reservation), `remove()` failures, the digest pass (declared size over the cap, a stalled body), the ledger's insert-race retry, the lost-activation and busy-revive races (a `ConnectionInterface` decorator injects them), the ledger row readers, index columns of the migrations, claim order, and the command's failure, advice and summary messages. `infection.json5` gained the template's signature-default ignore regex and disabled `PublicVisibility`/`ProtectedVisibility`. `DbRepository::files()` now lists its parameters one per line (no behaviour change) so the ignore regex matches its default.

## 0.1.0 — 2026-08-08

First release. Tracks `rasuvaeff/yii3-filestorage` `0.x`: the API settles
together with core's while the family is built out.

- The documented way to turn deduplication on did not work. `create()` is
  reached by rebinding `StorageInterface` to `DeduplicatingStorageFactory`, and
  the factory's wiring asked for `StorageInterface` to get the plain facade —
  which the application had just pointed at the factory. Every container
  resolving it answered `CircularReferenceException`, naming an interface the
  recipe never mentions. The factory now takes core's concrete `Storage::class`
  (core `^0.1.1`, which is the release that added that id), and a wiring test
  loads both packages' `config/di.php` and runs the recipe end to end. Every
  wiring test in this family had only ever loaded its own package's, which is
  why nothing saw it.
- `FileRowMapper` no longer accepts a size one past `PHP_INT_MAX`. The pattern
  bounds the digit count at nineteen, `'9223372036854775808'` is nineteen
  digits, and `(int)` saturates it — so a corrupted row mapped to a plausible
  `File` with the wrong size instead of `InvalidFileRowException`.
- `filestorage:deduplicate` re-checks `--max-bytes` against the byte count taken
  while hashing, not only against the size the row claims. A row understating
  its size was read in full regardless of the cap, which is the one thing the
  option exists to prevent. A failure to release the reservation on the error
  path is now reported and survived rather than aborting the run past its
  resume cursor.
- `filestorage:deduplicate` no longer closes by telling a multi-tenant operator
  to run `filestorage:gc --orphans --apply`. That command refuses while a
  `FileScopeProviderInterface` is bound — which is exactly the condition this
  one runs under — so the recipe sent them to a command that would not run, with
  nothing linking the refusal back. With a provider bound the line now names the
  unscoped maintenance entry point instead.

- `Command\DeduplicateCommand` → `filestorage:deduplicate`: the resumable
  migration from unique paths onto ledger-managed content keys. Dry-run by
  default, idempotent on a second pass, cursor-resumable, and it leaves the old
  objects for `filestorage:gc --orphans`. It lives here rather than in core
  because it must produce byte-identical keys to the `DeduplicatingStorage` the
  application configured — same `DedupScope`, same scope provider.
- `DeduplicatingStorage` now counts the byte length while hashing instead of
  reading `Upload::size()`, which is null for a body that never declares its
  length. Reserving zero there while committing the real size made every later
  add of the same content fail on the ledger's size check.
- Added `symfony/console`, `psr/http-factory` and `psr/http-message` to
  `require` — the new command needs them at runtime.

- `DbRepository`, implementing core's `RepositoryInterface` and
  `MaintenanceRepositoryInterface`, with an optional mandatory tenant predicate
  that no method skips.
- `DbScopedFileResolver`, resolving a file by id *and* the scope a signed token
  carries, so a download never needs the tenant filter turned off.
- `DbBlobLedger`, the transactional implementation of core's
  `BlobLedgerInterface`: reservations, revival, the joint file-row and
  reference commit, delayed scheduling, and leased collection with every guard
  in the statement that acts on it.
- Migrations under `src/Migration/` creating `filestorage_file`,
  `filestorage_blob` and `filestorage_blob_reservation`, with the table-name
  value objects `FileTableName`, `BlobTableName` and
  `BlobReservationTableName`.
- An integration suite that runs the migration registration exactly as the
  README documents it, rather than through an equivalent shortcut.
