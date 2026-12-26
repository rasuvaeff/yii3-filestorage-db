<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobState;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageDb\DbBlobLedger;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\DbScopedFileResolver;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorage;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorageFactory;
use Rasuvaeff\Yii3FilestorageDb\DuplicateId;
use Rasuvaeff\Yii3FilestorageDb\ExactId;
use Rasuvaeff\Yii3FilestorageDb\Exception\FileIdConflictException;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000000CreateFilestorageFileTable;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000001CreateFilestorageBlobTables;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261127000000AddFilestorageFileStorePathIndex;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261128000000MakeFilestorageFileScopeIdCaseSensitive;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261226000000WidenFilestorageFileTextColumns;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\ContentAddressableInMemoryStore;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\FixedScope;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\ServerDatabase;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception as DbException;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\Clock\StaticClock;

/**
 * The migrations and the whole ledger lifecycle on MySQL and PostgreSQL.
 *
 * Everything else in this package runs on SQLite, which accepts SQL the other
 * engines reject. The first `remove()` of a deduplicated file once failed on
 * both of them — the `NOT EXISTS` guard selected `'1'`, which `yiisoft/db`
 * quotes as a column name — while every SQLite test stayed green. So this
 * drives every statement the ledger issues, not only the DDL: two adds of the
 * same bytes, both removes, a released and a revived reservation, an expired
 * reservation, a claimed, abandoned, re-claimed and completed deletion, and
 * both migrations down.
 *
 * Runs only when `FILESTORAGE_TEST_DB` names a live server; the ungated
 * `database-integration` matrix job in CI supplies both.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    private const array TABLES = ['filestorage_blob_reservation', 'filestorage_blob', 'filestorage_file'];

    public function migrationsAndTheLedgerLifecycleWorkOnTheConfiguredDatabase(): void
    {
        $database = ServerDatabase::engine();

        if ($database === null) {
            Assert::true(getenv('FILESTORAGE_TEST_DB') === false || getenv('FILESTORAGE_TEST_DB') === '');

            return;
        }

        $db = ServerDatabase::connect($database);

        try {
            $this->dropTables($db);

            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            $files = new M260807000000CreateFilestorageFileTable();
            $blobs = new M260807000001CreateFilestorageBlobTables();
            $storePath = new M261127000000AddFilestorageFileStorePathIndex();
            $scopeCase = new M261128000000MakeFilestorageFileScopeIdCaseSensitive();
            $files->up($builder);
            $blobs->up($builder);
            $storePath->up($builder);
            $scopeCase->up($builder);
            $this->textColumnsAreWidenedOnceAndNeverNarrowed($database, $db, $builder);

            foreach (self::TABLES as $table) {
                Assert::notNull($db->getTableSchema($table, true), "{$table} was not created");
            }
            Assert::true(
                \in_array('idx_filestorage_file_store_path', $this->indexNames($db), strict: true),
                'the store/path index was not created',
            );

            $this->deduplicatedAddsAndRemoves($db);
            $this->reservationsAndCollection($db);
            $this->tenantsDifferingInCaseOrTrailingSpaceAreApart($db);
            $this->fileIdsAreComparedByteForByte($database, $db);
            $this->onlyADuplicateIdIsAnIdConflict($db);
            $this->groupsAreComparedByteForByte($db);
            $this->referencedPaths($db);
            if ($database !== 'pgsql') {
                // `LIKE` without `ESCAPE` on MySQL relies on the backslash
                // being the escape character, which this mode switches off:
                // a directory with `_` then found nothing, and the orphan
                // sweep quarantined bytes live rows point at
                $db->createCommand("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')")->execute();
                $this->referencedPaths($db);
                $db->createCommand('SET SESSION sql_mode = DEFAULT')->execute();
            }

            $scopeCase->down($builder);
            $storePath->down($builder);
            Assert::false(
                \in_array('idx_filestorage_file_store_path', $this->indexNames($db), strict: true),
                'the store/path index was not dropped',
            );
            $blobs->down($builder);
            $files->down($builder);

            foreach (self::TABLES as $table) {
                Assert::null($db->getTableSchema($table, true), "{$table} was not dropped");
            }
        } finally {
            $this->dropTables($db);
            $db->close();
        }
    }

    /**
     * Two adds of identical content share one object; removing the first
     * leaves the blob active, removing the second schedules it, and a
     * collector claims and deletes it once the grace period is over.
     */
    private function deduplicatedAddsAndRemoves(ConnectionInterface $db): void
    {
        $clock = new StaticClock($this->at('00:00'));
        $repository = new DbRepository($db);
        $ledger = new DbBlobLedger(db: $db, repository: $repository, clock: $clock);
        $http = new Psr17Factory();
        $store = new ContentAddressableInMemoryStore(new InMemoryStore('upload', $http, $clock));
        $storage = $this->storage($repository, $ledger, $store, $clock);

        $first = $storage->add(Upload::fromStream($http->createStream('hello'), 'a.txt', $http));
        $second = $storage->add(Upload::fromStream($http->createStream('hello'), 'b.txt', $http));
        $blob = BlobId::create('upload', $first->relativePath);

        Assert::same($second->relativePath, $first->relativePath);
        Assert::same($store->writeCount(), 1);
        Assert::same($ledger->find($blob)?->referenceCount, 2);
        Assert::same($ledger->find($blob)?->size, 5);
        // the batch lookup gc uses: one statement with correlated counts
        Assert::equals(
            $ledger->findMany([BlobId::create('upload', 'sha/00/00/none'), $blob]),
            [$blob->key() => $ledger->find($blob)],
        );

        // re-setting the hash a row already holds still finds the row
        Assert::true($repository->updateContentHash($second->id, (string) $second->contentHash));
        Assert::false($repository->updateContentHash('missing', (string) $second->contentHash));

        Assert::true($storage->remove($first->id));
        Assert::null($repository->find($first->id));
        Assert::same($ledger->find($blob)?->state, BlobState::Active);
        Assert::same($ledger->find($blob)?->referenceCount, 1);

        Assert::true($storage->remove($second->id));
        Assert::false($storage->remove($second->id));
        Assert::same($ledger->find($blob)?->state, BlobState::PendingDelete);
        Assert::same($ledger->find($blob)?->deleteAfter?->format('H:i'), '01:00');

        Assert::null($ledger->claimForDeletion($this->at('00:30'), $this->at('00:35')));

        $lease = $ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));
        Assert::same($lease?->blob->key(), $blob->key());
        Assert::same($ledger->find($blob)?->state, BlobState::Deleting);
        Assert::true($ledger->completeDeletion($lease));
        Assert::null($ledger->find($blob));
    }

    /**
     * The paths a writer that never commits takes: an explicit release, a
     * revival of a scheduled blob, a reservation left to expire, and a
     * collector that abandons its lease before another one finishes the job.
     */
    private function reservationsAndCollection(ConnectionInterface $db): void
    {
        $repository = new DbRepository($db);
        $ledger = new DbBlobLedger(db: $db, repository: $repository, clock: new StaticClock($this->at('00:00')));
        $blob = BlobId::create('upload', 'sha/2c/f2/original');
        $hash = hash('sha256', 'orphan');

        $reservation = $ledger->reserve($blob, $hash, 6, $this->at('00:10'));
        Assert::same($ledger->find($blob)?->state, BlobState::Writing);
        Assert::same($ledger->find($blob)?->reservationCount, 1);
        Assert::same($ledger->findMany([$blob])[$blob->key()]->reservationCount, 1);

        $ledger->release($reservation, $this->at('01:00'));
        Assert::same($ledger->find($blob)?->state, BlobState::PendingDelete);
        Assert::same($ledger->find($blob)?->reservationCount, 0);

        // joining a scheduled blob revives it, with nothing committed yet
        $ledger->reserve($blob, $hash, 6, $this->at('00:10'));
        Assert::same($ledger->find($blob)?->state, BlobState::Writing);
        Assert::null($ledger->claimForDeletion($this->at('02:00'), $this->at('02:05')));

        Assert::same($ledger->expireReservations($this->at('00:05'), $this->at('00:30')), 0);
        Assert::same($ledger->expireReservations($this->at('00:20'), $this->at('00:30')), 1);
        Assert::same($ledger->find($blob)?->state, BlobState::PendingDelete);
        Assert::same($ledger->find($blob)?->reservationCount, 0);

        $abandoned = $ledger->claimForDeletion($this->at('00:30'), $this->at('00:35'));
        Assert::notNull($abandoned);
        Assert::true($ledger->abandonDeletion($abandoned, $this->at('02:00')));
        Assert::false($ledger->completeDeletion($abandoned));
        Assert::same($ledger->find($blob)?->state, BlobState::PendingDelete);
        Assert::null($ledger->claimForDeletion($this->at('01:00'), $this->at('01:05')));

        $lease = $ledger->claimForDeletion($this->at('02:00'), $this->at('02:05'));
        Assert::notNull($lease);
        Assert::true($ledger->completeDeletion($lease));
        Assert::null($ledger->find($blob));
    }

    /**
     * The orphan sweep's lookup, on the engines whose `LIKE` and collation
     * differ from SQLite's: MySQL compares `=` and `LIKE` case-insensitively
     * by default, so the case variant comes back from the server and has to
     * be dropped by the exact comparison. A 512-character path goes past the
     * MySQL index prefix.
     */
    private function referencedPaths(ConnectionInterface $db): void
    {
        $repository = new DbRepository($db);
        $long = 'g/' . str_repeat('x', 500);
        $rows = [
            'r1' => 'g/ab/cd/k1/original',
            'r2' => 'g/ab/cd/k1/thumb.webp',
            'r3' => 'g/ab/cd/k1/sub/deeper',
            'r4' => 'G/AB/CD/K1/original',
            'r5' => 'a_b/original',
            'r6' => 'axb/original',
            'r9' => 'user_avatars/ab/cd/k1/original',
            'r10' => '50%!/x',
            'r11' => '50x!/x',
            'r7' => 'root.txt',
            'r8' => $long . '/original',
        ];
        foreach ($rows as $id => $path) {
            $repository->save(File::create(
                id: $id,
                storeName: 'upload',
                groupName: 'common',
                relativePath: $path,
                originalName: 'a.txt',
                size: 1,
                createdAt: $this->at('00:00'),
            ));
        }

        $paths = $repository->referencedPaths(
            'upload',
            ['g/ab/cd/k1', 'a_b', 'root.txt', $long, 'user_avatars/ab/cd/k1', '50%!'],
        );
        sort($paths);

        $expected = [
            'a_b/original',
            'g/ab/cd/k1/original',
            'g/ab/cd/k1/thumb.webp',
            $long . '/original',
            'root.txt',
            'user_avatars/ab/cd/k1/original',
            '50%!/x',
        ];
        sort($expected);

        Assert::same($paths, $expected);
        Assert::same($repository->referencedPaths('upload', ['ROOT.TXT', 'g/ab/cd/k2']), []);
        Assert::same($repository->referencedPaths('other', ['g/ab/cd/k1']), []);

        foreach (array_keys($rows) as $id) {
            $repository->delete($id);
        }
    }

    /**
     * MySQL's default collation compares `Acme` and `acme` — and `acme` and
     * `acmé` — as equal, which made two tenants one for every scoped
     * statement. The scope column is compared byte for byte — trailing spaces
     * included: `utf8mb4_bin` is PAD SPACE, so it made `acme ` and `acme` one
     * tenant, a match MySQL 8's NO PAD default had never made.
     */
    private function tenantsDifferingInCaseOrTrailingSpaceAreApart(ConnectionInterface $db): void
    {
        $scope = new FixedScope('Acme');
        $repository = new DbRepository($db, scopes: $scope);
        $repository->save(File::create(
            id: 'tenant-row',
            storeName: 'upload',
            groupName: 'common',
            relativePath: 'g/tenant-row',
            originalName: 'a.txt',
            size: 1,
            createdAt: $this->at('00:00'),
        ));

        Assert::true((new DbRepository($db))->hasTenantRows());

        foreach (['acme', 'ACME', 'Acmé', 'Acme ', 'Acme  '] as $other) {
            $scope->switchTo($other);
            Assert::null($repository->find('tenant-row'), "tenant \"{$other}\" must not see the row of \"Acme\"");
            Assert::false($repository->hasTenantRows());
            Assert::false($repository->delete('tenant-row'));
        }

        Assert::null((new DbScopedFileResolver($db))->findInScope('tenant-row', 'acme'));
        Assert::null((new DbScopedFileResolver($db))->findInScope('tenant-row', 'Acme '));

        $scope->switchTo('Acme');
        Assert::true($repository->delete('tenant-row'));
    }

    /**
     * `TEXT` ends at 65,535 bytes on MySQL and MariaDB: a longer description or
     * metadata document is refused there in strict mode (error 1406; MariaDB
     * says 1366 when the part that does not fit is multi-byte) while
     * PostgreSQL stores it. The table as 0.4.0 left it keeps working — the
     * code does not depend on the migration — and after it 70,000 bytes
     * survive on every engine. A column widened by hand is not rebuilt, and
     * the way down never narrows.
     *
     * @param 'mysql'|'mariadb'|'pgsql' $database
     */
    private function textColumnsAreWidenedOnceAndNeverNarrowed(
        string $database,
        ConnectionInterface $db,
        MigrationBuilder $builder,
    ): void {
        $widen = new M261226000000WidenFilestorageFileTextColumns();
        $repository = new DbRepository($db);
        // two bytes a character: the limit is in bytes
        $long = str_repeat('я', 35_000);
        $type = static fn(string $column): ?string => $db
            ->getTableSchema('filestorage_file', true)
            ?->getColumn($column)
            ?->getDbType();

        $repository->save($this->file('wide', 'g/wide', description: 'short', metadata: ['alt' => 'cat']));
        Assert::same($repository->find('wide')?->description, 'short');

        if ($database !== 'pgsql') {
            // ASCII on purpose: MariaDB answers 1406 only when the part that
            // does not fit is single-byte, and 1366 ("Incorrect string value")
            // when it is not. Both are refusals; this pins the documented one.
            $tooLong = str_repeat('x', 70_000);
            foreach ([['description' => $tooLong], ['metadata' => ['alt' => $tooLong]]] as $columns) {
                $refused = '';

                try {
                    $repository->save($this->file('wide', 'g/wide', ...$columns));
                } catch (DbException $e) {
                    $refused = substr($e->getMessage(), 0, 200);
                }
                Assert::string($refused)->contains('1406');
            }
            Assert::same($repository->find('wide')?->description, 'short');

            $db->createCommand('ALTER TABLE filestorage_file MODIFY description MEDIUMTEXT NULL')->execute();
            $widen->up($builder);
            Assert::same($type('description'), 'mediumtext');
            Assert::same($type('metadata'), 'longtext');
            $db->createCommand(
                'ALTER TABLE filestorage_file MODIFY description TEXT NULL, MODIFY metadata TEXT NOT NULL',
            )->execute();
        }

        $widen->up($builder);
        $widen->down($builder);

        $expected = $database === 'pgsql' ? 'text' : 'longtext';
        Assert::same($type('description'), $expected);
        Assert::same($type('metadata'), $expected);
        Assert::false($db->getTableSchema('filestorage_file', true)?->getColumn('description')?->isNotNull());
        Assert::true($db->getTableSchema('filestorage_file', true)?->getColumn('metadata')?->isNotNull());

        // the row written before the migration is still there, whole
        Assert::same($repository->find('wide')?->metadata, ['alt' => 'cat']);

        $repository->save($this->file('wide', 'g/wide', description: $long, metadata: ['alt' => $long]));
        Assert::same($repository->find('wide')?->description, $long);
        Assert::same($repository->find('wide')?->metadata, ['alt' => $long]);
        Assert::true($repository->delete('wide'));
    }

    /**
     * `filestorage_file.id` carries the table's default collation, which on
     * MySQL and MariaDB folds case and accents (and, on MariaDB, trailing
     * spaces). `find('ABC')` returned the row `abc`, `delete('ABC')` removed
     * it, and saving a file with the id `ABC` overwrote it. Every lookup is
     * exact now. What the engines still differ in: PostgreSQL stores `ABC`
     * beside `abc`, MySQL and MariaDB refuse it on the primary key — loudly.
     *
     * @param 'mysql'|'mariadb'|'pgsql' $database
     */
    private function fileIdsAreComparedByteForByte(string $database, ConnectionInterface $db): void
    {
        $repository = new DbRepository($db);
        $resolver = new DbScopedFileResolver($db);
        $ledger = new DbBlobLedger(db: $db, repository: $repository, clock: new StaticClock($this->at('00:00')));
        $blob = BlobId::create('upload', 'g/lower');
        $hash = hash('sha256', 'other');

        $repository->save($this->file('abc', 'g/lower'), $blob);
        $repository->save($this->file('unrelated', 'g/unrelated'));
        $blobRowId = $repository->findBlobRowId('abc');
        Assert::notNull($blobRowId);

        foreach (['ABC', 'Abc', 'ábc', 'abc '] as $other) {
            $label = "\"{$other}\" is not \"abc\"";

            Assert::null($repository->find($other), $label);
            Assert::same($repository->findMany([$other]), [], $label);
            Assert::null($repository->findBlobRowId($other), $label);
            Assert::null($resolver->findInScope($other, null), $label);
            Assert::false($repository->updateContentHash($other, $hash), $label);
            Assert::false($ledger->releaseFile($other, $this->at('01:00')), $label);
            Assert::false($repository->delete($other), $label);

            $collided = false;

            try {
                $repository->save($this->file($other, 'g/other'));
            } catch (FileIdConflictException $e) {
                // the family's exception, the driver's beneath it
                Assert::instanceOf($e->getPrevious(), IntegrityException::class, $label);
                $collided = true;
            }

            if ($other === 'ABC') {
                Assert::same($collided, $database !== 'pgsql', 'only the MySQL family refuses the second id');
            }

            // refused or stored beside it — never written over
            $kept = $repository->find('abc');
            Assert::same($kept?->id, 'abc', $label);
            Assert::same($kept?->relativePath, 'g/lower', $label);
            Assert::null($kept?->contentHash, $label);
            Assert::same($repository->findBlobRowId('abc'), $blobRowId, $label);

            if (!$collided) {
                Assert::same($repository->find($other)?->relativePath, 'g/other', $label);
                Assert::true($repository->delete($other), $label);
                Assert::notNull($repository->find('abc'), $label);
            }
        }

        $scope = new FixedScope('acme');
        $scoped = new DbRepository($db, scopes: $scope);
        $scoped->save($this->file('scoped', 'g/scoped'));
        Assert::null($scoped->find('SCOPED'));
        Assert::false($scoped->delete('SCOPED'));
        Assert::null($resolver->findInScope('SCOPED', 'acme'));
        Assert::same($resolver->findInScope('scoped', 'acme')?->id, 'scoped');

        if ($database !== 'pgsql') {
            // the binary comparison rides beside the indexed one: the row is
            // still found through the primary key, not by scanning the table
            $table = $db->getQuoter()->quoteTableName('filestorage_file');
            $where = static fn(string $id): string => substr(
                (new Query($db))->where(ExactId::condition($db, $id))->createCommand()->getRawSql(),
                offset: \strlen('SELECT * '),
            );

            foreach (
                [
                    "SELECT * FROM {$table} {$where('abc')}",
                    "SELECT * FROM {$table} {$where('scoped')} AND scope_id = 'acme'",
                    "UPDATE {$table} SET content_hash = NULL {$where('abc')}",
                    "DELETE FROM {$table} {$where('abc')}",
                ] as $statement
            ) {
                /** @var array<string, mixed>|null $plan */
                $plan = $db->createCommand('EXPLAIN ' . $statement)->queryOne();
                Assert::same($plan['key'] ?? null, 'PRIMARY', $statement);
            }
        }

        Assert::true($scoped->delete('scoped'));
        Assert::true($repository->delete('unrelated'));
        Assert::true($repository->delete('abc'));
    }

    /**
     * `save()` renames exactly one driver failure: the insert of an id that
     * is taken. Each engine says it differently — MySQL and MariaDB by code
     * 1062 on the key `PRIMARY`, PostgreSQL by SQLSTATE 23505 on a `…_pkey`
     * constraint — and `yiisoft/db` raises the same `IntegrityException` for
     * a NOT NULL column or any other unique index, which must stay what the
     * driver said. Inside a transaction too: PostgreSQL has aborted it by
     * then, so the answer cannot come from asking the database again.
     */
    private function onlyADuplicateIdIsAnIdConflict(ConnectionInterface $db): void
    {
        $scope = new FixedScope('tenant-a');
        $scoped = new DbRepository($db, scopes: $scope);
        $scoped->save($this->file('conflict', 'g/conflict'));
        $scope->switchTo('tenant-b');

        foreach (
            [
                'plain' => static fn() => $scoped->save(File::create(
                    id: 'conflict',
                    storeName: 'upload',
                    groupName: 'common',
                    relativePath: 'g/theirs',
                    originalName: 'theirs.txt',
                    size: 1,
                    createdAt: new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
                )),
                'inside a transaction' => static fn() => $db->transaction(
                    static fn() => $scoped->save(File::create(
                        id: 'conflict',
                        storeName: 'upload',
                        groupName: 'common',
                        relativePath: 'g/theirs',
                        originalName: 'theirs.txt',
                        size: 1,
                        createdAt: new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
                    )),
                ),
            ] as $how => $save
        ) {
            $conflict = null;

            try {
                $save();
            } catch (FileIdConflictException $e) {
                $conflict = $e;
            }

            Assert::instanceOf($conflict?->getPrevious(), IntegrityException::class, $how);
        }

        $scope->switchTo('tenant-a');
        Assert::same($scoped->find('conflict')?->originalName, 'a.txt');

        // the classifier on what the server itself answers
        $raw = static function (array $row) use ($db): ?IntegrityException {
            try {
                $db->createCommand()->insert('filestorage_file', $row)->execute();
            } catch (IntegrityException $e) {
                return $e;
            }

            return null;
        };
        $row = [
            'id' => 'conflict',
            'store_name' => 'upload',
            'group_name' => 'common',
            'relative_path' => 'g/raw',
            'original_name' => 'raw.txt',
            'size' => 1,
            'metadata' => '{}',
            'created_at' => '2026-01-01T00:00:00.000000+00:00',
            'updated_at' => '2026-01-01T00:00:00.000000+00:00',
        ];
        $duplicate = $raw($row);
        $notNull = $raw(['id' => 'no-metadata', 'metadata' => null] + $row);
        Assert::notNull($duplicate);
        Assert::notNull($notNull);
        Assert::true(DuplicateId::caused($db, $duplicate), $duplicate?->getMessage());
        Assert::false(DuplicateId::caused($db, $notNull), $notNull?->getMessage());

        // another unique index — one an application added — through save()
        $db->createCommand()->createIndex('filestorage_file', 'uq_probe_name', 'original_name', 'UNIQUE')->execute();
        $other = null;

        try {
            $scoped->save(File::create(
                id: 'same-name',
                storeName: 'upload',
                groupName: 'common',
                relativePath: 'g/same-name',
                originalName: 'a.txt',
                size: 1,
                createdAt: new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
            ));
        } catch (\Throwable $e) {
            $other = $e;
        }
        $db->createCommand()->dropIndex('filestorage_file', 'uq_probe_name')->execute();

        Assert::instanceOf($other, IntegrityException::class);
        Assert::null($scoped->find('same-name'));
        Assert::true($scoped->delete('conflict'));
    }

    /**
     * `files()` narrowed to groups. MySQL's and MariaDB's default collations
     * ignore case, so `group_name IN ('Media')` alone would bring the rows of
     * `media` there — another group, with another policy.
     */
    private function groupsAreComparedByteForByte(ConnectionInterface $db): void
    {
        $repository = new DbRepository($db);
        foreach (['g1' => 'Media', 'g2' => 'media', 'g3' => 'MEDIA', 'g4' => 'docs'] as $id => $group) {
            $repository->save(File::create(
                id: $id,
                storeName: 'upload',
                groupName: $group,
                relativePath: "g/{$id}",
                originalName: 'a.txt',
                size: 1,
                createdAt: new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
            ));
        }
        $ids = static fn(?array $groups): array => array_map(
            static fn(File $file): string => $file->id,
            iterator_to_array($repository->files(null, 100, $groups), preserve_keys: false),
        );

        Assert::same($ids(['Media']), ['g1']);
        Assert::same($ids(['media', 'docs']), ['g2', 'g4']);
        Assert::same($ids(['mEdIa']), []);
        Assert::same($ids([]), []);
        Assert::same($ids(null), ['g1', 'g2', 'g3', 'g4']);

        foreach (['g1', 'g2', 'g3', 'g4'] as $id) {
            Assert::true($repository->delete($id));
        }
    }

    /**
     * @param array<string, scalar|null> $metadata
     */
    private function file(string $id, string $relativePath, ?string $description = null, array $metadata = []): File
    {
        return File::create(
            id: $id,
            storeName: 'upload',
            groupName: 'common',
            relativePath: $relativePath,
            originalName: 'a.txt',
            size: 1,
            createdAt: $this->at('00:00'),
            description: $description,
            metadata: $metadata,
        );
    }

    /**
     * @return list<string>
     */
    private function indexNames(ConnectionInterface $db): array
    {
        $names = [];
        foreach ($db->getSchema()->getTableIndexes('filestorage_file', true) as $index) {
            $names[] = $index->name;
        }

        return $names;
    }

    private function storage(
        DbRepository $repository,
        DbBlobLedger $ledger,
        ContentAddressableInMemoryStore $store,
        StaticClock $clock,
    ): DeduplicatingStorage {
        $stores = new StoreRegistry([$store]);

        return (new DeduplicatingStorageFactory(
            unique: new Storage(
                stores: $stores,
                repository: $repository,
                pathGenerator: new RandomPathGenerator(),
                mimeTypeDetector: new FinfoMimeTypeDetector(),
                idGenerator: new Uuid7IdGenerator($clock),
                policies: new PolicyRegistry(),
                deliveryPolicies: new DeliveryPolicyRegistry(),
                clock: $clock,
                defaultUrlTtl: new DateInterval('PT1H'),
            ),
            stores: $stores,
            repository: $repository,
            ledger: $ledger,
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator($clock),
            policies: new PolicyRegistry(),
            clock: $clock,
        ))->create();
    }

    private function dropTables(ConnectionInterface $db): void
    {
        foreach (self::TABLES as $table) {
            $db->createCommand(sprintf('DROP TABLE IF EXISTS %s', $table))->execute();
        }
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-01-01T{$time}:00.000000+00:00");
    }
}
