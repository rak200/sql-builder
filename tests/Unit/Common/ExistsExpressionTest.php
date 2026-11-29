<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expression\Exists;
use Rak200\SqlBuilder\Common\Expression\Exists as ExistsExpression;
use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExistsExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Exists::class)]
#[CoversClass(ExistsExpressionRenderer::class)]
final class ExistsExpressionTest extends TestCase
{
    public function testWrapsSubqueryWithExists(): void
    {
        $select = Select::create()->select('1')->from('users');
        $expr = new ExistsExpression(new SubqueryExpression($select));

        $this->assertSame("EXISTS (({$select}))", (string) $expr);
    }
}
