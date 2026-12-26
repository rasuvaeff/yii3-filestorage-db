<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use Rasuvaeff\Yii3FilestorageDb\BlobReservationTableName;
use Rasuvaeff\Yii3FilestorageDb\BlobTableName;
use Rasuvaeff\Yii3FilestorageDb\FileTableName;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000000CreateFilestorageFileTable;
use Rasuvaeff\Yii3FilestorageDb\Migration\M260807000001CreateFilestorageBlobTables;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261127000000AddFilestorageFileStorePathIndex;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261128000000MakeFilestorageFileScopeIdCaseSensitive;
use Rasuvaeff\Yii3FilestorageDb\Migration\M261226000000WidenFilestorageFileTextColumns;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\InterceptingConnection;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

#[Test]
#[Covers(M260807000000CreateFilestorageFileTable::class)]
#[Covers(M260807000001CreateFilestorageBlobTables::class)]
#[Covers(M261127000000AddFilestorageFileStorePathIndex::class)]
#[Covers(M261128000000MakeFilestorageFileScopeIdCaseSensitive::class)]
#[Covers(M261226000000WidenFilestorageFileTextColumns::class)]
final class MigrationTest
{
    private ConnectionInterface $db;
    private MigrationBuilder $builder;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $this->db->open();
        $this->builder = new MigrationBuilder(db: $this->db, informer: new NullMigrationInformer());
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->db->close();
    }

    public function theFileTableCarriesEveryColumnAFileNeeds(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);

        $schema = $this->db->getTableSchema('filestorage_file', true);
        Assert::notNull($schema);
        Assert::same($schema?->getPrimaryKey(), ['id']);
        foreach (
            [
                'id', 'store_name', 'external_id', 'group_name', 'relative_path', 'original_name',
                'mime_type', 'size', 'description', 'content_hash', 'metadata', 'created_at',
                'updated_at', 'blob_id', 'scope_id',
            ] as $column
        ) {
            Assert::notNull($schema?->getColumn($column), "missing column {$column}");
        }
    }

    /**
     * MySQL and MariaDB reject a literal `DEFAULT` on a TEXT column (1101), and
     * `migrate:up` then creates nothing; SQLite accepts it. No column here needs
     * a default, so none may carry one — the cheap half of the regression, run
     * on every PR without a database server.
     */
    public function noColumnCarriesADefault(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);
        (new M260807000001CreateFilestorageBlobTables())->up($this->builder);

        foreach (['filestorage_file', 'filestorage_blob', 'filestorage_blob_reservation'] as $table) {
            $columns = $this->db->getTableSchema($table, true)?->getColumns() ?? [];
            Assert::true($columns !== [], "{$table} has no columns");

            foreach ($columns as $name => $column) {
                Assert::null($column->getDefaultValue(), "{$table}.{$name} carries a default");
            }
        }
    }

    /**
     * The ledger asks "does anything still reference this blob?" on every
     * release and every collection pass. Without this index that question is
     * a full scan of the largest table in the schema.
     */
    public function theFileTableIsIndexedForTheLedgersQuestions(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);

        $indexes = $this->indexNames('filestorage_file');
        Assert::true(\in_array('idx_filestorage_file_blob_id', $indexes, strict: true));
        Assert::true(\in_array('idx_filestorage_file_scope_id', $indexes, strict: true));
        Assert::true(\in_array('idx_filestorage_file_content_hash', $indexes, strict: true));
        Assert::true(\in_array('idx_filestorage_file_group_created', $indexes, strict: true));
    }

    public function theLedgerTablesCarryTheirColumnsAndIndexes(): void
    {
        (new M260807000001CreateFilestorageBlobTables())->up($this->builder);

        $blobs = $this->db->getTableSchema('filestorage_blob', true);
        Assert::notNull($blobs);
        Assert::same($blobs?->getPrimaryKey(), ['id']);
        foreach (
            [
                'id', 'store_name', 'relative_path', 'content_hash', 'size', 'state',
                'delete_after', 'lease_token', 'lease_expires_at', 'created_at', 'updated_at',
            ] as $column
        ) {
            Assert::notNull($blobs?->getColumn($column), "missing column {$column}");
        }
        // there is deliberately no reference_count: a reference is a file row
        Assert::null($blobs?->getColumn('reference_count'));

        $reservations = $this->db->getTableSchema('filestorage_blob_reservation', true);
        Assert::notNull($reservations);
        Assert::same($reservations?->getPrimaryKey(), ['token']);
        foreach (['token', 'blob_id', 'expires_at', 'created_at'] as $column) {
            Assert::notNull($reservations?->getColumn($column), "missing column {$column}");
        }

        Assert::true(\in_array(
            'idx_filestorage_blob_state_delete_after',
            $this->indexNames('filestorage_blob'),
            strict: true,
        ));
        Assert::true(\in_array(
            'idx_filestorage_blob_reservation_blob_id',
            $this->indexNames('filestorage_blob_reservation'),
            strict: true,
        ));
    }

    public function bothMigrationsRevert(): void
    {
        $file = new M260807000000CreateFilestorageFileTable();
        $blobs = new M260807000001CreateFilestorageBlobTables();

        $file->up($this->builder);
        $blobs->up($this->builder);
        $blobs->down($this->builder);
        $file->down($this->builder);

        Assert::null($this->db->getTableSchema('filestorage_file', true));
        Assert::null($this->db->getTableSchema('filestorage_blob', true));
        Assert::null($this->db->getTableSchema('filestorage_blob_reservation', true));
    }

    /**
     * Names come from the value objects, and index names follow them: two
     * installations sharing one PostgreSQL schema would otherwise collide on
     * a hard-coded index name.
     */
    public function customNamesReachTheSchemaAndItsIndexes(): void
    {
        (new M260807000000CreateFilestorageFileTable(new FileTableName('app_files')))->up($this->builder);
        (new M260807000001CreateFilestorageBlobTables(
            new BlobTableName('app_blobs'),
            new BlobReservationTableName('app_claims'),
        ))->up($this->builder);

        Assert::notNull($this->db->getTableSchema('app_files', true));
        Assert::notNull($this->db->getTableSchema('app_blobs', true));
        Assert::notNull($this->db->getTableSchema('app_claims', true));
        Assert::null($this->db->getTableSchema('filestorage_file', true));
        Assert::true(\in_array('idx_app_files_blob_id', $this->indexNames('app_files'), strict: true));
        Assert::true(\in_array('idx_app_claims_blob_id', $this->indexNames('app_claims'), strict: true));
    }

    /**
     * The orphan sweep's lookup filters on the store and a path prefix, in
     * that order, and reverting drops the index without touching the table.
     */
    public function theStorePathIndexCoversTheSweepsLookupAndReverts(): void
    {
        $index = new M261127000000AddFilestorageFileStorePathIndex();
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);

        $index->up($this->builder);
        Assert::same(
            $this->indexColumns('filestorage_file', 'idx_filestorage_file_store_path'),
            ['store_name', 'relative_path'],
        );

        $index->down($this->builder);
        Assert::false(\in_array('idx_filestorage_file_store_path', $this->indexNames('filestorage_file'), strict: true));
        Assert::notNull($this->db->getTableSchema('filestorage_file', true));
    }

    /**
     * SQLite compares `=` byte for byte already; the collation change is a
     * MySQL statement, and anywhere else up and down leave the column alone.
     * The MySQL leg of the cross-database suite runs the real thing.
     */
    public function theScopeCollationMigrationLeavesOtherEnginesAlone(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);
        $before = $this->db->getTableSchema('filestorage_file', true)?->getColumn('scope_id')?->getDbType();

        $migration = new M261128000000MakeFilestorageFileScopeIdCaseSensitive();
        $migration->up($this->builder);
        $migration->down($this->builder);

        Assert::same($this->db->getTableSchema('filestorage_file', true)?->getColumn('scope_id')?->getDbType(), $before);
    }

    /**
     * `TEXT` ends at 65,535 bytes on MySQL and MariaDB. Both columns go into
     * one `ALTER TABLE`, because each one would rebuild the table. The live
     * servers run the real statement in `CrossDatabaseMigrationTest`; SQLite
     * has no `MODIFY`, so here it is recorded instead of executed.
     */
    public function onMysqlBothTextColumnsAreWidenedInOneStatement(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);

        Assert::same(
            $this->widen(driver: 'mysql'),
            ['ALTER TABLE "filestorage_file" MODIFY "description" LONGTEXT NULL, MODIFY "metadata" LONGTEXT NOT NULL'],
        );
    }

    /**
     * A column somebody widened by hand is not rebuilt again and never
     * narrowed; only what is still `text` is touched, and a column that is
     * not there at all is not an error.
     *
     * @param list<string> $expected
     */
    #[DataProvider('partlyWideProvider')]
    public function aColumnThatIsAlreadyWideIsLeftAlone(string $columns, array $expected): void
    {
        $this->db->createCommand("CREATE TABLE app_files (id varchar(64) PRIMARY KEY, {$columns})")->execute();

        Assert::same($this->widen(driver: 'mysql', table: new FileTableName('app_files')), $expected);
    }

    public static function partlyWideProvider(): iterable
    {
        yield 'description already longtext' => [
            'description longtext, metadata text NOT NULL',
            ['ALTER TABLE "app_files" MODIFY "metadata" LONGTEXT NOT NULL'],
        ];
        yield 'metadata already mediumtext' => [
            'description text, metadata mediumtext NOT NULL',
            ['ALTER TABLE "app_files" MODIFY "description" LONGTEXT NULL'],
        ];
        yield 'both longtext' => ['description longtext, metadata longtext NOT NULL', []];
        yield 'both mediumtext' => ['description mediumtext, metadata mediumtext NOT NULL', []];
        yield 'no description column' => [
            'metadata text NOT NULL',
            ['ALTER TABLE "app_files" MODIFY "metadata" LONGTEXT NOT NULL'],
        ];
    }

    /**
     * The schema is read afresh: a cache filled before somebody widened the
     * columns by hand still says `text`, and trusting it rebuilds the table
     * for nothing.
     */
    public function aStaleSchemaCacheIsNotTrusted(): void
    {
        $this->db->createCommand(
            'CREATE TABLE app_files (id varchar(64) PRIMARY KEY, description text, metadata text NOT NULL)',
        )->execute();
        Assert::same($this->db->getTableSchema('app_files')?->getColumn('metadata')?->getDbType(), 'text');

        $this->db->createCommand('DROP TABLE app_files')->execute();
        $this->db->createCommand(
            'CREATE TABLE app_files (id varchar(64) PRIMARY KEY, description longtext, metadata longtext NOT NULL)',
        )->execute();
        // the premise: the cache still describes the table that is gone
        Assert::same($this->db->getTableSchema('app_files')?->getColumn('metadata')?->getDbType(), 'text');

        Assert::same($this->widen(driver: 'mysql', table: new FileTableName('app_files')), []);
    }

    /**
     * PostgreSQL and SQLite do not limit `text`: nothing is executed there,
     * nor for a table that does not exist, nor on the way down — narrowing a
     * widened column could cut stored data.
     */
    public function theWideningMigrationDoesNothingElsewhere(): void
    {
        Assert::same($this->widen(driver: 'mysql'), []);

        (new M260807000000CreateFilestorageFileTable())->up($this->builder);

        Assert::same($this->widen(driver: null), []);
        Assert::same($this->widen(driver: 'pgsql'), []);
        Assert::same($this->widen(driver: 'mysql', down: true), []);
    }

    public function theStorePathIndexFollowsTheTableName(): void
    {
        (new M260807000000CreateFilestorageFileTable(new FileTableName('app_files')))->up($this->builder);
        (new M261127000000AddFilestorageFileStorePathIndex(new FileTableName('app_files')))->up($this->builder);

        Assert::same($this->indexColumns('app_files', 'idx_app_files_store_path'), ['store_name', 'relative_path']);
    }

    /**
     * @return list<string> What the migration executes when the connection reports this driver.
     */
    private function widen(?string $driver, FileTableName $table = new FileTableName(), bool $down = false): array
    {
        $connection = new InterceptingConnection($this->db);
        $connection->driverName = $driver;
        $statements = [];
        $connection->onCreateCommand = function (?string $sql) use (&$statements): CommandInterface {
            $statements[] = (string) $sql;

            return $this->db->createCommand('SELECT 1');
        };

        $builder = new MigrationBuilder(db: $connection, informer: new NullMigrationInformer());
        $migration = new M261226000000WidenFilestorageFileTextColumns($table);
        $down ? $migration->down($builder) : $migration->up($builder);

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function indexNames(string $table): array
    {
        $names = [];
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            $names[] = $index->name;
        }

        return $names;
    }

    /**
     * Index columns matter as much as index names: the composite orders are the
     * ones the ledger and the repository filter and sort on.
     */
    public function everyIndexCoversTheColumnsItsQueryFiltersOn(): void
    {
        (new M260807000000CreateFilestorageFileTable())->up($this->builder);
        (new M260807000001CreateFilestorageBlobTables())->up($this->builder);

        Assert::same($this->indexColumns('filestorage_file', 'idx_filestorage_file_scope_id'), ['scope_id', 'id']);
        Assert::same(
            $this->indexColumns('filestorage_file', 'idx_filestorage_file_group_created'),
            ['group_name', 'created_at'],
        );
        Assert::same($this->indexColumns('filestorage_file', 'idx_filestorage_file_content_hash'), ['content_hash']);
        Assert::same($this->indexColumns('filestorage_file', 'idx_filestorage_file_blob_id'), ['blob_id']);
        Assert::same(
            $this->indexColumns('filestorage_blob', 'idx_filestorage_blob_state_delete_after'),
            ['state', 'delete_after'],
        );
        Assert::same($this->indexColumns('filestorage_blob', 'idx_filestorage_blob_content_hash'), ['content_hash']);
        Assert::same(
            $this->indexColumns('filestorage_blob_reservation', 'idx_filestorage_blob_reservation_blob_id'),
            ['blob_id'],
        );
        Assert::same(
            $this->indexColumns('filestorage_blob_reservation', 'idx_filestorage_blob_reservation_expires_at'),
            ['expires_at'],
        );
    }

    /**
     * @return list<string>
     */
    private function indexColumns(string $table, string $index): array
    {
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $candidate) {
            if ($candidate->name === $index) {
                return array_values($candidate->columnNames);
            }
        }

        return [];
    }
}
