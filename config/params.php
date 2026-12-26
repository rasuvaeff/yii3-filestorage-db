<?php

declare(strict_types=1);

use Rasuvaeff\Yii3FilestorageDb\Command\DeduplicateCommand;

return [
    'rasuvaeff/yii3-filestorage-db' => [
        // one source of truth: the repository, the ledger and the bundled
        // migrations all read these through the table-name value objects
        'fileTable' => 'filestorage_file',
        'blobTable' => 'filestorage_blob',
        'blobReservationTable' => 'filestorage_blob_reservation',
        // prepended to every name above; set it once to keep every rasuvaeff
        // table out of the way of your application's own
        'tablePrefix' => '',
        // With a FileScopeProviderInterface bound, a null scope is refused.
        // true lets a null scope mean "every tenant" for reads, updates and
        // deletes — through MaintenanceRepositoryInterface and
        // BlobLedgerInterface only, the keys core's maintenance commands
        // resolve. RepositoryInterface, DbRepository and the deduplicating
        // storage keep refusing, so a queue worker sharing the console params
        // is not opened up.
        'globalMaintenanceAccess' => false,
        // The deduplication settings, read by everything that deduplicates:
        // DeduplicatingStorageFactory (the live path) and
        // filestorage:deduplicate (existing rows) get the same DedupSettings.
        // They only matter once the application rebinds StorageInterface to
        // the factory's product.
        'deduplication' => [
            // tenant-group | tenant | global — how widely identical bytes are
            // shared. `global` discloses content existence across tenants.
            'scope' => 'tenant-group',
            // Above this an upload, or an existing object, keeps its unique
            // path. A positive number of bytes, or null for no limit.
            'maxBytes' => 104_857_600,
            // ISO 8601 durations, both strictly positive. reservationTtl: how
            // long an uncommitted write keeps its blob alive.
            // deleteGracePeriod: how long an unreferenced blob waits before a
            // collector may take it — keep core's gc.gracePeriod at least
            // this long.
            'reservationTtl' => 'PT15M',
            'deleteGracePeriod' => 'PT1H',
        ],
    ],
    'yiisoft/yii-console' => [
        'commands' => [
            'filestorage:deduplicate' => DeduplicateCommand::class,
        ],
    ],
];
