<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\BinaryExpressionRenderer as PostgresBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * `Binary::Regexp`, which PostgreSQL spells `~` and has no `REGEXP` for.
 *
 * PostgreSQL 17 rejects `REGEXP` as a syntax error and runs `~`, executed when the spelling was
 * written (#57).
 *
 * @internal
 */
#[CoversClass(BinaryExpressionRenderer::class)]
#[CoversClass(PostgresBinaryExpressionRenderer::class)]
#[CoversClass(PostgresDialect::class)]
final class RegexpOperatorTest extends TestCase
{
    public function testPostgresSpellsRegexpAsTilde(): void
    {
        $this->assertSame('SELECT "id" FROM "t" WHERE ("sku" ~ \'^A\')', self::matching()->toSql(new PostgresDialect()));
        $this->assertSame('SELECT "id" FROM "t" WHERE ("sku" ~ \'^A\')', self::matching()->toSql(new Postgres15Dialect()));
    }

    public function testTheTildeBindsItsPatternUnderPrepare(): void
    {
        $prepared = self::matching()->prepare(new PostgresDialect());

        $this->assertSame('SELECT "id" FROM "t" WHERE ("sku" ~ ?)', $prepared->sql);
        $this->assertSame(['^A'], $prepared->parameters);
    }

    public function testEveryOtherOperatorKeepsItsTextOnPostgres(): void
    {
        $this->assertSame('("a" = 1)', Expression::binary('a', BinaryOperator::Eq, 1)->toSql(new PostgresDialect()));
        $this->assertSame('("a" LIKE \'b%\')', Expression::like('a', 'b%')->toSql(new PostgresDialect()));
    }

    public function testTheOtherDialectsKeepRegexp(): void
    {
        $this->assertSame("SELECT `id` FROM `t` WHERE (`sku` REGEXP '^A')", self::matching()->toSql(new DefaultDialect()));
        $this->assertSame("SELECT `id` FROM `t` WHERE (`sku` REGEXP '^A')", self::matching()->toSql(new MariaDbDialect()));
    }

    /** A select filtered by a regular expression. */
    private static function matching(): Select
    {
        return Select::create()->select('id')->from('t')->where(Expression::binary('sku', BinaryOperator::Regexp, Expression::val('^A')));
    }
}
