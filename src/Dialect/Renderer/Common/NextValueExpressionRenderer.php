<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\NextValue as NextValueExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see NextValueExpression} as the standard `NEXT VALUE FOR name`.
 *
 * The name resolves as a table name does, so it matches the name `CREATE SEQUENCE` rendered on
 * the same dialect: MariaDB flattens `schema.name` to `schema_name` for both.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class NextValueExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the next value of a sequence. */
    public function render(NextValueExpression $component): string
    {
        $sql = $this->renderCall($this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->sequence)));

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** The call around the quoted sequence name. */
    protected function renderCall(string $sequence): string
    {
        return 'NEXT VALUE FOR ' . $sequence;
    }
}
