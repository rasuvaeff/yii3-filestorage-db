<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb;

use Override;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Repository\BatchRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3FilestorageDb\Exception\FileIdConflictException;
use Rasuvaeff\Yii3FilestorageDb\Exception\InvalidFileRowException;
use Rasuvaeff\Yii3FilestorageDb\Exception\MissingScopeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;

/**
 * File metadata in a database table.
 *
 * Every statement this class issues carries the tenant predicate when a
 * {@see FileScopeProviderInterface} is bound and resolves a tenant. No method
 * skips it for a resolved tenant — not for downloads, not for maintenance; the
 * only global path is the explicit `allowGlobalAccess` opt-in below. A signed
 * download that needs to read outside the current request's scope goes through
 * {@see DbScopedFileResolver}, which matches an *authenticated* scope rather
 * than turning the filter off.
 *
 * With no scope provider bound the package is single-tenant: no predicate is
 * added and `scope_id` stays null. That is a deliberate absence rather than a
 * predicate on null, so a single-tenant installation pays nothing.
 *
 * A *bound* provider that returns null is a tenant that did not resolve, and
 * every method refuses it with {@see MissingScopeException} rather than
 * dropping the predicate. The one way to act on every tenant with a provider
 * bound is the explicit `allowGlobalAccess` opt-in, meant for maintenance entry
 * points — `config/di.php` gives it only to the `MaintenanceRepositoryInterface`
 * and `BlobLedgerInterface` bindings, under the `globalMaintenanceAccess`
 * parameter; even then a new row is not written without a tenant. Null is never a
 * wildcard by accident, which is also how {@see DbScopedFileResolver} treats it.
 *
 * @api
 */
