<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expression\Subquery;
use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SubqueryExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Subquery::class)]
#[CoversClass(SubqueryExpressionRenderer::class)]
final class SubqueryExpressionTest extends TestCase
{
    public function testWrapsSelectInParentheses(): void
    {
        $select = Select::create()->select('id')->from('users');
        $subquery = new SubqueryExpression($select);

        $this->assertSame("({$select})", (string) $subquery);
    }

    public function testAppendsAliasWhenProvided(): void
    {
        $select = Select::create()->select('id')->from('users');
        $subquery = new SubqueryExpression($select, 'u');

        $this->assertSame("({$select}) AS `u`", (string) $subquery);
    }
}
