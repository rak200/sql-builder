<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Param as ParameterExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as BaseUuidInputExpressionRenderer;

/**
 * MariaDB UUID input renderer for {@see UuidStorage::Native}.
 *
 * Writes a literal or a placeholder as `CAST(… AS UUID)`. A `UUID` column takes the text without it, but
 * MariaDB compares two such texts as text where a query has the column in both a null-safe equality and
 * a range, and gives the wrong rows (MDEV-42872).
 *
 * Any other expression passes through, as on PostgreSQL: a `UUID` column needs no cast, which would keep
 * its index from being used, and MariaDB reads the text of any other as the UUID it is compared with.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class NativeUuidInputExpressionRenderer extends BaseUuidInputExpressionRenderer
{
    /** Cast a literal or a placeholder to `UUID`, and leave any other expression as it is. */
    public function render(UuidInputExpression $component): string
    {
        $inner = $component->inner;
        $sql = $this->renderInner($inner);

        if ($inner instanceof ValueExpression || $inner instanceof ParameterExpression) {
            $sql = "CAST({$sql} AS UUID)";
        }

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
