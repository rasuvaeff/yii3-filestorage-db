# Upgrade

## 0.5 → 1.0

Nothing to change in code or data, no migration. Requires `rasuvaeff/yii3-filestorage` `^1.0`; raise the family together.

## 0.4.x → 0.5.0

Requires `rasuvaeff/yii3-filestorage` ^0.11 — read its `UPGRADE.md` first. No migration here. Steps 1–3 are for
installations that turned deduplication on; 4–6 are for everybody.

1. **Move the deduplication settings into params.** `DeduplicatingStorageFactory::create()` no longer takes
   `dedupMaxBytes`, `reservationTtl` or `deleteGracePeriod`, and the arguments it keeps are all optional:
   `create(?DedupScope $scope = null, ?string $storeName = null, ?string $defaultGroup = null)`.

   ```php
   // before
   StorageInterface::class => static fn (DeduplicatingStorageFactory $f): StorageInterface => $f->create(
       scope: DedupScope::Tenant,
       dedupMaxBytes: 52_428_800,
       deleteGracePeriod: new DateInterval('PT2H'),
   ),

   // after: config/common/params.php
   'rasuvaeff/yii3-filestorage-db' => [
       'deduplication' => [
           'scope' => 'tenant',             // tenant-group (default) | tenant | global
           'maxBytes' => 52_428_800,        // a positive number of bytes; null = no limit
           'reservationTtl' => 'PT15M',     // ISO 8601
           'deleteGracePeriod' => 'PT2H',   // ISO 8601
       ],
   ],
   // and: config/common/di/filestorage.php
   StorageInterface::class => static fn (DeduplicatingStorageFactory $f): StorageInterface => $f->create(),
   ```

   A key you leave out keeps its default (the values `create()` used to default to); an unknown key, a zero delay
   or a cap of `0` is an `InvalidConfigException`. `filestorage:deduplicate` reads the same settings, so its
   `--scope` and `--max-bytes` no longer have to be repeated on the command line — drop them from cron entries
   unless you override the scope in `create()`.
2. **`filestorage:deduplicate`: `--max-bytes=0` and `--limit=0` are refused.** Both options are positive whole
   numbers now, as in core's commands. Zero used to mean "no cap" for `--max-bytes`; say that with
   `'maxBytes' => null` in the params instead. A value that is not a number (`100MB`) is an error, as before, now
   reported as `--max-bytes must be a positive whole number`.
3. **Multi-tenant installations: run `filestorage:deduplicate --apply` again, once per tenant.** The tenant segment
   of a content key (`sha/<tenant>/…`) is now 32 hex characters of SHA-256 of the tenant id; it was 16 characters
   of xxh128. Nothing is lost and nothing has to happen at deploy time, but until the command has run, a new upload
   does not join the blob an older upload of the same bytes created — it is stored a second time under the new
   key.

   ```bash
   # for each tenant, with the tenant established the way your other console jobs establish it
   ./yii filestorage:deduplicate --apply --limit=1000
   ./yii filestorage:deduplicate --apply --limit=1000 --after=<the last id it printed>   # until it prints none
   ./yii filestorage:gc --apply   # after the grace period: collects the blobs the rows left
   ```

   Each row is repointed to its new key and the blob it left is scheduled, not deleted: readers may still hold the
   old path, and `filestorage:gc` collects it once `deleteGracePeriod` has passed. A second run over the same rows
   reports them as already shared. Not affected: an installation with no `FileScopeProviderInterface` bound (its
   segment is the literal `shared`) and the `global` scope (no tenant segment at all).
