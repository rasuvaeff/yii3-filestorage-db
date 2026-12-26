<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb;

use DateInterval;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;

/**
 * The deduplication settings, in one place.
 *
 * The live path ({@see DeduplicatingStorage}) and the migration of existing
 * rows ({@see Command\DeduplicateCommand}) have to agree on every one of them:
 * a scope that differs lands migrated rows on keys no upload ever joins, and a
 * size cap that differs makes the command share what a live `add()` would have
 * kept unique. They used to be arguments of
 * `DeduplicatingStorageFactory::create()` on one side and command options with
 * their own defaults on the other. `config/di.php` builds this object from
 * `params['rasuvaeff/yii3-filestorage-db']['deduplication']` and hands the same
 * instance to both.
 *
 * @api
 */
final readonly class DedupSettings
{
    private const array KEYS = ['scope', 'maxBytes', 'reservationTtl', 'deleteGracePeriod'];

    /** @var int<1, max>|null */
    public ?int $maxBytes;

    /**
     * @param DedupScope $scope How widely identical bytes are shared.
     * @param int|null $maxBytes Above this an upload, or an existing object,
     *        keeps its unique path: hashing reads the body a second time,
     *        which is not a trade worth making for a multi-gigabyte file.
     *        A positive number of bytes; null is no limit.
     * @param DateInterval $reservationTtl How long an uncommitted write keeps
     *        its blob alive. Long enough for the slowest upload you accept.
     * @param DateInterval $deleteGracePeriod How long an unreferenced blob
     *        waits before a collector may take it. Readers may still hold its
     *        path, and a writer joining it is only safe while the two are
     *        apart in time. Keep core's `gc.gracePeriod` at least this long.
     *
     * @throws \InvalidArgumentException When `$maxBytes` is below one or an
     *         interval is not positive.
     */
    public function __construct(
        public DedupScope $scope = DedupScope::TenantGroup,
        ?int $maxBytes = 104_857_600,
        public DateInterval $reservationTtl = new DateInterval('PT15M'),
        public DateInterval $deleteGracePeriod = new DateInterval('PT1H'),
    ) {
        if ($maxBytes !== null && $maxBytes < 1) {
            throw new \InvalidArgumentException('maxBytes must be a positive number of bytes, or null for no limit');
        }

        $this->maxBytes = $maxBytes;
        PositiveInterval::require($reservationTtl, 'reservationTtl');
        PositiveInterval::require($deleteGracePeriod, 'deleteGracePeriod');
    }

    /**
     * From the `deduplication` params: `scope` is a {@see DedupScope} value,
     * `maxBytes` a positive integer or null, the two durations ISO 8601
     * (`PT15M`). A key left out keeps its default; an unknown key is refused,
     * because a misspelt one would otherwise silently be the default.
     *
     * @param array<array-key, mixed> $params
     *
     * @throws InvalidConfigException
     */
    public static function fromArray(array $params): self
    {
        $unknown = array_diff(array_keys($params), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidConfigException(sprintf(
                'Unknown deduplication setting "%s"; the settings are: %s',
                implode('", "', $unknown),
                implode(', ', self::KEYS),
            ));
        }

        $defaults = new self();
        $scope = self::scope($params['scope'] ?? $defaults->scope);
        $maxBytes = self::maxBytes(\array_key_exists('maxBytes', $params) ? $params['maxBytes'] : $defaults->maxBytes);

        try {
            return new self(
                scope: $scope,
                maxBytes: $maxBytes,
                reservationTtl: self::interval($params['reservationTtl'] ?? $defaults->reservationTtl, 'reservationTtl'),
                deleteGracePeriod: self::interval(
                    $params['deleteGracePeriod'] ?? $defaults->deleteGracePeriod,
                    'deleteGracePeriod',
                ),
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigException('deduplication.' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * The same settings with another sharing boundary.
     */
    public function withScope(DedupScope $scope): self
    {
        return new self($scope, $this->maxBytes, $this->reservationTtl, $this->deleteGracePeriod);
    }

    /**
     * @throws InvalidConfigException
     */
    private static function scope(mixed $value): DedupScope
    {
        if ($value instanceof DedupScope) {
            return $value;
        }

        return (\is_string($value) ? DedupScope::tryFrom($value) : null) ?? throw new InvalidConfigException(sprintf(
            'deduplication.scope must be one of: %s',
            implode(', ', array_column(DedupScope::cases(), 'value')),
        ));
    }

    /**
     * @return int<1, max>|null
     *
     * @throws InvalidConfigException
     */
    private static function maxBytes(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!\is_int($value) || $value < 1) {
            throw new InvalidConfigException(
                'deduplication.maxBytes must be a positive whole number of bytes, or null for no limit',
            );
        }

        return $value;
    }

    /**
     * @param non-empty-string $name
     *
     * @throws InvalidConfigException
     */
    private static function interval(mixed $value, string $name): DateInterval
    {
        if ($value instanceof DateInterval) {
            return $value;
        }

        try {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('not a string');
            }

            return new DateInterval($value);
        } catch (\Exception $e) {
            throw new InvalidConfigException(
                sprintf('deduplication.%s must be an ISO 8601 duration such as PT15M', $name),
                previous: $e,
            );
        }
    }
}
