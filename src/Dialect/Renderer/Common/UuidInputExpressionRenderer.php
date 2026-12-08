<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Default pass-through renderer for {@see UuidInputExpression}.
 *
 * The default dialect is unopinionated about UUID encoding — the inner
 * expression is emitted verbatim. Vendor dialects override to apply
 * `::uuid` casts (PostgreSQL) or `UUID_TO_BIN(...)` wrappers (MariaDB).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidInputExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a value bound for a UUID column. */
    public function render(UuidInputExpression $component): string
    {
        $sql = $this->dialect->renderExpression($component->inner);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
