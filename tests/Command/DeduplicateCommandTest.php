<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests\Command;

use DateInterval;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\ExtensionMap;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\ContentAddressedKeyGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Path\Sha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobState;
use Rasuvaeff\Yii3Filestorage\Store\Layout\FlatSiblingLayout;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageDb\BlobRowId;
use Rasuvaeff\Yii3FilestorageDb\Command\DeduplicateCommand;
use Rasuvaeff\Yii3FilestorageDb\ContentKeyCheck;
use Rasuvaeff\Yii3FilestorageDb\DbBlobLedger;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\DeduplicatingStorageFactory;
use Rasuvaeff\Yii3FilestorageDb\DedupScope;
use Rasuvaeff\Yii3FilestorageDb\DedupSettings;
use Rasuvaeff\Yii3FilestorageDb\FileRowMapper;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\ContentAddressableInMemoryStore;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\FixedKeyGenerator;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\FixedScope;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\InterceptingConnection;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\NonSeekableStream;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SpyStream;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SqliteDatabase;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\StallingStream;
use Rasuvaeff\Yii3FilestorageDb\Timestamps;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\Clock\StaticClock;

#[Test]
#[Covers(DeduplicateCommand::class)]
#[Covers(DbBlobLedger::class)]
#[Covers(DbRepository::class)]
#[Covers(DedupScope::class)]
#[Covers(ContentKeyCheck::class)]
#[Covers(FileRowMapper::class)]
#[Covers(Timestamps::class)]
#[Covers(BlobRowId::class)]
final class DeduplicateCommandTest
{
    private SqliteDatabase $database;
    private DbRepository $repository;
    private DbBlobLedger $ledger;
    private ContentAddressableInMemoryStore $store;
    private InMemoryStore $inner;
    private Psr17Factory $factory;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = new SqliteDatabase();
        $this->factory = new Psr17Factory();
        $clock = new StaticClock($this->at('00:00'));

        $this->repository = new DbRepository($this->database->db);
        $this->ledger = new DbBlobLedger($this->database->db, $this->repository, $clock);
        $this->inner = new InMemoryStore('upload', $this->factory, $clock);
        $this->store = new ContentAddressableInMemoryStore($this->inner);
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    /**
     * The default is a report. A migration whose first run rewrites rows is one
     * somebody eventually runs against the wrong database.
     */
    public function nothingIsWrittenWithoutApply(): void
    {
        $file = $this->store('a', 'hello');

        $tester = $this->run();

        Assert::string($this->display($tester))->contains('Dry run');
        Assert::string($this->display($tester))->contains('would move a to');
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
        Assert::null($this->ledger->find($this->blobFor('common', 'hello')));
    }

    public function applyRepointsTheRowAtItsContentKey(): void
    {
        $unique = $this->store('a', 'hello')->relativePath;
        $blob = $this->blobFor('common', 'hello');

        Assert::same($this->run(['--apply' => true])->getStatusCode(), Command::SUCCESS);

        Assert::same($this->repository->find('a')?->relativePath, $blob->relativePath());
        Assert::same($this->repository->find('a')?->contentHash, hash('sha256', 'hello'));
        Assert::same($this->store->bytesAt($blob->relativePath()), 'hello');
        Assert::same($this->ledger->find($blob)?->referenceCount, 1);
        Assert::same($unique === $blob->relativePath(), expected: false);
    }

    /**
     * `ArrayInput` keeps `1` and `'1'` on an option that takes no value; read
     * strictly, a migration started from code would silently stay a dry run.
     */
    #[DataProvider('truthyFlagProvider')]
    public function aTruthyApplyIsReadAsSet(int|string $flag): void
    {
        $this->store('a', 'hello');
        $blob = $this->blobFor('common', 'hello');

        Assert::same($this->run(['--apply' => $flag])->getStatusCode(), Command::SUCCESS);

        Assert::same($this->repository->find('a')?->relativePath, $blob->relativePath());
    }

    public static function truthyFlagProvider(): iterable
    {
        yield 'integer one' => [1];
        yield 'string one' => ['1'];
    }

    /**
     * Everything else about the row is the same file: the migration moves bytes
     * to a new address, it does not mint a new record.
     */
    public function theRowKeepsItsIdentity(): void
    {
        $before = $this->store('a', 'hello', group: 'avatars', description: 'my avatar');

        $this->run(['--apply' => true]);
        $after = $this->repository->find('a');

        Assert::same($after?->id, $before->id);
        Assert::same($after?->groupName, 'avatars');
        Assert::same($after?->originalName, $before->originalName);
        Assert::same($after?->description, 'my avatar');
        Assert::same($after?->createdAt->format('H:i'), $before->createdAt->format('H:i'));
    }

    /**
     * The old object is deliberately left in place: it becomes an orphan the
     * moment the row is repointed, and `filestorage:gc --orphans` reclaims it.
     * Deleting it here would race the readers still holding the old path.
     */
    public function theOldObjectIsLeftForTheOrphanSweep(): void
    {
        $unique = $this->store('a', 'hello')->relativePath;

        $tester = $this->run(['--apply' => true]);

        Assert::same($this->inner->bytesAt($unique), 'hello');
        // Whitespace squeezed out: SymfonyStyle wraps a success block to the
        // console width, and that width differs between runners — the command
        // name fits one line here and straddles two on Windows.
        Assert::string($this->display($tester))
            ->contains('filestorage:gc --orphans --apply');
    }

    /**
     * Two rows with the same bytes converge on one object — the entire point of
     * the exercise, and the thing a per-row migration could easily get wrong by
     * writing each row its own copy.
     */
    public function identicalRowsConvergeOnOneObject(): void
    {
        $this->store('a', 'hello');
        $this->store('b', 'hello');
        $before = $this->store->writeCount();

        $this->run(['--apply' => true]);

        $blob = $this->blobFor('common', 'hello');
        Assert::same($this->repository->find('a')?->relativePath, $blob->relativePath());
        Assert::same($this->repository->find('b')?->relativePath, $blob->relativePath());
        Assert::same($this->ledger->find($blob)?->referenceCount, 2);
        Assert::same($this->store->writeCount() - $before, 1, 'the second row must join, not write again');
    }

