<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Sql as SqlExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see SqlExpression}: its text as it is, each placeholder as the expression it takes, and
 * a literal question mark as PDO reads one.
 *
 * The parts render in order, so a binder records each value where its placeholder stands. A value
 * named twice renders, and binds, twice.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SqlExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the template with each placeholder's value, and with its alias where it is projected. */
    public function render(SqlExpression $component): string
    {
        $sql = '';

        foreach ($component->parts as $part) {
            $sql .= match (true) {
                $part instanceof ExpressionInterface => $this->dialect->renderExpression($part),
                // `??` under prepare(), which PDO passes to the engine as one `?` where it takes a lone
                // one for a placeholder, and `?` inline, as the engine reads it.
                $part === '?' => $this->dialect->binder !== null ? '??' : '?',
                default => $part,
            };
        }

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
