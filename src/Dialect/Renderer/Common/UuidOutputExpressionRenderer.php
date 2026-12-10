<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\UuidOutput as UuidOutputExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Default pass-through renderer for {@see UuidOutputExpression}.
 *
 * The default dialect is unopinionated about UUID encoding — the inner
 * column expression is emitted verbatim. Its alias, which
 * `Expr::uuidColumn()` puts on that column, renders after it when this
 * expression is the projection, as it does after the decoding on MariaDB.
 * An alias given to the wrapper itself takes its place, so the projection
 * carries one alias, never two.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidOutputExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a UUID column read back as text. */
    public function render(UuidOutputExpression $component): string
    {
        $inner = $component->inner;
        $sql = $this->dialect->renderExpression($inner);
        $alias = $component->alias ?? ($inner instanceof ColumnExpression ? $inner->alias : null);

        if ($alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($alias);
        }

        return $sql;
    }
}
