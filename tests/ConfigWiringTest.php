<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Yii3Filestorage\Exception\FileNotRemovedException;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\RepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\ScopedFileResolverInterface;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageDb\BlobReservationTableName;
use Rasuvaeff\Yii3FilestorageDb\BlobTableName;
use Rasuvaeff\Yii3FilestorageDb\Command\DeduplicateCommand;
use Rasuvaeff\Yii3FilestorageDb\DbBlobLedger;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\DbScopedFileResolver;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorage;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorageFactory;
use Rasuvaeff\Yii3FilestorageDb\DedupScope;
use Rasuvaeff\Yii3FilestorageDb\DedupSettings;
use Rasuvaeff\Yii3FilestorageDb\Exception\MissingScopeException;
use Rasuvaeff\Yii3FilestorageDb\FileTableName;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\ContentAddressableInMemoryStore;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\FixedScope;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SqliteDatabase;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Di\BuildingException;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Test\Support\Clock\StaticClock;

/**
 * `config/di.php` is covered by neither cs, nor psalm, nor the unit suite — it
 * is not in `src`. Without this test a mistake there surfaces at deploy time,
 * so it is exercised through a real container rather than by reading the array.
 *
 * @internal
 */
#[Test]
#[CoversNothing]
final class ConfigWiringTest
{
    private const string CORE = __DIR__ . '/../vendor/rasuvaeff/yii3-filestorage';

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

    public function everyServiceThisPackageOwnsResolves(): void
    {
        $container = $this->container();

        Assert::instanceOf($container->get(RepositoryInterface::class), DbRepository::class);
        Assert::instanceOf($container->get(MaintenanceRepositoryInterface::class), DbRepository::class);
        Assert::instanceOf($container->get(ScopedFileResolverInterface::class), DbScopedFileResolver::class);
        Assert::instanceOf($container->get(BlobLedgerInterface::class), DbBlobLedger::class);
        Assert::instanceOf($container->get(FileTableName::class), FileTableName::class);
        Assert::instanceOf($container->get(BlobTableName::class), BlobTableName::class);
        Assert::instanceOf($container->get(BlobReservationTableName::class), BlobReservationTableName::class);
    }

    /**
     * Without the maintenance opt-in both repository contracts are one object.
     */
    public function bothRepositoryContractsResolveToOneInstance(): void
    {
        $container = $this->container();

        Assert::same(
            $container->get(RepositoryInterface::class),
            $container->get(MaintenanceRepositoryInterface::class),
        );
    }

    public function theWiredRepositoryActuallyReachesTheDatabase(): void
    {
        $repository = $this->container()->get(RepositoryInterface::class);
        $repository->save(SqliteDatabase::file('a'));

        Assert::same($repository->find('a')?->id, 'a');
    }

    public function theWiredLedgerCommitsThroughTheWiredRepository(): void
    {
        $container = $this->container();
        $ledger = $container->get(BlobLedgerInterface::class);
        $blob = \Rasuvaeff\Yii3Filestorage\Store\BlobId::create('upload', 'sha/e3/b0/original');

        $reservation = $ledger->reserve(
            $blob,
            SqliteDatabase::HASH,
            12,
            new DateTimeImmutable('2026-01-01T00:10:00.000000+00:00'),
        );
        $ledger->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        Assert::same($container->get(RepositoryInterface::class)->find('a')?->id, 'a');
        Assert::same($ledger->find($blob)?->referenceCount, 1);
    }

    /**
     * The factory is bound, the deduplicating facade is not. Replacing
     * `StorageInterface` is a root-application decision — core owns that key,
     * and this package claiming it too would be the `Duplicate key` error the
     * whole arrangement exists to prevent.
     */
    public function dedupIsOfferedAsAFactoryRatherThanABinding(): void
    {
        $definitions = $this->definitions();

        Assert::true(\array_key_exists(DeduplicatingStorageFactory::class, $definitions));
        Assert::false(\array_key_exists(StorageInterface::class, $definitions));
    }

