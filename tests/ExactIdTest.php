<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use Rasuvaeff\Yii3FilestorageDb\ExactId;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\InterceptingConnection;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SqliteDatabase;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Query\Query;

/**
 * The predicate every lookup of a file row by id is built from. What it does
 * to real rows is checked on the live servers by `CrossDatabaseMigrationTest`;
 * this pins its shape, which mutation testing (SQLite only) cannot reach there.
 */
#[Test]
#[Covers(ExactId::class)]
final class ExactIdTest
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
     * SQLite and PostgreSQL compare `=` byte for byte already.
     */
    public function enginesThatCompareExactlyGetThePlainPredicate(): void
    {
        Assert::same(ExactId::condition($this->database->db, 'ABC'), ['id' => 'ABC']);

        $pgsql = new InterceptingConnection($this->database->db);
        $pgsql->driverName = 'pgsql';

        Assert::same(ExactId::condition($pgsql, 'ABC'), ['id' => 'ABC']);
    }

    /**
     * The plain predicate stays first: it is the one the server resolves
     * through the primary key. The cast beside it only filters that row.
     */
    public function theMysqlDriverKeepsTheIndexedPredicateAndAddsABinaryOne(): void
    {
        $mysql = new InterceptingConnection($this->database->db);
        $mysql->driverName = 'mysql';

        $sql = (new Query($mysql))
            ->from('filestorage_file')
            ->where(ExactId::condition($mysql, "it's"))
            ->createCommand()
            ->getRawSql();

        Assert::same(
            $sql,
            'SELECT * FROM "filestorage_file" WHERE ("id" = \'it\'\'s\') AND (CAST("id" AS BINARY) = \'it\'\'s\')',
        );
    }
}
