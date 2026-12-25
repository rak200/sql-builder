<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Dsn\DsnParser;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;

/**
 * @internal
 */
#[CoversClass(Dialect::class)]
#[CoversClass(DsnParser::class)]
final class DialectTest extends TestCase
{
    #[DataProvider('versions')]
    public function testAVersionKeepsItsLeadingDigitsAndDots(string $given, string $kept): void
    {
        $this->assertSame($kept, new DefaultDialect($given)->version);
    }

    /** @return iterable<string, array{string, string}> */
    public static function versions(): iterable
    {
        yield 'a major alone' => ['17', '17'];

        yield 'a major and a minor' => ['11.8', '11.8'];

        yield 'a release' => ['3.46.1', '3.46.1'];

        yield "MariaDB's report" => ['11.8.9-MariaDB-ubu2404', '11.8.9'];

        yield "PostgreSQL's report from a packaged build" => ['16.4 (Debian 16.4-1.pgdg120+2)', '16.4'];

        yield 'a development release' => ['18beta1', '18'];
    }

    public function testADialectBuiltWithoutAVersionHasNone(): void
    {
        $this->assertNull(new DefaultDialect()->version);
        $this->assertNull(new MariaDbDialect()->version);
    }

    #[DataProvider('notVersions')]
    public function testAVersionThatDoesNotStartWithADigitIsRefused(string $given): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("A dialect's version starts with its digits, such as 11.8; got '{$given}'.");

        new MariaDbDialect($given);
    }

    /** @return iterable<string, array{string}> */
    public static function notVersions(): iterable
    {
        yield 'a word' => ['latest'];

        yield 'nothing' => [''];

        yield 'a prefix before the digits' => ['v11.8'];
    }

    public function testTheBaseDialectSupportsEveryFeatureWhateverItsVersion(): void
    {
        foreach (Feature::cases() as $feature) {
            $this->assertTrue(new DefaultDialect()->supports($feature), $feature->name);
            $this->assertTrue(new DefaultDialect('1')->supports($feature), $feature->name);
            $this->assertTrue(new DefaultDialect()->supportedSince($feature), $feature->name);
        }
    }

    #[DataProvider('versionsAroundAThreshold')]
    public function testAFeatureFromAVersionIsSupportedFromThatVersionOn(?string $version, bool $supported): void
    {
        $this->assertSame($supported, new MariaDbDialect($version)->supports(Feature::UpdateReturning));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function versionsAroundAThreshold(): iterable
    {
        yield 'none' => [null, false];

        yield 'the one before' => ['12.3.4', false];

        yield 'the one before, without its last number' => ['12', false];

        yield 'the threshold' => ['13.0', true];

        yield 'the threshold, without its last number' => ['13', true];

        yield 'a release of it' => ['13.0.2', true];

        yield 'a later one' => ['13.1', true];
    }

    /** A number that either version leaves out counts as zero, where version_compare() puts 13 below 13.0 (#206). */
    #[DataProvider('versionsOfAnotherLength')]
    public function testANumberAVersionLeavesOutCountsAsZero(string $own, string $asked, bool $atLeast): void
    {
        $this->assertSame($atLeast, new DefaultDialect($own)->versionAtLeast($asked));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function versionsOfAnotherLength(): iterable
    {
        yield "the dialect's leaves one out" => ['13', '13.0', true];

        yield "the dialect's leaves two out" => ['13', '13.0.0', true];

        yield 'the one asked for leaves one out' => ['13.0', '13', true];

        yield 'a number left out is below any but zero' => ['13', '13.0.1', false];

        yield 'a zero before the last number stays' => ['10', '10.0.5', false];

        yield 'a number that ends in zero is not one' => ['11.1', '11.10', false];
    }

    public function testAFeatureForNoVersionOrForEveryOneIgnoresTheVersion(): void
    {
        $this->assertFalse(new MariaDbDialect('99')->supports(Feature::LateralJoin));
        $this->assertTrue(new MariaDbDialect()->supports(Feature::Sequences));
    }

    /** @param class-string<Dialect> $class */
    #[DataProvider('connections')]
    public function testAConnectionGivesTheDialectForItsServerAtItsVersion(string $driver, mixed $reported, string $class, ?string $version): void
    {
        $dialect = Dialect::fromPdo($this->connection($driver, $reported));

        $this->assertSame($class, $dialect::class);
        $this->assertSame($version, $dialect->version);
    }

    /** @return iterable<string, array{string, mixed, class-string<Dialect>, ?string}> */
    public static function connections(): iterable
    {
        yield 'MariaDB from 10.5' => ['mysql', '11.8.9-MariaDB-ubu2404', MariaDb105Dialect::class, '11.8.9'];

        yield 'MariaDB before 10.5' => ['mysql', '10.4.34-MariaDB-1:10.4.34+maria~ubu2004', MariaDbDialect::class, '10.4.34'];

        yield 'MariaDB behind the prefix it gives old clients' => ['mysql', '5.5.5-10.6.12-MariaDB-log', MariaDb105Dialect::class, '10.6.12'];

        yield 'MySQL' => ['mysql', '8.4.3', MariaDbDialect::class, null];

        yield 'a server reporting no version' => ['mysql', false, MariaDbDialect::class, null];

        yield 'PostgreSQL from 15' => ['pgsql', '17.11', Postgres15Dialect::class, '17.11'];

        yield 'PostgreSQL before 15' => ['pgsql', '14.25', PostgresDialect::class, '14.25'];

        yield 'PostgreSQL reporting no version' => ['pgsql', false, PostgresDialect::class, null];

        yield 'SQLite' => ['sqlite', '3.46.1', SqliteDialect::class, '3.46.1'];

        yield 'another driver' => ['sqlsrv', '16.0.1000', DefaultDialect::class, null];
    }

    /** A connection whose driver and server version are the ones given, whatever it is open to. */
    private function connection(string $driver, mixed $version): PDO
    {
        return new class($driver, $version) extends PDO {
            public function __construct(private readonly string $driver, private readonly mixed $version)
            {
                parent::__construct('sqlite::memory:');
            }

            public function getAttribute(int $attribute): mixed
            {
                return match ($attribute) {
                    PDO::ATTR_DRIVER_NAME => $this->driver,
                    PDO::ATTR_SERVER_VERSION => $this->version,
                    default => parent::getAttribute($attribute),
                };
            }
        };
    }
}
