<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite index renderer.
 *
 * Moves the schema of a qualified table to the index: an index belongs to the database its table is
 * in, and SQLite takes that name before the index and rejects it before the table. Refuses `CASCADE`
 * on DROP INDEX, which SQLite has no form of.
 *
 * SQLite builds every index as a B-tree, so it writes no method, and refuses one other than a B-tree.
 * It also refuses `NULLS FIRST` and `NULLS LAST` on a key, `INCLUDE`, and `concurrently()`: SQLite
 * builds and drops an index while it holds the write lock of the database.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /**
     * Refuse the index as part of its table: SQLite creates an index only with a statement of its own.
     *
     * @throws UnsupportedFeatureException always
     */
    public function renderDefinition(Index $component, Table $table): string
    {
        throw new UnsupportedFeatureException(
            "SQLite has no index inside CREATE or ALTER TABLE; toStatements() gives {$component->name} a CREATE INDEX of its own."
        );
    }

    /** Render DROP INDEX, refusing CASCADE. */
    protected function renderDrop(Index $component): string
    {
        if ($component->cascade) {
            throw new UnsupportedFeatureException('SQLite DROP INDEX does not support CASCADE.');
        }

        return parent::renderDrop($component);
    }

    /**
     * Nothing, or the refusal of an index built or dropped while the table takes writes.
     *
     * @throws UnsupportedFeatureException if the index is built or dropped concurrently
     */
    protected function renderConcurrently(Index $component): string
    {
        if ($component->concurrently) {
            throw new UnsupportedFeatureException(
                'SQLite builds and drops an index while it holds the write lock of the database; drop concurrently().'
            );
        }

        return '';
    }

    /**
     * A key as SQLite takes it: anything but a placement of its NULLs.
     *
     * @throws UnsupportedFeatureException if the key places its NULLs
     */
    protected function renderKey(ExpressionInterface|Order|string $key): string
    {
        if ($key instanceof Order && $key->nullsPlacement !== null) {
            throw new UnsupportedFeatureException('SQLite has no NULLS FIRST or NULLS LAST on an index key.');
        }

        return parent::renderKey($key);
    }

    /**
     * Nothing: SQLite builds every index as a B-tree, and takes no `USING`.
     *
     * @throws UnsupportedFeatureException if the index names a method other than a B-tree
     */
    protected function renderMethod(Index $component): string
    {
        if ($component->method === null || $component->method === IndexMethod::BTree) {
            return '';
        }

        throw new UnsupportedFeatureException(
            "SQLite has no {$component->method->value} index; it builds every index as a B-tree."
        );
    }

    /**
     * Nothing: SQLite has no `INCLUDE`.
     *
     * @throws UnsupportedFeatureException if the index stores columns beside its keys
     */
    protected function renderInclude(Index $component): string
    {
        if ($component->include !== []) {
            throw new UnsupportedFeatureException('SQLite has no INCLUDE on an index; add the columns to its keys.');
        }

        return '';
    }

    /** The index's name, after the database its table is in, where SQLite takes that name. */
    protected function renderName(Index $component): string
    {
        $name = parent::renderName($component);
        $dot = strrpos($component->table, '.');

        return $dot === false ? $name : $this->dialect->quoteIdentifier(substr($component->table, 0, $dot)) . '.' . $name;
    }

    /** The index's table without its database, which SQLite rejects there and reads from the index's name. */
    protected function renderTable(Index $component): string
    {
        $dot = strrpos($component->table, '.');
        $table = $dot === false ? $component->table : substr($component->table, $dot + 1);

        return $this->dialect->quoteIdentifier($this->dialect->resolveTableName($table));
    }
}
