<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Exception;

use Rasuvaeff\Yii3Filestorage\Exception\FilestorageException;
use RuntimeException;

/**
 * A new file row could not be inserted because its id is taken.
 *
 * Two ways there, and the caller cannot — and must not — tell them apart: the
 * id belongs to a row this repository does not see (another tenant's), or, on
 * MySQL and MariaDB, it differs from an existing id only in case, accents or
 * trailing spaces, which their primary key compares as equal. The existing row
 * is not touched. The driver's `IntegrityException` is the previous exception.
 *
 * Only a duplicate id is this exception. Any other integrity violation, and
 * every other driver failure, passes through as the driver reported it.
 *
 * @api
 */
final class FileIdConflictException extends RuntimeException implements FilestorageException {}
