<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Extract;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ExtractExpressionRenderer as PostgresExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ExtractExpressionRenderer as SqliteExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A part of a date or time, as a whole number on every dialect (#79): SQLite has no `EXTRACT`, and
 * PostgreSQL gives the second with its fraction.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(Extract::class)]
#[CoversClass(ExtractExpressionRenderer::class)]
#[CoversClass(PostgresExtractExpressionRenderer::class)]
#[CoversClass(SqliteExtractExpressionRenderer::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class ExtractExpressionTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectReadsThePartAsItsEngineDoes(Dialect $dialect, DatePart $part, string $sql): void
    {
        $this->assertSame($sql, Expr::extract($part, 'at')->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, DatePart, string}> */
    public static function spellings(): iterable
    {
        $formats = ['%Y', '%m', '%d', '%H', '%M', '%S'];

        foreach (DatePart::cases() as $i => $part) {
            yield "default, {$part->name}" => [new DefaultDialect(), $part, "EXTRACT({$part->value} FROM `at`)"];

            yield "MariaDB, {$part->name}" => [new MariaDbDialect(), $part, "EXTRACT({$part->value} FROM `at`)"];

            yield "PostgreSQL, {$part->name}" => [new PostgresDialect(), $part, $part === DatePart::Second ? 'FLOOR(EXTRACT(SECOND FROM "at"))' : "EXTRACT({$part->value} FROM \"at\")"];

            yield "SQLite, {$part->name}" => [new SqliteDialect(), $part, "CAST(STRFTIME('{$formats[$i]}', `at`) AS INTEGER)"];
        }
    }

    public function testTheValueIsNormalised(): void
    {
        $extract = Expr::extract(DatePart::Month, 'at');

        $this->assertEquals(new ColumnReference('at'), $extract->expression);
        $this->assertSame(DatePart::Month, $extract->part);
    }

    /** The alias renders where the part is projected, and not in the GROUP BY. */
    public function testTheAliasRendersWhereThePartIsProjected(): void
    {
        $year = Expr::extract(DatePart::Year, 'at')->as('year');

        $this->assertSame("SELECT CAST(STRFTIME('%Y', `at`) AS INTEGER) AS `year` FROM `t` GROUP BY CAST(STRFTIME('%Y', `at`) AS INTEGER)", Select::create()->select($year)->from('t')->groupBy($year)->toSql(new SqliteDialect()));
    }

    /** The format is written as a literal, and the value binds. */
    public function testTheValueBindsAndTheFormatDoesNot(): void
    {
        $prepared = Expr::extract(DatePart::Day, Expr::val('2024-01-31'))->prepare(new SqliteDialect());

        $this->assertSame("CAST(STRFTIME('%d', ?) AS INTEGER)", $prepared->sql);
        $this->assertSame(['2024-01-31'], $prepared->parameters);
    }
}
