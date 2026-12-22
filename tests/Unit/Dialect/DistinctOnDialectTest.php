<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer as MariaDbSelectRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SelectRenderer as PostgresSelectRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SelectRenderer as SqliteSelectRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * `DISTINCT ON` on each dialect, as each engine was measured to run it (#89): PostgreSQL in full,
 * MariaDB in no version from 10.4 to 13.1, and SQLite in none of 3.40 and 3.54.
 *
 * @internal
 */
#[CoversClass(SelectRenderer::class)]
#[CoversClass(MariaDbSelectRenderer::class)]
#[CoversClass(PostgresSelectRenderer::class)]
#[CoversClass(SqliteSelectRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class DistinctOnDialectTest extends TestCase
{
    public function testPostgresRendersDistinctOn(): void
    {
        $this->assertSame('SELECT DISTINCT ON ("customer_id") "customer_id", "id" FROM "orders" ORDER BY "customer_id" ASC, "id" ASC', self::firstOrders()->toSql(new PostgresDialect()));
    }

    #[DataProvider('refusals')]
    public function testMariaDbAndSqliteRefuseDistinctOn(Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        self::firstOrders()->toSql($dialect);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function refusals(): iterable
    {
        $hint = 'number the rows of each group with ROW_NUMBER() OVER (PARTITION BY the DISTINCT ON expressions ORDER BY the rest of the ORDER BY) in a derived table, and keep the rows numbered 1.';

        yield 'MariaDB with no version' => [new MariaDbDialect(), "MariaDB does not support DISTINCT ON; {$hint}"];

        yield 'MariaDB 13.1' => [new MariaDbDialect('13.1'), "MariaDB does not support DISTINCT ON; {$hint}"];

        yield 'SQLite' => [new SqliteDialect(), "SQLite does not support DISTINCT ON; {$hint}"];
    }

    public function testMariaDbAndSqliteRenderDistinct(): void
    {
        $query = Select::create()->distinct()->select('customer_id')->from('orders');

        $this->assertSame('SELECT DISTINCT `customer_id` FROM `orders`', $query->toSql(new MariaDbDialect()));
        $this->assertSame('SELECT DISTINCT `customer_id` FROM `orders`', $query->toSql(new SqliteDialect()));
    }

    /** PostgreSQL 17 rejects it: FOR UPDATE is not allowed with DISTINCT clause. */
    #[DataProvider('postgresLocks')]
    public function testPostgresRefusesALockBesideDistinctOn(Select $query): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL does not support a lock on a query with DISTINCT ON; select the key of each row it keeps in a subquery, and lock the rows with those keys in the outer query.');

        $query->toSql(new PostgresDialect());
    }

    /** @return iterable<string, array{Select}> */
    public static function postgresLocks(): iterable
    {
        yield 'FOR UPDATE' => [self::firstOrders()->forUpdate()];

        yield 'FOR SHARE, beside DISTINCT' => [self::firstOrders()->distinct()->forShare()->noWait()];
    }

    public function testPostgresNamesAGroupByBesideDistinctOnFirst(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL does not support a lock on a query with GROUP BY,');

        self::firstOrders()->groupBy('customer_id', 'id')->forUpdate()->toSql(new PostgresDialect());
    }

    /** The form the refusal names, which PostgreSQL runs: the lock holds only the rows kept. */
    public function testPostgresLocksTheRowsADistinctOnSubqueryKeeps(): void
    {
        $query = Select::create()->select('id')->from('orders')->where(Expr::in('id', Select::create()->distinctOn('customer_id')->select('id')->from('orders')->orderBy('customer_id')->orderBy('id')))->forUpdate();

        $this->assertSame('SELECT "id" FROM "orders" WHERE ("id" IN (SELECT DISTINCT ON ("customer_id") "id" FROM "orders" ORDER BY "customer_id" ASC, "id" ASC)) FOR UPDATE', $query->toSql(new PostgresDialect()));
    }

    private static function firstOrders(): Select
    {
        return Select::create()->distinctOn('customer_id')->select('customer_id', 'id')->from('orders')->orderBy('customer_id')->orderBy('id');
    }
}