    /**
     * The recipe printed above the factory binding, executed. Every other test
     * here loads this package's `config/di.php` alone, which is precisely the
     * blind spot: the recipe only means anything on top of core's definitions,
     * and the factory it hands the application asks for the very key the
     * application is being told to replace.
     */
    public function theDocumentedApplicationOverrideResolves(): void
    {
        $container = $this->container(
            extra: [
                // The factory refuses a store that cannot put-if-absent, so the
                // default double would fail this test for the wrong reason.
                StoreInterface::class => static fn(
                    StreamFactoryInterface $streams,
                ): StoreInterface => new ContentAddressableInMemoryStore(
                    inner: new InMemoryStore(name: 'upload', streamFactory: $streams),
                ),
                StorageInterface::class => static fn(DeduplicatingStorageFactory $factory): StorageInterface
                    => $factory->create(),
            ],
            core: true,
        );

        Assert::instanceOf($container->get(StorageInterface::class), DeduplicatingStorage::class);
    }

    /**
     * The deduplicating facade replaces core's, so an `add()` without a group
     * has to go where core's would: `params['rasuvaeff/yii3-filestorage']['defaultGroup']`.
     * The factory used to be wired without it and fell back to `common` —
     * with core set to `media`, a group-less upload landed in `common`, under
     * that group's policy. Here `common` refuses everything and `media` takes
     * plain text, so the wrong group is an exception and the right one a row.
     */
    public function aGroupLessAddThroughTheDocumentedOverrideLandsInCoresDefaultGroup(): void
    {
        $container = $this->deduplicatingContainer(coreParams: [
            'defaultGroup' => 'media',
            'policies' => [
                'common' => ['maxBytes' => 1],
                'media' => ['allowedMimeTypes' => ['text/plain'], 'maxBytes' => 1024],
            ],
        ]);
        $storage = $container->get(StorageInterface::class);
        $http = $container->get(StreamFactoryInterface::class);

        $file = $storage->add(Upload::fromStream($http->createStream('hello world'), 'note.txt', $http));

        Assert::instanceOf($storage, DeduplicatingStorage::class);
        Assert::same($file->groupName, 'media');
        Assert::same($container->get(RepositoryInterface::class)->find($file->id)?->groupName, 'media');
        // the very group core's own facade uses for the same call
        Assert::same(
            $container->get(Storage::class)
                ->add(Upload::fromStream($http->createStream('unique'), 'note.txt', $http))
                ->groupName,
            'media',
        );
    }

    /**
     * A group named in `create()` is the application's explicit choice and
     * still wins over core's parameter.
     */
    public function aDefaultGroupNamedInCreateWinsOverCoresParameter(): void
    {
        $container = $this->deduplicatingContainer(
            coreParams: ['defaultGroup' => 'media'],
            create: static fn(DeduplicatingStorageFactory $factory): StorageInterface
                => $factory->create(defaultGroup: 'docs'),
        );
        $http = $container->get(StreamFactoryInterface::class);

        $file = $container->get(StorageInterface::class)
            ->add(Upload::fromStream($http->createStream('hello world'), 'note.txt', $http));

        Assert::same($file->groupName, 'docs');
    }

    /**
     * Read alone — without core's params in the array, as every other test
     * here reads it — the wiring must still build, and the group is the
     * library default.
     */
    public function withoutCoresParamsTheFactoryKeepsTheLibraryDefaultGroup(): void
    {
        $container = $this->deduplicatingContainer(coreParams: null);
        $http = $container->get(StreamFactoryInterface::class);

        $file = $container->get(StorageInterface::class)
            ->add(Upload::fromStream($http->createStream('hello world'), 'note.txt', $http));

        Assert::same($file->groupName, 'common');
    }

