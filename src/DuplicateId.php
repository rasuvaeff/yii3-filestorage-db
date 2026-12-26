<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;

/**
 * Whether a failed insert of a file row failed on its primary key.
 *
 * `yiisoft/db` raises one `IntegrityException` for every constraint — a
 * duplicate key, a NOT NULL column, a foreign key — so the driver's own answer
 * is read. Nothing is asked of the database again: on PostgreSQL the failed
 * statement has already aborted the surrounding transaction, and a second
 * query there would fail too.
 *
 * | Engine | A duplicate primary key is |
 * |---|---|
 * | MySQL, MariaDB | driver code 1062 (`ER_DUP_ENTRY`) naming the key `PRIMARY` |
 * | PostgreSQL | SQLSTATE `23505` (`unique_violation`) naming a `…_pkey` constraint |
 * | SQLite | driver code 19 (`SQLITE_CONSTRAINT`) with `UNIQUE constraint failed: <table>.id` |
 *
 * Only identifiers are matched in the message — key, constraint and column
 * names. MySQL and PostgreSQL translate the sentence around them
 * (`lc_messages`), never the names; SQLite's messages have one language.
 *
 * Anything else is not a duplicate id as far as this class is concerned,
 * including a driver it does not know: the exception then passes through
 * unchanged rather than being renamed on a guess.
 *
 * @internal
 */
final readonly class DuplicateId
{
    private const int MYSQL_DUPLICATE_ENTRY = 1062;
    private const string PGSQL_UNIQUE_VIOLATION = '23505';
    private const int SQLITE_CONSTRAINT = 19;

    private function __construct() {}

    public static function caused(ConnectionInterface $db, IntegrityException $e): bool
    {
        // PDO's errorInfo: SQLSTATE, the driver's own code, the driver's message
        $info = $e->errorInfo ?? [];
        $state = isset($info[0]) && \is_string($info[0]) ? $info[0] : '';
        $code = isset($info[1]) && \is_int($info[1]) ? $info[1] : 0;
        $message = isset($info[2]) && \is_string($info[2]) ? $info[2] : '';

        return match ($db->getDriverName()) {
            // 'filestorage_file.PRIMARY' on MySQL 8, 'PRIMARY' on MariaDB
            'mysql' => $code === self::MYSQL_DUPLICATE_ENTRY
                && preg_match("/['.]PRIMARY'/", $message) === 1,
            'pgsql' => $state === self::PGSQL_UNIQUE_VIOLATION
                && preg_match('/"[^"\n]*_pkey"/', $message) === 1,
            'sqlite' => $code === self::SQLITE_CONSTRAINT
                && preg_match('/\AUNIQUE constraint failed: [^\s,]+\.id\z/', $message) === 1,
            default => false,
        };
    }
}
