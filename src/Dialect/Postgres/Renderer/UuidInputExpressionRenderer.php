<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Common\Expression\Param as ParameterExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as BaseUuidInputExpressionRenderer;

/**
 * PostgreSQL UUID input renderer.
 *
 * Appends an explicit `::uuid` cast when the inner expression is a literal
 * value or a parameter placeholder — `'aaaa-…'::uuid` / `?::uuid` — so
 * PostgreSQL knows the type in contexts where it cannot infer one from a
 * target column (e.g. `SELECT ? AS id`). Column references and other
 * expression types pass through without the cast: in `WHERE uuid_col =
 * other_uuid_col` both sides already have a known type.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidInputExpressionRenderer extends BaseUuidInputExpressionRenderer
{
    /** Cast a literal or a placeholder with `::uuid`, and leave any other expression as it is. */
    public function render(UuidInputExpression $component): string
    {
        $inner = $component->inner;
        $sql = $this->dialect->renderExpression($inner);

        if ($inner instanceof ValueExpression || $inner instanceof ParameterExpression) {
            $sql .= '::uuid';
        }

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