    /**
     * One source for the deduplication settings: the `deduplication` params.
     * The live path and `filestorage:deduplicate` are handed the same object,
     * so the command's defaults cannot differ from what uploads are keyed and
     * capped with — they used to be `create()` arguments on one side and
     * option defaults on the other.
     */
    public function theDeduplicationParamsReachTheStorageAndTheCommand(): void
    {
        $container = $this->deduplicatingContainer(coreParams: [], params: [
            'deduplication' => ['scope' => 'global', 'maxBytes' => 5, 'deleteGracePeriod' => 'PT2H'],
        ]);
        $settings = $container->get(DedupSettings::class);
        $storage = $container->get(StorageInterface::class);
        $http = $container->get(StreamFactoryInterface::class);

        Assert::same($settings->scope, DedupScope::Global);
        Assert::same($settings->maxBytes, 5);
        // a key left out of the params keeps its default
        Assert::same($settings->reservationTtl->i, 15);

        $shared = $storage->add(Upload::fromStream($http->createStream('hello'), 'a.txt', $http));
        $unique = $storage->add(Upload::fromStream($http->createStream('hello!'), 'b.txt', $http));
        Assert::true(str_starts_with($shared->relativePath, 'sha/'));
        Assert::string($shared->relativePath)->notContains('shared');
        Assert::false(str_starts_with($unique->relativePath, 'sha/'));

        // the command, without an option: the same scope and the same cap
        $tester = new CommandTester($container->get(DeduplicateCommand::class));
        $tester->execute([]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());

        Assert::string($display)->contains('Scope global,');
        Assert::string($display)->contains(sprintf('skipping %s: 6 bytes is over --max-bytes', $unique->id));
        Assert::string($display)->contains('Would migrate 0 of 2 rows; 1 already shared, 1 skipped, 0 failed.');

        // and the grace period: removed at 00:00, collectable two hours later
        Assert::true($storage->remove($shared->id));
        Assert::same(
            $container->get(BlobLedgerInterface::class)
                ->find(BlobId::create('upload', $shared->relativePath))?->deleteAfter?->format('H:i'),
            '02:00',
        );
    }

    /**
     * A setting nobody could have meant fails where it is resolved, naming
     * the key — not somewhere inside the first upload.
     */
    public function aBadDeduplicationSettingIsRefusedByName(): void
    {
        $container = $this->container(params: ['deduplication' => ['maxBytes' => 0]]);
        $cause = null;

        try {
            $container->get(DedupSettings::class);
        } catch (BuildingException $e) {
            // the container's own wrapper; what it wraps is the refusal
            $cause = $e->getPrevious();
        }

        Assert::instanceOf($cause, InvalidConfigException::class);
        Assert::same(
            $cause?->getMessage(),
            'deduplication.maxBytes must be a positive whole number of bytes, or null for no limit',
        );
    }

    /**
     * The documented application override on top of core's definitions, with
     * a store that can put-if-absent.
     *
     * @param array<string, mixed>|null $coreParams
     * @param (\Closure(DeduplicatingStorageFactory): StorageInterface)|null $create
     * @param array<string, mixed> $params
     */
    private function deduplicatingContainer(?array $coreParams, ?\Closure $create = null, array $params = []): Container
    {
        return $this->container(
            extra: [
                StoreInterface::class => static fn(
                    StreamFactoryInterface $streams,
                ): StoreInterface => new ContentAddressableInMemoryStore(
                    inner: new InMemoryStore(name: 'upload', streamFactory: $streams),
                ),
                StorageInterface::class => $create ?? static fn(DeduplicatingStorageFactory $factory): StorageInterface
                    => $factory->create(),
            ],
            params: $params,
            core: true,
            coreParams: $coreParams,
        );
    }

    /**
     * The same wiring without the override: core's facade, untouched. Proves
     * the extra definition core carries for the factory's benefit does not
     * change what a plain installation gets.
     */
    public function coreStillResolvesItsOwnFacadeWithoutTheOverride(): void
    {
        Assert::instanceOf($this->container(core: true)->get(StorageInterface::class), Storage::class);
    }

    /**
     * The one-source rule. Core binds the facade; this package binds the
     * metadata half. Either side claiming the other's key makes installing
     * both a `yiisoft/config` `Duplicate key` error.
     */
    public function thisPackageBindsNeitherTheFacadeNorTheStore(): void
    {
        $definitions = $this->definitions();

        Assert::false(\array_key_exists(StorageInterface::class, $definitions));
        Assert::false(\array_key_exists(StoreInterface::class, $definitions));
    }

