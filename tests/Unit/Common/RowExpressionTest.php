<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Row;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RowExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A row value, and the comparisons it takes part in (#71).
 *
 * @internal
 */
#[CoversClass(Row::class)]
#[CoversClass(RowExpressionRenderer::class)]
#[CoversClass(Expression::class)]
final class RowExpressionTest extends TestCase
{
    public function testItRendersItsItemsInParentheses(): void
    {
        $this->assertSame('(`a`, `b`)', (string) Expression::row('a', 'b'));
        $this->assertSame('(`a`)', (string) Expression::row('a'));
    }

    /** A string is a column and anything else a value, as a function's arguments are read. */
    public function testItReadsItsItemsAsAFunctionReadsItsArguments(): void
    {
        $row = Expression::row('a', 1, Expression::val('x'), Expression::raw('NOW()'));

        $this->assertSame("(`a`, 1, 'x', NOW())", (string) $row);

        $prepared = Select::create()->from('t')->where(Expression::eq($row, Expression::row('b', 2, 'c', true)))->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "t" WHERE (("a", ?, ?, NOW()) = ("b", ?, "c", ?))', $prepared->sql);
        $this->assertSame([1, 'x', 2, true], $prepared->parameters);
    }

    public function testItComparesWithAnotherRowOnEveryDialect(): void
    {
        $seek = Expression::gt(Expression::row('created_at', 'id'), Expression::row(Expression::val('2026-01-01'), 7));

        foreach ([new DefaultDialect(), new MariaDbDialect(), new PostgresDialect(), new SqliteDialect()] as $dialect) {
            $this->assertSame(
                "SELECT * FROM t WHERE ((created_at, id) > ('2026-01-01', 7))",
                str_replace(['`', '"'], '', Select::create()->from('t')->where($seek)->toSql($dialect)),
                $dialect::class
            );
        }
    }

    public function testItIsTestedAgainstAListOfRows(): void
    {
        $this->assertSame(
            '((`a`, `b`) IN ((1, 2), (3, 4)))',
            (string) Expression::in(Expression::row('a', 'b'), [Expression::row(1, 2), Expression::row(3, 4)])
        );
    }

    public function testItIsAliasedOnlyWhereItIsProjected(): void
    {
        $this->assertSame('SELECT (1, 2) AS `pair`', (string) Select::create()->select(Expression::row(1, 2)->as('pair')));
        $this->assertSame(
            'SELECT * FROM `t` WHERE ((`a`, `b`) = (1, 2))',
            (string) Select::create()->from('t')->where(Expression::eq(Expression::row('a', 'b')->as('pair'), Expression::row(1, 2)))
        );
    }

    /** Spread from an array with keys, the items still come out as a list. */
    public function testItsItemsAreAList(): void
    {
        $row = new Row(...['first' => Expression::ref('a'), 'second' => Expression::ref('b')]);

        $this->assertSame([0, 1], array_keys($row->items));
        $this->assertSame('(`a`, `b`)', (string) $row);
    }

    public function testARowOfNoItemsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A row takes at least one item.');

        Expression::row();
    }
}
