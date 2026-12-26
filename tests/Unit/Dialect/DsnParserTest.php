<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Dsn\DsnParser;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;

/**
 * @internal
 */
#[CoversClass(DsnParser::class)]
#[CoversClass(Dialect::class)]
final class DsnParserTest extends TestCase
{
    public function testMariaDbSchemeReturnsMariaDbDialect(): void
    {
        $this->assertInstanceOf(MariaDbDialect::class, Dialect::fromDsn('mariadb://host/db'));
    }

    public function testMysqlSchemeReturnsMariaDbDialect(): void
    {
        $this->assertInstanceOf(MariaDbDialect::class, Dialect::fromDsn('mysql://host/db'));
    }

    public function testPostgresSchemeReturnsPostgresDialect(): void
    {
        $this->assertInstanceOf(PostgresDialect::class, Dialect::fromDsn('postgres://host/db'));
        $this->assertInstanceOf(PostgresDialect::class, Dialect::fromDsn('pgsql://host/db'));
    }

    #[DataProvider('olderVersions')]
    public function testAVersionBeforeTheOldestIsRefused(string $dsn, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Dialect::fromDsn($dsn);
    }

    /** @return iterable<string, array{string, string}> */
    public static function olderVersions(): iterable
    {
        yield 'MariaDB' => ['mariadb://h/db?version=11.8', MariaDbDialect::class . ' renders for version 12.3 and later, and 11.8 is before it.'];

        yield "MySQL, whose version is no MariaDB's" => ['mysql://h/db?version=8.4', MariaDbDialect::class . ' renders for version 12.3 and later, and 8.4 is before it.'];

        yield 'PostgreSQL' => ['postgres://h/db?version=17.9', PostgresDialect::class . ' renders for version 18 and later, and 17.9 is before it.'];
    }

    public function testSqliteSchemeReturnsSqliteDialect(): void
    {
        $this->assertInstanceOf(SqliteDialect::class, Dialect::fromDsn('sqlite::memory:'));
        $this->assertInstanceOf(SqliteDialect::class, Dialect::fromDsn('sqlite:/var/lib/app.db'));
        $this->assertInstanceOf(SqliteDialect::class, Dialect::fromDsn('sqlite3:///app.db'));
        $this->assertInstanceOf(SqliteDialect::class, Dialect::fromDsn('SQLite::memory:?version=3.40'));
    }

    public function testUnknownSchemeFallsBackToDefault(): void
    {
        $this->assertSame(DefaultDialect::class, Dialect::fromDsn('sqlsrv:Server=h;Database=db')::class);
        $this->assertInstanceOf(DefaultDialect::class, Dialect::fromDsn('not-a-dsn'));
    }

    public function testPostgresqlIsAPostgresScheme(): void
    {
        $this->assertInstanceOf(PostgresDialect::class, Dialect::fromDsn('postgresql://h/db'));
    }

    public function testTheSchemeIsReadWithoutRegardToCase(): void
    {
        $this->assertInstanceOf(PostgresDialect::class, Dialect::fromDsn('PGSQL://h/db'));
    }

    public function testOnlyALeadingSchemeCounts(): void
    {
        $this->assertSame(DefaultDialect::class, Dialect::fromDsn('x.mysql://h')::class);
    }

    public function testTheVersionIsReadFromTheQueryStringOnly(): void
    {
        $this->assertNull(Dialect::fromDsn('mariadb://h/db&version=13.0')->version);
    }

    public function testTheDialectCarriesTheVersion(): void
    {
        $this->assertSame('12.3', Dialect::fromDsn('mariadb://h/db?version=12.3')->version);
        $this->assertSame('13.1.2', Dialect::fromDsn('mysql://h/db?version=13.1.2')->version);
        $this->assertSame('18', Dialect::fromDsn('postgres://h/db?version=18')->version);
        $this->assertSame('19.1', Dialect::fromDsn('pgsql://h/db?version=19.1')->version);
        $this->assertSame('3.40', Dialect::fromDsn('sqlite::memory:?version=3.40')->version);
        $this->assertNull(Dialect::fromDsn('mariadb://h/db')->version);
    }

    public function testAVersionThatDoesNotStartWithADigitCountsAsNone(): void
    {
        $dialect = Dialect::fromDsn('mariadb://h/db?version=v12.3');

        $this->assertSame(MariaDbDialect::class, $dialect::class);
        $this->assertNull($dialect->version);
    }

    public function testAnUnknownSchemeTakesNoVersion(): void
    {
        $this->assertNull(Dialect::fromDsn('sqlsrv:Server=h?version=16')->version);
    }
}
