<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Filterable;
use Rak200\SqlBuilder\Common\Expression\StringAgg;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\StringAggExpressionRenderer as MariaDbStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\StringAggExpressionRenderer as PostgresStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\StringAggExpressionRenderer as SqliteStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\Binder;

/**
 * The values of a group joined into one text (#79): MariaDB and SQLite write `GROUP_CONCAT()`,
 * MariaDB takes its separator only as a literal, and PostgreSQL's `STRING_AGG()` only text.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(StringAgg::class)]
#[CoversTrait(Filterable::class)]
#[CoversClass(StringAggExpressionRenderer::class)]
#[CoversClass(MariaDbStringAggExpressionRenderer::class)]
#[CoversClass(PostgresStringAggExpressionRenderer::class)]
#[CoversClass(SqliteStringAggExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class StringAggExpressionTest extends TestCase
{
    /** Unordered, ordered, and ordered with a filter: inside a SELECT, which leaves the alias out of the condition. */
    #[DataProvider('spellings')]
    public function testEachDialectJoinsTheValuesAsItsEngineDoes(Dialect $dialect, string $plain, string $ordered, string $filtered): void
    {
        $render = static fn (StringAgg $names): string => $dialect->renderExpression($names);

        $this->assertSame($plain, $render(Expr::stringAgg('name', ', ')));
        $this->assertSame($ordered, $render(Expr::stringAgg('name', ', ')->orderBy('name')->orderBy('id', Direction::DESC)));
        $this->assertSame($filtered, $render(Expr::stringAgg('name', ', ')->orderBy('name')->filter(Expr::eq('status', 'paid'))));
    }

    /** @return iterable<string, array{Dialect, string, string, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [
            new DefaultDialect(),
            "STRING_AGG(`name`, ', ')",
            "STRING_AGG(`name`, ', ' ORDER BY `name` ASC, `id` DESC)",
            "STRING_AGG(`name`, ', ' ORDER BY `name` ASC) FILTER (WHERE (`status` = 'paid'))",
        ];

        yield 'MariaDB' => [
            new MariaDbDialect(),
            "GROUP_CONCAT(`name` SEPARATOR ', ')",
            "GROUP_CONCAT(`name` ORDER BY `name` ASC, `id` DESC SEPARATOR ', ')",
            "GROUP_CONCAT(CASE WHEN (`status` = 'paid') THEN `name` END ORDER BY `name` ASC SEPARATOR ', ')",
        ];

        yield 'PostgreSQL' => [
            new PostgresDialect(),
            "STRING_AGG(CAST(\"name\" AS TEXT), ', ')",
            "STRING_AGG(CAST(\"name\" AS TEXT), ', ' ORDER BY \"name\" ASC, \"id\" DESC)",
            "STRING_AGG(CAST(\"name\" AS TEXT), ', ' ORDER BY \"name\" ASC) FILTER (WHERE (\"status\" = 'paid'))",
        ];

        yield 'SQLite' => [
            new SqliteDialect(),
            "GROUP_CONCAT(`name`, ', ')",
            "GROUP_CONCAT(`name`, ', ' ORDER BY `name` ASC, `id` DESC)",
            "GROUP_CONCAT(`name`, ', ' ORDER BY `name` ASC) FILTER (WHERE (`status` = 'paid'))",
        ];
    }

    /** Aliased to `STRING_AGG`, as the other aggregates are to their name, so the column has one name on every engine. */
    public function testTheAliasIsTheSameOnEveryEngine(): void
    {
        $select = static fn (StringAgg $names): Select => Select::create()->select($names)->from('t');

        $this->assertSame("SELECT GROUP_CONCAT(`name` SEPARATOR ',') AS `STRING_AGG` FROM `t`", $select(Expr::stringAgg('name', ','))->toSql(new MariaDbDialect()));
        $this->assertSame("SELECT STRING_AGG(CAST(\"name\" AS TEXT), ',') AS \"names\" FROM \"t\"", $select(Expr::stringAgg('name', ',', 'names'))->toSql(new PostgresDialect()));
    }

    /** The separator is a literal on every dialect, escaped as each quotes a string, and never binds. */
    public function testTheSeparatorIsALiteralThatNeverBinds(): void
    {
        $names = Expr::stringAgg('name', "it's")->filter(Expr::eq('status', 'paid'));

        $this->assertSame("STRING_AGG(`name`, 'it''s') FILTER (WHERE (`status` = ?))", new DefaultDialect()->withBinder($binder = new Binder())->renderExpression($names));
        $this->assertSame(['paid'], $binder->values());

        $prepared = $names->prepare(new MariaDbDialect());
        $this->assertSame("GROUP_CONCAT(CASE WHEN (`status` = ?) THEN `name` END SEPARATOR 'it''s') AS `STRING_AGG`", $prepared->sql);
        $this->assertSame(['paid'], $prepared->parameters);
    }

    /** An order takes a direction and a NULL placement, which MariaDB's dialect writes as it writes them in a query. */
    public function testAnOrderTakesADirectionAndANullPlacement(): void
    {
        $names = Expr::stringAgg('name', ',')->orderBy('age', Direction::DESC, Nulls::LAST);

        $this->assertEquals([new Order('age', Direction::DESC, Nulls::LAST)], $names->orderBy);
        $this->assertEquals(new ColumnReference('name'), $names->expression);
        $this->assertSame(',', $names->separator);
        $this->assertSame("GROUP_CONCAT(`name` ORDER BY `age` IS NULL ASC, `age` DESC SEPARATOR ',')", new MariaDbDialect()->renderExpression($names));
        $this->assertSame("GROUP_CONCAT(`name`, ',' ORDER BY `age` DESC NULLS LAST)", new SqliteDialect()->renderExpression($names));
    }
}
