<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Func;
use Rak200\SqlBuilder\Common\Expression\Func as FunctionExpression;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer;

/**
 * @internal
 */
#[CoversClass(FunctionExpression::class)]
#[CoversClass(FunctionExpressionRenderer::class)]
final class FunctionExpressionTest extends TestCase
{
    public function testUppercasesFunctionName(): void
    {
        $this->assertSame('UPPER(`name`)', (string) new FunctionExpression('upper', 'name'));
    }

    public function testNormalizesStringArgToColumnReference(): void
    {
        $this->assertSame('LENGTH(`name`)', (string) new FunctionExpression('LENGTH', 'name'));
    }

    public function testNormalizesScalarArgsToValueExpressions(): void
    {
        $this->assertSame('DATE_ADD(`created_at`, 7)', (string) new FunctionExpression('DATE_ADD', 'created_at', 7));
    }

    public function testAcceptsNoArguments(): void
    {
        $this->assertSame('NOW()', (string) new FunctionExpression('NOW'));
    }

    public function testAppendsAlias(): void
    {
        $expr = new FunctionExpression('count', '*')->as('total');

        $this->assertSame('COUNT(*) AS `total`', (string) $expr);
    }

    public function testAnExpressionArgumentPassesThrough(): void
    {
        $this->assertSame("UPPER('x')", (string) new FunctionExpression('upper', Expr::raw("'x'")));
    }

    public function testArgumentsRenderWithTheGivenDialect(): void
    {
        $this->assertSame('LOWER("email", 5)', new Func('lower', 'email', 5)->toSql(new PostgresDialect()));
    }
}
