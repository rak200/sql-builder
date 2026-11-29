<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Exists as ExistsExpression;
use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExistsExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(ExistsExpression::class)]
#[CoversClass(ExistsExpressionRenderer::class)]
final class ExistsExpressionTest extends TestCase
{
    public function testWrapsSubqueryWithExists(): void
    {
        $select = Select::create()->select('1')->from('users');
        $expr = new ExistsExpression(new SubqueryExpression($select));

        $this->assertSame("EXISTS (({$select}))", (string) $expr);
    }

    public function testAnAliasFollowsTheTest(): void
    {
        $sql = (string) Expr::exists(Select::create()->select('id')->from('users'))->as('has_users');

        $this->assertSame('EXISTS ((SELECT `id` FROM `users`)) AS `has_users`', $sql);
    }
}
