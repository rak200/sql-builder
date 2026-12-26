<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as BaseUuidInputExpressionRenderer;

/**
 * MariaDB / MySQL UUID input renderer.
 *
 * Converts a text UUID to the 16 bytes a `BINARY(16)` column stores with
 * `UNHEX(REPLACE(<inner>, '-', ''))`. MariaDB has no `UUID_TO_BIN()`, which is MySQL's
 * (MDEV-15854), and both functions used here exist on every MariaDB and MySQL. The bytes are
 * the ones MySQL's `UUID_TO_BIN()` writes without its swap flag, so a column that either one
 * filled reads back the same through {@see UuidOutputExpressionRenderer}.
 *
 * The conversion raises no error for a text that is not a UUID, as `UUID_TO_BIN()` would, so
 * {@see MariaDbDialect::checkUuid()} refuses a literal or a placeholder's value before it is sent.
 *
 * Placeholders flow through unchanged: in bind mode the binder emits its usual `?` and the
 * conversion stays on the SQL side, so the caller still binds the **text** UUID.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidInputExpressionRenderer extends BaseUuidInputExpressionRenderer
{
    /** Convert the text UUID to its 16 bytes, as UUIDs are stored as `BINARY(16)` here. */
    public function render(UuidInputExpression $component): string
    {
        $sql = 'UNHEX(REPLACE(' . $this->renderInner($component->inner) . ", '-', ''))";

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
