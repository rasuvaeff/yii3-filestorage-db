<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use DateTimeImmutable;
use Rasuvaeff\Yii3Filestorage\Exception\BlobBusyException;
use Rasuvaeff\Yii3Filestorage\Exception\LedgerException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobLease;
use Rasuvaeff\Yii3Filestorage\Store\BlobReservation;
use Rasuvaeff\Yii3Filestorage\Store\BlobState;
use Rasuvaeff\Yii3Filestorage\Store\BlobToken;
use Rasuvaeff\Yii3FilestorageDb\BlobRowId;
use Rasuvaeff\Yii3FilestorageDb\DbBlobLedger;
use Rasuvaeff\Yii3FilestorageDb\DbRepository;
use Rasuvaeff\Yii3FilestorageDb\PositiveInterval;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\FixedScope;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\InterceptingConnection;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\SqliteDatabase;
use Rasuvaeff\Yii3FilestorageDb\Tests\Support\StatementRecorder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Test\Support\Clock\StaticClock;

#[Test]
#[Covers(DbBlobLedger::class)]
#[Covers(BlobRowId::class)]
#[Covers(PositiveInterval::class)]
final class DbBlobLedgerTest
{
    private SqliteDatabase $database;
    private DbRepository $repository;
    private DbBlobLedger $ledger;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->database = new SqliteDatabase();
        $this->repository = new DbRepository($this->database->db);
        $this->ledger = new DbBlobLedger(
            db: $this->database->db,
            repository: $this->repository,
            clock: new StaticClock($this->at('00:00')),
        );
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->database->close();
    }

    public function aFirstReservationCreatesAWritingBlob(): void
    {
        $this->reserve();

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Writing);
        Assert::same($record?->reservationCount, 1);
        Assert::same($record?->referenceCount, 0);
        Assert::same($record?->contentHash, SqliteDatabase::HASH);
        Assert::same($record?->size, 12);
    }

    public function findReturnsNullForAnUnknownBlob(): void
    {
        Assert::null($this->ledger->find($this->blob()));
    }

    public function aSecondWriterJoinsWithItsOwnToken(): void
    {
        $first = $this->reserve();
        $second = $this->reserve();

        Assert::false($first->token->equals($second->token));
        Assert::same($this->ledger->find($this->blob())?->reservationCount, 2);
    }

    public function commitInsertsTheFileRowAndTurnsTheReservationIntoAReference(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Active);
        Assert::same($record?->referenceCount, 1);
        Assert::same($record?->reservationCount, 0);
        Assert::same($this->repository->find('a')?->id, 'a');
        Assert::same($this->repository->findBlobRowId('a'), BlobRowId::for($this->blob()));
    }

    public function commitRejectsATokenTheLedgerNeverIssued(): void
    {
        $this->reserve();

        Expect::exception(LedgerException::class)->withMessageContaining('Unknown reservation');

        $this->ledger->commit($this->forgedReservation(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
    }

    /**
     * The commit must not have written the file row before discovering the
     * reservation was gone: the whole point of one transaction is that half of
     * it cannot survive.
     */
    public function aRefusedCommitLeavesNoFileRow(): void
    {
        $this->reserve();

        try {
            $this->ledger->commit($this->forgedReservation(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        } catch (LedgerException) {
            // asserted in its own test
        }

        Assert::null($this->repository->find('a'));
    }

    public function commitRejectsAFileThatDoesNotPointAtTheBlob(): void
    {
        $reservation = $this->reserve();

        Expect::exception(LedgerException::class)->withMessageContaining('does not point at blob');

        $this->ledger->commit($reservation, SqliteDatabase::file('a', relativePath: 'elsewhere/original'), SqliteDatabase::graceEnd());
    }

    public function commitRejectsAFileStoredInAnotherStore(): void
    {
        $reservation = $this->reserve();

        Expect::exception(LedgerException::class)->withMessageContaining('does not point at blob');

        $this->ledger->commit($reservation, SqliteDatabase::file('a', storeName: 'archive'), SqliteDatabase::graceEnd());
    }

    public function reserveRejectsContentThatDisagreesWithTheStoredBlob(): void
    {
        $this->reserve();

        // spans the concatenation on purpose: asserting one half lets the operands swap undetected
        Expect::exception(LedgerException::class)
            ->withMessageContaining('already holds different content (hash ' . SqliteDatabase::HASH . ', 12 bytes)');

        $this->reserve(hash: SqliteDatabase::OTHER_HASH);
    }

    public function reserveRejectsASizeThatDisagreesWithTheStoredBlob(): void
    {
        $this->reserve();

        Expect::exception(LedgerException::class)->withMessageContaining('already holds different content');

        $this->reserve(size: 999);
    }

    public function releasingTheLastClaimSchedulesTheBlobWithoutDeletingIt(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::PendingDelete);
        Assert::same($record?->deleteAfter?->format('H:i'), '01:00');
    }

    public function releasingOneOfTwoClaimsLeavesTheBlobAlone(): void
    {
        $first = $this->reserve();
        $this->reserve();

        $this->ledger->release($first, $this->at('01:00'));

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Writing);
        Assert::same($record?->reservationCount, 1);
    }

    public function releasingAnUnknownReservationIsANoOp(): void
    {
        $this->ledger->release($this->forgedReservation(), $this->at('01:00'));

        Assert::null($this->ledger->find($this->blob()));
    }

    /**
     * One writer must not be able to release another's claim by presenting a
     * token for a different blob.
     */
    public function aTokenOnlyReleasesItsOwnBlob(): void
    {
        $reservation = $this->reserve();
        $wrongBlob = new BlobReservation($this->otherBlob(), $reservation->token, $this->at('00:10'));

        $this->ledger->release($wrongBlob, $this->at('01:00'));

        Assert::same($this->ledger->find($this->blob())?->reservationCount, 1);
    }

    public function reservingAPendingDeleteBlobRevivesIt(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        $this->reserve();

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Writing);
        Assert::null($record?->deleteAfter);
    }

    /**
     * A blob whose last reference was removed and then regained goes back to
     * active, not to writing: something committed is holding it again.
     */
    public function revivingABlobThatStillHasReferencesReturnsItToActive(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        $this->reserve();

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Active);
        Assert::same($record?->referenceCount, 1);
        Assert::same($record?->reservationCount, 1);
    }

    public function releaseFileDropsTheRowAndSchedulesTheBlob(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        Assert::true($this->ledger->releaseFile('a', $this->at('01:00')));

        Assert::null($this->repository->find('a'));
        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::PendingDelete);
        Assert::same($record?->referenceCount, 0);
    }

    public function releaseFileKeepsABlobOtherFilesStillReference(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('b'), SqliteDatabase::graceEnd());

        Assert::true($this->ledger->releaseFile('a', $this->at('01:00')));

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Active);
        Assert::same($record?->referenceCount, 1);
    }

    public function releaseFileReportsAnUnknownIdentifier(): void
    {
        Assert::false($this->ledger->releaseFile('nope', $this->at('01:00')));
    }

    public function releaseFileHandlesARowWithNoBlob(): void
    {
        $this->repository->save(SqliteDatabase::file('a'));

        Assert::true($this->ledger->releaseFile('a', $this->at('01:00')));
        Assert::null($this->ledger->find($this->blob()));
    }

    /**
     * The ledger reaches the file table only through the scoped repository, so
     * another tenant's id resolves to nothing — and neither the row nor the
     * blob accounting moves.
     */
    public function releaseFileCannotReachAnotherTenantsRow(): void
    {
        $scope = new FixedScope('tenant-a');
        $scoped = new DbRepository($this->database->db, scopes: $scope);
        $ledger = new DbBlobLedger(
            db: $this->database->db,
            repository: $scoped,
            clock: new StaticClock($this->at('00:00')),
        );
        $ledger->commit($this->reserveWith($ledger), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        $scope->switchTo('tenant-b');

        Assert::false($ledger->releaseFile('a', $this->at('01:00')));
        Assert::same($ledger->find($this->blob())?->state, BlobState::Active);
    }

    public function expiredReservationsAreSweptAndWhatTheyHeldIsScheduled(): void
    {
        $this->reserve();

        Assert::same($this->ledger->expireReservations($this->at('00:30'), $this->at('01:00')), 1);

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::PendingDelete);
        Assert::same($record?->reservationCount, 0);
    }

    public function aLiveReservationSurvivesTheSweep(): void
    {
        $this->reserve();

        Assert::same($this->ledger->expireReservations($this->at('00:05'), $this->at('01:00')), 0);
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Writing);
    }

    public function aReservationIsSweptExactlyAtItsDeadline(): void
    {
        $this->reserve();

        Assert::same($this->ledger->expireReservations($this->at('00:09'), $this->at('01:00')), 0);
        Assert::same($this->ledger->expireReservations($this->at('00:10'), $this->at('01:00')), 1);
    }

    /**
     * The sweep updates only the blobs whose reservations it just deleted. A
     * pass over every row would push each already-scheduled blob's grace period
     * forward on every collection run — and since a run always sweeps first,
     * nothing would ever become collectable.
     */
    public function theSweepDoesNotPostponeAnAlreadyScheduledBlob(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::same($this->ledger->expireReservations($this->at('02:00'), $this->at('03:00')), 0);

        Assert::same($this->ledger->find($this->blob())?->deleteAfter?->format('H:i'), '01:00');
        Assert::true($this->ledger->claimForDeletion($this->at('02:00'), $this->at('02:05')) !== null);
    }

    /**
     * A swept reservation on a blob a file still references must not schedule
     * it: the sweep is about abandoned writers, not about live rows.
     */
    public function aSweepDoesNotScheduleAReferencedBlob(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $this->reserve();

        $this->ledger->expireReservations($this->at('00:30'), $this->at('01:00'));

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Active);
    }

    public function nothingIsCollectableBeforeItsGracePeriodEnds(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::null($this->ledger->claimForDeletion($this->at('00:59'), $this->at('01:05')));
    }

    public function anExpiredScheduleIsClaimedExclusively(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Assert::same($lease?->blob->key(), $this->blob()->key());
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Deleting);
        Assert::null($this->ledger->claimForDeletion($this->at('01:01'), $this->at('01:06')));
    }

    public function aBlobThatIsNotReadyIsSkippedRatherThanEndingTheScan(): void
    {
        $this->ledger->release($this->reserve(), $this->at('02:00'));
        $this->ledger->release($this->reserveOther(), $this->at('01:00'));

        $lease = $this->ledger->claimForDeletion($this->at('01:30'), $this->at('01:35'));

        Assert::same($lease?->blob->key(), $this->otherBlob()->key());
    }

    public function anAbandonedLeaseIsStolenAfterItExpires(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $first = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        $second = $this->ledger->claimForDeletion($this->at('01:05'), $this->at('01:10'));

        Assert::instanceOf($first, BlobLease::class);
        Assert::instanceOf($second, BlobLease::class);
        Assert::false($first->token->equals($second->token));
    }

    public function aStolenLeaseCanNoLongerCompleteTheDeletion(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $first = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));
        $this->ledger->claimForDeletion($this->at('01:05'), $this->at('01:10'));

        Assert::false($this->ledger->completeDeletion($first ?? $this->forgedLease()));
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Deleting);
    }

    public function completingADeletionRemovesTheLedgerRow(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Assert::true($this->ledger->completeDeletion($lease ?? $this->forgedLease()));
        Assert::null($this->ledger->find($this->blob()));
    }

    public function completingWithoutALeaseIsRefused(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::false($this->ledger->completeDeletion($this->forgedLease()));
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::PendingDelete);
    }

    /**
     * The race the whole design exists for: a writer commits between the claim
     * and the delete. In memory this branch is unreachable; here it is one
     * statement away, and the `NOT EXISTS` guard is what refuses it.
     */
    public function aBlobReferencedAgainAfterTheClaimIsNotDeleted(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        // a concurrent writer that already held a reservation commits its row
        $this->repository->save(SqliteDatabase::file('a'), $this->blob());

        Assert::false($this->ledger->completeDeletion($lease ?? $this->forgedLease()));
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Deleting);
    }

    /**
     * Same race, but on the scheduling side: a reservation taken between the
     * release and the schedule keeps the blob out of the collection queue.
     */
    public function aBlobReservedAgainIsNotScheduled(): void
    {
        $first = $this->reserve();
        $this->reserve();

        $this->ledger->release($first, $this->at('01:00'));

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Writing);
        Assert::null($this->ledger->claimForDeletion($this->at('02:00'), $this->at('02:05')));
    }

    public function abandoningADeletionReturnsTheBlobToTheQueueWithBackoff(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Assert::true($this->ledger->abandonDeletion($lease ?? $this->forgedLease(), $this->at('02:00')));

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::PendingDelete);
        Assert::same($record?->deleteAfter?->format('H:i'), '02:00');
        Assert::null($record?->leaseExpiresAt);
    }

    public function abandoningWithoutALeaseIsRefused(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::false($this->ledger->abandonDeletion($this->forgedLease(), $this->at('02:00')));
    }

    /**
     * A blob a collector is holding keeps its lease through a release of some
     * other claim. Only the holder, or the expiry, moves it.
     */
    public function schedulingDoesNotDisturbALeasedBlob(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        $this->ledger->release($this->forgedReservation(), $this->at('03:00'));

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Deleting);
        Assert::true($this->ledger->completeDeletion($lease ?? $this->forgedLease()));
    }

    public function reservingADeletingBlobIsRefusedAsBusy(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Expect::exception(BlobBusyException::class)->withMessageContaining('is being deleted');

        $this->reserve();
    }

    /**
     * The probe from the 1.0 review (`remigrate.php`): `filestorage:deduplicate`
     * repointing a row that already shared a blob — another `--scope`, another
     * key generator — left the old blob `active` with no reference, where
     * neither the blob collector nor the orphan sweep would ever take it.
     */
    public function repointingACommittedRowSchedulesTheBlobItLeft(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        // the grace period end is the caller's: the ledger has none of its own
        $this->ledger->commit($this->reserveOther(), $this->fileOnOtherBlob('a'), $this->at('05:30'));

        $left = $this->ledger->find($this->blob());
        Assert::same($left?->state, BlobState::PendingDelete);
        Assert::same($left?->referenceCount, 0);
        Assert::same($left?->deleteAfter?->format('H:i'), '05:30');
        Assert::same($this->ledger->find($this->otherBlob())?->state, BlobState::Active);
        Assert::null($this->ledger->claimForDeletion($this->at('05:29'), $this->at('05:35')));
        Assert::true($this->ledger->claimForDeletion($this->at('05:30'), $this->at('05:35')) instanceof BlobLease);
    }

    public function repointingLeavesABlobOtherRowsStillReferenceActive(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('b'), SqliteDatabase::graceEnd());
        $this->ledger->commit($this->reserveOther(), $this->fileOnOtherBlob('a'), SqliteDatabase::graceEnd());

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Active);
        Assert::same($this->ledger->find($this->blob())?->referenceCount, 1);
    }

    public function recommittingARowToTheSameBlobDoesNotScheduleIt(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Active);
        Assert::null($this->ledger->find($this->blob())?->deleteAfter);
    }

    /**
     * A collector that died between its claim and its delete leaves the row
     * `deleting` until the next `gc`. Once the lease has expired a writer
     * joins rather than failing until then: since 0.9 the collector deletes
     * through the quarantine, a stale collector's `completeDeletion()` is
     * refused, and it restores — keeping the bytes the writer re-published.
     */
    public function aWriterJoinsABlobWhoseDeletionLeaseExpired(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $lease = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        $later = $this->ledgerAt('01:05');
        $reservation = $later->reserve($this->blob(), SqliteDatabase::HASH, 12, $this->at('01:20'));

        $record = $later->find($this->blob());
        Assert::same($record?->state, BlobState::Writing);
        Assert::null($record?->leaseExpiresAt);
        Assert::false($this->ledger->completeDeletion($lease ?? $this->forgedLease()), 'the stale lease must not delete');
        Assert::false($this->ledger->abandonDeletion($lease ?? $this->forgedLease(), $this->at('02:00')));

        $later->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        Assert::same($later->find($this->blob())?->state, BlobState::Active);
    }

    /**
     * The join and the claim are not serialised by a lock: a writer can read
     * an `active` blob, and a collector with a snapshot that does not see the
     * writer's uncommitted reservation can claim it after the last reference
     * goes. `commit()` used to activate that `deleting` row regardless,
     * erasing the lease while the collector deleted the bytes.
     */
    public function commitRefusesABlobAClaimTookAfterTheReservation(): void
    {
        $reservation = $this->reserve();
        $this->database->db->createCommand()->update(
            'filestorage_blob',
            ['state' => BlobState::Deleting->value, 'lease_token' => 'cafebabecafebabe', 'lease_expires_at' => '2026-01-01T01:05:00.000000+00:00'],
            ['id' => BlobRowId::for($this->blob())],
        )->execute();

        try {
            $this->ledger->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
            Assert::fail('Expected LedgerException');
        } catch (LedgerException $e) {
            Assert::string($e->getMessage())->contains('is being deleted');
        }

        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Deleting);
        Assert::same($record?->reservationCount, 1, 'the reservation is rolled back, not consumed');
        Assert::null($this->repository->find('a'));
        Assert::true($this->ledger->completeDeletion(new BlobLease($this->blob(), new BlobToken('cafebabecafebabe'), $this->at('01:05'))) === false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPositiveIntervalProvider(): iterable
    {
        yield 'zero' => ['PT0S'];
        yield 'zero days' => ['P0D'];
    }

    /**
     * Two blobs with the same content in different stores are two rows. A
     * ledger keyed by hash would have merged them, and a delete in one store
     * would have removed what the other still points at.
     */
    public function theSameContentInAnotherStoreIsADifferentBlob(): void
    {
        $this->reserve();
        $other = BlobId::create('archive', 'sha/e3/b0/original');
        $this->ledger->reserve($other, SqliteDatabase::HASH, 12, $this->at('00:10'));

        Assert::same($this->ledger->find($this->blob())?->reservationCount, 1);
        Assert::same($this->ledger->find($other)?->reservationCount, 1);
        Assert::same((new Query($this->database->db))->from('filestorage_blob')->count(), 2);
    }

    /**
     * A ledger row that cannot be read is loud, because the alternative is a
     * collector acting on a state or a counter it guessed.
     *
     * @param scalar|null $value
     */
    #[DataProvider('corruptBlobRowProvider')]
    public function aBlobRowThatCannotBeReadIsLoud(string $column, mixed $value, string $message): void
    {
        $this->reserve();
        $this->database->db->createCommand()
            ->update('filestorage_blob', [$column => $value], ['id' => BlobRowId::for($this->blob())])
            ->execute();

        Expect::exception(LedgerException::class)->withMessageContaining($message);

        $this->ledger->find($this->blob());
    }

    /**
     * @return iterable<string, array{string, scalar|null, string}>
     */
    public static function corruptBlobRowProvider(): iterable
    {
        // NOT NULL columns keep the null cases out of reach; what a corrupted
        // row can actually hold is a wrong *value*
        yield 'an unknown state' => ['state', 'confused', 'unknown state'];
        yield 'an empty hash' => ['content_hash', '', 'must hold a non-empty string'];
        yield 'a negative size' => ['size', -3, 'must hold a non-negative integer'];
        yield 'a negative numeric string size' => ['size', '-12', 'must hold a non-negative integer'];
        // Non-numeric text in `size` is unreachable here: `yiisoft/db` typecasts
        // on read from the column schema, so SQLite hands back an int whatever
        // was written. The string branch in the reader is for drivers that
        // return `bigint` as a string; `FileRowMapperTest` covers it directly.
    }

    /**
     * Every ledger statement has to name the blob it means. A guard reduced to
     * state and counters passes every single-blob test here and rewrites the
     * whole ledger the first time two blobs exist — and `['and', [], …]` is
     * not a contradiction in `yiisoft/db`, it is a clause that disappears.
     */
    public function schedulingOneBlobLeavesEveryOtherAlone(): void
    {
        $this->reserveOther();
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::PendingDelete);
        Assert::same($this->ledger->find($this->otherBlob())?->state, BlobState::Writing);
    }

    /**
     * "Is anything holding this blob?" means *this* blob. A guard that asked
     * whether anything holds *any* blob would refuse to collect anything for
     * as long as the installation had one live file — which is always.
     */
    public function anotherBlobsReferencesAndClaimsDoNotBlockCollection(): void
    {
        $this->ledger->commit($this->reserveOther(), $this->fileOnOtherBlob('other'), SqliteDatabase::graceEnd());
        $this->reserveOther();

        $this->ledger->release($this->reserve(), $this->at('01:00'));

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::PendingDelete);
        Assert::instanceOf(
            $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05')),
            BlobLease::class,
        );
    }

    public function claimingOneBlobDoesNotLeaseAnother(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->ledger->release($this->reserveOther(), $this->at('01:00'));

        $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        $states = [
            $this->ledger->find($this->blob())?->state,
            $this->ledger->find($this->otherBlob())?->state,
        ];
        Assert::same(\count(array_filter(
            $states,
            static fn(?BlobState $s): bool => $s === BlobState::Deleting,
        )), 1);
    }

    public function completingADeletionRemovesOnlyItsOwnRow(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->ledger->release($this->reserveOther(), $this->at('01:00'));
        $first = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));
        $second = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Assert::true($this->ledger->completeDeletion($first ?? $this->forgedLease()));

        Assert::same(
            $this->ledger->find(($second ?? $this->forgedLease())->blob)?->state,
            BlobState::Deleting,
        );
    }

    public function abandoningADeletionTouchesOnlyItsOwnRow(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->ledger->release($this->reserveOther(), $this->at('01:00'));
        $first = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));
        $second = $this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05'));

        Assert::true($this->ledger->abandonDeletion($first ?? $this->forgedLease(), $this->at('02:00')));

        Assert::same(
            $this->ledger->find(($second ?? $this->forgedLease())->blob)?->state,
            BlobState::Deleting,
        );
    }

    /**
     * A commit consumes exactly one reservation. Consuming by token alone, or
     * by blob alone, would take a claim another writer is still holding.
     */
    public function committingConsumesOnlyItsOwnReservation(): void
    {
        $mine = $this->reserve();
        $theirs = $this->reserve();
        $elsewhere = $this->reserveOther();

        $this->ledger->commit($mine, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        Assert::same($this->ledger->find($this->blob())?->reservationCount, 1);
        Assert::same($this->ledger->find($this->otherBlob())?->reservationCount, 1);
        // the survivors are still usable, which is what "not consumed" means
        $this->ledger->commit($theirs, SqliteDatabase::file('b'), SqliteDatabase::graceEnd());
        Assert::same($this->ledger->find($this->blob())?->referenceCount, 2);
        Assert::same($elsewhere->blob->key(), $this->otherBlob()->key());
    }

    public function committingOneBlobDoesNotActivateAnother(): void
    {
        $this->reserveOther();

        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());

        Assert::same($this->ledger->find($this->otherBlob())?->state, BlobState::Writing);
    }

    public function revivingOneBlobDoesNotTouchAnother(): void
    {
        $this->ledger->release($this->reserveOther(), $this->at('02:00'));
        $this->ledger->release($this->reserve(), $this->at('01:00'));

        $this->reserve();

        Assert::same($this->ledger->find($this->blob())?->state, BlobState::Writing);
        $other = $this->ledger->find($this->otherBlob());
        Assert::same($other?->state, BlobState::PendingDelete);
        Assert::same($other?->deleteAfter?->format('H:i'), '02:00');
    }

    /**
     * The candidate scan and the claim are two statements, so a blob can gain
     * a reference between them. The claim has to notice, and the caller has to
     * read the affected-row count rather than assume the update did something.
     */
    public function aScheduledBlobThatRegainedAReferenceIsNotCollected(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->repository->save(SqliteDatabase::file('a'), $this->blob());

        Assert::null($this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05')));
        Assert::same($this->ledger->find($this->blob())?->state, BlobState::PendingDelete);
    }

    /**
     * Core's optional batch lookup (review 1.0 pass 2, maintenance N7):
     * `filestorage:gc` asks the ledger about every object of every quarantine
     * entry on every run. `findMany()` answers what `find()` answers for each
     * blob — counts and dates included — and leaves out the unknown ones.
     */
    public function findManyAnswersWhatFindAnswersForEachBlob(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $this->reserve();
        $this->ledger->commit($this->reserveOther(), $this->fileOnOtherBlob('b'), SqliteDatabase::graceEnd());
        $this->ledger->releaseFile('b', $this->at('01:00'));
        $writing = BlobId::create('upload', 'sha/aa/bb/original');
        $this->ledger->reserve($writing, SqliteDatabase::HASH, 5, $this->at('00:10'));
        $unknown = BlobId::create('upload', 'sha/ff/ff/original');

        $records = $this->ledger->findMany([$this->blob(), $this->otherBlob(), $writing, $unknown, $this->blob()]);

        Assert::same(array_keys($records), [$this->blob()->key(), $this->otherBlob()->key(), $writing->key()]);
        foreach ([$this->blob(), $this->otherBlob(), $writing] as $blob) {
            Assert::equals($records[$blob->key()], $this->ledger->find($blob));
        }
        Assert::same($records[$this->blob()->key()]->referenceCount, 1);
        Assert::same($records[$this->blob()->key()]->reservationCount, 1);
        Assert::same($records[$this->otherBlob()->key()]->state, BlobState::PendingDelete);
        Assert::same($records[$writing->key()]->state, BlobState::Writing);
    }

    /**
     * The point of the capability: one query per page of blobs — rows and
     * both counts together — instead of three per blob; none at all for an
     * empty page. A page longer than 500 blobs is split, so no driver meets
     * an unbounded `IN` list.
     */
    public function findManyIsOneQueryPerChunk(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $ledger = $this->ledgerOver($connection);
        $ledger->commit($this->reserveWith($ledger), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $queries = 0;
        $connection->onCreateCommand = static function (?string $sql, \Closure $proceed) use (&$queries): mixed {
            ++$queries;

            return $proceed();
        };

        Assert::same($ledger->findMany([]), []);
        Assert::same($queries, 0);

        Assert::count($ledger->findMany([$this->blob(), $this->otherBlob()]), 1);
        Assert::same($queries, 1);

        $queries = 0;
        $page = array_map(
            static fn(int $i): BlobId => BlobId::create('upload', "sha/{$i}/original"),
            // two full statements and one more: the chunk is 500 blobs
            range(1, 1001),
        );
        Assert::equals($ledger->findMany([$this->blob(), ...$page]), [$this->blob()->key() => $ledger->find($this->blob())]);
        Assert::same($queries, 3 + 3);
    }

    private function reserve(string $hash = SqliteDatabase::HASH, int $size = 12): BlobReservation
    {
        return $this->ledger->reserve($this->blob(), $hash, $size, $this->at('00:10'));
    }

    private function reserveWith(DbBlobLedger $ledger): BlobReservation
    {
        return $ledger->reserve($this->blob(), SqliteDatabase::HASH, 12, $this->at('00:10'));
    }

    private function reserveOther(): BlobReservation
    {
        return $this->ledger->reserve($this->otherBlob(), SqliteDatabase::OTHER_HASH, 34, $this->at('00:10'));
    }

    private function fileOnOtherBlob(string $id): File
    {
        return SqliteDatabase::file($id, relativePath: $this->otherBlob()->relativePath());
    }

    private function blob(): BlobId
    {
        return BlobId::create('upload', 'sha/e3/b0/original');
    }

    private function otherBlob(): BlobId
    {
        return BlobId::create('upload', 'sha/da/39/original');
    }

    private function forgedReservation(): BlobReservation
    {
        return new BlobReservation($this->blob(), new BlobToken('deadbeefdeadbeef'), $this->at('00:10'));
    }

    private function forgedLease(): BlobLease
    {
        return new BlobLease($this->blob(), new BlobToken('deadbeefdeadbeef'), $this->at('01:05'));
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-01-01T{$time}:00.000000+00:00");
    }

    /**
     * Review pass 2 N-B1: every transaction the ledger owns runs at READ
     * COMMITTED on the MySQL driver, and on no other. The two that drop a
     * holder lock the blob row, which SQLite's query builder refuses.
     */
    public function theLedgersOwnTransactionsRunAtReadCommittedOnMysqlOnly(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $ledger = $this->ledgerOver($connection);
        $connection->driverName = 'mysql';

        $ledger->commit($this->reserveWith($ledger), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $reservation = $this->reserveWith($ledger);
        $locks = 0;
        foreach ([
            fn() => $ledger->release($reservation, $this->at('01:00')),
            fn() => $ledger->releaseFile('a', $this->at('01:00')),
        ] as $drop) {
            try {
                $drop();
            } catch (\Yiisoft\Db\Exception\NotSupportedException) {
                ++$locks;
            }
        }
        $ledger->expireReservations($this->at('00:00'), $this->at('01:00'));

        Assert::same($locks, 2);
        Assert::same($connection->isolationLevels, array_fill(0, 6, TransactionInterface::READ_COMMITTED));

        $connection->driverName = null;
        $connection->isolationLevels = [];
        $ledger->expireReservations($this->at('00:00'), $this->at('01:00'));

        Assert::same($connection->isolationLevels, [null]);
    }

    /**
     * Two sweeps at once lock the blobs in one order, or they deadlock.
     */
    public function theExpirySweepTakesTheBlobsInOneOrder(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $ledger = $this->ledgerOver($connection);
        $recorder = new StatementRecorder($connection);

        $ledger->expireReservations($this->at('00:00'), $this->at('01:00'));

        Assert::string($recorder->statements()[0])->contains('ORDER BY "blob_id"');
    }

    /**
     * Inside an application transaction the level cannot be set, and MariaDB
     * answers a changed row with error 1020 — which yiisoft/db raises as an
     * `IntegrityException`. It must not reach `reserve()`'s insert-race retry
     * or the caller as a driver error.
     */
    public function aSnapshotConflictIsALedgerExceptionNamingTheCause(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $conflict = new IntegrityException('1020 Record has changed since last read', ['HY000', 1020, 'Record has changed']);
        $attempts = 0;
        $connection->onTransaction = static function () use ($conflict, &$attempts): never {
            ++$attempts;

            throw $conflict;
        };

        try {
            $this->reserveWith($this->ledgerOver($connection));
            Assert::fail('Expected LedgerException');
        } catch (LedgerException $e) {
            Assert::same(
                $e->getMessage(),
                'A blob row changed after this transaction\'s snapshot (MariaDB error 1020 under REPEATABLE READ):'
                . ' the ledger was called inside a transaction it does not own. Retry that transaction, or run it'
                . ' at READ COMMITTED',
            );
            Assert::same($e->getCode(), 0);
            Assert::same($e->getPrevious(), $conflict);
            Assert::same($attempts, 1, 'a snapshot conflict is not an insert race to retry');
        }
    }

    /** Another driver error with error info stays what it was. */
    public function anotherDatabaseErrorIsRethrownAsIs(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $failure = new \Yiisoft\Db\Exception\Exception('gone away', ['HY000', 2006, 'MySQL server has gone away']);
        $connection->onTransaction = static fn(): never => throw $failure;

        try {
            $this->ledgerOver($connection)->releaseFile('a', $this->at('01:00'));
            Assert::fail('Expected the driver exception');
        } catch (\Yiisoft\Db\Exception\Exception $e) {
            Assert::same($e, $failure);
        }
    }

    public function reserveRetriesOnceWhenAnotherWriterWonTheInsertRace(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $calls = 0;
        $connection->onTransaction = static function (\Closure $proceed) use (&$calls): mixed {
            if (++$calls === 1) {
                throw new IntegrityException('UNIQUE constraint failed');
            }

            return $proceed();
        };

        $reservation = $this->reserveWith($this->ledgerOver($connection));

        Assert::same($calls, 2);
        Assert::same($reservation->blob->key(), $this->blob()->key());
        $record = $this->ledger->find($this->blob());
        Assert::same($record?->state, BlobState::Writing);
        Assert::same($record?->reservationCount, 1);
    }

    public function reserveGivesUpWithALedgerExceptionWhenTheRaceRepeats(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $failures = [];
        $connection->onTransaction = static function (\Closure $proceed) use (&$failures): never {
            throw $failures[] = new IntegrityException('UNIQUE constraint failed #' . (\count($failures) + 1));
        };

        try {
            $this->reserveWith($this->ledgerOver($connection));
            Assert::fail('Expected LedgerException');
        } catch (LedgerException $e) {
            Assert::same($e->getMessage(), sprintf('Blob "%s" could not be reserved', $this->blob()->key()));
            Assert::same($e->getCode(), 0);
            Assert::count($failures, 2);
            Assert::same($e->getPrevious(), $failures[1]);
        }

        Assert::null($this->ledger->find($this->blob()));
    }

    public function commitFailsWhenTheBlobRowVanishedBeforeActivation(): void
    {
        $reservation = $this->reserve();
        $connection = new InterceptingConnection($this->database->db);
        $connection->onTransaction = function (\Closure $proceed): mixed {
            $this->database->db->createCommand()
                ->delete('filestorage_blob', ['id' => BlobRowId::for($this->blob())])
                ->execute();

            return $proceed();
        };

        try {
            $this->ledgerOver($connection)->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
            Assert::fail('Expected LedgerException');
        } catch (LedgerException $e) {
            Assert::same(
                $e->getMessage(),
                sprintf('Blob "%s" disappeared while its reservation was being committed', $this->blob()->key()),
            );
        }

        Assert::null($this->repository->find('a'));
    }

    public function joiningFailsAsBusyWhenACollectorMovedTheBlobMeanwhile(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $connection = new InterceptingConnection($this->database->db);
        $moved = false;
        $connection->onCreateCommand = function (?string $sql, \Closure $proceed) use (&$moved) {
            if ($sql === null && !$moved) {
                $moved = true;
                $this->database->db->createCommand()->update(
                    'filestorage_blob',
                    ['state' => BlobState::Deleting->value],
                    ['id' => BlobRowId::for($this->blob())],
                )->execute();
            }

            return $proceed();
        };

        try {
            $this->reserveWith($this->ledgerOver($connection));
            Assert::fail('Expected BlobBusyException');
        } catch (BlobBusyException $e) {
            Assert::same(
                $e->getMessage(),
                sprintf('Blob "%s" changed state while it was being joined. Retry', $this->blob()->key()),
            );
        }
    }

    /**
     * Candidates are taken in id order, so two collectors scanning the same
     * backlog contend for the same blob first instead of each other's leftovers.
     */
    public function collectableBlobsAreClaimedInIdOrder(): void
    {
        $blobs = [$this->blob(), $this->otherBlob()];
        usort($blobs, static fn(BlobId $a, BlobId $b): int => BlobRowId::for($b) <=> BlobRowId::for($a));

        foreach ($blobs as $blob) {
            $this->ledger->release(
                $this->ledger->reserve($blob, hash('sha256', $blob->key()), 12, $this->at('00:10')),
                $this->at('01:00'),
            );
        }

        $first = $this->ledger->claimForDeletion($this->at('02:00'), $this->at('02:05'));

        $lowest = min(BlobRowId::for($this->blob()), BlobRowId::for($this->otherBlob()));
        Assert::same($first === null ? null : BlobRowId::for($first->blob), $lowest);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('integerColumnProvider')]
    public function readsAnIntegerColumnTheWayEveryDriverReturnsIt(array $row, ?int $expected): void
    {
        if ($expected === null) {
            Expect::exception(LedgerException::class)
                ->withMessage('Blob column "size" must hold a non-negative integer');
        }

        Assert::same($this->callPrivate('integer', $row, 'size'), $expected);
    }

    public static function integerColumnProvider(): iterable
    {
        yield 'an int' => [['size' => 12], 12];
        yield 'zero' => [['size' => 0], 0];
        yield 'a numeric string' => [['size' => '12'], 12];
        yield 'a zero string' => [['size' => '0'], 0];
        yield 'the widest digit run' => [['size' => '1234567890123456789'], 1_234_567_890_123_456_789];
        yield 'a negative int' => [['size' => -1], null];
        yield 'a negative string' => [['size' => '-1'], null];
        yield 'text' => [['size' => 'abc'], null];
        yield 'digits with a prefix' => [['size' => 'x12'], null];
        yield 'digits with a suffix' => [['size' => '12x'], null];
        yield 'too many digits' => [['size' => '12345678901234567890'], null];
        yield 'a float' => [['size' => 1.5], null];
        yield 'a bool' => [['size' => true], null];
        yield 'null' => [['size' => null], null];
        yield 'missing' => [[], null];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('stateColumnProvider')]
    public function readsTheStateColumnStrictly(array $row, ?BlobState $expected): void
    {
        if ($expected === null) {
            Expect::exception(LedgerException::class)->withMessage('Blob row holds an unknown state');
        }

        Assert::same($this->callPrivate('state', $row), $expected);
    }

    public static function stateColumnProvider(): iterable
    {
        yield 'a known state' => [['state' => 'pending_delete'], BlobState::PendingDelete];
        yield 'an unknown state' => [['state' => 'confused'], null];
        yield 'a number' => [['state' => 5], null];
        yield 'null' => [['state' => null], null];
        yield 'missing' => [[], null];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('stringColumnProvider')]
    public function readsATextColumnStrictly(array $row, ?string $expected): void
    {
        if ($expected === null) {
            Expect::exception(LedgerException::class)
                ->withMessage('Blob column "content_hash" must hold a non-empty string');
        }

        Assert::same($this->callPrivate('string', $row, 'content_hash'), $expected);
    }

    public static function stringColumnProvider(): iterable
    {
        yield 'text' => [['content_hash' => 'abc'], 'abc'];
        yield 'empty' => [['content_hash' => ''], null];
        yield 'a number' => [['content_hash' => 5], null];
        yield 'null' => [['content_hash' => null], null];
        yield 'missing' => [[], null];
    }

    private function ledgerAt(string $time): DbBlobLedger
    {
        return new DbBlobLedger($this->database->db, $this->repository, new StaticClock($this->at($time)));
    }

    private function ledgerOver(InterceptingConnection $connection): DbBlobLedger
    {
        return new DbBlobLedger($connection, $this->repository, new StaticClock($this->at('00:00')));
    }

    /**
     * The row readers are private and their rejection branches cannot be reached
     * through a real driver: `yiisoft/db` typecasts on read and the columns are
     * NOT NULL. They guard against drivers that hand back strings or nulls, so
     * they are exercised directly.
     */
    private function callPrivate(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod(DbBlobLedger::class, $method))->invoke($this->ledger, ...$arguments);
    }

    /**
     * An unknown blob anywhere in the page is left out, not the end of the
     * answer: `gc` asks about every object of a quarantine entry at once, and
     * a blob after the unknown one is still referenced.
     */
    public function findManyAnswersPastAnUnknownBlob(): void
    {
        $this->ledger->commit($this->reserve(), SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
        $unknown = BlobId::create('upload', 'sha/ff/ff/original');

        $records = $this->ledger->findMany([$unknown, $this->blob()]);

        Assert::same(array_keys($records), [$this->blob()->key()]);
    }

    /**
     * Two collectors died mid-delete. A writer joining one of the expired
     * deletions takes that blob back and leaves the other one leased — still
     * the stale collector's to finish or the next one's to steal.
     */
    public function joiningAnExpiredDeletionTakesBackOnlyThatBlob(): void
    {
        $this->ledger->release($this->reserve(), $this->at('01:00'));
        $this->ledger->release($this->reserveOther(), $this->at('01:00'));
        Assert::instanceOf($this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05')), BlobLease::class);
        Assert::instanceOf($this->ledger->claimForDeletion($this->at('01:00'), $this->at('01:05')), BlobLease::class);

        $later = $this->ledgerAt('01:05');
        $later->reserve($this->blob(), SqliteDatabase::HASH, 12, $this->at('01:20'));

        Assert::same($later->find($this->blob())?->state, BlobState::Writing);
        $other = $later->find($this->otherBlob());
        Assert::same($other?->state, BlobState::Deleting);
        Assert::equals($other?->leaseExpiresAt, $this->at('01:05'));
    }

    /**
     * The re-read that settles a zero affected-row count reads this blob's
     * row, not whichever row comes first: another blob created earlier and
     * still `writing` must not make a claimed blob look committable.
     */
    public function commitReReadsItsOwnBlobBesideAnEarlierOne(): void
    {
        $this->reserveOther();
        $reservation = $this->reserve();
        $this->database->db->createCommand()->update(
            'filestorage_blob',
            ['state' => BlobState::Deleting->value, 'lease_token' => 'cafebabecafebabe', 'lease_expires_at' => '2026-01-01T01:05:00.000000+00:00'],
            ['id' => BlobRowId::for($this->blob())],
        )->execute();

        try {
            $this->ledger->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
            Assert::fail('Expected LedgerException');
        } catch (LedgerException $e) {
            Assert::same(
                $e->getMessage(),
                sprintf('Blob "%s" is being deleted; its reservation cannot be committed', $this->blob()->key()),
            );
        }

        Assert::null($this->repository->find('a'));
    }

    /**
     * Off SQLite the re-read is a locking read (`FOR UPDATE`): inside an
     * application's REPEATABLE READ transaction a plain SELECT answers from
     * the snapshot. Driven here with the MySQL driver name over SQLite's
     * query builder, whose refusal of a `FOR` clause is the evidence that the
     * lock was asked for.
     */
    public function theReReadAsksForARowLockOffSqlite(): void
    {
        $connection = new InterceptingConnection($this->database->db);
        $ledger = $this->ledgerOver($connection);
        $reservation = $this->reserveWith($ledger);
        $this->database->db->createCommand()->update(
            'filestorage_blob',
            ['state' => BlobState::Deleting->value, 'lease_token' => 'cafebabecafebabe', 'lease_expires_at' => '2026-01-01T01:05:00.000000+00:00'],
            ['id' => BlobRowId::for($this->blob())],
        )->execute();
        $connection->driverName = 'mysql';

        Expect::exception(\Yiisoft\Db\Exception\NotSupportedException::class)->withMessageContaining('FOR clause');

        $ledger->commit($reservation, SqliteDatabase::file('a'), SqliteDatabase::graceEnd());
    }
}
