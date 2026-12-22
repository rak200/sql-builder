<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Concat;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ConcatExpressionRenderer as MariaDbConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ConcatExpressionRenderer as PostgresConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * Text joined end to end, as each engine joins it (#79): MariaDB's `||` is a logical OR, and
 * PostgreSQL's takes no two operands of which neither is text.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(Concat::class)]
#[CoversClass(ConcatExpressionRenderer::class)]
#[CoversClass(MariaDbConcatExpressionRenderer::class)]
#[CoversClass(PostgresConcatExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
final class ConcatExpressionTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectJoinsThePartsAsItsEngineDoes(Dialect $dialect, string $parts, string $one): void
    {
        $this->assertSame($parts, Expr::concat('first_name', Expr::val(' '), 'last_name')->toSql($dialect));
        $this->assertSame($one, Expr::concat('code')->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, string, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [new DefaultDialect(), "(`first_name` || ' ' || `last_name`)", '(`code`)'];

        yield 'MariaDB' => [new MariaDbDialect(), "CONCAT(`first_name`, ' ', `last_name`)", 'CONCAT(`code`)'];

        yield 'PostgreSQL' => [new PostgresDialect(), "(CAST(\"first_name\" AS TEXT) || ' ' || \"last_name\")", '(CAST("code" AS TEXT))'];

        yield 'SQLite' => [new SqliteDialect(), "(`first_name` || ' ' || `last_name`)", '(`code`)'];
    }

    /** A string is a column, an expression passes through, and any other scalar is a value. */
    public function testEachPartIsNormalised(): void
    {
        $concat = Expr::concat('a', 1, Expr::raw('x'));

        $this->assertEquals([new ColumnReference('a'), new Value(1), Expr::raw('x')], $concat->parts);
        $this->assertSame('(`a` || 1 || x)', $concat->toSql(new DefaultDialect()));
    }

    /** Parts spread from a map keep their order, and become a list the dialects index from 0. */
    public function testPartsSpreadFromAMapBecomeAList(): void
    {
        $concat = new Concat(...['first' => 'a', 'second' => 'b']);

        $this->assertSame([0, 1], array_keys($concat->parts));
        $this->assertSame('(CAST("a" AS TEXT) || "b")', $concat->toSql(new PostgresDialect()));
    }

    public function testAConcatTakesAtLeastOnePart(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('concat() takes at least one part.');

        Expr::concat();
    }

    /** The alias renders where the text is projected, and not inside a condition. */
    public function testTheAliasRendersWhereTheTextIsProjected(): void
    {
        $name = Expr::concat('first_name', 'last_name')->as('name');

        $this->assertSame('SELECT CONCAT(`first_name`, `last_name`) AS `name` FROM `t` WHERE (CONCAT(`first_name`, `last_name`) = \'x\')', Select::create()->select($name)->from('t')->where(Expr::eq($name, 'x'))->toSql(new MariaDbDialect()));
    }

    /** Each value binds where its part stands. */
    public function testEachValueBindsWhereItsPartStands(): void
    {
        $prepared = Expr::concat(Expr::val('a'), 'b', Expr::val('c'))->prepare(new PostgresDialect());

        $this->assertSame('(CAST(? AS TEXT) || "b" || ?)', $prepared->sql);
        $this->assertSame(['a', 'c'], $prepared->parameters);
    }
}
