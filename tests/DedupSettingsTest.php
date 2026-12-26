<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests;

use DateInterval;
use DateTimeImmutable;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3FilestorageDb\DedupScope;
use Rasuvaeff\Yii3FilestorageDb\DedupSettings;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * The one object the live path and `filestorage:deduplicate` both read. What
 * it refuses matters as much as what it carries: a zero delay turns races the
 * ledger only tolerates under a delay into ordinary events, and a setting
 * nobody could have meant must not quietly become the default.
 */
#[Test]
#[Covers(DedupSettings::class)]
final class DedupSettingsTest
{
    public function theDefaultsAreTheValuesTheFactoryUsedToHave(): void
    {
        $settings = new DedupSettings();

        Assert::same($settings->scope, DedupScope::TenantGroup);
        Assert::same($settings->maxBytes, 104_857_600);
        Assert::same($this->seconds($settings->reservationTtl), 900);
        Assert::same($this->seconds($settings->deleteGracePeriod), 3600);
    }

    public function anEmptyParamsArrayIsTheDefaults(): void
    {
        $settings = DedupSettings::fromArray([]);

        Assert::same($settings->scope, DedupScope::TenantGroup);
        Assert::same($settings->maxBytes, 104_857_600);
        Assert::same($this->seconds($settings->reservationTtl), 900);
        Assert::same($this->seconds($settings->deleteGracePeriod), 3600);
    }

    public function everySettingIsReadFromTheParams(): void
    {
        $settings = DedupSettings::fromArray([
            'scope' => 'global',
            'maxBytes' => 1,
            'reservationTtl' => 'PT30S',
            'deleteGracePeriod' => 'P1D',
        ]);

        Assert::same($settings->scope, DedupScope::Global);
        Assert::same($settings->maxBytes, 1);
        Assert::same($this->seconds($settings->reservationTtl), 30);
        Assert::same($this->seconds($settings->deleteGracePeriod), 86_400);
    }

    /**
     * Application config is PHP, so the values can already be objects.
     */
    public function objectsAreTakenAsTheyAre(): void
    {
        $ttl = new DateInterval('PT5M');
        $settings = DedupSettings::fromArray(['scope' => DedupScope::Tenant, 'reservationTtl' => $ttl]);

        Assert::same($settings->scope, DedupScope::Tenant);
        Assert::same($settings->reservationTtl, $ttl);
    }

    /**
     * Null is the one way to say "no limit" — and a key that is present with
     * null is not the same as a key left out.
     */
    public function aNullCapIsNoLimitAndIsNotTheDefault(): void
    {
        Assert::null(DedupSettings::fromArray(['maxBytes' => null])->maxBytes);
        Assert::null((new DedupSettings(maxBytes: null))->maxBytes);
        Assert::same(DedupSettings::fromArray(['scope' => 'tenant'])->maxBytes, 104_857_600);
    }

    public function withScopeChangesOnlyTheScope(): void
    {
        $settings = new DedupSettings(
            maxBytes: 7,
            reservationTtl: new DateInterval('PT1M'),
            deleteGracePeriod: new DateInterval('PT2M'),
        );
        $global = $settings->withScope(DedupScope::Global);

        Assert::same($global->scope, DedupScope::Global);
        Assert::same($global->maxBytes, 7);
        Assert::same($global->reservationTtl, $settings->reservationTtl);
        Assert::same($global->deleteGracePeriod, $settings->deleteGracePeriod);
        Assert::same($settings->scope, DedupScope::TenantGroup);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('refusedParamsProvider')]
    public function paramsNobodyCouldHaveMeantAreRefused(array $params, string $message): void
    {
        Expect::exception(InvalidConfigException::class)->withMessage($message);

        DedupSettings::fromArray($params);
    }

    public static function refusedParamsProvider(): iterable
    {
        $scope = 'deduplication.scope must be one of: tenant-group, tenant, global';
        $cap = 'deduplication.maxBytes must be a positive whole number of bytes, or null for no limit';
        $duration = static fn(string $name): string
            => "deduplication.{$name} must be an ISO 8601 duration such as PT15M";

        yield 'a misspelt key' => [
            ['maxbytes' => 5, 'ttl' => 'PT1M'],
            'Unknown deduplication setting "maxbytes", "ttl"; the settings are: scope, maxBytes, reservationTtl, '
            . 'deleteGracePeriod',
        ];
        yield 'an unknown scope' => [['scope' => 'per-user'], $scope];
        yield 'a scope that is not a string' => [['scope' => 1], $scope];
        yield 'a null scope' => [['scope' => false], $scope];
        yield 'a zero cap' => [['maxBytes' => 0], $cap];
        yield 'a negative cap' => [['maxBytes' => -1], $cap];
        yield 'a cap as a string' => [['maxBytes' => '100'], $cap];
        yield 'a cap as a float' => [['maxBytes' => 1.5], $cap];
        yield 'a duration that is not ISO 8601' => [['reservationTtl' => '15 minutes'], $duration('reservationTtl')];
        yield 'a duration in seconds' => [['deleteGracePeriod' => 3600], $duration('deleteGracePeriod')];
        yield 'a zero time to live' => [['reservationTtl' => 'PT0S'], 'deduplication.reservationTtl must be a positive interval'];
        yield 'a zero grace period' => [
            ['deleteGracePeriod' => 'P0D'],
            'deduplication.deleteGracePeriod must be a positive interval',
        ];
    }

    /**
     * Zero is the dangerous one: a zero grace makes "scheduled" and
     * "collectable" one instant, a zero time to live lets the sweep drop a
     * claim mid-upload. An inverted interval moves time backwards.
     */
    #[DataProvider('refusedArgumentsProvider')]
    public function theConstructorRefusesTheSame(string $argument, mixed $value, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        new DedupSettings(...[$argument => $value]);
    }

    public static function refusedArgumentsProvider(): iterable
    {
        $inverted = new DateInterval('PT1H');
        $inverted->invert = 1;
        $cap = 'maxBytes must be a positive number of bytes, or null for no limit';

        yield 'a zero cap' => ['maxBytes', 0, $cap];
        yield 'a negative cap' => ['maxBytes', -5, $cap];
        yield 'a zero time to live' => ['reservationTtl', new DateInterval('PT0S'), 'reservationTtl must be a positive interval'];
        yield 'a zero grace period' => [
            'deleteGracePeriod',
            new DateInterval('PT0S'),
            'deleteGracePeriod must be a positive interval',
        ];
        yield 'an inverted grace period' => ['deleteGracePeriod', $inverted, 'deleteGracePeriod must be a positive interval'];
    }

    private function seconds(DateInterval $interval): int
    {
        $from = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        return $from->add($interval)->getTimestamp() - $from->getTimestamp();
    }
}
