<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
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
 * PostgreSQL in full, MariaDB from 10.5, and SQLite in none of 3.40, 3.46 and 3.54.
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

    #[DataProvider('mariaDbFrom105')]
    public function testMariaDbRendersBothFrom105(Dialect $dialect): void
    {
        $this->assertSame('(SELECT `v` FROM `x`) EXCEPT ALL (SELECT `v` FROM `y`)', Set::create(self::from('x'))->except(self::from('y'), all: true)->toSql($dialect));
        $this->assertSame('((SELECT `v` FROM `x`) UNION ALL (SELECT `v` FROM `y`)) INTERSECT ALL (SELECT `v` FROM `z`)', Set::create(self::from('x'))->union(self::from('y'), all: true)->intersect(self::from('z'), all: true)->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect}> */
    public static function mariaDbFrom105(): iterable
    {
        yield '10.5' => [new MariaDbDialect('10.5')];

        yield 'the 10.5 preset' => [new MariaDb105Dialect()];

        yield '13.1' => [new MariaDbDialect('13.1')];
    }

    /** @param callable(): Set $set */
    #[DataProvider('mariaDbBefore105')]
    public function testMariaDbRefusesBothBefore105(callable $set, Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $set()->toSql($dialect);
    }

    /** @return iterable<string, array{callable(): Set, Dialect, string}> */
    public static function mariaDbBefore105(): iterable
    {
        $except = static fn (): Set => Set::create(self::from('x'))->except(self::from('y'), all: true);
        $intersect = static fn (): Set => Set::create(self::from('x'))->intersect(self::from('y'), all: true);
        $nested = static fn (): Set => Set::create(self::from('x'))->union(Set::create(self::from('y'))->intersect(self::from('z'), all: true));

        yield 'EXCEPT ALL on 10.4' => [$except, new MariaDbDialect('10.4'), 'MariaDB supports EXCEPT ALL from 10.5, and this dialect renders for 10.4.'];

        yield 'INTERSECT ALL on 10.4' => [$intersect, new MariaDbDialect('10.4.34'), 'MariaDB supports INTERSECT ALL from 10.5, and this dialect renders for 10.4.34.'];

        yield 'INTERSECT ALL in a nested set' => [$nested, new MariaDbDialect('10.4'), 'MariaDB supports INTERSECT ALL from 10.5, and this dialect renders for 10.4.'];

        yield 'EXCEPT ALL with no version' => [$except, new MariaDbDialect(), "MariaDB supports EXCEPT ALL from 10.5, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo()."];
    }

    /** The operators without `ALL` render on every version, and with none. */
    public function testMariaDbRendersTheOtherOperatorsWithNoVersion(): void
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
