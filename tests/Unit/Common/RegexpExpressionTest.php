<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Regexp;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RegexpExpressionRenderer as MariaDbRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\RegexpExpressionRenderer as PostgresRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\RegexpExpressionRenderer as SqliteRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A regular-expression match, case-sensitive on MariaDB and PostgreSQL alike unless it ignores case
 * (#78).
 *
 * @internal
 */
#[CoversClass(Expression::class)]
#[CoversClass(Regexp::class)]
#[CoversClass(RegexpExpressionRenderer::class)]
#[CoversClass(MariaDbRegexpExpressionRenderer::class)]
#[CoversClass(PostgresRegexpExpressionRenderer::class)]
#[CoversClass(SqliteRegexpExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class RegexpExpressionTest extends TestCase
{
    /** Each dialect's spelling of a match, keeping case and ignoring it. */
    #[DataProvider('spellings')]
    public function testEachDialectSpellsTheMatch(Dialect $dialect, bool $caseInsensitive, string $sql): void
    {
        $this->assertSame($sql, Expression::regexp('sku', '^A', $caseInsensitive)->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, bool, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [new DefaultDialect(), false, "(`sku` REGEXP '^A')"];

        yield 'default, ignoring case' => [new DefaultDialect(), true, "(`sku` REGEXP CONCAT('(?i)', '^A'))"];

        yield 'MariaDB' => [new MariaDbDialect(), false, "(`sku` REGEXP CONCAT('(?-i)', '^A'))"];

        yield 'MariaDB, ignoring case' => [new MariaDbDialect(), true, "(`sku` REGEXP CONCAT('(?i)', '^A'))"];

        yield 'PostgreSQL' => [new PostgresDialect(), false, "(\"sku\" ~ '^A')"];

        yield 'PostgreSQL, ignoring case' => [new PostgresDialect(), true, "(\"sku\" ~* '^A')"];

        yield 'SQLite' => [new SqliteDialect(), false, "(`sku` REGEXP '^A')"];
    }

    public function testSqliteRefusesAMatchThatIgnoresCase(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("SQLite does not support a regexp() that ignores case: its REGEXP calls the application's regexp() function, so write that function's own flag in the pattern.");

        Expression::regexp('sku', '^A', caseInsensitive: true)->toSql(new SqliteDialect());
    }

    public function testThePatternBindsAfterTheSubject(): void
    {
        $prepared = Select::create()->select('id')->from('t')
            ->where(new Regexp(new Value('subject'), new Value('pattern'), caseInsensitive: true))
            ->prepare(new MariaDbDialect())
        ;

        $this->assertSame("SELECT `id` FROM `t` WHERE (? REGEXP CONCAT('(?i)', ?))", $prepared->sql);
        $this->assertSame(['subject', 'pattern'], $prepared->parameters);
    }

    public function testThePatternIsAValueAndAnExpressionIsUsedAsItIs(): void
    {
        $this->assertSame("(\"sku\" ~ 'sku')", Expression::regexp('sku', 'sku')->toSql(new PostgresDialect()));
        $this->assertSame('("sku" ~ "rule"."pattern")', Expression::regexp('sku', Expression::ref('rule.pattern'))->toSql(new PostgresDialect()));
    }

    public function testAMatchKeepsCaseUnlessItIsAskedNotTo(): void
    {
        $this->assertFalse(Expression::regexp('sku', '^A')->caseInsensitive);
        $this->assertFalse(new Regexp(Expression::ref('sku'), new Value('^A'))->caseInsensitive);
    }

    public function testAMatchKeepsItsAliasOnlyWhereItIsProjected(): void
    {
        $match = Expression::regexp('sku', '^A')->as('hit');

        $this->assertSame(
            "SELECT (\"sku\" ~ '^A') AS \"hit\" FROM \"t\" WHERE (\"sku\" ~ '^A')",
            Select::create()->select($match)->from('t')->where($match)->toSql(new PostgresDialect())
        );
    }
}
