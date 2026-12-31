# rasuvaeff/yii3-filestorage-db

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/yii3-filestorage-db/v)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-filestorage-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![Build](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/yii3-filestorage-db/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-filestorage-db/php)](https://packagist.org/packages/rasuvaeff/yii3-filestorage-db)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[Русская версия](README.ru.md)

The metadata half of [`rasuvaeff/yii3-filestorage`](https://github.com/rasuvaeff/yii3-filestorage):
file records in a database table, optional tenant scoping that no code path can
switch off, and the ledger that makes deduplicated bytes safe to delete.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Requirements

- PHP 8.3+
- `ext-json`
- `rasuvaeff/yii3-filestorage` ^1.0
- `yiisoft/db` ^2.0 and the driver of one of the supported databases
- `symfony/console` ^6.4 || ^7.0 || ^8.0, `psr/http-factory` ^1.0 and
  `psr/http-message` ^2.0 — for `filestorage:deduplicate`, which reads objects
  back through the store
- `yiisoft/db-migration` ^2.1 — **not** `^2.0`, see [Migrations](#migrations)

Supported databases — a closed list, the engines the integration suite runs on
every build:

| Database | Minimum | Driver | Why that minimum |
|---|---|---|---|
| SQLite | 3 | `yiisoft/db-sqlite` | — |
| MySQL | 8.0.17 | `yiisoft/db-mysql` | `utf8mb4_0900_bin`, the NO PAD binary collation the tenant column needs; the migration refuses an older server |
| MariaDB | 10.4 | `yiisoft/db-mysql` | The driver's own minimum; `utf8mb4_nopad_bin` and the `DYNAMIC` row format default are older (10.2.2) |
| PostgreSQL | 9 (the driver's minimum) | `yiisoft/db-pgsql` | — |

CI runs MySQL 8.4, MariaDB 11.8 and PostgreSQL 17. Other `yiisoft/db` drivers
(Oracle, SQL Server) are not supported: the ledger's guards, the exact
comparisons and the migrations are written and tested for these four.

## Installation

```bash
composer require rasuvaeff/yii3-filestorage-db
```

This package binds `RepositoryInterface`, `MaintenanceRepositoryInterface`,
`ScopedFileResolverInterface` and `BlobLedgerInterface`, plus `DbRepository` and
`DbBlobLedger` by class. Core binds the facade. `BlobLedgerInterface` is what
core's `filestorage:gc` resolves; the deduplicating storage and
`filestorage:deduplicate` are wired with `DbBlobLedger::class` — so rebinding
`BlobLedgerInterface` (a decorator, say) changes `gc` only.
You still bind a `StoreInterface` — a local `FileSystemStore`, or
`rasuvaeff/yii3-filestorage-flysystem` for S3 and friends.

## Migrations

Register by namespace:

```php
// config/common/di/db-migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [['Rasuvaeff\\Yii3FilestorageDb\\Migration']],
    ],
];
```

```bash
./yii migrate:up
```

Three tables: `filestorage_file`, `filestorage_blob` and
`filestorage_blob_reservation`, an index on `filestorage_file`
`(store_name, relative_path)` for the orphan sweep (`M261127000000…`, added in
0.3.0 — an existing installation picks it up with the next `migrate:up`). On
MySQL it indexes the first 191 characters of the path, on PostgreSQL it uses
`varchar_pattern_ops` so that `LIKE 'dir/%'` can use it. MySQL 8 builds it online; on
PostgreSQL a plain `CREATE INDEX` blocks writes while it builds, so for a large
busy table create it first with `CREATE INDEX CONCURRENTLY idx_filestorage_file_store_path
ON filestorage_file (store_name, relative_path varchar_pattern_ops)` — the
migration uses `IF NOT EXISTS` and then only records itself.

`M261128000000…` (0.4.0) switches `filestorage_file.scope_id` to a binary NO
PAD collation on MySQL and MariaDB, whose default collations compare `Acme`,
`acme` and `Acmé` as one tenant: `utf8mb4_0900_bin` on MySQL 8.0.17+,
`utf8mb4_nopad_bin` on MariaDB. Not `utf8mb4_bin` — that one is PAD SPACE and
would make `acme ` and `acme` one tenant, a match MySQL 8's default never
made. MySQL older than 8.0.17 has no such collation and the migration throws
there. It only makes comparison stricter, so it cannot fail on existing rows;
on SQLite and PostgreSQL it does nothing. On MySQL and MariaDB it rebuilds the
table and blocks writes to it meanwhile — see [UPGRADE.md](UPGRADE.md).

`M261226000000…` (0.4.1) widens `filestorage_file.description` and `metadata`
from `TEXT` to `LONGTEXT` on MySQL and MariaDB. `TEXT` ends at 65,535 bytes
there: a longer description or metadata document was refused with error 1406
in strict mode (MariaDB reports 1366 when the part that does not fit is
multi-byte) and cut outside it, while PostgreSQL and SQLite stored it whole. A
column you already widened is left alone, and on PostgreSQL and SQLite the
migration does nothing. It rebuilds the table once and blocks writes to it
meanwhile — see [UPGRADE.md](UPGRADE.md). The code does not depend on it: an
unmigrated table keeps working, with the old limit.

> **`yiisoft/db-migration` ^2.1 is a hard requirement.** On 2.0.x this exact
> registration silently found nothing: namespace resolution matched a
> *neighbouring* namespace as if it were a parent, landed in the core package's
> directory, and `migrate:up` printed "up-to-date", exited 0 and created no
> tables. 2.1.0 carries the fix ([#350](https://github.com/yiisoft/db-migration/pull/350)),
> and this package's integration suite runs the recipe above on every CI build
> rather than trusting it.

## Configuration

```php
// config/common/params.php
return [
    'rasuvaeff/yii3-filestorage-db' => [
        'fileTable' => 'filestorage_file',
        'blobTable' => 'filestorage_blob',
        'blobReservationTable' => 'filestorage_blob_reservation',
        'tablePrefix' => '',
        'globalMaintenanceAccess' => false,
        'deduplication' => [
            'scope' => 'tenant-group',       // tenant-group | tenant | global
            'maxBytes' => 104_857_600,       // a positive number of bytes, or null for no limit
            'reservationTtl' => 'PT15M',     // ISO 8601, positive
            'deleteGracePeriod' => 'PT1H',   // ISO 8601, positive
        ],
    ],
];
```

The prefix is prepended to all three. Names are validated by typed value
objects — `FileTableName`, `BlobTableName`, `BlobReservationTableName` — which
the migrations resolve from the container, so the schema and the queries cannot
disagree about a name. `globalMaintenanceAccess` is the maintenance opt-in
described under [Tenant scoping](#tenant-scoping). `deduplication` is the one
source of the deduplication settings, read by the live path and by
`filestorage:deduplicate` alike — see [Turning it on](#turning-it-on).

## Tenant scoping

Bind `FileScopeProviderInterface` and every statement this package issues gains
a `scope_id` predicate. Leave it unbound and the installation is single-tenant:
no predicate, no cost. The column is compared byte for byte, on MySQL and
MariaDB too — case, accents and trailing spaces count: `Acme`, `acme` and
`acme ` are three tenants. The `M261128…` migration gives `scope_id` a binary
NO PAD collation (`utf8mb4_0900_bin` on MySQL 8.0.17+, `utf8mb4_nopad_bin` on
MariaDB; older MySQL is refused, see [UPGRADE.md](UPGRADE.md)).

```php
// config/common/di/filestorage.php
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;

return [
    FileScopeProviderInterface::class => static fn (TenantContext $tenants): FileScopeProviderInterface
        => new class ($tenants) implements FileScopeProviderInterface {
            public function __construct(private TenantContext $tenants) {}

            public function currentScopeId(): ?string
            {
                return $this->tenants->currentId();
            }
        },
];
```

Only your application knows what a tenant is — from `rasuvaeff/yii3-tenancy`, a
session, a subdomain — so this package cannot bind it for you without being
wrong in every installation that does it differently.

**A bound provider that returns `null` is refused, not obeyed.** Bound means
multi-tenant, and a null there is a tenant that did not resolve — an anonymous
route, a failed lookup, a job started without its context. Every
`DbRepository` method, `DeduplicatingStorage::add()` and
`filestorage:deduplicate` then throw `MissingScopeException` (or, for the
command, exit with an error) rather than drop the predicate. Before 0.4.0 the
predicate was silently dropped there, and `find()`/`remove()` reached every
tenant's rows.

**Global access is an explicit opt-in, for maintenance only.** Core's
`filestorage:gc`, `stat`, `verify` and `backfill-hash` (and `-images`'
`filestorage:images:warm`) read through `MaintenanceRepositoryInterface`, so a
multi-tenant cron job whose tenant does not resolve throws until its entry
point either leaves the provider unbound, or sets `globalMaintenanceAccess` —
see [UPGRADE.md](UPGRADE.md):

```php
// config/console/params.php
return [
    'rasuvaeff/yii3-filestorage-db' => ['globalMaintenanceAccess' => true],
];
```

Then a null scope means "every tenant" for reads, updates and deletes (a new
row still needs a tenant) — but only through the two keys those commands
resolve: `MaintenanceRepositoryInterface` and `BlobLedgerInterface` (`gc`
releases expired rows through the ledger). `RepositoryInterface`,
`DbRepository`, `DbBlobLedger` and the deduplicating storage keep refusing. That
is what makes the console params a safe place for it: Yii3 shares them with
every console process, queue workers included, and a worker without a tenant
still gets `MissingScopeException`, not every tenant's rows. Constructing
`DbRepository(allowGlobalAccess: true)` yourself is the same opt-in, without
that fence.

> **Under `globalMaintenanceAccess` the DI ids `MaintenanceRepositoryInterface`
> and `BlobLedgerInterface` see every tenant.** They exist for core's
> maintenance commands. Application code that runs in a container with the
> flag on — a console command or a queue job of your own — must inject
> `DbRepository` and `DbBlobLedger` (or `RepositoryInterface`), which keep
> refusing a tenant that did not resolve. Injecting one of the two maintenance
> ids there reads, updates and releases other tenants' files.

**No method skips the predicate for a resolved tenant.** Not for downloads, not
for maintenance. A signed download has no ambient tenant, which is the point of
signing it, and the shortcut everyone reaches for — looking up by id with the
filter off — reads any file whose id leaks. Use `ScopedFileResolverInterface`
instead: the scope was authenticated when the token was minted, travels inside
the HMAC, and is matched as a second predicate.

```php
$file = $resolver->findInScope($payload->fileId, $payload->scopeId);
```

`null` is a scope, not the absence of one: it matches `scope_id IS NULL`, which
is what an unscoped application's rows carry. An unscoped token is never a
wildcard — the resolver and the repository agree that null never means "every
tenant" unless the maintenance opt-in says so.

## Deduplication

Two people upload the same file. One object on disk, two rows in the database —
and the object must not disappear when the first row does. `BlobLedgerInterface`
is how that is coordinated; this package is the transactional implementation.

```php
$blob = BlobId::create('upload', $contentAddressedPath);

$reservation = $ledger->reserve($blob, $sha256, $size, $expiresAt);  // claim the key
$store->putIfAbsent($upload, $blob->object, $mediaType);              // publish the bytes
$ledger->commit($reservation, $file, $deleteAfter);                   // row + reference, one transaction
```

On any failure between steps, `release($reservation, $deleteAfter)`. Removal is
`releaseFile($fileId, $deleteAfter)`.

| Rule | Why |
|---|---|
| Shared bytes are **never** deleted inside a request | An object deleted mid-request is one some concurrent add has already decided to reuse. The last release only marks a blob `pending_delete` |
| Only a collector deletes, and only under a lease | Exclusive and expiring, so a worker that dies mid-delete is recovered by the next one stealing the lease rather than blocking forever |
| Every guard is in the statement that acts | A `SELECT` then an `UPDATE` is two moments with a gap, and the gap is where a committed row ends up pointing at deleted bytes |
| Ownership is a `BlobId`, never a content hash | A hash is identical across stores, groups and tenants, so a hash-keyed count lets one tenant delete what another is reading |
| There is no `reference_count` column | A reference *is* a file row with this blob's id, and the guards ask `NOT EXISTS`. A counter is a second source of truth that can drift, and every underflow guard only detects drift after it happens |

States are `writing`, `active`, `pending_delete` and `deleting`. A writer joins
any of them. A `deleting` blob whose lease is still live answers
`BlobBusyException` — retry once the lease expires; after that the writer takes
the blob back (a collector that died under its lease no longer blocks the
content until the next `gc`, and its stale `completeDeletion()` is refused).
`commit()` refuses to activate a blob a collector claimed after the join. A
row that `commit()` moves to another content key schedules the blob it left,
for the `$deleteAfter` the caller passes — the ledger has no grace period of
its own.

The collection pass is `filestorage:gc` (core). Use it; do not write your own.
If you must, the order is **quarantine → `completeDeletion()` → purge, or
restore when refused** — deleting the object before `completeDeletion()` is the
race core 0.9 introduced the quarantine to close: a collector whose lease was
stolen deletes bytes a writer has just re-published, and the refusal comes
after the delete.

```php
$ledger->expireReservations($now, $deleteAfter);         // sweep abandoned writers first

while ($lease = $ledger->claimForDeletion($now, $now->add($leaseTtl))) {
    try {
        // null when no member of the blob existed any more
        $entry = $store->quarantine($store->layout()->deletion($lease->blob->object), $now);
    } catch (StoreException|\InvalidArgumentException) {
        // InvalidArgumentException: the layout refused the key — a
        // configuration mistake, which must not end the run either
        $ledger->abandonDeletion($lease, $retryAfter);   // back off, keep the row

        continue;
    }

    if ($ledger->completeDeletion($lease)) {             // refuses if the blob was revived
        if ($entry !== null) {
            $store->purge($entry);
        }
    } elseif ($entry !== null) {
        $store->restore($entry);                         // keeps a writer's re-publication
    }
}
```

### Turning it on

The protocol above is driven for you by `DeduplicatingStorage`. It is **not**
bound by this package: replacing `StorageInterface` is a root-application
decision, because core owns that key and two vendor packages claiming one is a
`yiisoft/config` `Duplicate key` error by design. So the application opts in:

```php
// config/common/di/filestorage.php
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3FilestorageDb\DedupScope;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorageFactory;

return [
    StorageInterface::class => static fn (
        DeduplicatingStorageFactory $factory,
    ): StorageInterface => $factory->create(),
];
```

The scope, the size cap and the two delays come from the `deduplication`
params above — one `DedupSettings` object that `config/di.php` hands to the
factory and to `filestorage:deduplicate`, so the migration of existing rows
cannot run with other values than uploads do. `maxBytes` is the size above
which an upload keeps a unique object (`null`: no limit), `reservationTtl` how
long an uncommitted write keeps its blob alive, `deleteGracePeriod` how long an
unreferenced blob waits for the collector — keep core's `gc.gracePeriod` at
least that long. A value nobody could have meant — a zero delay, a cap of `0`,
a misspelt key — is an `InvalidConfigException` when the settings are resolved:
with zero grace "scheduled" and "collectable" are one instant, and a writer
joining a blob that is losing its last reference races the collector instead
of being ahead of it.

`create()` takes three optional overrides, each null by default:
`create(?DedupScope $scope, ?string $storeName, ?string $defaultGroup)` — another
sharing boundary than the configured one (pass the same to
`filestorage:deduplicate --scope`), another store than the registry's default,
another group for an `add()` without one.

That override points `StorageInterface` at a facade the factory *builds*, so the
factory cannot ask for `StorageInterface` to get the plain one — it would be
handed the object it is in the middle of constructing. It asks core for
`Storage::class` instead, the concrete id core binds alongside the interface for
exactly this since 0.1.1. Nothing to configure, and the same rule applies to any
decorator you write yourself.

An `add()` without a group goes where core's own facade would send it:
`params['rasuvaeff/yii3-filestorage']['defaultGroup']`, which this package's
wiring hands the factory. A `defaultGroup` passed to `create()` wins; a factory
you construct yourself takes the group as its own `defaultGroup` argument, and
falls back to `common` without one.

`create()` refuses four configurations that would otherwise lose data quietly,
and says what to do instead: a store that does not implement
`ContentAddressableStoreInterface`; a ledger on a different
connection than the repository — which makes `commit()` two transactions rather
than one, so a crash between them leaves a row with no reference or a reference
with no row; content keys the store's layout cannot delete one by one (core's
`LayoutCompatibility`, below); and — with a `FileScopeProviderInterface` bound
and a scope other than `Global` — a key generator that leaves the tenant out of
the key, which would share bytes across tenants under a scope that promises
not to. The last two are checked by `DeduplicatingStorage`'s own constructor,
so a storage built without the factory is refused the same way
(`InvalidConfigException`).

**Isolation on MySQL and MariaDB.** The ledger reads a blob row and then
updates it under a guard that re-checks the row, so it runs its own
transactions as `READ COMMITTED` on the MySQL driver whatever the session
default is. Under REPEATABLE READ, MariaDB 11.6.2+ with
`innodb_snapshot_isolation=ON` (its default) fails that `UPDATE` with error 1020
"Record has changed since last read" whenever another connection changed the
row in between — two simultaneous uploads of one file, or removing a file
while the same bytes are uploaded. Called inside a transaction you already
opened, the level cannot be set (`yiisoft/db` sets it only on the outermost
transaction): there error 1020 surfaces as a `LedgerException` naming the
cause — an `AddException`/`FileNotRemovedException` from `DeduplicatingStorage` — and
you retry your transaction or run it at `READ COMMITTED`. PostgreSQL already
defaults to `READ COMMITTED`; SQLite is left alone. Whoever drops a holder of a
blob locks its row until the end of the transaction, so that of two simultaneous
removals the second sees the first and schedules the blob. Call the ledger in a
`READ COMMITTED` transaction of yours for this to hold: under REPEATABLE READ
PostgreSQL still answers from the old snapshot after the wait. Writes under
`READ COMMITTED` need `binlog_format` `ROW` or `MIXED` (the MySQL and MariaDB
defaults), not `STATEMENT`.

The content key comes from core's `ContentAddressedKeyGeneratorInterface`
(`Sha256KeyGenerator` unless one is bound), and it is given the extension of
the *detected* media type through core's `ExtensionMap` — the same one, with the
same `extensionOverrides`, that names unique files. `Sha256KeyGenerator` ignores
it, so existing keys do not move. For a flat tree such as
`sha/ab/cd/<sha>.<ext>`, bind core's `FlatSha256KeyGenerator` and give the
store `FlatSiblingLayout` — **both, always**. With the default
`DirectoryLayout` a collected blob would take its whole `ab/cd/` directory, and
with it every other blob that shares the first four hex digits, so `create()`
and `filestorage:deduplicate` check the pair with core's
`LayoutCompatibility::assertContentKeys()` and refuse a mismatch
(`InvalidConfigException`) before anything is written:

```php
use Rasuvaeff\Yii3Filestorage\Path\ContentAddressedKeyGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;

return [
    ContentAddressedKeyGeneratorInterface::class => FlatSha256KeyGenerator::class,
];
```

Since core 0.10 the local stores — `FileSystemStore` and
`PublicFileSystemStore` — are content-addressable, so `create()` accepts them
too. A single-tenant site that keeps one flat pool under its web root:

```php
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\PublicFileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\Layout\FlatSiblingLayout;

$store = new PublicFileSystemStore(
    new FileSystemStore(
        name: 'public',
        rootPath: '/app/public/uploads',
        streamFactory: $streams,
        quarantinePath: '/app/runtime/quarantine',
        layout: new FlatSiblingLayout(),
        ownedPrefixes: ['blobs', 'avatars'],
    ),
    baseUrl: '/uploads',
    webRoot: '/app/public',
);
// bound as ContentAddressedKeyGeneratorInterface: keys become blobs/ab/cd/<sha>.<ext>
$keys = new FlatSha256KeyGenerator(prefix: 'blobs');
```

The prefix replaces the scope, tenant included — which is why it is refused
once a `FileScopeProviderInterface` is bound (see the table below).

`filestorage:deduplicate` takes the same generator and the same `ExtensionMap`,
and derives the extension from the media type the row records — the one
detected when the file was added — so a migrated row lands exactly where a live
`add()` of the same bytes would.

Everything the consumer sees is unchanged. `add()` still returns a `File` with
its own id, group, description and metadata; two uploads of the same bytes just
end up pointing at one object. Above `deduplication.maxBytes` an upload silently takes
the unique path — the content key *is* the hash, so it cannot be chosen without
reading the whole body, and that read is not worth an unbounded second pass. It
stays in the deduplicating store, and `remove()` deletes its bytes, exactly as
the base facade would; shared bytes are only ever deleted by the collector. A
body that declares no length is also stopped at the group's `maxBytes` while it
is hashed, with the base facade's `UploadSizeException`.

**`add()` can throw `BlobBusyException`.** It happens when the same content is
uploaded while `filestorage:gc` is deleting that very blob. No row was saved,
and the package does not retry: how long a request may wait is the
application's decision. The collector normally holds a blob only while it moves
the object into the quarantine, so a few short attempts are enough. If the
collector crashed, the blob stays busy until its lease expires (5 minutes in
`filestorage:gc`): stop after a bounded number of attempts and ask the client
to retry, `503` in HTTP terms.

```php
for ($attempt = 1; ; ++$attempt) {
    try {
        $file = $storage->add($upload(), groupName: 'photos'); // a closure: a fresh Upload each time
        break;
    } catch (BlobBusyException $busy) {
        if ($attempt === 5) {
            throw $busy;
        }

        usleep(200_000);
    }
}
```

**Links minted outside the tenant's request.** With deduplication on,
`StorageInterface` resolves to `DeduplicatingStorage`, which implements core's
`ProxyUrlAwareStorageInterface`: `$storage->withProxyUrls($urls->forScope($tenantId))->urlFor($file)`
(`-web`'s `HmacProxyUrlGenerator::forScope()`) returns the same decorator over a
base facade minting through the pinned generator — ledger, store and keys
shared. It hands the call on to the wrapped facade, so that one has to
implement `ProxyUrlAwareStorageInterface` too — core's `Storage` does, and so
can a decorator of your own in between; anything else is an
`InvalidConfigException` naming the class, not a link minted through the
unpinned generator.

**What `remove()` throws.** `false` when there was no such file. Core's
`FileNotRemovedException` when nothing was removed — the release failed, the
row and its bytes are both still there. `RemoveException` only for the other
half: the row is gone and the object of a unique-path row could not be deleted,
an orphan for `filestorage:gc --orphans`. A release can land although it failed,
when only the reply to COMMIT is lost, so the row is read again to tell. When it
cannot be read either, the failure of the database reaches you as it is.

### What it does not do

| Expectation | Reality | Instead |
|---|---|---|
| Existing `blobs/ab/cd/<sha>.<ext>` addresses kept by a multi-tenant installation | `new FlatSha256KeyGenerator(prefix: 'blobs')` replaces the `sha/<tenant>/<group>` prefix, and with it the tenant — refused under a bound provider unless the scope is `Global` | Single-tenant (no provider bound): the prefixed generator with `FlatSiblingLayout`. Otherwise a generator that keeps the tenant in the key |
| Adopting objects already at their content key without copying | There is no `filestorage:adopt`; `filestorage:deduplicate` reads, hashes and re-publishes every row | `filestorage:deduplicate`; or a command of your own over `BlobLedgerInterface` — `reserve()`, then `commit()` with the row — when the SHA-256 and the size of every object are already known |
| Equal bytes shared across groups | The default `TenantGroup` puts the group into the key | `DedupScope::Global` (or `Tenant`), see below |

### How widely bytes are shared

`DedupScope` is a security choice, not a space/CPU dial:

| Scope | Pool | When |
|---|---|---|
| `TenantGroup` *(default)* | per tenant, per group | Always safe. The only one appropriate for untrusted tenants |
| `Tenant` | per tenant | One tenant's groups share; tenants stay apart |
| `Global` | everything | Saves the most space, and **discloses content existence across tenants** |

The disclosure is real: whoever uploads a file learns from the write timing, and
from a quota that does not move, whether that exact content already existed.
Between one tenant's own files that says nothing new. Across tenants it is an
oracle — upload a suspected document, see whether it was "already there".

### Enabling it on data that already exists

`filestorage:backfill-hash` (core) computes integrity hashes and stops there — it
deliberately does not pretend that existing random paths became shared. Moving
them is `filestorage:deduplicate`, which this package ships:

```bash
./yii filestorage:deduplicate                      # a report, changes nothing
./yii filestorage:deduplicate --apply --limit=500
./yii filestorage:deduplicate --apply --limit=500 --after=<the last id it printed>
./yii filestorage:gc --orphans --apply             # reclaim what the rows used to point at
```

| Option | Default | Notes |
|---|---|---|
| `--apply` | off | Without it nothing is written |
| `--scope` | the `deduplication.scope` param | **Must be** the scope the running storage uses, which the default is. Pass it only when the application overrides the scope in `create()`; a mismatch lands every migrated row on a key no future upload will ever join |
| `--store` | the default store | Must implement `ContentAddressableStoreInterface`, or the command refuses before reading anything |
| `--after` / `--limit` | — / 1000 | Cursor and batch size. The command prints the last id it reached. `--limit` is a positive whole number |
| `--max-bytes` | the `deduplication.maxBytes` param | Rows above it keep their unique object, exactly as a live `add()` would. A positive whole number; "no limit" is `maxBytes => null` in the params, not an option value |

`--limit` and `--max-bytes` mean what they mean in core's commands: a positive
whole number. `0`, a negative number and anything that is not a number
(`100MB`) are refused with `--<option> must be a positive whole number` before
a row is read — zero used to lift the cap in one and mean "one row" in the
other.

Per row it reads the object, hashes it, reserves the content key, publishes with
`putIfAbsent()`, and repoints the row in the transaction that records the
reference — the same protocol a live `add()` uses, so a crash anywhere leaves
either the old row or the new one, never a row pointing at nothing. The
application may keep running: only the columns that describe the bytes change,
so an edit made meanwhile stays, and a row that was removed or moved since it
was read fails (`failed <id>: … was removed or moved while it was being
migrated`) instead of coming back. An application that itself saves a `File` it
read before the migration writes the old path back; the row then keeps its old
object, and the next run moves it again. A second run over the same range is a no-op: a
row already at its content key is recognised and skipped. A run with a
different key — another `--scope`, key generator or `extensionOverrides` —
moves already-shared rows again, and schedules the blob each row
left, so `filestorage:gc` collects it after the grace period.

A read that returns nothing before the end of the object — a stalled source —
fails that row (`failed <id>: …`) before anything is reserved: the row keeps its
object, hash and size, and the run goes on to the summary and the resume
cursor. A live `add()` answers the same condition with core's
`UploadFailedException`, thrown as it is and having written nothing: there the
body is the client's upload, here it is an object read back from a store.

**The old object is left behind on purpose.** It becomes an orphan the moment
its row is repointed, and `filestorage:gc --orphans --apply` reclaims it once
in-flight reads have drained. Deleting it inside the migration would race the
readers still holding the old path.

**The tenant scope is the ambient one.** Rows come from `DbRepository`, which
filters by whatever `FileScopeProviderInterface` reports, and the content key
mixes that same scope in — so a multi-tenant installation runs this once per
tenant, with the tenant established the way its other CLI jobs establish it. The
scope in force is printed before any work starts, and a bound provider with no
tenant is refused — even under the maintenance opt-in, which would page every
tenant's rows into one pool. With **no** provider bound the command cannot tell
tenants apart, so it refuses while any row carries a `scope_id`, unless
`--scope=global` pools them on purpose.

**Under tenancy the reclaim step moves.** `filestorage:gc --orphans` refuses
while a `FileScopeProviderInterface` is bound — a tenant-filtered set of rows
cannot prove an object unreferenced, so the sweep would classify every other
tenant's objects as orphans. Run the migration once per tenant as above, then
the sweep **once**, from a maintenance entry point that leaves the scope
provider unbound. The command says so in its closing line rather than leaving
you to discover it at the refusal.

## Maintenance

`DbRepository` implements `MaintenanceRepositoryInterface`, so a long job pages
by id and resumes where it stopped:

```php
$afterId = null;
do {
    $page = iterator_to_array($repository->files($afterId, limit: 500), false);
    foreach ($page as $file) {
        // …
        $afterId = $file->id;
    }
} while ($page !== []);
```

The cursor keeps the tenant predicate. A third argument narrows the walk to
groups — `files($afterId, 500, ['avatars', 'documents'])` is
`group_name IN (...)`, compared byte for byte on every engine; `null` is every
group, and an empty list is no rows at all, answered without a statement.

`DbRepository` also implements core's `BatchRepositoryInterface`:
`findMany(list<string> $ids): list<File>` reads a list page of files in one
statement per 500 ids, scoped like `find()` — an id that does not exist and an
id of another tenant are both simply absent from the answer.

`referencedPaths($storeName, $directories)` is what `filestorage:gc --orphans`
asks once per listing page: the paths of the store's rows that live in any of
the given directories. It runs one parameterized statement per 200 directories
(`relative_path LIKE '<dir>/%' ESCAPE '!'` or equal to a root-level path), takes
`_` and `%` in a directory literally — with an escape character declared in the
statement, so MySQL's `NO_BACKSLASH_ESCAPES` mode does not turn them back into
wildcards — and then compares the store and the directory exactly in PHP — MySQL's default collation would otherwise answer for `A/x` when
asked about `a`. It keeps the tenant predicate too, which is one more reason the
sweep runs from an entry point with no scope provider bound.

`findMany($ids)` reads a batch of rows in one statement per 500 ids, scoped like
`find()`; ids that do not exist or belong to another tenant are absent from the
result.

`DbBlobLedger` implements core's optional `BlobLedgerBatchLookupInterface`:
`filestorage:gc` asks it about every object of a quarantine page with one
`findMany($blobs)` — one statement per 500 blobs, the blob rows with their
reference and reservation counts as correlated subqueries — instead of three
statements per object. The answer is what `find()` would give for each blob,
unknown blobs left out.

## Storage format

| Decision | Why |
|---|---|
| Timestamps are `Y-m-d\TH:i:s.uP` text, normalised to UTC | Microseconds survive (a truncating column would break `File`'s round-trip contract), and the ledger compares deadlines as strings — which only agrees with chronological order when every row carries the same offset |
| `metadata` is JSON in a text column | The shape is a flat `array<string, scalar\|null>` and nothing queries inside it, so a native JSON column would buy nothing and cost portability. `LONGTEXT` on MySQL and MariaDB since 0.4.1, like `description`: plain `TEXT` ends at 65,535 bytes there |
| `save()` is a scoped update falling through to an insert, not an upsert | An upsert matches on the primary key alone, so another tenant's row would be silently taken over. Ids are unguessable, but "unguessable" is not a boundary |
| A file id is matched byte for byte on every engine | MySQL's and MariaDB's default collations ignore case and accents (MariaDB's also trailing spaces), so `find('ABC')` used to return the row `abc`, `delete('ABC')` removed it and `save()` of `ABC` overwrote it. Every statement that picks a row by id now adds `CAST(id AS BINARY) = :id` beside `id = :id` on the MySQL driver; the plain predicate still resolves through the primary key. The column keeps its collation — `filestorage_attachment.file_id` references it |
| On MySQL and MariaDB two ids that differ only in case cannot both exist | The primary key still compares by the column's collation. Saving `ABC` while `abc` exists leaves `abc` untouched and throws `Exception\FileIdConflictException` (`add()` wraps it in `AddException`) — the same exception as for an id that belongs to another tenant, with the driver's `IntegrityException` as the previous one. PostgreSQL and SQLite store both. The bundled id generators produce lowercase UUIDs, so only a custom `IdGeneratorInterface` can run into it |
| An id that is taken is `FileIdConflictException`, and only that | `yiisoft/db` raises one `IntegrityException` for every constraint. A duplicate primary key is recognised by what the driver itself reports — MySQL and MariaDB: code 1062 on the key `PRIMARY`; PostgreSQL: SQLSTATE `23505` on a `…_pkey` constraint; SQLite: `UNIQUE constraint failed: <table>.id` — and renamed. Every other integrity violation (a unique index of your own, a NOT NULL column) and every other driver failure passes through unchanged |
| The tenant segment of a content key is 32 hex characters of SHA-256 | `sha/<tenant>/<group>/…`: the tenant id is hashed because it may be an email or anything else a path cannot hold, and two tenants on one segment would share a pool — so it is 128 bits of a hash nobody can aim. Before 0.5.0 it was 16 characters of xxh128; see [UPGRADE.md](UPGRADE.md) |
| A malformed row is an exception, not a coerced `File` | `InvalidFileRowException`. Coercing until `File::create()` stops refusing turns a corrupted row into a plausible record pointing at the wrong object |
| The blob primary key is `sha256(store:path)` | A unique index over the pair would need the whole 512-character path in the key (a prefix cannot enforce uniqueness), which MySQL refuses under the `COMPACT` row format, and a derived key makes two writers racing to create one blob collide on the primary key instead of producing two rows |

## Examples

Runnable, self-contained, no server needed — see [`examples/`](examples/).

## Development

No PHP or Composer on the host; everything runs in Docker.

```bash
make build            # validate, normalize, require-checker, cs, psalm, test
make test-integration # the documented migration recipe, executed
make cs-fix
make mutation
make release-check
```

`make test-integration` runs on SQLite. The same suite runs against MySQL or
PostgreSQL when `FILESTORAGE_TEST_DB` names one (CI does both) — the ledger
concurrency cases then use two server connections, on MySQL under
`NO_BACKSLASH_ESCAPES,ANSI_QUOTES`; the image needs `pdo_mysql`/`pdo_pgsql`,
which `composer:2` lacks:

```bash
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=3306 \
  <php-image-with-pdo_mysql-and-pdo_pgsql> vendor/bin/testo --suite=Integration
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
