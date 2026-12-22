<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see Index} as `CREATE [UNIQUE] INDEX` or `DROP INDEX`.
 *
 * The default DROP INDEX form follows the PostgreSQL syntax — only the
 * index name (plus optional `IF EXISTS` and `CASCADE`). Engines that
 * require the parent table on DROP (e.g. MariaDB / MySQL) override
 * {@see renderDrop()}.
 *
 * An index's name is one identifier, quoted whole: a dot in it is part of the name. An index lives in
 * its table's schema, so the schema comes from the table alone, and a dialect whose engine writes it
 * somewhere else overrides {@see renderName()} and {@see renderTable()}.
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

    protected function renderCreate(Index $component): string
    {
        $unique = $component->unique ? 'UNIQUE ' : '';
        $columns = implode(', ', array_map(
            fn (string $column) => $this->dialect->quoteIdentifier($column),
            $component->columns
        ));

        return sprintf(
            'CREATE %sINDEX%s %s ON %s (%s)',
            $unique,
            $component->ifNotExists ? ' IF NOT EXISTS' : '',
            $this->renderName($component),
            $this->renderTable($component),
            $columns
        );
    }

    protected function renderDrop(Index $component): string
    {
        $ifExists = $component->ifExists ? ' IF EXISTS' : '';
        $sql = sprintf('DROP INDEX%s %s', $ifExists, $this->renderName($component));

        if ($component->cascade) {
            $sql .= ' CASCADE';
        }

        return $sql;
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
}
