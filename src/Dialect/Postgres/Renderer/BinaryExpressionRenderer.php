<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as BaseBinaryExpressionRenderer;

/**
 * PostgreSQL binary expression renderer.
 *
 * Spells `Binary::Regexp` as `~`, PostgreSQL's regular-expression match: PostgreSQL has no
 * `REGEXP` operator, and 17 rejects it as a syntax error. `~` matches case-sensitively, where
 * MariaDB's `REGEXP` follows the collation, which is case-insensitive by default.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class BinaryExpressionRenderer extends BaseBinaryExpressionRenderer
{
    /** The operator, with `REGEXP` spelled `~`. */
    protected function renderOperator(BinaryExpression $component): string
    {
        return $component->operator === BinaryOperator::Regexp ? '~' : parent::renderOperator($component);
    }
}
