<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see Column} definition: `"name" TYPE[(length)] NULL|NOT NULL
 * [GENERATED ALWAYS AS (expr) STORED|VIRTUAL] [DEFAULT expr]
 * [ON UPDATE CURRENT_TIMESTAMP[(precision)]] [AUTO_INCREMENT] [PRIMARY KEY] [COMMENT 'text']`, where the
 * type holds `UNSIGNED`, `CHARACTER SET name` and `COLLATE name` ({@see Dialect::columnAttributes()}).
 *
 * A primary key is `NOT NULL` whatever the column declares. A column is nullable until
 * `nullable(false)`, so a key that says nothing would be `NULL PRIMARY KEY`. MariaDB, and PostgreSQL
 * up to 17, build that key as NOT NULL, but PostgreSQL 18 rejects it (*conflicting NULL/NOT NULL
 * declarations*), and SQLite lets a key that is not an `INTEGER` hold any number of NULLs.
 *
 * A generated column takes no default, no auto-increment and no `ON UPDATE` on any engine, which each
 * rejects beside one, so a column with any of them is refused.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /**
     * Render a column definition.
     *
     * @throws InvalidArgumentException for a generated column with a default, an auto-increment or an `ON UPDATE`
     */
    public function render(Column $component): string
    {
        if ($component->generatedAs !== null && $component->default !== null) {
            throw new InvalidArgumentException("A generated column takes no default; drop the default of {$component->name} or its generatedAs().");
        }

        if ($component->generatedAs !== null && $component->autoIncrement) {
            throw new InvalidArgumentException("A generated column takes no auto-increment; drop autoIncrement() or generatedAs() from {$component->name}.");
        }

        if ($component->generatedAs !== null && $component->onUpdateCurrentTimestamp) {
            throw new InvalidArgumentException("A generated column takes no ON UPDATE; drop onUpdateCurrentTimestamp() or generatedAs() from {$component->name}.");
        }

        $name = $this->dialect->quoteIdentifier($component->name);

        $sql = "{$name} {$this->renderType($component)}";
        $sql .= $this->renderNullability($component);

        if ($component->generatedAs !== null) {
            $sql .= $this->renderGenerated($component, $component->generatedAs);
        }

        if ($component->default !== null) {
            $sql .= ' DEFAULT ' . $this->renderDefault($component->default);
        }

        if ($component->onUpdateCurrentTimestamp) {
            $sql .= $this->renderOnUpdate($component);
        }

        if ($component->autoIncrement) {
            $sql .= $this->renderAutoIncrement($component);
        }

        if ($component->primaryKey) {
            $sql .= ' PRIMARY KEY';
        }

        if ($component->comment !== null) {
            $sql .= $this->renderComment($component, $component->comment);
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

    /** `NOT NULL` for a primary key, the declared nullability for any other column. */
    protected function renderNullability(Column $component): string
    {
        return $component->nullable && !$component->primaryKey ? ' NULL' : ' NOT NULL';
    }

    /**
     * ` GENERATED ALWAYS AS (expr) STORED` or ` VIRTUAL`, the form all three engines take. The kind is
     * written either way: PostgreSQL before 18 takes the clause with `STORED` alone.
     */
    protected function renderGenerated(Column $component, ExpressionInterface $expression): string
    {
        return ' GENERATED ALWAYS AS (' . $this->dialect->renderExpression($expression) . ') ' . ($component->stored ? 'STORED' : 'VIRTUAL');
    }

    /** The value after `DEFAULT`, rendered as any other expression. */
    protected function renderDefault(ExpressionInterface $default): string
    {
        return $this->dialect->renderExpression($default);
    }

    /**
     * ` ON UPDATE CURRENT_TIMESTAMP`, with the column's precision, which MySQL asks to be the same in
     * both and MariaDB gives it by itself.
     *
     * @throws InvalidArgumentException for a column that is not a date and time
     */
    protected function renderOnUpdate(Column $component): string
    {
        if (!in_array($component->type, [DataType::DateTime, DataType::Timestamp, DataType::TimestampTz], true)) {
            throw new InvalidArgumentException("ON UPDATE CURRENT_TIMESTAMP goes on a date and time alone, and {$component->name} is {$component->type->value}.");
        }

        return ' ON UPDATE CURRENT_TIMESTAMP' . ($component->length === null ? '' : "({$component->length})");
    }

    /** ` COMMENT 'text'`, last in the definition, as MariaDB takes it. */
    protected function renderComment(Column $component, string $comment): string
    {
        return ' COMMENT ' . $this->dialect->quoteValue($comment);
    }

    /** MySQL's `AUTO_INCREMENT`, which the default dialect and MariaDB take. */
    protected function renderAutoIncrement(Column $component): string
    {
        return ' AUTO_INCREMENT';
    }
}
