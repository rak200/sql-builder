<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL Index renderer.
 *
 * `DROP INDEX` on MariaDB requires the parent table (`DROP INDEX name ON
 * table`) and accepts neither `IF EXISTS` (before 10.1.4) nor `CASCADE`.
 * `IF EXISTS` is allowed silently — it's a no-op DDL hint with valid
 * MariaDB syntax — but `CASCADE` is rejected because MariaDB drops indexes
 * unconditionally and cannot model the restrict/cascade distinction.
 *
 * An index's method follows its keys, `(keys) USING BTREE`, as it does inside a table. MariaDB takes
 * no expression as a key, no NULLs placement, no `WHERE` and no `INCLUDE`, so each is refused, and it
 * keeps a key descending from 10.8; before, it takes `DESC` and builds the key ascending, so that is
 * refused too. `concurrently()` writes `LOCK=NONE`, with which MariaDB builds or drops the index
 * while the table takes writes, or fails rather than lock it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    protected function renderCreate(Index $component): string
    {
        return sprintf(
            'CREATE %sINDEX%s %s ON %s (%s)%s%s%s%s',
            $component->unique ? 'UNIQUE ' : '',
            $component->ifNotExists ? ' IF NOT EXISTS' : '',
            $this->renderName($component),
            $this->renderTable($component),
            $this->renderKeys($component),
            $this->renderMethod($component),
            $this->renderInclude($component),
            $this->renderWhere($component),
            $component->concurrently ? ' LOCK=NONE' : ''
        );
    }

    /**
     * `DROP INDEX name ON table`, or, to drop it while the table takes writes, `ALTER TABLE table DROP
     * INDEX name, LOCK=NONE`: MariaDB takes `LOCK=NONE` on ALTER TABLE, and rejects it on DROP INDEX
     * as a syntax error, from 10.4 to 13.1.
     */
    protected function renderDrop(Index $component): string
    {
        if ($component->table === '') {
            throw new UnsupportedFeatureException(
                'MariaDB DROP INDEX requires the parent table; set Index::table() before dropping.'
            );
        }

        if ($component->cascade) {
            throw new UnsupportedFeatureException(
                'MariaDB DROP INDEX does not support CASCADE.'
            );
        }

        $ifExists = $component->ifExists ? ' IF EXISTS' : '';

        if ($component->concurrently) {
            return sprintf(
                'ALTER TABLE %s DROP INDEX%s %s, LOCK=NONE',
                $this->renderTable($component),
                $ifExists,
                $this->renderName($component)
            );
        }

        return sprintf(
            'DROP INDEX%s %s ON %s',
            $ifExists,
            $this->renderName($component),
            $this->renderTable($component)
        );
    }

    /**
     * A key as MariaDB takes it: a column, ascending or, from 10.8, descending.
     *
     * @throws UnsupportedFeatureException if the key is an expression, places its NULLs, or is descending before 10.8
     */
    protected function renderKey(ExpressionInterface|Order|string $key): string
    {
        $expression = $key instanceof Order ? $key->expression : $key;

        if (!is_string($expression) && !static::isColumn($expression)) {
            throw new UnsupportedFeatureException(
                'MariaDB takes no expression as an index key; index a generated column that holds it.'
            );
        }

        if ($key instanceof Order && $key->nullsPlacement !== null) {
            throw new UnsupportedFeatureException('MariaDB has no NULLS FIRST or NULLS LAST on an index key.');
        }

        if ($key instanceof Order && $key->direction === Direction::DESC && !$this->dialect->supports(Feature::DescendingIndex)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DescendingIndex, 'MariaDB', 'a descending index key');
        }

        return parent::renderKey($key);
    }

    /**
     * ` USING BTREE`, or nothing for an index that names no method.
     *
     * InnoDB builds an index `USING HASH` as a B-tree, or, when it is unique, as a hash in a hidden
     * column, so this refuses it with the methods MariaDB has none of.
     *
     * @throws UnsupportedFeatureException if the index names a method other than a B-tree
     */
    protected function renderMethod(Index $component): string
    {
        return match ($component->method) {
            null, IndexMethod::BTree => parent::renderMethod($component),
            IndexMethod::Hash => throw new UnsupportedFeatureException(
                'MariaDB builds an InnoDB index USING HASH as a B-tree, or as a hash in a hidden column when it is unique; '
                . "drop using(), and a MEMORY table's index is a hash."
            ),
            default => throw new UnsupportedFeatureException(
                "MariaDB has no {$component->method->value} index; it builds an index as a B-tree."
            ),
        };
    }

    /**
     * Nothing: MariaDB has no `INCLUDE`.
     *
     * @throws UnsupportedFeatureException if the index stores columns beside its keys
     */
    protected function renderInclude(Index $component): string
    {
        if ($component->include !== []) {
            throw new UnsupportedFeatureException('MariaDB has no INCLUDE on an index; add the columns to its keys.');
        }

        return '';
    }

    /**
     * Nothing: MariaDB has no partial index.
     *
     * @throws UnsupportedFeatureException if the index has a `WHERE`
     */
    protected function renderWhere(Index $component): string
    {
        if ($component->where !== null) {
            throw new UnsupportedFeatureException('MariaDB has no partial index; an index there holds every row of its table.');
        }

        return '';
    }
}
