<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Cast;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\CastExpressionRenderer as MariaDbCastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\CastExpressionRenderer as SqliteCastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A value converted to a type named as each engine names it (#79): MariaDB's `CAST` rejects
 * `BIGINT`, `DOUBLE PRECISION`, `TEXT` and `TIMESTAMP`, and SQLite reads a `DATE` cast as a number.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(Cast::class)]
#[CoversClass(CastExpressionRenderer::class)]
#[CoversClass(MariaDbCastExpressionRenderer::class)]
#[CoversClass(SqliteCastExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class CastExpressionTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectNamesTheTypeAsItsEngineDoes(Dialect $dialect, CastType $type, string $sql): void
    {
        $this->assertSame($sql, Expr::cast('at', $type)->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, CastType, string}> */
    public static function spellings(): iterable
    {
        $expected = [
            'default' => [new DefaultDialect(), ['BIGINT', 'DOUBLE PRECISION', 'TEXT', 'DATE', 'TIMESTAMP', 'TIME'], '`at`'],
            'MariaDB' => [new MariaDbDialect(), ['SIGNED', 'DOUBLE', 'CHAR', 'DATE', 'DATETIME', 'TIME'], '`at`'],
            'PostgreSQL' => [new PostgresDialect(), ['BIGINT', 'DOUBLE PRECISION', 'TEXT', 'DATE', 'TIMESTAMP', 'TIME'], '"at"'],
        ];

        foreach ($expected as $name => [$dialect, $types, $column]) {
            foreach (CastType::cases() as $i => $type) {
                yield "{$name}, {$type->name}" => [$dialect, $type, "CAST({$column} AS {$types[$i]})"];
            }
        }

        yield 'SQLite, Integer' => [new SqliteDialect(), CastType::Integer, 'CAST(`at` AS INTEGER)'];

        yield 'SQLite, Double' => [new SqliteDialect(), CastType::Double, 'CAST(`at` AS REAL)'];

        yield 'SQLite, Text' => [new SqliteDialect(), CastType::Text, 'CAST(`at` AS TEXT)'];

        yield 'SQLite, Date' => [new SqliteDialect(), CastType::Date, 'DATE(`at`)'];

        yield 'SQLite, DateTime' => [new SqliteDialect(), CastType::DateTime, 'DATETIME(`at`)'];

        yield 'SQLite, Time' => [new SqliteDialect(), CastType::Time, 'TIME(`at`)'];
    }

    /** A string is a column, an expression passes through, and any other scalar is a value. */
    public function testTheValueIsNormalised(): void
    {
        $this->assertEquals(new ColumnReference('code'), Expr::cast('code', CastType::Integer)->expression);
        $this->assertEquals(new Value(12), Expr::cast(12, CastType::Text)->expression);
        $this->assertSame(CastType::Text, Expr::cast(12, CastType::Text)->type);
        $this->assertSame("CAST('12' AS SIGNED)", Expr::cast(Expr::val('12'), CastType::Integer)->toSql(new MariaDbDialect()));
    }

    /** The alias renders where the value is projected, and not inside a condition. */
    public function testTheAliasRendersWhereTheValueIsProjected(): void
    {
        $day = Expr::cast('at', CastType::Date)->as('day');

        $this->assertSame("SELECT DATE(`at`) AS `day` FROM `t` WHERE (DATE(`at`) = '2024-01-31')", Select::create()->select($day)->from('t')->where(Expr::eq($day, '2024-01-31'))->toSql(new SqliteDialect()));
        $this->assertSame('SELECT CAST(`at` AS DATETIME) AS `d` FROM `t`', Select::create()->select(Expr::cast('at', CastType::DateTime)->as('d'))->from('t')->toSql(new MariaDbDialect()));
    }

    /** The value binds, in each form a dialect writes. */
    public function testTheValueBinds(): void
    {
        $prepared = Expr::cast(Expr::val('2024-01-31 10:00'), CastType::Date)->prepare(new SqliteDialect());

        $this->assertSame('DATE(?)', $prepared->sql);
        $this->assertSame(['2024-01-31 10:00'], $prepared->parameters);
    }
}