    /**
     * Only the application knows what a tenant is. A backend package binding
     * this would force one tenancy library on everybody and be wrong in every
     * installation that does it differently.
     */
    public function theScopeProviderIsLeftToTheApplication(): void
    {
        Assert::false(\array_key_exists(FileScopeProviderInterface::class, $this->definitions()));
    }

    /**
     * Unbound is the single-tenant case, and it has to resolve rather than
     * explode — this is the nullable-constructor-default shape that has
     * bitten this monorepo before.
     */
    public function theRepositoryResolvesWithNoScopeProviderBound(): void
    {
        $repository = $this->container()->get(RepositoryInterface::class);
        $repository->save(SqliteDatabase::file('a'));

        Assert::same($repository->find('a')?->id, 'a');
    }

    public function bindingAScopeProviderMakesTheRepositoryScoped(): void
    {
        $container = $this->container([
            FileScopeProviderInterface::class => static fn(): FileScopeProviderInterface
                => new FixedScope('tenant-a'),
        ]);
        $repository = $container->get(RepositoryInterface::class);
        $repository->save(SqliteDatabase::file('a'));

        Assert::null(
            $container->get(ScopedFileResolverInterface::class)->findInScope('a', 'tenant-b'),
        );
        Assert::same(
            $container->get(ScopedFileResolverInterface::class)->findInScope('a', 'tenant-a')?->id,
            'a',
        );
    }

    /**
     * The global opt-in is off by default — a bound provider returning null
     * is refused everywhere.
     */
    public function aNullScopeIsRefusedByDefault(): void
    {
        [$container] = $this->tenantRowAndNullScope();

        foreach ([RepositoryInterface::class, MaintenanceRepositoryInterface::class, DbRepository::class] as $id) {
            $refused = false;

            try {
                $container->get($id)->find('a');
            } catch (MissingScopeException) {
                $refused = true;
            }

            Assert::true($refused, "{$id} must refuse a null scope");
        }
    }

