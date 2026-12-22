<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer as MariaDbSelectRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SelectRenderer as PostgresSelectRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SetRenderer as PostgresSetRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SelectRenderer as SqliteSelectRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * How each dialect writes a lock, and what it refuses, as each engine was measured to run it (#69).
 *
 * @internal
 */
#[CoversClass(SelectRenderer::class)]
#[CoversClass(MariaDbSelectRenderer::class)]
#[CoversClass(PostgresSelectRenderer::class)]
#[CoversClass(PostgresSetRenderer::class)]
#[CoversClass(SqliteSelectRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class RowLockingDialectTest extends TestCase
{
    /** MariaDB parses no `FOR SHARE` in any version measured, 10.4 to 13.1, and `LOCK IN SHARE MODE` in all. */
    public function testMariaDbWritesAShareLockInShareMode(): void
    {
        $dialect = new MariaDb105Dialect();

        $this->assertSame('SELECT * FROM `jobs` LOCK IN SHARE MODE', Select::create()->from('jobs')->forShare()->toSql($dialect));
        $this->assertSame('SELECT * FROM `jobs` LOCK IN SHARE MODE NOWAIT', Select::create()->from('jobs')->forShare()->noWait()->toSql($dialect));
        $this->assertSame('SELECT * FROM `jobs` FOR UPDATE NOWAIT', Select::create()->from('jobs')->forUpdate()->noWait()->toSql($dialect));
    }

    public function testMariaDbSkipsLockedRowsFrom106(): void
    {
        $query = Select::create()->from('jobs')->forShare()->skipLocked();

        $this->assertSame('SELECT * FROM `jobs` LOCK IN SHARE MODE SKIP LOCKED', $query->toSql(new MariaDbDialect('10.6')));
    }

    #[DataProvider('mariaDbBefore106')]
    public function testMariaDbRefusesSkipLockedBefore106(Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        Select::create()->from('jobs')->forUpdate()->skipLocked()->toSql($dialect);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function mariaDbBefore106(): iterable
    {
        yield '10.5' => [new MariaDb105Dialect(), 'MariaDB supports SKIP LOCKED from 10.6, and this dialect renders for 10.5.'];

        yield 'no version' => [new MariaDbDialect(), "MariaDB supports SKIP LOCKED from 10.6, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo()."];
    }

    public function testMariaDbRefusesALockThatNamesItsTables(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support a lock that names its tables (FOR UPDATE OF); it locks the rows of every table the query reads.');

        Select::create()->from('jobs', 'j')->forShare('j')->toSql(new MariaDbDialect('13.1'));
    }

    /** MariaDB locks the rows a grouped query reads, and a locked operand in parentheses. */
    public function testMariaDbLocksBesideGroupingAndInASetOperation(): void
    {
        $dialect = new MariaDbDialect('11.8');

        $this->assertSame('SELECT `status` FROM `jobs` GROUP BY `status` HAVING (COUNT(*) > 1) FOR UPDATE', Select::create()->select('status')->from('jobs')->groupBy('status')->having(Expr::gt(Expr::count(), 1))->forUpdate()->toSql($dialect));
        $this->assertSame('(SELECT `id` FROM `a` FOR UPDATE) UNION (SELECT `id` FROM `b`)', Set::create(Select::create()->select('id')->from('a')->forUpdate())->union(Select::create()->select('id')->from('b'))->toSql($dialect));
    }

    public function testPostgresNamesTheTablesByAliasAndSkipsLockedRows(): void
    {
        $query = Select::create()->select('j.id')->from('jobs', 'j')->leftJoin('users', 'u', Expr::eq('u.id', Expr::ref('j.user_id')))->forUpdate('j')->skipLocked();

        $this->assertSame('SELECT "j"."id" FROM "jobs" AS "j" LEFT JOIN "users" AS "u" ON ("u"."id" = "j"."user_id") FOR UPDATE OF "j" SKIP LOCKED', $query->toSql(new PostgresDialect()));
    }

    /** PostgreSQL 17 rejects each: FOR UPDATE is not allowed with GROUP BY clause, or with DISTINCT clause. */
    #[DataProvider('postgresGroupings')]
    public function testPostgresRefusesALockBesideGrouping(Select $query, string $clause): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("PostgreSQL does not support a lock on a query with {$clause}, whose rows are not rows of a table; lock the rows in a derived table, and apply the {$clause} in the outer query.");

        $query->toSql(new PostgresDialect());
    }

    /** @return iterable<string, array{Select, string}> */
    public static function postgresGroupings(): iterable
    {
        $query = static fn (): Select => Select::create()->select('status')->from('jobs');

        yield 'GROUP BY' => [$query()->groupBy('status')->forUpdate(), 'GROUP BY'];

        yield 'HAVING' => [$query()->having(Expr::gt(Expr::count(), 1))->forShare(), 'HAVING'];

        yield 'DISTINCT' => [$query()->distinct()->forUpdate()->noWait(), 'DISTINCT'];

        yield 'GROUP BY and DISTINCT' => [$query()->distinct()->groupBy('status')->forUpdate(), 'GROUP BY'];
    }

    /** The refusal reads the query's own clauses: a locked derived table under a GROUP BY is what PostgreSQL runs. */
    public function testPostgresLocksADerivedTableThatAnOuterQueryGroups(): void
    {
        $query = Select::create()->select('d.status')->from(Select::create()->select('status')->from('jobs')->forUpdate(), 'd')->groupBy('d.status');

        $this->assertSame('SELECT "d"."status" FROM (SELECT "status" FROM "jobs" FOR UPDATE) AS "d" GROUP BY "d"."status"', $query->toSql(new PostgresDialect()));
    }

    #[DataProvider('postgresLockedOperands')]
    public function testPostgresRefusesALockedOperand(Set $set): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL does not support a lock on an operand of UNION, INTERSECT or EXCEPT; lock the rows in a derived table inside the operand.');

        $set->toSql(new PostgresDialect());
    }

    /** @return iterable<string, array{Set}> */
    public static function postgresLockedOperands(): iterable
    {
        $plain = static fn (): Select => Select::create()->select('id')->from('a');
        $locked = static fn (): Select => Select::create()->select('id')->from('b')->forUpdate();

        yield 'the first operand' => [Set::create($locked())->union($plain())];

        yield 'a later operand' => [Set::create($plain())->intersect($locked())];

        yield 'an operand of a nested set' => [Set::create($plain())->except(Set::create($plain())->union($locked()))];
    }

    public function testPostgresLocksADerivedTableInsideAnOperand(): void
    {
        $operand = Select::create()->select('d.id')->from(Select::create()->select('id')->from('b')->forUpdate(), 'd');

        $this->assertSame('(SELECT "id" FROM "a") UNION (SELECT "d"."id" FROM (SELECT "id" FROM "b" FOR UPDATE) AS "d")', Set::create(Select::create()->select('id')->from('a'))->union($operand)->toSql(new PostgresDialect()));
    }

    /** @param callable(): string $render */
    #[DataProvider('sqliteLocks')]
    public function testSqliteRefusesEveryLock(callable $render): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('SQLite does not lock rows: a transaction that writes locks the whole database, and one begun with BEGIN IMMEDIATE takes that lock before its first read.');

        $render();
    }

    /** @return iterable<string, array{callable(): string}> */
    public static function sqliteLocks(): iterable
    {
        yield 'FOR UPDATE' => [static fn (): string => Select::create()->from('jobs')->forUpdate()->toSql(new SqliteDialect())];

        yield 'FOR SHARE, NOWAIT' => [static fn (): string => Select::create()->from('jobs')->forShare()->noWait()->toSql(new SqliteDialect())];

        yield 'a locked operand' => [static fn (): string => Set::create(Select::create()->from('a')->forUpdate())->union(Select::create()->from('b'))->toSql(new SqliteDialect())];
    }

    public function testSqliteRendersAQueryWithNoLockAsBefore(): void
    {
        $this->assertSame('SELECT * FROM `jobs` LIMIT 1', Select::create()->from('jobs')->limit(1)->toSql(new SqliteDialect()));
    }
}
