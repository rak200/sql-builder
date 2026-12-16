<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see Column} definition: `"name" TYPE[(length)] NULL|NOT NULL
 * [DEFAULT expr] [AUTO_INCREMENT] [PRIMARY KEY]`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a column definition. */
    public function render(Column $component): string
    {
        $name = $this->dialect->quoteIdentifier($component->name);

        $sql = "{$name} {$this->renderType($component)}";
        $sql .= $this->renderNullability($component);

        if ($component->default !== null) {
            $sql .= ' DEFAULT ' . $this->renderDefault($component->default);
        }

        if ($component->autoIncrement) {
            $sql .= $this->renderAutoIncrement($component);
        }

        if ($component->primaryKey) {
            $sql .= ' PRIMARY KEY';
        }

        return $sql;
    }

    /**
     * Render the column type clause (`TYPE[(length)]`).
     *
     * Override-point for vendor dialects that need to remap a logical type
     * to a different physical storage type (e.g. MariaDB maps the logical
     * `UUID` to `BINARY(16)`).
     *
     * @param Column $component the column whose type is being rendered
     *
     * @return string the type clause without surrounding whitespace
     */
    protected function renderType(Column $component): string
    {
        return $this->dialect->columnType($component);
    }

    /** `NULL` or `NOT NULL`, as the column declares. */
    protected function renderNullability(Column $component): string
    {
        return $component->nullable ? ' NULL' : ' NOT NULL';
    }

    /** The value after `DEFAULT`, rendered as any other expression. */
    protected function renderDefault(ExpressionInterface $default): string
    {
        return $this->dialect->renderExpression($default);
    }

    /** MySQL's `AUTO_INCREMENT`, which the default dialect and MariaDB take. */
    protected function renderAutoIncrement(Column $component): string
    {
        return ' AUTO_INCREMENT';
    }
}
