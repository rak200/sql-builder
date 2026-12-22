<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Filterable;
use Rak200\SqlBuilder\Common\Expression\Func;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\FunctionExpressionRenderer as MariaDbFunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * The `FILTER (WHERE …)` of an aggregate (#79): native on PostgreSQL and SQLite, and a `CASE` in
 * the argument on MariaDB, which has none, for the aggregates that skip the NULL it gives a row left
 * out.
 *
 * @internal
 */
#[CoversTrait(Filterable::class)]
#[CoversClass(Expr::class)]
#[CoversClass(Func::class)]
#[CoversClass(FunctionExpressionRenderer::class)]
#[CoversClass(MariaDbFunctionExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
final class FilterableTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectFiltersTheAggregateAsItsEngineCan(Dialect $dialect, string $sql): void
    {
        $paid = Expr::eq('status', 'paid');

        $this->assertSame($sql, Select::create()->select(Expr::count()->filter($paid), Expr::sum('total', 'paid')->filter($paid))->from('orders')->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [new DefaultDialect(), "SELECT COUNT(*) FILTER (WHERE (`status` = 'paid')) AS `COUNT`, SUM(`total`) FILTER (WHERE (`status` = 'paid')) AS `paid` FROM `orders`"];

        yield 'MariaDB' => [new MariaDbDialect(), "SELECT COUNT(CASE WHEN (`status` = 'paid') THEN 1 END) AS `COUNT`, SUM(CASE WHEN (`status` = 'paid') THEN `total` END) AS `paid` FROM `orders`"];

        yield 'PostgreSQL' => [new PostgresDialect(), "SELECT COUNT(*) FILTER (WHERE (\"status\" = 'paid')) AS \"COUNT\", SUM(\"total\") FILTER (WHERE (\"status\" = 'paid')) AS \"paid\" FROM \"orders\""];

        yield 'SQLite' => [new SqliteDialect(), "SELECT COUNT(*) FILTER (WHERE (`status` = 'paid')) AS `COUNT`, SUM(`total`) FILTER (WHERE (`status` = 'paid')) AS `paid` FROM `orders`"];
    }

    /** Each aggregate that skips NULL takes the CASE, and only `*` becomes the constant `1`. */
    #[DataProvider('filterable')]
    public function testMariaDbMovesTheConditionIntoTheArgument(Func $aggregate, string $sql): void
    {
        $this->assertSame($sql, new MariaDbDialect()->renderExpression($aggregate->filter(Expr::eq('a', 1))));
    }

    /** @return iterable<string, array{Func, string}> */
    public static function filterable(): iterable
    {
        yield 'COUNT of a column' => [Expr::count('id'), 'COUNT(CASE WHEN (`a` = 1) THEN `id` END)'];

        yield 'SUM' => [Expr::sum('total'), 'SUM(CASE WHEN (`a` = 1) THEN `total` END)'];

        yield 'AVG' => [Expr::avg('total'), 'AVG(CASE WHEN (`a` = 1) THEN `total` END)'];

        yield 'MIN' => [Expr::min('total'), 'MIN(CASE WHEN (`a` = 1) THEN `total` END)'];

        yield 'MAX' => [Expr::max('total'), 'MAX(CASE WHEN (`a` = 1) THEN `total` END)'];

        yield 'a lowercase name' => [Expr::func('max', 'total'), 'MAX(CASE WHEN (`a` = 1) THEN `total` END)'];
    }

    /** Any other function may not skip a NULL, and MariaDB has no FILTER to give it. */
    public function testMariaDbRefusesAFilterOnAnyOtherFunction(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support FILTER; the MariaDB dialect writes it as a CASE in the argument of COUNT, SUM, AVG, MIN, MAX and stringAgg(), which skip the NULL it gives a row the condition leaves out, and not in the argument of JSON_ARRAYAGG(): write the CASE there yourself where JSON_ARRAYAGG() skips NULL too.');

        new MariaDbDialect()->renderExpression(Expr::func('JSON_ARRAYAGG', 'id')->filter(Expr::eq('a', 1)));
    }

    /** A function without a filter renders as it always has, on MariaDB too. */
    public function testAFunctionWithoutAFilterRendersAsBefore(): void
    {
        $this->assertNull(Expr::count()->filter);
        $this->assertSame('JSON_ARRAYAGG(`id`)', new MariaDbDialect()->renderExpression(Expr::func('JSON_ARRAYAGG', 'id')));
        $this->assertSame('COUNT(*)', new MariaDbDialect()->renderExpression(Expr::func('COUNT', '*')));
    }

    /** A second condition AND-composes with the first, as WHERE does. */
    public function testASecondConditionAndComposesWithTheFirst(): void
    {
        $first = Expr::eq('a', 1);
        $count = Expr::count()->filter($first);

        $this->assertSame($first, $count->filter);
        $this->assertSame('COUNT(*) FILTER (WHERE ((`a` = 1) AND (`b` = 2)))', new DefaultDialect()->renderExpression($count->filter(Expr::eq('b', 2))));
        $this->assertSame('COUNT(CASE WHEN ((`a` = 1) AND (`b` = 2)) THEN 1 END)', new MariaDbDialect()->renderExpression($count));
    }

    /** Inside a window, the filter comes before OVER, and MariaDB's CASE inside the argument. */
    public function testAFilteredAggregateRunsOverAWindow(): void
    {
        $running = Expr::over(Expr::count()->filter(Expr::eq('a', 1)), Window::create()->orderBy('id'));

        $this->assertSame('COUNT(*) FILTER (WHERE ("a" = 1)) OVER (ORDER BY "id" ASC)', new PostgresDialect()->renderExpression($running));
        $this->assertSame('COUNT(CASE WHEN (`a` = 1) THEN 1 END) OVER (ORDER BY `id` ASC)', new MariaDbDialect()->renderExpression($running));
    }

    /** The condition's values bind where the condition stands, before the argument's on MariaDB. */
    public function testTheConditionBindsWhereItStands(): void
    {
        $sum = Expr::sum(Expr::val(2), 'two')->filter(Expr::eq('status', 'paid'));

        $this->assertSame(['paid', 2], $sum->prepare(new MariaDbDialect())->parameters);
        $this->assertSame([2, 'paid'], $sum->prepare(new PostgresDialect())->parameters);
    }
}