    /**
     * A second pass over the same range does nothing. Without this a migration
     * interrupted halfway cannot simply be re-run.
     */
    public function aSecondRunIsANoOp(): void
    {
        $this->store('a', 'hello');
        $this->run(['--apply' => true]);

        $tester = $this->run(['--apply' => true]);

        Assert::string($this->display($tester))->contains('Migrated 0 of 1 row');
        Assert::string($this->display($tester))->contains('1 already shared');
        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->referenceCount, 1);
    }

    public function theCursorResumesWhereTheLastBatchStopped(): void
    {
        $this->store('a', 'one');
        $this->store('b', 'two');

        $tester = $this->run(['--apply' => true, '--after' => 'a']);

        Assert::string($this->display($tester))->contains('Migrated 1 of 1 row');
        Assert::string($this->display($tester))->contains('Last id: b');
        Assert::same($this->repository->find('a')?->contentHash, null, 'the row before the cursor is untouched');
    }

    public function theBatchStopsAtItsLimit(): void
    {
        $this->store('a', 'one');
        $this->store('b', 'two');
        $this->store('c', 'three');

        $tester = $this->run(['--apply' => true, '--limit' => '2']);

        Assert::string($this->display($tester))->contains('Migrated 2 of 2 rows');
        Assert::null($this->repository->find('c')?->contentHash);
    }

    /**
     * Same cap a live add applies, for the same reason: the content key is the
     * hash, so addressing a multi-gigabyte object means reading it twice.
     */
    public function rowsOverTheCapKeepTheirUniqueObject(): void
    {
        $file = $this->store('a', 'hello');

        $tester = $this->run(['--apply' => true, '--max-bytes' => '2']);

        Assert::string($this->display($tester))->contains('over --max-bytes');
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
    }

    public function aRowWhoseBytesAreGoneIsReportedAndSkipped(): void
    {
        $this->store('a', 'hello');
        $this->inner->clear();

        $tester = $this->run(['--apply' => true]);

        Assert::string($this->display($tester))->contains('unreadable: a');
        Assert::same($tester->getStatusCode(), Command::SUCCESS);
    }

    /**
     * The scope decides the key, so a typo would migrate every row onto keys no
     * future upload ever joins — silently, and only detectably much later. It
     * fails up front instead.
     */
    public function anUnknownScopeIsRefusedBeforeAnythingIsRead(): void
    {
        $file = $this->store('a', 'hello');

        $tester = $this->run(['--apply' => true, '--scope' => 'per-user']);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains('Unknown scope "per-user"');
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
    }

    public function theScopeChangesTheKeyTheRowLandsOn(): void
    {
        $this->store('a', 'hello');

        $this->run(['--apply' => true, '--scope' => 'global']);

        Assert::same(
            $this->repository->find('a')?->relativePath,
            $this->blobFor('common', 'hello', DedupScope::Global)->relativePath(),
        );
    }

    /**
     * A store that cannot promise atomic put-if-absent has nothing to migrate
     * onto, and finding that out row by row would leave the table half moved.
     */
    public function aStoreThatCannotDeduplicateIsRefusedUpFront(): void
    {
        $this->store('a', 'hello');
        $plain = new InMemoryStore('plain', $this->factory, new StaticClock($this->at('00:00')));

        $tester = $this->run(['--apply' => true], new StoreRegistry([$plain]));

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains('cannot deduplicate');
    }

    /**
     * Rows belonging to another physical store are not this run's business —
     * their bytes are not even reachable from here.
     */
    public function rowsInAnotherStoreAreLeftAlone(): void
    {
        $this->repository->save(File::create(
            id: 'a',
            storeName: 'elsewhere',
            groupName: 'common',
            relativePath: 'ab/cd/ef/original.bin',
            originalName: 'a.txt',
            size: 5,
            createdAt: $this->at('00:00'),
        ));

        $display = $this->display($this->run(['--apply' => true]));

        Assert::same($this->repository->find('a')?->relativePath, 'ab/cd/ef/original.bin');
        Assert::string($display)->contains('Migrated 0 of 1 row; 0 already shared, 1 skipped, 0 failed.');
        Assert::string($display)->notContains('unreadable');
    }


    /**
     * The header, exactly. It is the only place an operator sees which scope and
     * which tenant the run is about to key everything under — the two settings
     * that decide whether the migration lands where future uploads will look.
     */
    public function theHeaderNamesTheScopeTheTenantAndTheStore(): void
    {
        $display = $this->display($this->run());

        Assert::string($display)->contains('Scope tenant-group, tenant (none), store "upload".');
    }

    public function theHeaderNamesTheTenantWhenOneIsBound(): void
    {
        $tester = new CommandTester(new DeduplicateCommand(
            stores: new StoreRegistry([$this->store]),
            repository: $this->repository,
            ledger: $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            scopes: new FixedScope('tenant-a'),
        ));
        $tester->execute([]);

        Assert::string($this->display($tester))->contains('tenant tenant-a,');
    }

    /**
     * The content key mixes the tenant in, and the rows come from the
     * repository. A bound provider returning null would key every row into
     * the `shared` pool — and under the repository's global opt-in, page every
     * tenant's rows into it, merging tenants. Refused before anything is read.
     */
    public function aBoundProviderReturningNullIsRefusedBeforeAnythingIsRead(): void
    {
        $file = $this->store('a', 'hello');
        $writes = $this->store->writeCount();
        $scopes = new FixedScope();

        $tester = new CommandTester(new DeduplicateCommand(
            stores: new StoreRegistry([$this->store]),
            repository: new DbRepository($this->database->db, scopes: $scopes, allowGlobalAccess: true),
            ledger: $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            scopes: $scopes,
        ));

        Assert::same($tester->execute(['--apply' => true]), Command::FAILURE);
        Assert::string($this->display($tester))->contains($this->normalised(
            FileScopeProviderInterface::class . ' is bound but returned no scope. This command keys rows by the '
            . 'tenant in force, so establish the tenant first and run it once per tenant — or, for a '
            . 'single-tenant installation, leave the provider unbound.',
        ));
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
        Assert::same($this->store->writeCount(), $writes);
    }

    /**
     * The refusal has to say which values are acceptable, or the operator's next
     * move is another guess.
     */
    public function theScopeRefusalListsTheAcceptableValues(): void
    {
        $display = $this->display($this->run(['--scope' => 'per-user']));

        Assert::string($display)->contains('Use one of: tenant-group, tenant, global.');
        Assert::string($display)->contains('the deduplication.scope parameter');
    }

    /**
     * Every counter, in one report. A migration that says "migrated 3" while it
     * skipped two and failed one is a migration nobody can reconcile against
     * the table afterwards.
     */
    public function everyOutcomeIsCountedSeparately(): void
    {
        $this->store('a', 'hello');                       // moved
        $this->store('b', 'small', size: 9_999_999);      // skipped: over the cap
        $gone = $this->store('c', 'vanished');            // skipped: unreadable
        $this->inner->deleteObject(new StoredObjectId($gone->relativePath));

        $display = $this->display($this->run(['--apply' => true, '--max-bytes' => '1000']));

        Assert::string($display)->contains('Migrated 1 of 3 rows; 0 already shared, 2 skipped, 0 failed.');
    }

    public function oneRowIsReportedInTheSingular(): void
    {
        $this->store('a', 'hello');

        Assert::string($this->display($this->run()))
            ->contains('Would migrate 1 of 1 row; 0 already shared, 0 skipped, 0 failed.');
    }

    /**
     * "No cap" is said in one place: `deduplication.maxBytes => null`. A row
     * larger than any sane default then migrates without an option.
     */
    public function aNullCapInTheSettingsMeansNoCap(): void
    {
        $contents = str_repeat('x', 300_000);
        $this->store('a', $contents);

        $this->run(['--apply' => true], settings: new DedupSettings(maxBytes: null));

        Assert::same($this->repository->find('a')?->relativePath, $this->blobFor('common', $contents)->relativePath());
    }

    /**
     * Leaving `--max-bytes` out means the configured cap, the one the live
     * path applies — not a default of the command's own that could differ
     * from it. Passing the option overrides it for this run.
     */
    public function leavingMaxBytesOutMeansTheConfiguredCap(): void
    {
        $unique = $this->store('a', 'hello')->relativePath;
        $settings = new DedupSettings(maxBytes: 4);

        $display = $this->display($this->run(['--apply' => true], settings: $settings));

        Assert::string($display)->contains('skipping a: 5 bytes is over --max-bytes');
        Assert::same($this->repository->find('a')?->relativePath, $unique);

        $this->run(['--apply' => true, '--max-bytes' => '5'], settings: $settings);

        Assert::same($this->repository->find('a')?->relativePath, $this->blobFor('common', 'hello')->relativePath());
    }

    /**
     * The cap goes on to the store too, which refuses an oversized object
     * itself rather than trusting a caller that already checked — and a
     * setting of "no limit" reaches it as the store's own "no cap", zero.
     */
    public function theCapIsHandedToTheStore(): void
    {
        $this->store('a', 'hello');
        $this->store('b', 'other');

        $this->run(['--apply' => true, '--limit' => 1, '--max-bytes' => 5]);
        $this->run(['--apply' => true, '--after' => 'a'], settings: new DedupSettings(maxBytes: null));

        Assert::same($this->store->maxBytesGivenFor($this->blobFor('common', 'hello')->relativePath()), 5);
        Assert::same($this->store->maxBytesGivenFor($this->blobFor('common', 'other')->relativePath()), 0);
    }

    /**
     * Leaving `--scope` out means the configured scope, which is what the
     * running storage keys uploads with.
     */
    public function leavingScopeOutMeansTheConfiguredScope(): void
    {
        $this->store('a', 'hello');

        $display = $this->display(
            $this->run(['--apply' => true], settings: new DedupSettings(scope: DedupScope::Global)),
        );

        Assert::string($display)->contains('Scope global,');
        Assert::same(
            $this->repository->find('a')?->relativePath,
            $this->blobFor('common', 'hello', DedupScope::Global)->relativePath(),
        );
    }

    /**
     * One meaning for a bounding option, the one core's commands have: a
     * positive whole number. `--max-bytes=0` used to lift the cap and
     * `--limit=0` meant one row; `100MB` read as a number is zero, and an
     * unanchored pattern takes `x100` for 100. All refused, nothing migrated.
     */
    #[DataProvider('badNumbersProvider')]
    public function aBoundingOptionThatIsNotAPositiveWholeNumberIsRefused(string $option, string $value): void
    {
        $unique = $this->store('a', 'hello')->relativePath;
        $refused = null;

        try {
            $this->run(['--apply' => true, "--{$option}" => $value]);
        } catch (InvalidOptionException $e) {
            $refused = $e->getMessage();
        }

        Assert::same($refused, sprintf('--%s must be a positive whole number, got "%s"', $option, $value));
        Assert::same($this->repository->find('a')?->relativePath, $unique);
        Assert::same($this->store->writeCount(), 1);
    }

    public static function badNumbersProvider(): iterable
    {
        foreach (['limit', 'max-bytes'] as $option) {
            foreach (['0', '-1', '100MB', 'x100', '1.5', '', ' 5', '1e3', '9999999999999999999'] as $value) {
                yield "--{$option}={$value}" => [$option, $value];
            }
        }
    }

    /**
     * A row exactly at the cap is within it. Off by one here means the boundary
     * documented in `--max-bytes` is not the boundary enforced.
     */
    public function aRowExactlyAtTheCapStillMigrates(): void
    {
        $this->store('a', 'hello');

        $this->run(['--apply' => true, '--max-bytes' => '5']);

        Assert::same($this->repository->find('a')?->relativePath, $this->blobFor('common', 'hello')->relativePath());
    }

    /**
     * The cap is checked twice, and the second check is the one that matters.
     * The first uses the size the row records, and this class already treats a
     * recorded size as something that can have drifted — so a row understating
     * itself was read in full whatever the cap said, which is the single thing
     * `--max-bytes` exists to prevent. The second check sees the number counted
     * while hashing.
     */
    public function aRowUnderstatingItsSizeIsStoppedByTheCountedNumber(): void
    {
        $this->store('a', 'hello', size: 1);

        $tester = $this->run(['--apply' => true, '--max-bytes' => '2']);

        Assert::string($this->display($tester))
            ->contains('skipping a: 5 bytes counted is over --max-bytes, though the row said 1');
        Assert::null($this->repository->find('a')?->contentHash, 'and it was not migrated');
        // Counted as skipped, not as failed, and the distinction is the point:
        // the store refuses the same object a moment later and the row stays
        // put either way, so "not migrated" alone cannot tell a bounded run
        // from a broken one — and only the failed count turns the exit red.
        Assert::string($this->display($tester))->contains('0 already shared, 1 skipped, 0 failed');
        Assert::same($tester->getStatusCode(), Command::SUCCESS);
    }

    /**
     * The row gets the size counted while hashing — the number the ledger was
     * given — not the store's answer on the reuse branch, which measures the
     * object already there. The live `add()` does the same for the same
     * reason.
     */
    public function theRowGetsTheCountedSizeNotTheReusedObjects(): void
    {
        $this->store('a', 'hello');
        $this->store('b', 'hello');
        $this->run(['--apply' => true, '--limit' => '1']);
        $this->store->misreportReuseSize(3);

        $this->run(['--apply' => true, '--after' => 'a']);

        Assert::same($this->repository->find('b')?->size, 5);
    }

    public function theSkipMessageNamesTheRowAndItsSize(): void
    {
        $this->store('a', 'hello');

        Assert::string($this->display($this->run(['--apply' => true, '--max-bytes' => '2'])))
            ->contains('skipping a: 5 bytes is over --max-bytes');
    }

    /**
     * The closing advice only appears when there is something to clean up.
     * Telling an operator to run the collector after a run that moved nothing
     * is how the collector gets run on a schedule nobody reviewed.
     */
    public function theOrphanReminderOnlyFollowsRealWork(): void
    {
        Assert::string($this->display($this->run(['--apply' => true])))->notContains('filestorage:gc');

        $this->store('a', 'hello');
        Assert::string($this->display($this->run()))->notContains('filestorage:gc');
    }

    /**
     * The size in the ledger is counted from the bytes, not read off the row.
     * A row whose recorded size drifted — exactly what `verify --deep` exists to
     * find — would otherwise reserve the real hash beside a stale size, and
     * every later upload of that content would fail on the mismatch.
     */
    public function theReservedSizeComesFromTheBytesNotTheRow(): void
    {
        $this->store('a', 'hello', size: 9_999);

        $this->run(['--apply' => true]);

        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->size, 5);
    }

    /**
     * A row that fails mid-migration must not leave its reservation behind: the
     * blob would stay alive forever, holding bytes nothing references.
     */
    public function aFailedRowReleasesItsReservation(): void
    {
        $this->store('a', 'hello');
        $this->store->failNextPut();

        $tester = $this->run(['--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains('1 row could not be migrated.');
        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->reservationCount, 0);
    }


    /**
     * The full closing sentence: it is the only place the operator is told the
     * old objects still exist and what reclaims them. A truncated version reads
     * as "done", and the storage never shrinks.
     */
    public function theClosingLineSaysExactlyWhatIsLeftToDo(): void
    {
        $this->store('a', 'hello');

        // Asserted in two halves because the success block hard-wraps at the
        // terminal width; together they still pin both concatenation operands.
        $display = $this->display($this->run(['--apply' => true]));

        Assert::string($display)->contains('Done. The objects the migrated rows used to point at are orphans now');
        Assert::string($display)->contains('reclaim them with `filestorage:gc --orphans --apply` once in-flight reads');
    }

    /**
     * The short recipe is wrong for the installation that is *most* likely to
     * run this: `gc --orphans` refuses under a bound scope provider, and this
     * command only works under one when the ambient scope is set. Sending a
     * multi-tenant operator to a command that will not run leaves the objects
     * stranded with nothing linking the refusal back to here.
     */
    public function theClosingLineSendsAMultiTenantOperatorSomewhereThatWorks(): void
    {
        $this->store('a', 'hello');

        $tester = new CommandTester(new DeduplicateCommand(
            stores: new StoreRegistry([$this->store]),
            repository: $this->repository,
            ledger: $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            scopes: new FixedScope('tenant-a'),
        ));
        $tester->execute(['--apply' => true]);

        $display = $this->display($tester);

        Assert::string($display)->contains('maintenance entry point that leaves');
        Assert::string($display)->contains('the sweep refuses under a bound scope provider');
    }

    public function theLimitCanBeOne(): void
    {
        $this->store('a', 'one');
        $this->store('b', 'two');

        $tester = $this->run(['--apply' => true, '--limit' => '1']);

        Assert::string($this->display($tester))->contains('Migrated 1 of 1 row');
        Assert::null($this->repository->find('b')?->contentHash);
    }

    /**
     * A row in another store is skipped on the store name alone, before its
     * bytes are looked for. Falling through would migrate a row whose path
     * happens to exist here — pointing this store's object at another store's
     * record.
     */
    public function aRowInAnotherStoreIsSkippedEvenWhenItsPathExistsHere(): void
    {
        $here = $this->store('a', 'hello');
        $this->repository->save(File::create(
            id: 'b',
            storeName: 'elsewhere',
            groupName: 'common',
            relativePath: $here->relativePath,
            originalName: 'a.txt',
            size: 5,
            createdAt: $this->at('00:00'),
        ));

        $this->run(['--apply' => true]);

        Assert::same($this->repository->find('b')?->relativePath, $here->relativePath);
        Assert::null($this->repository->find('b')?->contentHash);
    }

    /**
     * The key generator is swappable, and the migration has to use the injected
     * one — a migration keyed differently from the running storage lands every
     * row where no future upload will look.
     */
    public function anInjectedKeyGeneratorDecidesWhereRowsLand(): void
    {
        $this->store('a', 'hello');
        $tester = new CommandTester(new DeduplicateCommand(
            stores: new StoreRegistry([$this->store]),
            repository: $this->repository,
            ledger: $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            keys: new FixedKeyGenerator('shared/one'),
        ));
        $tester->execute(['--apply' => true]);

        Assert::same(
            $this->repository->find('a')?->relativePath,
            'shared/one/' . hash('sha256', 'hello') . '/original.bin',
        );
    }

    /**
     * The extension comes from the media type the row recorded — the type
     * detected when the file was added — through the same map the live path
     * uses.
     */
    public function aFlatKeyCarriesTheRecordedTypesExtension(): void
    {
        $this->useFlatLayout();
        $this->store('a', 'hello', mimeType: 'text/plain');

        $this->run(['--apply' => true], keys: new FlatSha256KeyGenerator(), extensions: new ExtensionMap(['text/plain' => 'text']));

        Assert::same($this->repository->find('a')?->relativePath, (new FlatSha256KeyGenerator())->generate(
            DedupScope::TenantGroup->keyFor('common', null),
            hash('sha256', 'hello'),
            'text',
        ));
    }

    /**
     * The migration and the live path must agree on every content key, or the
     * rows they produce never share an object. A file added through the
     * deduplicating facade is already where the command would put it.
     */
    public function aFileTheLivePathSharedIsAlreadyWhereTheCommandWouldPutIt(): void
    {
        $this->useFlatLayout();
        $clock = new StaticClock($this->at('00:00'));
        $stores = new StoreRegistry([$this->store]);
        $storage = (new DeduplicatingStorageFactory(
            unique: new Storage(
                stores: $stores,
                repository: $this->repository,
                pathGenerator: new RandomPathGenerator(),
                mimeTypeDetector: new FinfoMimeTypeDetector(),
                idGenerator: new Uuid7IdGenerator($clock),
                policies: new PolicyRegistry(),
                deliveryPolicies: new DeliveryPolicyRegistry(),
                clock: $clock,
                defaultUrlTtl: new DateInterval('PT1H'),
            ),
            stores: $stores,
            repository: $this->repository,
            ledger: $this->ledger,
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator($clock),
            policies: new PolicyRegistry(),
            clock: $clock,
            keys: new FlatSha256KeyGenerator(),
        ))->create();
        $storage->add(Upload::fromStream($this->factory->createStream('hello'), 'a.txt', $this->factory));

        $display = $this->display($this->run(['--apply' => true], keys: new FlatSha256KeyGenerator()));

        Assert::string($display)->contains('Migrated 0 of 1 row; 1 already shared, 0 skipped, 0 failed.');
    }

    /**
     * Content longer than one read: the byte counter has to accumulate across
     * chunks, or the ledger records the size of the last chunk.
     */
    public function theSizeAccumulatesAcrossReads(): void
    {
        $contents = str_repeat('x', 700_000);
        $this->store('a', $contents);

        $this->run(['--apply' => true]);

        Assert::same($this->ledger->find($this->blobFor('common', $contents))?->size, 700_000);
    }

    /**
     * Summary A1: a flat key under the default `DirectoryLayout` makes deleting
     * one blob delete its whole fan-out bucket. Refused before any row is read —
     * in a dry run too, whose report would name targets that must never exist.
     */
    public function aFlatKeyGeneratorOnTheDirectoryLayoutIsRefusedBeforeAnythingIsWritten(): void
    {
        $file = $this->store('a', 'hello');
        $writes = $this->store->writeCount();

        $tester = $this->run(['--apply' => true], keys: new FlatSha256KeyGenerator());
        $dryRun = $this->run([], keys: new FlatSha256KeyGenerator());

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($dryRun->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains('cannot share a store');
        Assert::string($this->display($dryRun))->notContains('would move');
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
        Assert::same($this->store->writeCount(), $writes);
        Assert::null($this->ledger->find(BlobId::create('upload', (new FlatSha256KeyGenerator())->generate(
            DedupScope::TenantGroup->keyFor('common', null),
            hash('sha256', 'hello'),
            'txt',
        ))));
    }

    /**
     * With no provider bound the command cannot see `scope_id`: in a
     * multi-tenant table it paged every tenant's rows and keyed them all into
     * `sha/shared/...`, so two tenants' identical files shared one blob under a
     * scope that promises they never do. Refused while any row carries a
     * tenant; `--scope=global` is the one scope that pools them on purpose.
     */
    public function tenantRowsWithoutABoundProviderAreRefused(): void
    {
        $acme = $this->store('a', 'hello', tenant: 'acme');
        $beta = $this->store('b', 'hello', tenant: 'beta');

        $tester = $this->run(['--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains($this->normalised(
            'No ' . FileScopeProviderInterface::class . ' is bound, but rows belong to tenants. Run this command '
            . 'once per tenant with the tenant established, as the application\'s other CLI jobs do, or pass '
            . '--scope=global to share across tenants on purpose.',
        ));
        Assert::same($this->repository->find('a')?->relativePath, $acme->relativePath);
        Assert::same($this->repository->find('b')?->relativePath, $beta->relativePath);
        Assert::null($this->ledger->find($this->blobFor('common', 'hello')));
    }

    public function tenantRowsWithoutABoundProviderMayBePooledOnPurposeWithTheGlobalScope(): void
    {
        $this->store('a', 'hello', tenant: 'acme');
        $this->store('b', 'hello', tenant: 'beta');
        $blob = $this->blobFor('common', 'hello', DedupScope::Global);

        Assert::same($this->run(['--apply' => true, '--scope' => 'global'])->getStatusCode(), Command::SUCCESS);

        Assert::same($this->repository->find('a')?->relativePath, $blob->relativePath());
        Assert::same($this->repository->find('b')?->relativePath, $blob->relativePath());
    }

    /**
     * A generator that drops the tenant from the key turns the per-tenant pool
     * the bound provider establishes into one shared by every tenant.
     */
    public function aGeneratorThatIgnoresTheTenantIsRefusedUnderATenantScope(): void
    {
        $this->useFlatLayout();
        $stores = new StoreRegistry([$this->store]);
        $keys = new FlatSha256KeyGenerator(prefix: 'blobs');

        $tester = $this->run(['--apply' => true], stores: $stores, keys: $keys, scopes: new FixedScope('acme'));
        $global = $this->run(
            ['--apply' => true, '--scope' => 'global'],
            stores: $stores,
            keys: $keys,
            scopes: new FixedScope('acme'),
        );

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))->contains('ignores the tenant');
        Assert::string($this->display($tester))->contains('choose the "global" scope to share across tenants on purpose');
        Assert::same($global->getStatusCode(), Command::SUCCESS);
    }

    /**
     * Flat content keys need the sibling layout; under `DirectoryLayout` the
     * command refuses them (summary A1).
     */
    private function useFlatLayout(): void
    {
        $this->inner = new InMemoryStore('upload', $this->factory, new StaticClock($this->at('00:00')), new FlatSiblingLayout());
        $this->store = new ContentAddressableInMemoryStore($this->inner);
    }

    private function run(
        array $arguments = [],
        ?StoreRegistry $stores = null,
        ?DbBlobLedger $ledger = null,
        ?ContentAddressedKeyGeneratorInterface $keys = null,
        ?ExtensionMap $extensions = null,
        ?FileScopeProviderInterface $scopes = null,
        ?DedupSettings $settings = null,
    ): CommandTester {
        $tester = new CommandTester(new DeduplicateCommand(
            stores: $stores ?? new StoreRegistry([$this->store]),
            repository: $scopes === null ? $this->repository : new DbRepository($this->database->db, scopes: $scopes),
            ledger: $ledger ?? $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            scopes: $scopes,
            keys: $keys,
            extensions: $extensions,
            settings: $settings ?? new DedupSettings(),
        ));
        $tester->execute($arguments);

        return $tester;
    }

    private function store(
        string $id,
        string $contents,
        string $group = 'common',
        ?string $description = null,
        ?int $size = null,
        ?string $mimeType = null,
        ?string $tenant = null,
    ): File {
        $result = $this->inner->write(
            Upload::fromStream($this->factory->createStream($contents), 'a.txt', $this->factory),
            $group,
            new RandomPathGenerator(),
        );

        $file = File::create(
            id: $id,
            storeName: 'upload',
            groupName: $group,
            relativePath: $result->relativePath,
            originalName: 'a.txt',
            size: $size ?? $result->size,
            createdAt: $this->at('00:00'),
            mimeType: $mimeType,
            description: $description,
        );
        ($tenant === null ? $this->repository : new DbRepository($this->database->db, scopes: new FixedScope($tenant)))
            ->save($file);

        return $file;
    }

    private function blobFor(string $group, string $contents, DedupScope $scope = DedupScope::TenantGroup): BlobId
    {
        return BlobId::create('upload', (new Sha256KeyGenerator())->generate(
            $scope->keyFor($group, null),
            hash('sha256', $contents),
        ));
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-01-01T{$time}:00.000000+00:00");
    }

    /**
     * `files()` is a generator and the mapper throws mid-iteration, so one
     * hand-edited row aborted the whole run before the summary and before the
     * cursor was printed — leaving no counts and no way to resume.
     */
    public function anUnreadableRowIsReportedWithTheCursorRatherThanThrown(): void
    {
        $this->store('a', 'hello');
        $this->database->db
            ->createCommand("UPDATE filestorage_file SET metadata = 'not json' WHERE id = :id", [':id' => 'a'])
            ->execute();

        $tester = $this->run(['--apply' => true]);

        Assert::string($this->display($tester))->contains('unreadable row after');
    }

    /**
     * The console output with wrapping squeezed out.
     *
     * SymfonyStyle wraps its blocks to the console width, and that width is not
     * the same on every CI runner — a phrase that fits one line locally
     * straddles two on Windows, and the assertion fails for a reason that has
     * nothing to do with the command.
     */
    private function display(CommandTester $tester): string
    {
        return $this->normalised($tester->getDisplay());
    }

    private function normalised(string $text): string
    {
        return (string) preg_replace('/[\\s!\\[\\]]+/u', ' ', $text);
    }

    public function theScopeRefusalExplainsWhichValueToUse(): void
    {
        Assert::string($this->display($this->run(['--scope' => 'per-user'])))->contains(
            'Unknown scope "per-user". Use one of: '
            . implode(', ', array_column(DedupScope::cases(), 'value'))
            . '. It must be the scope the running storage uses — the deduplication.scope parameter, which is '
            . 'the default here — or migrated rows land on keys future uploads never join.',
        );
    }

    public function theMultiTenantAdviceSaysWhyTheSweepRefusesUnderAScope(): void
    {
        $this->store('a', 'hello');
        $tester = new CommandTester(new DeduplicateCommand(
            stores: new StoreRegistry([$this->store]),
            repository: $this->repository,
            ledger: $this->ledger,
            streams: $this->factory,
            clock: new StaticClock($this->at('01:00')),
            scopes: new FixedScope('tenant-a'),
        ));
        $tester->execute(['--apply' => true]);

        Assert::string($this->display($tester))->contains(
            '`filestorage:gc --orphans --apply` run from a maintenance entry point that leaves '
            . FileScopeProviderInterface::class
            . ' unbound — the sweep refuses under a bound scope provider, because a tenant-filtered set of rows '
            . 'cannot prove an object unreferenced',
        );
    }

    public function aSecondRunCountsEveryRowAsAlreadyShared(): void
    {
        $this->store('a', 'hello');
        $this->run(['--apply' => true]);

        $display = $this->display($this->run(['--apply' => true]));

        Assert::string($display)->contains('Migrated 0 of 1 row; 1 already shared, 0 skipped, 0 failed.');
    }

    public function anUnreadableRowFailsTheRunAndNamesTheRowBeforeIt(): void
    {
        $this->store('a', 'hello');
        $this->store('b', 'world');
        $this->database->db
            ->createCommand("UPDATE filestorage_file SET metadata = 'not json' WHERE id = :id", [':id' => 'b'])
            ->execute();

        $afterA = $this->run(['--apply' => true, '--after' => 'a']);
        $display = $this->display($afterA);

        Assert::same($afterA->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains('unreadable row after a — ');
        Assert::string($display)->contains('Migrated 0 of 0 rows; 0 already shared, 0 skipped, 1 failed.');
        Assert::string($display)->contains('1 row could not be migrated.');

        $fromStart = $this->display($this->run(['--apply' => true]));
        Assert::string($fromStart)->contains('unreadable row after (start) — ');
    }

    public function aRowOverTheCapIsSkippedBeforeItIsRead(): void
    {
        $this->store('a', 'hello');

        $display = $this->display($this->run(['--apply' => true, '--max-bytes' => '2']));

        Assert::string($display)->contains('skipping a: 5 bytes is over --max-bytes');
        Assert::string($display)->notContains('bytes counted');
    }

    public function aFailedRowNamesItselfAndTheCause(): void
    {
        $this->store('a', 'hello');
        $this->store->failNextPut();

        $display = $this->display($this->run(['--apply' => true]));

        Assert::string($display)->contains('failed a: Store is unavailable while writing');
    }

    public function anObjectThatVanishesBetweenHashingAndPublishingFailsTheRowAndReleasesIt(): void
    {
        $this->store('a', 'hello');
        $this->store->vanishAfterFirstStream();

        $tester = $this->run(['--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))
            ->contains('failed a: Object for "a" disappeared while it was being migrated');
        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->reservationCount, 0);
        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->state, BlobState::PendingDelete);
    }

    /**
     * The release is what a database outage breaks next, and it must not take
     * the run with it: the summary and the resume cursor still print, and the
     * operator is told which reservation is left to expire.
     */
    public function aReleaseThatFailsTooIsNamedInsteadOfAbortingTheRun(): void
    {
        $this->store('a', 'hello');
        $this->store->failNextPut();
        $connection = new InterceptingConnection($this->database->db);
        $transactions = 0;
        $connection->onTransaction = static function (\Closure $proceed) use (&$transactions): mixed {
            if (++$transactions === 2) {
                throw new \RuntimeException('database went away');
            }

            return $proceed();
        };
        $ledger = new DbBlobLedger($connection, $this->repository, new StaticClock($this->at('00:00')));

        $tester = $this->run(['--apply' => true], ledger: $ledger);
        $display = $this->display($tester);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains(
            'could not release the reservation for a (database went away) — it expires on its own, and '
            . '`filestorage:gc --apply` sweeps it',
        );
        Assert::string($display)->contains('Last id: a — resume with --after=a');
    }

    /**
     * The page is read before the first object is copied, so an edit has all
     * that time to land. The migration wrote its own old copy of the row.
     */
    public function anEditMadeWhileTheRowIsMigratedStays(): void
    {
        $file = $this->store('a', 'hello', description: 'old text');

        $tester = $this->run(['--apply' => true], ledger: $this->ledgerWithAWriterBeforeTheCommit(function () use ($file): void {
            $this->repository->save(File::create(
                id: $file->id,
                storeName: $file->storeName,
                groupName: $file->groupName,
                relativePath: $file->relativePath,
                originalName: 'renamed.txt',
                size: $file->size,
                createdAt: $file->createdAt,
                mimeType: 'text/plain',
                description: 'new text',
                metadata: ['alt' => 'new'],
            ));
        }));

        $row = $this->repository->find('a');
        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::same($row?->description, 'new text');
        Assert::same($row?->originalName, 'renamed.txt');
        Assert::same($row?->mimeType, 'text/plain');
        Assert::same($row?->metadata, ['alt' => 'new']);
        Assert::same($row?->relativePath, $this->blobFor('common', 'hello')->relativePath());
        Assert::same($row?->contentHash, hash('sha256', 'hello'));
        Assert::equals($row?->updatedAt, $this->at('01:00'));
        Assert::same($this->ledger->find($this->blobFor('common', 'hello'))?->referenceCount, 1);
    }

    public function aFileRemovedWhileItIsMigratedStaysRemoved(): void
    {
        $this->store('a', 'hello');

        $tester = $this->run(['--apply' => true], ledger: $this->ledgerWithAWriterBeforeTheCommit(function (): void {
            $this->repository->delete('a');
        }));

        $blob = $this->ledger->find($this->blobFor('common', 'hello'));
        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->display($tester))
            ->contains('failed a: File "a" was removed or moved while it was being migrated');
        Assert::null($this->repository->find('a'));
        Assert::same($blob?->state, BlobState::PendingDelete);
        Assert::same($blob?->reservationCount, 0);
    }

    #[DataProvider('movedRowProvider')]
    public function aRowMovedWhileItIsMigratedKeepsItsNewObject(string $storeName, ?string $path): void
    {
        $file = $this->store('a', 'hello');
        $path ??= $file->relativePath;

        $tester = $this->run(['--apply' => true], ledger: $this->ledgerWithAWriterBeforeTheCommit(function () use ($storeName, $path): void {
            $this->database->db->createCommand()
                ->update('filestorage_file', ['store_name' => $storeName, 'relative_path' => $path], ['id' => 'a'])
                ->execute();
        }));

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($this->repository->find('a')?->storeName, $storeName);
        Assert::same($this->repository->find('a')?->relativePath, $path);
    }

    public static function movedRowProvider(): iterable
    {
        yield 'to another path' => ['upload', 'replaced/original.txt'];
        yield 'to another store' => ['archive', null];
    }

    /**
     * The first transaction of a migrated row is its reservation, the second
     * one writes the row.
     */
    private function ledgerWithAWriterBeforeTheCommit(\Closure $writer): DbBlobLedger
    {
        $connection = new InterceptingConnection($this->database->db);
        $transactions = 0;
        $connection->onTransaction = static function (\Closure $proceed) use (&$transactions, $writer): mixed {
            if (++$transactions === 2) {
                $writer();
            }

            return $proceed();
        };

        return new DbBlobLedger($connection, $this->repository, new StaticClock($this->at('00:00')));
    }

    /**
     * A collector holding one content stopped the whole run, without a summary
     * and without a cursor.
     */
    public function aRowWhoseContentIsBeingDeletedFailsAloneAndTheRunGoesOn(): void
    {
        $blob = $this->blobFor('common', 'hello');
        $this->ledger->release(
            $this->ledger->reserve($blob, hash('sha256', 'hello'), 5, $this->at('00:10')),
            $this->at('00:00'),
        );
        Assert::notNull($this->ledger->claimForDeletion($this->at('00:30'), $this->at('05:00')));
        $this->store('a', 'hello');
        $this->store('b', 'other');

        $tester = $this->run(['--apply' => true]);
        $display = $this->display($tester);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains('failed a: Blob "' . $blob->key() . '" is being deleted');
        Assert::string($display)->contains('Migrated 1 of 2 rows; 0 already shared, 0 skipped, 1 failed.');
        Assert::string($display)->contains('Last id: b — resume with --after=b');
    }

    public function anObjectTheStoreCannotOpenFailsAloneAndTheRunGoesOn(): void
    {
        $this->store('a', 'hello');
        $this->store('b', 'other');
        $this->store->wrapNextStream(static fn(): never => throw new \RuntimeException('permission denied'));

        $tester = $this->run(['--apply' => true]);
        $display = $this->display($tester);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains('failed a: permission denied');
        Assert::string($display)->contains('Migrated 1 of 2 rows; 0 already shared, 0 skipped, 1 failed.');
    }

    /**
     * The tenant segment of a content key changed from 16 hex characters of
     * xxh128 to 32 of SHA-256, so a store deduplicated before the change holds
     * its blobs at keys no new upload computes. Running the command again is
     * the migration: each row moves to the new key, the blob it left is
     * scheduled — not deleted: readers may still hold its path — and a second
     * run finds everything where it belongs.
     */
    public function rowsAtAnOldTenantKeyConvergeOnTheNewOneAndLeaveTheOldBlobScheduled(): void
    {
        $scope = new FixedScope('tenant-a');
        $repository = new DbRepository($this->database->db, scopes: $scope);
        $ledger = new DbBlobLedger($this->database->db, $repository, new StaticClock($this->at('00:00')));
        $hash = hash('sha256', 'hello');
        $keys = new Sha256KeyGenerator();
        // the key as 0.4 built it
        $old = BlobId::create(
            'upload',
            $keys->generate('sha/' . substr(hash('xxh128', 'tenant-a'), 0, 16) . '/common', $hash),
        );
        $new = BlobId::create('upload', $keys->generate(DedupScope::TenantGroup->keyFor('common', 'tenant-a'), $hash));
        Assert::true($old->relativePath() !== $new->relativePath());

        foreach (['a', 'b'] as $id) {
            $reservation = $ledger->reserve($old, $hash, 5, $this->at('00:10'));
            $this->store->putIfAbsent(
                Upload::fromStream($this->factory->createStream('hello'), 'a.txt', $this->factory),
                new StoredObjectId($old->relativePath()),
            );
            $ledger->commit($reservation, File::create(
                id: $id,
                storeName: 'upload',
                groupName: 'common',
                relativePath: $old->relativePath(),
                originalName: 'a.txt',
                size: 5,
                createdAt: $this->at('00:00'),
                contentHash: $hash,
            ), $this->at('01:00'));
        }
        Assert::same($ledger->find($old)?->referenceCount, 2);

        $run = fn(): CommandTester => $this->run(['--apply' => true], ledger: $ledger, scopes: $scope);
        $first = $run();

        Assert::same($first->getStatusCode(), Command::SUCCESS);
        Assert::string($this->display($first))->contains('Migrated 2 of 2 rows; 0 already shared, 0 skipped, 0 failed.');
        foreach (['a', 'b'] as $id) {
            Assert::same($repository->find($id)?->relativePath, $new->relativePath());
        }
        Assert::same($ledger->find($new)?->state, BlobState::Active);
        Assert::same($ledger->find($new)?->referenceCount, 2);
        Assert::same($this->store->bytesAt($new->relativePath()), 'hello');

        // the old blob lost its last reference with the second row: scheduled
        // for the end of the grace period, its bytes untouched until then
        $left = $ledger->find($old);
        Assert::same($left?->state, BlobState::PendingDelete);
        Assert::same($left?->referenceCount, 0);
        Assert::same($left?->deleteAfter?->format('H:i'), '02:00');
        Assert::same($this->store->bytesAt($old->relativePath()), 'hello');

        Assert::string($this->display($run()))
            ->contains('Migrated 0 of 2 rows; 2 already shared, 0 skipped, 0 failed.');
    }

    /**
     * The row records the type detected when the file was added, and a store
     * that keeps one with the object (an S3 `Content-Type`) gets it from
     * there — the object moves, its type must not turn into a guess.
     */
    public function theRowsMediaTypeIsHandedToTheStore(): void
    {
        $this->store('a', 'hello', mimeType: 'image/png');
        $this->store('b', 'other');

        $this->run(['--apply' => true]);

        Assert::same($this->store->mediaTypeGivenFor($this->blobFor('common', 'hello')->relativePath()), 'image/png');
        Assert::null($this->store->mediaTypeGivenFor($this->blobFor('common', 'other')->relativePath()));
    }

    /**
     * A read that returns nothing before the end is a stall, not the end.
     * Taken for the end, the part that had arrived was hashed as the whole
     * object and the row was repointed at that truncated content's key. The
     * row fails instead — untouched, with nothing reserved — and the run goes
     * on to the other rows, the summary and the resume cursor.
     *
     * @param \Closure(StreamInterface): StreamInterface $stall
     */
    #[DataProvider('stalledObjectsProvider')]
    public function aStalledObjectIsAFailedRowAndTheRunGoesOn(\Closure $stall, string $message): void
    {
        $this->store('a', 'alpha');
        $stalled = $this->store('b', 'hello world');
        $this->store('c', 'gamma');
        $this->store->wrapStreamsOf($stalled->relativePath, $stall);

        $tester = $this->run(['--apply' => true]);
        $display = $this->display($tester);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains("failed b: {$message}");
        Assert::string($display)->contains('Migrated 2 of 3 rows; 0 already shared, 0 skipped, 1 failed.');
        Assert::string($display)->contains('Last id: c — resume with --after=c');
        Assert::string($display)->contains('1 row could not be migrated.');

        Assert::same($this->repository->find('b')?->toArray(), $stalled->toArray());
        Assert::same($this->store->bytesAt($stalled->relativePath), 'hello world');
        foreach (['', 'hello', 'hello world'] as $part) {
            Assert::null($this->ledger->find($this->blobFor('common', $part)), "nothing was reserved for \"{$part}\"");
        }
        Assert::same((new Query($this->database->db))->from('filestorage_blob_reservation')->count(), 0);
        Assert::same((new Query($this->database->db))->from('filestorage_blob')->count(), 2);

        Assert::same($this->repository->find('a')?->relativePath, $this->blobFor('common', 'alpha')->relativePath());
        Assert::same($this->repository->find('c')?->relativePath, $this->blobFor('common', 'gamma')->relativePath());
    }

    public static function stalledObjectsProvider(): iterable
    {
        $hashing = 'Could not hash the object: the stream returned no bytes before EOF';

        yield 'before the first byte' => [
            static fn(StreamInterface $stream): StreamInterface => StallingStream::midStream((string) $stream),
            $hashing,
        ];
        yield 'after five bytes' => [
            static fn(StreamInterface $stream): StreamInterface => StallingStream::after((string) $stream, 5),
            $hashing,
        ];
        yield 'after the last byte, without reporting the end' => [
            static fn(StreamInterface $stream): StreamInterface => new SpyStream($stream, neverEof: true),
            $hashing,
        ];
        // a body that cannot seek is spooled by Upload::fromStream() before it
        // is hashed, and the stall surfaces in that copy, as core's exception
        yield 'while a body that cannot seek is spooled' => [
            static fn(StreamInterface $stream): StreamInterface => new NonSeekableStream(
                StallingStream::after((string) $stream, 5),
            ),
            'Upload stream returned no bytes before EOF',
        ];
    }

    /**
     * A dry run reads the object too, and reports the same failure: "would
     * move" for a row whose hash could not be computed would name a key the
     * real run never lands on.
     */
    public function aStalledObjectFailsTheDryRunToo(): void
    {
        $stalled = $this->store('a', 'hello world');
        $this->store->wrapStreamsOf(
            $stalled->relativePath,
            static fn(StreamInterface $stream): StreamInterface => StallingStream::after((string) $stream, 5),
        );

        $tester = $this->run();
        $display = $this->display($tester);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($display)->contains('failed a: Could not hash the object');
        Assert::string($display)->notContains('would move a');
        Assert::string($display)->contains('Would migrate 0 of 1 row; 0 already shared, 0 skipped, 1 failed.');
    }

    /**
     * An empty read that coincides with the end is the end, not a stall.
     */
    public function anEmptyReadAtTheEndOfTheObjectEndsTheHashingPass(): void
    {
        $file = $this->store('a', 'hello');
        $this->store->wrapNextStream(
            static fn(StreamInterface $stream): StreamInterface => StallingStream::atEnd((string) $stream),
        );

        Assert::same($this->run()->getStatusCode(), Command::SUCCESS);
        Assert::same($this->repository->find('a')?->relativePath, $file->relativePath);
    }
}
