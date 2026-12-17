<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Dsn\DsnParser;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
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

    public function testVersionHintSelectsVersionedDialect(): void
    {
        $this->assertInstanceOf(MariaDb105Dialect::class, Dialect::fromDsn('mariadb://h/db?version=10.5'));
        $this->assertInstanceOf(MariaDb105Dialect::class, Dialect::fromDsn('mariadb://h/db?version=10.6'));
        $this->assertInstanceOf(Postgres15Dialect::class, Dialect::fromDsn('postgres://h/db?version=15'));
        $this->assertInstanceOf(Postgres15Dialect::class, Dialect::fromDsn('postgres://h/db?version=16.2'));
    }

    public function testOlderVersionFallsBackToBaseDialect(): void
    {
        $mariaDb = Dialect::fromDsn('mariadb://h/db?version=10.3');
        $this->assertInstanceOf(MariaDbDialect::class, $mariaDb);
        $this->assertNotInstanceOf(MariaDb105Dialect::class, $mariaDb);

        $postgres = Dialect::fromDsn('postgres://h/db?version=14');
        $this->assertInstanceOf(PostgresDialect::class, $postgres);
        $this->assertNotInstanceOf(Postgres15Dialect::class, $postgres);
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
        $this->assertSame(MariaDbDialect::class, Dialect::fromDsn('mariadb://h/db&version=10.5')::class);
    }

    public function testTheDialectCarriesTheVersion(): void
    {
        $this->assertSame('11.8', Dialect::fromDsn('mariadb://h/db?version=11.8')->version);
        $this->assertSame('10.3', Dialect::fromDsn('mariadb://h/db?version=10.3')->version);
        $this->assertSame('16.2', Dialect::fromDsn('postgres://h/db?version=16.2')->version);
        $this->assertSame('14', Dialect::fromDsn('postgres://h/db?version=14')->version);
        $this->assertSame('3.40', Dialect::fromDsn('sqlite::memory:?version=3.40')->version);
        $this->assertNull(Dialect::fromDsn('mariadb://h/db')->version);
    }

    public function testAVersionThatDoesNotStartWithADigitCountsAsNone(): void
    {
        $dialect = Dialect::fromDsn('mariadb://h/db?version=v11.8');

        $this->assertSame(MariaDbDialect::class, $dialect::class);
        $this->assertNull($dialect->version);
    }

    public function testAnUnknownSchemeTakesNoVersion(): void
    {
        $this->assertNull(Dialect::fromDsn('sqlsrv:Server=h?version=16')->version);
    }
}
