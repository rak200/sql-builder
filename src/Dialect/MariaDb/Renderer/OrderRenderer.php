<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Dialect\Renderer\Common\OrderRenderer as BaseOrderRenderer;

/**
 * MariaDB ORDER BY entry renderer.
 *
 * Emulates `NULLS FIRST` and `NULLS LAST`, which MariaDB rejects as a syntax error, by sorting on
 * whether the expression is NULL before sorting on the expression itself: `expr IS NULL DESC`
 * puts NULLs first and `expr IS NULL ASC` puts them last, whatever the direction of the sort. It
 * renders wherever an order does, inside `OVER (…)` included.
 *
 * The expression renders twice, so under `prepare()` a value in it binds twice, once per
 * placeholder.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class OrderRenderer extends BaseOrderRenderer
{
    /** Render an ORDER BY entry, emulating its NULL placement. */
    public function render(Order $component): string
    {
        if ($component->nullsPlacement === null) {
            return parent::render($component);
        }

        return sprintf(
            '%s IS NULL %s, %s %s',
            $this->dialect->renderExpression($component->expression),
            $component->nullsPlacement === NullsPlacement::FIRST ? 'DESC' : 'ASC',
            $this->dialect->renderExpression($component->expression),
            $component->direction->value
        );
    }
}
