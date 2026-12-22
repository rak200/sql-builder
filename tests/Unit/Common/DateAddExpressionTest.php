<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\DateAdd;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DateAddExpressionRenderer as MariaDbDateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\DateAddExpressionRenderer as SqliteDateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A date moved by an amount of a unit, landing on the last day of a month as MariaDB and PostgreSQL
 * land (#79): SQLite would carry the extra days into the next month, so its dialect steps back over
 * them.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(DateAdd::class)]
#[CoversClass(DateAddExpressionRenderer::class)]
#[CoversClass(MariaDbDateAddExpressionRenderer::class)]
#[CoversClass(SqliteDateAddExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class DateAddExpressionTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectMovesTheDateAsItsEngineDoes(Dialect $dialect, DatePart $unit, string $sql): void
    {
        $this->assertSame($sql, Expr::dateAdd('at', 1, $unit)->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, DatePart, string}> */
    public static function spellings(): iterable
    {
        $units = ['years', 'months', 'days', 'hours', 'minutes', 'seconds'];

        foreach (DatePart::cases() as $i => $unit) {
            yield "default, {$unit->name}" => [new DefaultDialect(), $unit, "(`at` + 1 * INTERVAL '1' {$unit->value})"];

            yield "MariaDB, {$unit->name}" => [new MariaDbDialect(), $unit, "DATE_ADD(`at`, INTERVAL 1 {$unit->value})"];

            yield "PostgreSQL, {$unit->name}" => [new PostgresDialect(), $unit, "(\"at\" + 1 * INTERVAL '1' {$unit->value})"];

            $stepped = in_array($unit, [DatePart::Year, DatePart::Month], true);
            $sqlite = "DATETIME(`at`, 1 || ' {$units[$i]}'" . ($stepped
                ? ", '-' || CASE WHEN STRFTIME('%d', `at`, 1 || ' {$units[$i]}') = STRFTIME('%d', `at`) THEN 0 ELSE STRFTIME('%d', `at`, 1 || ' {$units[$i]}') END || ' days')"
                : ')');

            yield "SQLite, {$unit->name}" => [new SqliteDialect(), $unit, $sqlite];
        }
    }

    /** An amount of months on SQLite steps back over the days carried into the next month. */
    public function testSqliteStepsBackOverTheDaysAMonthCarries(): void
    {
        $this->assertSame("DATETIME(`at`, 1 || ' months', '-' || CASE WHEN STRFTIME('%d', `at`, 1 || ' months') = STRFTIME('%d', `at`) THEN 0 ELSE STRFTIME('%d', `at`, 1 || ' months') END || ' days')", Expr::dateAdd('at', 1, DatePart::Month)->toSql(new SqliteDialect()));
    }

    /** A string is a column, an integer amount is a value, and an expression passes through. */
    public function testTheDateAndTheAmountAreNormalised(): void
    {
        $add = Expr::dateAdd('at', -7, DatePart::Day);

        $this->assertEquals(new ColumnReference('at'), $add->expression);
        $this->assertEquals(new Value(-7), $add->amount);
        $this->assertSame(DatePart::Day, $add->unit);
        $this->assertSame('DATE_ADD(`at`, INTERVAL `days` DAY)', Expr::dateAdd('at', Expr::ref('days'), DatePart::Day)->toSql(new MariaDbDialect()));
        $this->assertSame('("at" + -7 * INTERVAL \'1\' DAY)', $add->toSql(new PostgresDialect()));
    }

    /** The alias renders where the date is projected, and not inside a condition. */
    public function testTheAliasRendersWhereTheDateIsProjected(): void
    {
        $due = Expr::dateAdd('at', 30, DatePart::Day)->as('due');

        $this->assertSame('SELECT DATE_ADD(`at`, INTERVAL 30 DAY) AS `due` FROM `t` WHERE (DATE_ADD(`at`, INTERVAL 30 DAY) < NOW())', Select::create()->select($due)->from('t')->where(Expr::lt($due, Expr::raw('NOW()')))->toSql(new MariaDbDialect()));
    }

    /**
     * Each part of SQLite's stepped-back form renders where it stands, so each value it binds takes
     * a placeholder of its own, in the order they stand.
     */
    public function testEachValueBindsWhereItStands(): void
    {
        $prepared = Expr::dateAdd(Expr::val('2024-01-31'), Expr::val(1), DatePart::Month)->prepare(new SqliteDialect());

        $this->assertSame("DATETIME(?, ? || ' months', '-' || CASE WHEN STRFTIME('%d', ?, ? || ' months') = STRFTIME('%d', ?) THEN 0 ELSE STRFTIME('%d', ?, ? || ' months') END || ' days')", $prepared->sql);
        $this->assertSame(['2024-01-31', 1, '2024-01-31', 1, '2024-01-31', '2024-01-31', 1], $prepared->parameters);

        $this->assertSame(['2024-01-31', 7], Expr::dateAdd(Expr::val('2024-01-31'), 7, DatePart::Day)->prepare(new MariaDbDialect())->parameters);
    }
}
