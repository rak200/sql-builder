<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SetRenderer as MariaDbSetRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SetRenderer as SqliteSetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * `EXCEPT ALL` and `INTERSECT ALL` on each dialect, as each engine was measured to run them (#88):
 * PostgreSQL and MariaDB in full, and SQLite in none of 3.40, 3.46 and 3.54.
 *
 * @internal
 */
#[CoversClass(SetRenderer::class)]
#[CoversClass(MariaDbSetRenderer::class)]
#[CoversClass(SqliteSetRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class ExceptIntersectAllDialectTest extends TestCase
{
    public function testPostgresRendersBoth(): void
    {
        $this->assertSame('(SELECT "v" FROM "x") EXCEPT ALL (SELECT "v" FROM "y")', Set::create(self::from('x'))->except(self::from('y'), all: true)->toSql(new PostgresDialect()));
        $this->assertSame('(SELECT "v" FROM "x") INTERSECT ALL (SELECT "v" FROM "y")', Set::create(self::from('x'))->intersect(self::from('y'), all: true)->toSql(new PostgresDialect()));
    }

    public function testMariaDbRendersBoth(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('(SELECT `v` FROM `x`) EXCEPT ALL (SELECT `v` FROM `y`)', Set::create(self::from('x'))->except(self::from('y'), all: true)->toSql($dialect));
        $this->assertSame('((SELECT `v` FROM `x`) UNION ALL (SELECT `v` FROM `y`)) INTERSECT ALL (SELECT `v` FROM `z`)', Set::create(self::from('x'))->union(self::from('y'), all: true)->intersect(self::from('z'), all: true)->toSql($dialect));
    }

    public function testMariaDbRendersTheOtherOperators(): void
    {
        $set = Set::create(self::from('x'))->union(self::from('y'), all: true)->except(self::from('z'))->intersect(self::from('w'));

        $this->assertSame('((SELECT `v` FROM `x`) UNION ALL (SELECT `v` FROM `y`) EXCEPT (SELECT `v` FROM `z`)) INTERSECT (SELECT `v` FROM `w`)', $set->toSql(new MariaDbDialect()));
    }

    /** @param callable(): Set $set */
    #[DataProvider('sqliteRefusals')]
    public function testSqliteRefusesBoth(callable $set, string $operator, string $plain): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("SQLite does not support {$operator}; number the copies of each row in both operands with ROW_NUMBER() OVER (PARTITION BY every column), and use {$plain}.");

        $set()->toSql(new SqliteDialect());
    }

    /** @return iterable<string, array{callable(): Set, string, string}> */
    public static function sqliteRefusals(): iterable
    {
        yield 'EXCEPT ALL' => [static fn (): Set => Set::create(self::from('x'))->except(self::from('y'), all: true), 'EXCEPT ALL', 'EXCEPT'];

        yield 'INTERSECT ALL' => [static fn (): Set => Set::create(self::from('x'))->intersect(self::from('y'), all: true), 'INTERSECT ALL', 'INTERSECT'];

        yield 'INTERSECT ALL after a UNION' => [static fn (): Set => Set::create(self::from('x'))->union(self::from('y'))->intersect(self::from('z'), all: true), 'INTERSECT ALL', 'INTERSECT'];
    }

    public function testSqliteRendersTheOtherOperatorsBare(): void
    {
        $set = Set::create(self::from('x'))->union(self::from('y'), all: true)->except(self::from('z'))->intersect(self::from('w'));

        $this->assertSame('SELECT `v` FROM `x` UNION ALL SELECT `v` FROM `y` EXCEPT SELECT `v` FROM `z` INTERSECT SELECT `v` FROM `w`', $set->toSql(new SqliteDialect()));
    }

    private static function from(string $table): Select
    {
        return Select::create()->select('v')->from($table);
    }
}