    /**
     * Review pass 2 N-B2: console params are shared by every console process,
     * queue workers included, so an opt-in that flipped the one repository
     * gave a worker without a tenant every tenant's rows. The parameter now
     * reaches only the two keys core's maintenance commands resolve —
     * `MaintenanceRepositoryInterface` and `BlobLedgerInterface` — while the
     * hot-path repository and the deduplicating storage keep refusing.
     */
    public function theGlobalOptInReachesOnlyTheMaintenanceKeys(): void
    {
        [$container] = $this->tenantRowAndNullScope(params: ['globalMaintenanceAccess' => true]);

        foreach ([RepositoryInterface::class, DbRepository::class] as $id) {
            $refused = false;

            try {
                $container->get($id)->find('a');
            } catch (MissingScopeException) {
                $refused = true;
            }

            Assert::true($refused, "{$id} must still refuse a null scope");
        }

        $removed = null;

        try {
            $container->get(DeduplicatingStorageFactory::class)->create()->remove('a');
        } catch (FileNotRemovedException $e) {
            $removed = $e->getPrevious();
        }
        Assert::instanceOf($removed, MissingScopeException::class);

        Assert::same($container->get(MaintenanceRepositoryInterface::class)->find('a')?->id, 'a');
        Assert::true(
            $container->get(BlobLedgerInterface::class)
                ->releaseFile('a', new DateTimeImmutable('2026-01-01T01:00:00.000000+00:00')),
            'gc releases rows through the ledger, so the ledger it resolves must see them',
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{0: Container}
     */
    private function tenantRowAndNullScope(array $params = []): array
    {
        $scope = new FixedScope('tenant-a');
        $extra = [
            FileScopeProviderInterface::class => static fn(): FileScopeProviderInterface => $scope,
            StoreInterface::class => static fn(StreamFactoryInterface $streams): StoreInterface
                => new ContentAddressableInMemoryStore(inner: new InMemoryStore(name: 'upload', streamFactory: $streams)),
        ];
        $this->container($extra)->get(RepositoryInterface::class)->save(SqliteDatabase::file('a'));
        $scope->switchTo(null);

        return [$this->container($extra, params: $params, core: true)];
    }

    /**
     * The migration for existing data lives here rather than in core because it
     * has to produce byte-identical content keys to the storage the application
     * configured — same `DedupScope`, same scope provider.
     */
    public function theDeduplicateCommandIsWiredAndNamed(): void
    {
        Assert::instanceOf($this->container()->get(DeduplicateCommand::class), DeduplicateCommand::class);

        Assert::same(
            $this->params()['yiisoft/yii-console']['commands'],
            ['filestorage:deduplicate' => DeduplicateCommand::class],
        );
    }

    /**
     * `params.php` has to carry every key `di.php` reads, or the package fails
     * to boot against its own defaults.
     */
    public function everyParameterTheWiringReadsIsShipped(): void
    {
        $own = $this->params()['rasuvaeff/yii3-filestorage-db'];

        foreach (
            ['fileTable', 'blobTable', 'blobReservationTable', 'tablePrefix', 'globalMaintenanceAccess', 'deduplication'] as $key
        ) {
            Assert::true(\array_key_exists($key, $own), "params is missing \"{$key}\"");
        }
    }

    /**
     * The prefix has to reach all three names, or a prefixed installation gets
     * two of its tables namespaced and one not.
     */
    public function theTablePrefixReachesEveryName(): void
    {
        $container = $this->container(params: ['tablePrefix' => 'app_']);

        Assert::same($container->get(FileTableName::class)->value, 'app_filestorage_file');
        Assert::same($container->get(BlobTableName::class)->value, 'app_filestorage_blob');
        Assert::same(
            $container->get(BlobReservationTableName::class)->value,
            'app_filestorage_blob_reservation',
        );
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $coreParams Overrides of core's own params. Given, both packages'
     *        params are one array — what `yiisoft/config` hands every `di.php` of an application. Null,
     *        this package's `di.php` sees only its own params: the file read alone.
     */
    private function container(
        array $extra = [],
        array $params = [],
        bool $core = false,
        ?array $coreParams = null,
    ): Container {
        $definitions = $this->definitions($params, $coreParams);
        if ($core) {
            // Core's own definitions beneath this package's. That the two
            // packages claim no key of each other's is checked by
            // `bin/config-merge-harness`, which runs the real config plugin.
            $definitions += $this->coreDefinitions($coreParams ?? []);
        }

        $definitions[ConnectionInterface::class] = fn(): ConnectionInterface => $this->database->db;
        $definitions[StreamFactoryInterface::class] = Psr17Factory::class;
        $definitions[StoreInterface::class] = static fn(
            StreamFactoryInterface $streams,
        ): StoreInterface => new InMemoryStore(name: 'upload', streamFactory: $streams);
        $definitions[StoreRegistry::class] = static fn(StoreInterface $store): StoreRegistry
            => new StoreRegistry([$store]);
        $definitions[ClockInterface::class] = static fn(): ClockInterface => new StaticClock(
            new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'),
        );

        // `$extra` first: it stands for the application layer, which beats the
        // vendor layer in `yiisoft/config`. With core merged in, a recipe that
        // replaces one of core's keys is the whole point of the argument.
        return new Container(ContainerConfig::create()->withDefinitions($extra + $definitions));
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed>|null $coreParams
     *
     * @return array<string, mixed>
     */
    private function definitions(array $overrides = [], ?array $coreParams = null): array
    {
        $params = $this->params();
        $params['rasuvaeff/yii3-filestorage-db'] = [
            ...$params['rasuvaeff/yii3-filestorage-db'],
            ...$overrides,
        ];
        if ($coreParams !== null) {
            $params['rasuvaeff/yii3-filestorage'] = $this->coreParams($coreParams)['rasuvaeff/yii3-filestorage'];
        }

        return require __DIR__ . '/../config/di.php';
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function coreDefinitions(array $overrides = []): array
    {
        $params = $this->coreParams($overrides);

        return require self::CORE . '/config/di.php';
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, array<string, mixed>>
     */
    private function coreParams(array $overrides): array
    {
        $params = require self::CORE . '/config/params.php';
        $params['rasuvaeff/yii3-filestorage'] = [...$params['rasuvaeff/yii3-filestorage'], ...$overrides];

        return $params;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function params(): array
    {
        return require __DIR__ . '/../config/params.php';
    }
}
