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
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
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
        $this->expectExceptionMessage("A dialect's version starts with its digits, such as 12.3; got '{$given}'.");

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

    /** A dialect that names no oldest version renders for none in particular, and takes any. */
    public function testADialectWithNoOldestVersionTakesAnyVersion(): void
    {
        $this->assertSame('1', new DefaultDialect('1')->version);
        $this->assertFalse(new SqliteDialect()->versionAtLeast('0'));
        $this->assertTrue(new SqliteDialect('3.46')->versionAtLeast('3.46'));
    }

    /** A subclass renders for its parent's oldest version, or for one it names. */
    public function testASubclassNamesAnOldestVersionOfItsOwn(): void
    {
        $later = new class extends MariaDbDialect {
            public const string MINIMUM_VERSION = '13.0';
        };

        $this->assertNull($later->version);
        $this->assertTrue($later->supports(Feature::UpdateReturning));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(' renders for version 13.0 and later, and 12.3 is before it.');

        new $later('12.3');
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
        yield 'MariaDB' => ['mysql', '12.3.4-MariaDB-ubu2404', MariaDbDialect::class, '12.3.4'];

        yield 'a later MariaDB' => ['mysql', '13.1.2-MariaDB-ubu2604', MariaDbDialect::class, '13.1.2'];

        yield 'MariaDB behind the prefix for old clients' => ['mysql', '5.5.5-12.3.4-MariaDB-log', MariaDbDialect::class, '12.3.4'];

        yield 'an enterprise build, which adds a release of its own' => ['mysql', '12.3.2-10-MariaDB-enterprise-log', MariaDbDialect::class, '12.3.2'];

        yield 'an enterprise build behind the prefix' => ['mysql', '5.5.5-12.3.2-1-MariaDB-enterprise-log', MariaDbDialect::class, '12.3.2'];

        yield 'MySQL' => ['mysql', '8.4.3', MariaDbDialect::class, null];

        yield 'a server reporting no version' => ['mysql', false, MariaDbDialect::class, null];

        yield 'PostgreSQL' => ['pgsql', '18.7', PostgresDialect::class, '18.7'];

        yield 'PostgreSQL from a packaged build' => ['pgsql', '19.0 (Debian 19.0-1.pgdg13+1)', PostgresDialect::class, '19.0'];

        yield 'PostgreSQL reporting no version' => ['pgsql', false, PostgresDialect::class, null];

        yield 'SQLite' => ['sqlite', '3.46.1', SqliteDialect::class, '3.46.1'];

        yield 'another driver' => ['sqlsrv', '16.0.1000', DefaultDialect::class, null];
    }

    /** The refusal names the server's version, whatever stands around it in what the server reports. */
    #[DataProvider('olderServers')]
    public function testAConnectionToAnOlderServerIsRefused(string $driver, string $reported, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Dialect::fromPdo($this->connection($driver, $reported));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function olderServers(): iterable
    {
        $mariaDb = MariaDbDialect::class . ' renders for version 12.3 and later, and ';

        yield 'MariaDB' => ['mysql', '11.8.9-MariaDB-ubu2404', $mariaDb . '11.8.9 is before it.'];

        yield 'MariaDB behind the prefix it gives old clients' => ['mysql', '5.5.5-10.6.12-MariaDB-log', $mariaDb . '10.6.12 is before it.'];

        yield 'an enterprise build' => ['mysql', '10.6.8-4-MariaDB-enterprise-log', $mariaDb . '10.6.8 is before it.'];

        yield 'PostgreSQL' => ['pgsql', '17.11', PostgresDialect::class . ' renders for version 18 and later, and 17.11 is before it.'];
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
