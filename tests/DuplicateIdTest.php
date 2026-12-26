<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use Rasuvaeff\Yii3FilestorageDb\DuplicateId;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\InterceptingConnection;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SqliteDatabase;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Exception\IntegrityException;

/**
 * How a duplicate primary key is told from every other integrity violation,
 * per engine. The messages below are the ones the servers in the integration
 * suite really answer (`CrossDatabaseMigrationTest` feeds the classifier live
 * exceptions on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17); this pins the
 * decision, which mutation testing (SQLite only) cannot reach there.
 */
#[Test]
#[Covers(DuplicateId::class)]
final class DuplicateIdTest
{
    private SqliteDatabase $database;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = new SqliteDatabase();
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    /**
     * @param array<int, mixed>|null $errorInfo
     */
    #[DataProvider('answersProvider')]
    public function onlyADuplicatePrimaryKeyIsADuplicateId(string $driver, ?array $errorInfo, bool $expected): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $connection->driverName = $driver;

        Assert::same(
            DuplicateId::caused($connection, new IntegrityException('SQLSTATE[...]', $errorInfo)),
            $expected,
        );
    }

    public static function answersProvider(): iterable
    {
        $mysqlDuplicate = "Duplicate entry 'abc' for key 'filestorage_file.PRIMARY'";
        $pgsqlDuplicate = "ERROR:  duplicate key value violates unique constraint \"filestorage_file_pkey\"\n"
            . 'DETAIL:  Key (id)=(abc) already exists.';
        $sqliteDuplicate = 'UNIQUE constraint failed: filestorage_file.id';

        yield 'MySQL 8: table.PRIMARY' => ['mysql', ['23000', 1062, $mysqlDuplicate], true];
        yield 'MariaDB: PRIMARY' => ['mysql', ['23000', 1062, "Duplicate entry 'abc' for key 'PRIMARY'"], true];
        yield 'MySQL, translated message' => [
            'mysql',
            ['23000', 1062, "Дублирующаяся запись 'abc' по ключу 'filestorage_file.PRIMARY'"],
            true,
        ];
        yield 'MySQL: another unique key' => [
            'mysql',
            ['23000', 1062, "Duplicate entry 'x' for key 'filestorage_file.uq_app_path'"],
            false,
        ];
        yield 'MySQL: a NOT NULL column' => ['mysql', ['23000', 1048, "Column 'metadata' cannot be null"], false];
        yield 'MySQL: the right text under another code' => ['mysql', ['23000', 1061, $mysqlDuplicate], false];
        yield 'MySQL: a foreign key' => [
            'mysql',
            ['23000', 1452, 'Cannot add or update a child row: a foreign key constraint fails'],
            false,
        ];
        yield 'MariaDB: a snapshot conflict' => ['mysql', ['HY000', 1020, 'Record has changed since last read'], false];

        yield 'PostgreSQL: the primary key' => ['pgsql', ['23505', 7, $pgsqlDuplicate], true];
        yield 'PostgreSQL, translated message' => [
            'pgsql',
            [
                '23505',
                7,
                "ОШИБКА:  повторяющееся значение ключа нарушает ограничение уникальности \"app_files_pkey\"\n"
                . 'DETAIL:  Ключ "(id)=(abc)" уже существует.',
            ],
            true,
        ];
        yield 'PostgreSQL: another unique index' => [
            'pgsql',
            [
                '23505',
                7,
                "ERROR:  duplicate key value violates unique constraint \"uq_app_path\"\n"
                . 'DETAIL:  Key (relative_path)=(x_pkey) already exists.',
            ],
            false,
        ];
        yield 'PostgreSQL: a NOT NULL column' => [
            'pgsql',
            ['23502', 7, 'ERROR:  null value in column "metadata" of relation "filestorage_file_pkey" violates'],
            false,
        ];

        yield 'SQLite: the id' => ['sqlite', ['23000', 19, $sqliteDuplicate], true];
        yield 'SQLite: a custom table' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: app_files.id'], true];
        yield 'SQLite: another unique index' => [
            'sqlite',
            ['23000', 19, 'UNIQUE constraint failed: filestorage_file.relative_path'],
            false,
        ];
        yield 'SQLite: a composite index ending with the id' => [
            'sqlite',
            ['23000', 19, 'UNIQUE constraint failed: filestorage_file.store_name, filestorage_file.id'],
            false,
        ];
        yield 'SQLite: a NOT NULL column' => [
            'sqlite',
            ['23000', 19, 'NOT NULL constraint failed: filestorage_file.id'],
            false,
        ];
        yield 'SQLite: the right text under another code' => ['sqlite', ['HY000', 1, $sqliteDuplicate], false];
        yield 'SQLite: text after the column' => ['sqlite', ['23000', 19, $sqliteDuplicate . ' and more'], false];

        // the right answer of one engine is not an answer of another
        yield 'a MySQL answer on PostgreSQL' => ['pgsql', ['23000', 1062, $mysqlDuplicate], false];
        yield 'a PostgreSQL answer on SQLite' => ['sqlite', ['23505', 7, $pgsqlDuplicate], false];
        yield 'a SQLite answer on MySQL' => ['mysql', ['23000', 19, $sqliteDuplicate], false];

        yield 'a driver this package does not know' => ['oci', ['23000', 1, 'ORA-00001: unique constraint'], false];
        yield 'no error info at all' => ['sqlite', null, false];
        yield 'error info with the wrong types' => ['sqlite', [23000, '19', ['UNIQUE constraint failed: t.id']], false];
        yield 'the right code beside a message that is not text' => [
            'sqlite',
            ['23000', 19, ['UNIQUE constraint failed: t.id']],
            false,
        ];
        yield 'the right code and no message' => ['mysql', ['23000', 1062], false];
        yield 'the message under another index' => ['mysql', ['23000', 1062, 'no key named', $mysqlDuplicate], false];
        // PostgreSQL is told by SQLSTATE: the driver code beside it plays no part
        yield 'PostgreSQL without a driver code' => ['pgsql', [0 => '23505', 2 => $pgsqlDuplicate], true];
        yield 'MySQL without an SQLSTATE' => ['mysql', [1 => 1062, 2 => $mysqlDuplicate], true];
        yield 'a code given as text' => ['mysql', ['23000', '1062', $mysqlDuplicate], false];
        yield 'an SQLSTATE given as a number' => ['pgsql', [23505, 7, $pgsqlDuplicate], false];
    }
}
