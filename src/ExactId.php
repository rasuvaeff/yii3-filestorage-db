<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;

/**
 * The condition that finds a file row by its id, byte for byte, on every
 * engine.
 *
 * `filestorage_file.id` carries the table's default collation. On MySQL and
 * MariaDB that one ignores case and accents (and on MariaDB trailing spaces),
 * so `id = 'ABC'` also answers for the row `abc`: a `find()` returned it, a
 * `delete()` removed it, and a `save()` overwrote it. SQLite and PostgreSQL
 * compare exactly already and get the plain predicate.
 *
 * On the MySQL driver the plain predicate stays and a binary comparison is
 * added next to it. The first one is what the optimizer resolves through the
 * primary key (`EXPLAIN` shows `PRIMARY` on MySQL 8.4 and MariaDB 11.8); the
 * second one only filters the single row that lookup returns. A cast alone
 * would hide the column from the index and scan the table.
 *
 * `CAST(... AS BINARY)`, not the `BINARY` operator: MySQL deprecated the
 * operator in 8.0.27.
 *
 * The column itself is not changed — `filestorage_attachment.file_id`
 * references it, and a foreign key requires both sides to share a collation.
 *
 * @internal
 */
final readonly class ExactId
{
    private const string PARAMETER = ':fs_exact_id';

    private function __construct() {}

    /**
     * @return array<mixed>
     */
    public static function condition(ConnectionInterface $db, string $id): array
    {
        if ($db->getDriverName() !== 'mysql') {
            return ['id' => $id];
        }

        return [
            'and',
            ['id' => $id],
            new Expression(
                sprintf('CAST(%s AS BINARY) = %s', $db->getQuoter()->quoteColumnName('id'), self::PARAMETER),
                [self::PARAMETER => $id],
            ),
        ];
    }
}
