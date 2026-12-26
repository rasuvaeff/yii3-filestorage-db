<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\Id\IdGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Mime\ExtensionMap;
use Rasuvaeff\Yii3Filestorage\Mime\MimeTypeDetectorInterface;
use Rasuvaeff\Yii3Filestorage\Path\ContentAddressedKeyGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\Sha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Store\ContentAddressableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;

/**
 * Assembles {@see DeduplicatingStorage}, or explains why it cannot.
 *
 * Deduplication is the one thing in this family an application opts into by
 * overriding `StorageInterface` in its own config — core binds the base facade,
 * and a second vendor package binding the same key is the `Duplicate key` error
 * everything else here is arranged to avoid. So the wiring happens in the
 * application layer, and this factory exists so that it is three lines rather
 * than a dozen.
 *
 * The checks matter more than the assembly. Both preconditions fail silently
 * if nobody looks: a store without atomic put-if-absent corrupts data under
 * concurrency, and a ledger on a different connection than the repository makes
 * `commit()` two transactions instead of one — which is the same as having no
 * transaction at all. Neither shows up in a single-process test.
 *
 * @api
 */
final readonly class DeduplicatingStorageFactory
{
    private const string DEFAULT_GROUP = 'common';

    /**
     * @param non-empty-string|null $defaultGroup The group an `add()` without
     *        one goes to — the base facade's. `config/di.php` passes core's
     *        `defaultGroup` parameter, so replacing `StorageInterface` with
     *        this factory's product does not move group-less uploads to
     *        another group and another policy. Null: `common`.
     * @param DedupSettings $settings Built by `config/di.php` from the
     *        `deduplication` params, the same instance `filestorage:deduplicate`
     *        gets.
     */
    public function __construct(
        private StorageInterface $unique,
        private StoreRegistry $stores,
        private DbRepository $repository,
        private DbBlobLedger $ledger,
        private MimeTypeDetectorInterface $mimeTypeDetector,
        private IdGeneratorInterface $idGenerator,
        private PolicyRegistry $policies,
        private ClockInterface $clock,
        private ?FileScopeProviderInterface $scopes = null,
        private ?ContentAddressedKeyGeneratorInterface $keys = null,
        private ?ExtensionMap $extensions = null,
        private ?string $defaultGroup = null,
        private DedupSettings $settings = new DedupSettings(),
    ) {}

    /**
     * Every argument is an override; left out, each one is what the factory
     * was built with. The size cap and the two delays are not arguments at
     * all: they come from {@see DedupSettings} alone, because the migration
     * command and the collector have to run with the same ones.
     *
     * @param DedupScope|null $scope Null: the scope of the settings. Another
     *        one here has to be passed to `filestorage:deduplicate --scope`
     *        as well.
     * @param non-empty-string|null $storeName Null: the registry's default store.
     * @param non-empty-string|null $defaultGroup Null: the group the factory
     *        was built with.
     *
     * @throws InvalidConfigException When the store cannot deduplicate safely:
     *         no atomic put-if-absent, a ledger on another connection, content
     *         keys the store's layout cannot delete one by one, or — with a
     *         scope provider bound and a scope other than `Global` — keys that
     *         leave the tenant out.
     */
    public function create(
        ?DedupScope $scope = null,
        ?string $storeName = null,
        ?string $defaultGroup = null,
    ): DeduplicatingStorage {
        $store = $this->stores->get($storeName);

        if (!$store instanceof ContentAddressableStoreInterface) {
            throw new InvalidConfigException(
                "Store \"{$store->name()}\" cannot deduplicate: it does not implement "
                . ContentAddressableStoreInterface::class . '. Sharing bytes between files needs atomic '
                . 'put-if-absent, which not every adapter can promise — with Flysystem, bind '
                . 'FlysystemContentAddressableStore and declare AdapterSemantics. Without it, keep the base '
                . 'StorageInterface binding: unique storage is fully functional, just not deduplicating',
            );
        }

        if (!$this->ledger->sharesConnectionWith($this->repository)) {
            throw new InvalidConfigException(
                'The blob ledger and the file repository are on different database connections, so committing a '
                . 'file row and its blob reference would be two transactions rather than one — a crash between '
                . 'them leaves a row with no reference, or a reference with no row. Bind one '
                . 'Yiisoft\\Db\\Connection\\ConnectionInterface and give it to both',
            );
        }

        // the content-key checks run in DeduplicatingStorage's constructor,
        // so a storage built without this factory gets them too
        return new DeduplicatingStorage(
            unique: $this->unique,
            ledger: $this->ledger,
            store: $store,
            keys: $this->keys ?? new Sha256KeyGenerator(),
            mimeTypeDetector: $this->mimeTypeDetector,
            idGenerator: $this->idGenerator,
            policies: $this->policies,
            clock: $this->clock,
            settings: $scope === null ? $this->settings : $this->settings->withScope($scope),
            defaultGroup: $defaultGroup ?? $this->defaultGroup ?? self::DEFAULT_GROUP,
            scopes: $this->scopes,
            extensions: $this->extensions ?? new ExtensionMap(),
            stores: $this->stores,
        );
    }
}
