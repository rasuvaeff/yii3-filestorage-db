<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Migration;

use Rasuvaeff\Yii3FilestorageDb\FileTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Widens `description` and `metadata` to `LONGTEXT` on MySQL and MariaDB,
 * where `TEXT` ends at 65,535 bytes.
 *
 * A longer value is refused there with error 1406 in strict mode (the default)
 * and cut without one outside it, while PostgreSQL and SQLite store it whole —
 * so the limit depended on the server and was written down nowhere.
 *
 * Only a `text` column on the MySQL driver is changed. A column already widened
 * by hand is left alone, so nobody pays for a second table rebuild and a
 * `longtext` is never narrowed. Both columns go into one `ALTER TABLE`: the
 * type change rebuilds the table (`ALGORITHM=COPY`), writes wait for it, and
 * one rebuild is cheaper than two. Nullability stays as it was: `description`
 * nullable, `metadata` `NOT NULL`.
 *
 * `down()` keeps the wider columns: narrowing them could cut stored data.
 *
 * Not transactional: MySQL commits implicitly on `ALTER TABLE`.
 *
 * @api
 */
final readonly class M261226000000WidenFilestorageFileTextColumns implements RevertibleMigrationInterface
{
    private const array DEFINITIONS = [
        'description' => 'LONGTEXT NULL',
        'metadata' => 'LONGTEXT NOT NULL',
    ];

    public function __construct(
        private FileTableName $table = new FileTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $db = $b->getDb();

        if ($db->getDriverName() !== 'mysql') {
            return;
        }

        // refresh: a cached schema could still describe the old column
        $schema = $db->getTableSchema($this->table->value, true);
        $quoter = $db->getQuoter();
        $changes = [];

        foreach (self::DEFINITIONS as $column => $definition) {
            if ($schema?->getColumn($column)?->getDbType() === 'text') {
                $changes[] = sprintf('MODIFY %s %s', $quoter->quoteColumnName($column), $definition);
            }
        }

        if ($changes === []) {
            return;
        }

        $b->execute(sprintf(
            'ALTER TABLE %s %s',
            $quoter->quoteTableName($this->table->value),
            implode(', ', $changes),
        ));
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