4. **Exceptions that changed class.**

   | Where | Before | Now |
   |---|---|---|
   | `DbRepository::save()` — the id is taken (another tenant's row, or on MySQL/MariaDB an id differing only in case) | `Yiisoft\Db\Exception\IntegrityException` | `Exception\FileIdConflictException`, the driver's exception as its previous one. Any other integrity violation is still `IntegrityException` |
   | `DeduplicatingStorage::remove()` — the release failed, nothing was removed | `RemoveException` | core's `FileNotRemovedException`. `RemoveException` now only means: the row is gone, its object was left |
   | `DeduplicatingStorage::add()` — the upload body stopped before its end | `AddException` (previous: `StoreException`) | core's `UploadFailedException`, thrown as it is |

   Code that catches core's `FilestorageException` marker catches all three, as before.
5. **Constructors and signatures, if you build these classes by hand** (the container wiring is updated for you):
   - `DbBlobLedger` has no `deleteGracePeriod` argument; `commit($reservation, $file, $deleteAfter)` is handed the
     end of the grace period for a blob the row pointed at before (core's `BlobLedgerInterface`).
   - `DeduplicatingStorage` takes `DedupSettings $settings` in place of `scope`, `dedupMaxBytes`, `reservationTtl`
     and `deleteGracePeriod`.
   - `DeduplicatingStorageFactory` takes `DbBlobLedger $ledger` (it used to accept any `BlobLedgerInterface` and
     refuse the others at `create()`), and a `DedupSettings $settings`.
   - `DeduplicatingStorage::withProxyUrls()` needs the wrapped facade to implement core's
     `ProxyUrlAwareStorageInterface` — core's `Storage` does. A decorator of your own between the two has to
     implement it and hand the call on.
   - `DbRepository::files()` has a third parameter, `?array $groupNames` (core's
     `MaintenanceRepositoryInterface`).
   - `DeduplicateCommand`'s constructor is `@internal`: resolve the command from the container.
6. **Internal now, and out of the documentation:** `DbRepository::findBlobRowId()`, `DbRepository::hasTenantRows()`,
   the `$blob` parameter of `DbRepository::save()`, `DbBlobLedger::sharesConnectionWith()`; the constant
   `DbBlobLedger::FIND_MANY_CHUNK` is private. They are the ledger's plumbing and may change without a major
   version. `findMany()` and `usesConnection()` stay public.

Worth checking while you are here, though nothing changed: under `globalMaintenanceAccess` the DI ids
`MaintenanceRepositoryInterface` and `BlobLedgerInterface` see every tenant. Your own console commands and queue
jobs that run in that container must inject `DbRepository` / `DbBlobLedger` instead.

## 0.4.1 → 0.4.2

No migration. One behaviour to know about if deduplication is on **and** core's
`params['rasuvaeff/yii3-filestorage']['defaultGroup']` is not `common`: an `add()` without a group used to go to
`common`; it now goes to core's default group, as it does without deduplication. Rows already written keep the
group they have. If you passed `defaultGroup:` to `DeduplicatingStorageFactory::create()` to work around this, it
keeps working and can be removed.

## 0.4.0 → 0.4.1

1. **MySQL and MariaDB: run `./yii migrate:up`.** `M261226000000WidenFilestorageFileTextColumns` changes
   `filestorage_file.description` and `metadata` from `TEXT` to `LONGTEXT`. `TEXT` ends at 65,535 bytes: a longer
   description or metadata document was refused with error 1406 in strict mode (MariaDB reports 1366 when the part
   that does not fit is multi-byte) and cut outside it. The migration does nothing on PostgreSQL and SQLite, nor to a
   column you already widened; `migrate:down` keeps the wider columns.
   - **The table is locked for writes while it is rebuilt.** Both columns change in one `ALTER TABLE`, which copies
     `filestorage_file` once; uploads and deletions wait for it. Run it in a maintenance window on a large table.
   - The order against the code deploy does not matter: 0.4.1 works on an unmigrated table, with the old limit.
2. **Nothing to do, but know it: file ids are compared byte for byte.** On MySQL and MariaDB `find()`, `delete()`,
   `save()`, `updateContentHash()` and `DbScopedFileResolver::findInScope()` used to match an id that differed from
   the stored one only in case or accents (on MariaDB also in trailing spaces): `find('ABC')` returned the row `abc`,
   and `save()` of `ABC` overwrote it. They are exact now, on every engine. The primary key keeps the column's
   collation, so two such ids still cannot both exist on MySQL and MariaDB: saving the second one leaves the first
   untouched and throws `Yiisoft\Db\Exception\IntegrityException` (`AddException` from `add()`). The bundled id
   generators produce lowercase UUIDs; check a custom `IdGeneratorInterface` whose ids differ only in case.

## 0.3.x → 0.4.0

1. **Run `./yii migrate:up`.** On MySQL/MariaDB the new
   `M261128000000MakeFilestorageFileScopeIdCaseSensitive` switches `filestorage_file.scope_id` to a binary NO PAD
   collation — `utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB. Tenant ids that differ only in
   case, accents or trailing spaces become different tenants — that is the fix; normalise (and trim) the ids your
   `FileScopeProviderInterface` returns if you relied on the old folding.
   - **MySQL older than 8.0.17** has no NO PAD binary collation: the migration throws `RuntimeException` there rather
     than promise an exact comparison it cannot make. Upgrade the server first.
   - **The table is locked for writes while it is rebuilt.** Changing the collation of an indexed column is an
     `ALGORITHM=COPY` rebuild on MySQL and MariaDB; uploads and deletions wait for it. It takes roughly as long as
     copying `filestorage_file` once — run it in a maintenance window on a large table.
   - **Row format `DYNAMIC` is required** (the default since MySQL 5.7.9 and MariaDB 10.2.2). On a `COMPACT` table
     the rebuilt 255-character `utf8mb4` index exceeds 767 bytes and the `ALTER` fails; convert with
     `ALTER TABLE filestorage_file ROW_FORMAT=DYNAMIC` first.
2. **Multi-tenant installations: check every console and maintenance entry point.** A bound
   `FileScopeProviderInterface` that returns `null` is now refused with `MissingScopeException` by every
   `DbRepository` method — it used to drop the tenant predicate silently. Core's `filestorage:gc` (also without
   `--orphans`: it pages `files()` to release application rows), `filestorage:stat`, `filestorage:verify` and
   `filestorage:backfill-hash` read through `MaintenanceRepositoryInterface`, so a cron job whose tenant does not
   resolve now throws instead of acting on every tenant. For each such entry point, either:
   - leave the provider unbound there (as `gc --orphans` already requires), or
   - keep it and set, in the console params:

     ```php
     'rasuvaeff/yii3-filestorage-db' => ['globalMaintenanceAccess' => true],
     ```

     A null scope then means every tenant for reads, updates and deletes — through `MaintenanceRepositoryInterface`
     and `BlobLedgerInterface` only, the two keys core's maintenance commands (and `-images`' `warm`) resolve.
     `RepositoryInterface`, `DbRepository`, `DbBlobLedger` and the deduplicating storage keep refusing, so queue workers
     and other console jobs that share the console params are not opened up. Do not resolve
     `MaintenanceRepositoryInterface` or `BlobLedgerInterface` in your own request or job code: under this flag they
     are the global ones.
3. `filestorage:deduplicate` refuses a bound provider returning null even under the maintenance opt-in (it would key
   every tenant into one pool): run it once per tenant, as before.
4. `DeduplicatingStorageFactory::create()`, `DeduplicatingStorage`, `DeduplicateCommand` and `DbBlobLedger` refuse a
   zero or negative `reservationTtl`/`deleteGracePeriod`. `new DeduplicatingStorage(...)` also runs the content-key
   checks of point 5 itself, so building it by hand no longer skips them.
5. **Requires `rasuvaeff/yii3-filestorage` ^0.10.** `DeduplicatingStorageFactory::create()` and
   `filestorage:deduplicate` now refuse (`InvalidConfigException` / command failure) a content-key generator whose keys
   the store's layout cannot delete one by one — `FlatSha256KeyGenerator` needs `FlatSiblingLayout` on the store — and,
   with a `FileScopeProviderInterface` bound and a scope other than `Global`, a generator that leaves the tenant out of
   the key (`FlatSha256KeyGenerator(prefix: …)`). A configuration that boots on 0.3 may stop booting: fix the pair, it
   was deleting neighbouring blobs or sharing bytes across tenants.
6. **`filestorage:deduplicate` with no provider bound** now refuses while any row carries a `scope_id`. Run it per
   tenant with the provider bound, or pass `--scope=global` if pooling every tenant is intended.
7. **MariaDB 11.6.2+, calling `add()`/`remove()` inside your own transaction.** The ledger runs its own transactions
   at `READ COMMITTED` on the MySQL driver, which closes error 1020 ("Record has changed since last read") for
   concurrent uploads of the same bytes. Inside a transaction you opened, it cannot change the level: there a
   concurrent change still fails, now as `LedgerException` (wrapped in `AddException`/`RemoveException`) naming the
   cause instead of a driver `IntegrityException`. Retry your transaction, or open it at `READ COMMITTED`. Statement-
   based binary logging (`binlog_format=STATEMENT`) does not allow writes under `READ COMMITTED`; `ROW` and `MIXED`
   (the defaults) do.
