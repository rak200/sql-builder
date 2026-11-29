<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * Renders a {@see TableReference} (table name or subquery) with optional alias.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class TableReferenceRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a table reference, or a subquery under its alias. */
    public function render(TableReference $component): string
    {
        if ($component->source instanceof Select) {
            // The reference's constructor refuses a subquery without an alias, so one is always here.
            assert($component->alias !== null);

            return sprintf(
                '(%s) AS %s',
                $this->dialect->renderSelect($component->source),
                $this->dialect->quoteIdentifier($component->alias)
            );
        }

        if ($component->alias !== null) {
            return sprintf(
                '%s AS %s',
                $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->source)),
                $this->dialect->quoteIdentifier($component->alias)
            );
        }

        return $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->source));
    }
}