final readonly class DbRepository implements MaintenanceRepositoryInterface, BatchRepositoryInterface
{
    /**
     * Directories per statement. Each one binds two parameters, and SQLite
     * builds before 3.32 refuse more than 999.
     */
    private const int DIRECTORY_BATCH = 200;

    /**
     * Ids per `findMany()` statement, under the same 999-parameter ceiling.
     */
    private const int ID_BATCH = 500;

    /**
     * What `repoint()` writes: the columns that describe the bytes.
     */
    private const array CONTENT_COLUMNS = [
        'external_id',
        'relative_path',
        'size',
        'content_hash',
        'updated_at',
        'blob_id',
    ];

    private string $table;
    private FileRowMapper $mapper;

    /**
     * @param bool $allowGlobalAccess With a provider bound, let a null scope
     *        mean "every tenant" for reads, updates and deletes instead of
     *        refusing. For a maintenance entry point that shares the
     *        application's provider — never for a request path, where a null
     *        is a tenant that failed to resolve.
     */
    public function __construct(
        private ConnectionInterface $db,
        FileTableName $table = new FileTableName(),
        private ?FileScopeProviderInterface $scopes = null,
        private bool $allowGlobalAccess = false,
    ) {
        $this->table = $table->value;
        $this->mapper = new FileRowMapper();
    }

    #[Override]
    public function find(string $id): ?File
    {
        $row = $this->row($id);

        return $row === null ? null : $this->mapper->fromRow($row);
    }

    /**
     * Several rows in one statement per batch of ids, in no particular order.
     *
     * Scoped exactly like {@see find()}: an id that does not exist and an id
     * of another tenant are both simply absent from the result. The id is
     * compared exactly here as well: the statement only narrows, and every
     * row is checked against the asked ids in PHP — MySQL's default collation
     * would also answer for an id differing only in case.
     *
     * @param list<string> $ids
     *
     * @return list<File>
     *
     * @throws InvalidFileRowException
     * @throws MissingScopeException
     */
    #[Override]
    public function findMany(array $ids): array
    {
        $files = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::ID_BATCH) as $batch) {
            $wanted = array_fill_keys($batch, value: true);

            /** @var list<array<string, mixed>> $rows */
            $rows = (new Query($this->db))
                ->from($this->table)
                ->where($this->scoped(['in', 'id', $batch]))
                ->all();

            foreach ($rows as $row) {
                $file = $this->mapper->fromRow($row);
                if (isset($wanted[$file->id])) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * Replaces the row with this id, or inserts it — an upsert by id, with
     * `scope_id` assigned once, on insert, and never rewritten by a replace.
     *
     * Deliberately not an `upsert`. An upsert matches on the primary key
     * alone, so a row belonging to another tenant would be silently taken
     * over — ids are generated and unguessable, but "unguessable" is not a
     * boundary. A scoped update that affects nothing falls through to an
     * insert, where a foreign id collides on the primary key and fails loudly.
     *
     * The id is matched byte for byte ({@see ExactId}). On MySQL and MariaDB
     * the primary key still compares by the column's collation, so an id that
     * differs from an existing one only in case, accents or (MariaDB) trailing
     * spaces is not that row — the update leaves it alone — and cannot be
     * inserted beside it either: the insert fails on the primary key, exactly
     * like a foreign tenant's id.
     *
     * @param BlobId|null $blob Internal: the ledger's side of `commit()`, for a
     *        row that shares bytes. Not part of the contract — application code
     *        calls `save($file)`, and a blob set by hand is a reference the
     *        ledger never counted.
     *
     * @throws FileIdConflictException The id belongs to a row this repository
     *         cannot see (another tenant's), or — MySQL and MariaDB — collides
     *         with an existing id that differs only in case, accents or
     *         trailing spaces. The existing row is untouched.
     * @throws IntegrityException Any other integrity violation, as the driver
     *         reported it.
     * @throws \JsonException
     */
    #[Override]
    public function save(File $file, ?BlobId $blob = null): void
    {
        $scopeId = $this->scopeId();
        // only reachable under the global opt-in: updating any tenant's row is
        // what it is for, inserting a row that belongs to no tenant is not
        $tenantless = $scopeId === null && $this->scopes instanceof FileScopeProviderInterface;

        $row = $this->mapper->toRow($file, $blob, $scopeId);

        // An update must not touch the two columns a File does not carry.
        //
        // `blob_id` belongs to the ledger. `RepositoryInterface::save()` takes
        // a File and nothing else, so it is the only way an application can
        // persist an edited description or metadata — and writing the full row
        // there set `blob_id` to null, which makes the blob look unreferenced
        // and lets the next `filestorage:gc` delete bytes a live row still
        // points at.
        //
        // `scope_id` is the row's tenant, assigned once on insert. With no
        // scope provider bound — the maintenance entry point this package's
        // own commands recommend — writing it would set every touched row's
        // scope to null.
        $updates = $row;
        unset($updates['scope_id']);
        if ($blob === null) {
            unset($updates['blob_id']);
        }

        $updated = $this->db->createCommand()
            ->update($this->table, $updates, $this->scoped(ExactId::condition($this->db, $file->id)))
            ->execute();

        if ($updated > 0 || $this->row($file->id) !== null) {
            return;
        }

        if ($tenantless) {
            throw $this->missingScope('insert a new row');
        }

        try {
            $this->db->createCommand()->insert($this->table, $row)->execute();
        } catch (IntegrityException $e) {
            if (!DuplicateId::caused($this->db, $e)) {
                throw $e;
            }

            throw new FileIdConflictException(
                sprintf(
                    'File id "%s" is taken: it belongs to a row this repository does not see, or differs from an '
                    . 'existing id only in a way the primary key does not tell apart',
                    $file->id,
                ),
                0,
                $e,
            );
        }
    }

    #[Override]
    public function delete(string $id): bool
    {
        return $this->db->createCommand()
            ->delete($this->table, $this->scoped(ExactId::condition($this->db, $id)))
            ->execute() > 0;
    }

    /**
     * Scoped like every other statement. `$groupNames` narrows by
     * `group_name IN (...)`; an empty list is no rows, answered without a
     * statement — never every row.
     *
     * @param list<non-empty-string>|null $groupNames
     *
     * @return iterable<int, File>
     *
     * @throws InvalidFileRowException
     * @throws MissingScopeException
     */
    #[Override]
    public function files(
        ?string $afterId = null,
        int $limit = 1000,
        ?array $groupNames = null,
    ): iterable {
        if ($groupNames === []) {
            return;
        }

        $condition = $afterId === null ? [] : ['>', 'id', $afterId];
        if ($groupNames !== null) {
            $groups = $this->inGroups($groupNames);
            $condition = $condition === [] ? $groups : ['and', $condition, $groups];
        }
        $condition = $this->scoped($condition);

        /** @var array<array-key, array<string, mixed>> $rows */
        $rows = (new Query($this->db))
            ->from($this->table)
            ->where($condition === [] ? null : $condition)
            ->orderBy(['id' => \SORT_ASC])
            ->limit($limit)
            ->all();

        foreach ($rows as $row) {
            yield $this->mapper->fromRow($row);
        }
    }

    /**
     * One statement per batch of directories: `relative_path LIKE '<dir>/%'
     * ESCAPE '!'` for rows below a directory, `relative_path IN (...)` for root-level
     * rows, which are their own directory.
     *
     * The database only narrows; the answer is decided here. `LIKE 'd/%'` also
     * matches `d/sub/x`, and MySQL's default collation compares both `LIKE`
     * and `=` case- and accent-insensitively — so every row that comes back
     * is checked against the exact store name and the exact directory. No
     * `DISTINCT` either: under that collation it would fold `A/x` and `a/x`
     * into one row, and if the survivor is the one the exact check discards,
     * the real reference is lost and the sweep deletes referenced bytes.
     */
    #[Override]
    public function referencedPaths(string $storeName, array $directories): array
    {
        $wanted = array_fill_keys($directories, value: true);
        $paths = [];
        $seen = [];

        foreach (array_chunk(array_values(array_unique($directories)), self::DIRECTORY_BATCH) as $batch) {
            /** @var list<array<string, mixed>> $rows */
            $rows = (new Query($this->db))
                ->select(['store_name', 'relative_path'])
                ->from($this->table)
                ->where($this->scoped([
                    'and',
                    ['store_name' => $storeName],
                    ['or', ...$this->startsWithAny($batch), ['in', 'relative_path', $batch]],
                ]))
                ->all();

            foreach ($rows as $row) {
                $path = isset($row['relative_path']) && \is_string($row['relative_path']) ? $row['relative_path'] : '';
                if (
                    $path !== ''
                    && ($row['store_name'] ?? null) === $storeName
                    && isset($wanted[$this->directoryOf($path)])
                    && !isset($seen[$path])
                ) {
                    // a list beside a set: a numeric path is an int key in PHP
                    $seen[$path] = true;
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    #[Override]
    public function updateContentHash(string $id, string $contentHash): bool
    {
        // MySQL counts changed rows, not matched ones: re-setting the hash a
        // row already holds reports 0, which is "found", not "missing"
        $updated = $this->db->createCommand()
            ->update($this->table, ['content_hash' => $contentHash], $this->scoped(ExactId::condition($this->db, $id)))
            ->execute();

        return $updated > 0 || $this->row($id) !== null;
    }

    /**
     * Moves a row from the object it was read with to a shared one, and
     * nothing else: one guarded `UPDATE` of the columns that describe the
     * bytes. The row's description, metadata and group may have been edited
     * since `$seen` was read, and stay as they are now.
     *
     * @internal The ledger's side of `repoint()`.
     *
     * @return bool False when the row is gone or points at another object by
     *         now. It is never inserted.
     */
    public function repoint(File $seen, File $shared, BlobId $blob): bool
    {
        $row = $this->mapper->toRow($shared, $blob);

        // the path always changes, so a matched row is a changed row on MySQL too
        return $this->db->createCommand()->update(
            $this->table,
            array_intersect_key($row, array_flip(self::CONTENT_COLUMNS)),
            $this->scoped([
                'and',
                ExactId::condition($this->db, $seen->id),
                ['store_name' => $seen->storeName, 'relative_path' => $seen->relativePath],
            ]),
        )->execute() > 0;
    }

    /**
     * The ledger row this file references, or null when it owns its object.
     *
     * Scoped like everything else: the ledger asks through the repository
     * precisely so that a cross-tenant id cannot be used to discover, or
     * decrement, a blob belonging to somebody else.
     *
     * @internal The ledger's side of `commit()` and `releaseFile()`.
     *
     * @param non-empty-string $id
     *
     * @return non-empty-string|null
     */
    public function findBlobRowId(string $id): ?string
    {
        $row = $this->row($id);

        return $row === null ? null : $this->mapper->blobRowId($row);
    }

    /**
     * Whether any row this repository can see belongs to a tenant.
     *
     * Asked by `filestorage:deduplicate` when no scope provider is bound: the
     * command then reads every row and keys them all into one pool, which is
     * only right when the table really is single-tenant. Scoped like every
     * other statement here.
     *
     * @internal Asked by `filestorage:deduplicate` only.
     *
     * @throws MissingScopeException
     */
    public function hasTenantRows(): bool
    {
        return (new Query($this->db))
            ->from($this->table)
            ->where($this->scoped(['not', ['scope_id' => null]]))
            ->exists();
    }

    /**
     * Whether this repository writes through that exact connection.
     *
     * Asked by {@see DeduplicatingStorageFactory}: a ledger and a repository on
     * different connections cannot commit together, and nothing else would
     * notice until a crash landed between the two transactions.
     */
    public function usesConnection(ConnectionInterface $db): bool
    {
        return $this->db === $db;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = (new Query($this->db))
            ->from($this->table)
            ->where($this->scoped(ExactId::condition($this->db, $id)))
            ->one();

        return $row;
    }

    /**
     * `group_name IN (...)`, compared byte for byte.
     *
     * MySQL's and MariaDB's default collations ignore case, so there `Media`
     * would also bring the rows of `media` — another group, with another
     * policy. This one cannot be decided in PHP afterwards the way
     * {@see findMany()} does it: a page whose rows were all dropped there
     * would look like the end of the table to a caller paging by cursor. So
     * on the MySQL driver a binary comparison rides beside the plain one,
     * which is still what an index on `group_name` serves.
     *
     * @param non-empty-list<string> $groupNames
     *
     * @return array<mixed>
     */
    private function inGroups(array $groupNames): array
    {
        $groupNames = array_unique($groupNames);
        $plain = ['in', 'group_name', $groupNames];
        if ($this->db->getDriverName() !== 'mysql') {
            return $plain;
        }

        $parameters = [];
        foreach ($groupNames as $groupName) {
            $parameters[':fs_group_' . \count($parameters)] = $groupName;
        }

        return [
            'and',
            $plain,
            new Expression(
                sprintf(
                    'CAST(%s AS BINARY) IN (%s)',
                    $this->db->getQuoter()->quoteColumnName('group_name'),
                    implode(', ', array_keys($parameters)),
                ),
                $parameters,
            ),
        ];
    }

    /**
     * `relative_path LIKE '<dir>/%' ESCAPE '!'`, one per directory.
     *
     * Not `yiisoft/db`'s `Like` condition: it escapes with a backslash, and
     * its MySQL builder emits no `ESCAPE` clause, so the backslash only works
     * while it is MySQL's default escape character. Under
     * `sql_mode=NO_BACKSLASH_ESCAPES` there is none — `\_` is then a literal
     * backslash followed by a wildcard, a directory with `_` in its name
     * matches nothing, and the orphan sweep quarantines bytes live rows point
     * at. `!` declared as the escape in the statement means the same thing on
     * every engine and in every mode.
     *
     * @param list<string> $directories
     *
     * @return list<Expression>
     */
    private function startsWithAny(array $directories): array
    {
        $column = $this->db->getQuoter()->quoteColumnName('relative_path');
        $conditions = [];

        foreach ($directories as $i => $directory) {
            $parameter = ":fs_dir_{$i}";
            $conditions[] = new Expression(
                "{$column} LIKE {$parameter} ESCAPE '!'",
                [$parameter => strtr($directory . '/', ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'],
            );
        }

        return $conditions;
    }

    /**
     * {@see File::directory()} for a path that has not been mapped to a File.
     */
    private function directoryOf(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false || $slash === 0 ? $path : substr($path, 0, $slash);
    }

    /**
     * The scope every statement filters by: null when no provider is bound,
     * or under the explicit global opt-in.
     *
     * @return non-empty-string|null
     *
     * @throws MissingScopeException
     */
    private function scopeId(): ?string
    {
        if (!$this->scopes instanceof FileScopeProviderInterface) {
            return null;
        }

        $scopeId = $this->scopes->currentScopeId();
        if ($scopeId === null && !$this->allowGlobalAccess) {
            throw $this->missingScope('run a statement');
        }

        return $scopeId;
    }

    private function missingScope(string $action): MissingScopeException
    {
        return new MissingScopeException(sprintf(
            '%s is bound but returned no scope, so this repository will not %s without a tenant predicate. '
            . 'Establish the tenant first. A maintenance command that must see every tenant gets it through '
            . 'the globalMaintenanceAccess parameter (or %s with allowGlobalAccess: true), or runs with the '
            . 'provider unbound',
            FileScopeProviderInterface::class,
            $action,
            self::class,
        ));
    }

    /**
     * Adds the mandatory tenant predicate, when there is one.
     *
     * @param array<mixed> $condition
     *
     * @return array<mixed>
     *
     * @throws MissingScopeException
     */
    private function scoped(array $condition): array
    {
        $scopeId = $this->scopeId();
        if ($scopeId === null) {
            return $condition;
        }

        return $condition === []
            ? ['scope_id' => $scopeId]
            : ['and', $condition, ['scope_id' => $scopeId]];
    }
}
