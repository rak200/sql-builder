<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see Index} as `CREATE [UNIQUE] INDEX` or `DROP INDEX`, and as part of its table's
 * definition.
 *
 * The default forms follow the PostgreSQL syntax: `CREATE [UNIQUE] INDEX [CONCURRENTLY] [IF NOT
 * EXISTS] name ON table [USING method] (keys) [INCLUDE (columns)] [WHERE condition]`, and DROP INDEX
 * with only the index name (plus optional `CONCURRENTLY`, `IF EXISTS` and `CASCADE`). Engines that
 * require the parent table on DROP (e.g. MariaDB / MySQL) override {@see renderDrop()}.
 *
 * An index's name is one identifier, quoted whole: a dot in it is part of the name. An index lives in
 * its table's schema, so the schema comes from the table alone, and a dialect whose engine writes it
 * somewhere else overrides {@see renderName()} and {@see renderTable()}.
 *
 * CREATE INDEX and {@see renderDefinition()} render each part through the same step, {@see renderKey()},
 * {@see renderMethod()}, {@see renderInclude()} and {@see renderWhere()}, so a dialect that refuses a
 * part, or writes it otherwise, overrides one step for both; CREATE and DROP INDEX write
 * `CONCURRENTLY` through {@see renderConcurrently()}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a CREATE or DROP INDEX statement. */
    public function render(Index $component): string
    {
        return match ($component->mode) {
            Index::MODE_CREATE => $this->renderCreate($component),
            Index::MODE_DROP => $this->renderDrop($component),
            default => throw new InvalidArgumentException(
                "Unsupported index mode: {$component->mode}"
            ),
        };
    }

    /**
     * Render the index as part of its table's definition, `[UNIQUE] INDEX name (keys)`, the form
     * `CREATE TABLE` and `ALTER TABLE ... ADD` share, the name quoted whole and the method after the
     * keys.
     *
     * The index's `ifNotExists()` writes `IF NOT EXISTS` in ALTER TABLE, where MariaDB takes it, and
     * nothing in CREATE TABLE, which MariaDB rejects it in and where an index is as new as its table.
     * Its `concurrently()` writes nothing here: the table's statement carries it.
     */
    public function renderDefinition(Index $component, Table $table): string
    {
        return sprintf(
            '%sINDEX%s %s (%s)%s%s%s',
            $component->unique ? 'UNIQUE ' : '',
            $component->ifNotExists && $table->mode === Table::MODE_ALTER ? ' IF NOT EXISTS' : '',
            $this->dialect->quoteSingleIdentifier($component->name),
            $this->renderKeys($component),
            $this->renderMethod($component),
            $this->renderInclude($component),
            $this->renderWhere($component)
        );
    }

    protected function renderCreate(Index $component): string
    {
        return sprintf(
            'CREATE %sINDEX%s%s %s ON %s%s (%s)%s%s',
            $component->unique ? 'UNIQUE ' : '',
            $this->renderConcurrently($component),
            $component->ifNotExists ? ' IF NOT EXISTS' : '',
            $this->renderName($component),
            $this->renderTable($component),
            $this->renderMethod($component),
            $this->renderKeys($component),
            $this->renderInclude($component),
            $this->renderWhere($component)
        );
    }

    protected function renderDrop(Index $component): string
    {
        $sql = sprintf(
            'DROP INDEX%s%s %s',
            $this->renderConcurrently($component),
            $component->ifExists ? ' IF EXISTS' : '',
            $this->renderName($component)
        );

        if ($component->cascade) {
            $sql .= ' CASCADE';
        }

        return $sql;
    }

    /** ` CONCURRENTLY`, for an index built or dropped while the table takes writes, or nothing. */
    protected function renderConcurrently(Index $component): string
    {
        return $component->concurrently ? ' CONCURRENTLY' : '';
    }

    /** The index's keys, each through {@see renderKey()}, as the parentheses after the table hold them. */
    protected function renderKeys(Index $component): string
    {
        return implode(', ', array_map($this->renderKey(...), $component->columns));
    }

    /**
     * One key: a column's name, quoted; an expression, through {@see renderKeyExpression()}; or an
     * {@see Order}'s expression, with its direction and, when it places them, where its NULLs sort.
     */
    protected function renderKey(ExpressionInterface|Order|string $key): string
    {
        if (is_string($key)) {
            return $this->dialect->quoteIdentifier($key);
        }

        if (!$key instanceof Order) {
            return $this->renderKeyExpression($key);
        }

        $sql = $this->renderKeyExpression($key->expression) . ' ' . $key->direction->value;

        return $key->nullsPlacement === null ? $sql : $sql . ' ' . $key->nullsPlacement->value;
    }

    /**
     * An expression as a key: a column as it renders, and anything else in parentheses, which
     * PostgreSQL requires around an expression that is not a function call and SQLite takes.
     */
    protected function renderKeyExpression(ExpressionInterface $expression): string
    {
        $sql = $this->dialect->renderExpression($expression);

        return static::isColumn($expression) ? $sql : "({$sql})";
    }

    /** ` USING method`, or nothing for an index that names none. */
    protected function renderMethod(Index $component): string
    {
        return $component->method === null ? '' : ' USING ' . $component->method->value;
    }

    /** ` INCLUDE (columns)`, or nothing for an index that stores none beside its keys. */
    protected function renderInclude(Index $component): string
    {
        if ($component->include === []) {
            return '';
        }

        return sprintf(' INCLUDE (%s)', implode(', ', array_map(
            fn (string $column) => $this->dialect->quoteIdentifier($column),
            $component->include
        )));
    }

    /** ` WHERE condition`, or nothing for an index of every row. */
    protected function renderWhere(Index $component): string
    {
        return $component->where === null ? '' : ' WHERE ' . $this->dialect->renderExpression($component->where);
    }

    /** The index as the statement names it: its name, quoted whole as one identifier. */
    protected function renderName(Index $component): string
    {
        return $this->dialect->quoteSingleIdentifier($component->name);
    }

    /** The index's table as the statement names it, schema included, through {@see Dialect::resolveTableName()}. */
    protected function renderTable(Index $component): string
    {
        return $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->table));
    }

    /** Whether an expression is a bare column, which a key holds without parentheses. */
    protected static function isColumn(ExpressionInterface $expression): bool
    {
        return $expression instanceof ColumnReference || $expression instanceof ColumnExpression;
    }
}
