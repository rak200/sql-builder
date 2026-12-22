<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Dml;

use Rak200\SqlBuilder\Common\Enum\Lock\Strength;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\Utils\Str;

/**
 * Renders a {@see Select} statement: SELECT, FROM, JOIN, WHERE, GROUP BY,
 * HAVING, ORDER BY, LIMIT and OFFSET.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SelectRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a SELECT statement. */
    public function render(Select $component): string
    {
        $sql = $this->renderWith($component);
        $sql .= $this->renderSelectClause($component);
        $sql .= $this->renderFrom($component);
        $sql .= $this->renderJoins($component);
        $sql .= $this->renderWhere($component);
        $sql .= $this->renderGroupBy($component);
        $sql .= $this->renderHaving($component);
        $sql .= $this->renderOrderBy($component);
        $sql .= $this->renderLimitOffset($component);
        $sql .= $this->renderLock($component);

        return trim($sql);
    }

    protected function renderWith(Select $component): string
    {
        if (count($component->ctes) === 0) {
            return '';
        }

        $keyword = $component->recursive ? 'WITH RECURSIVE ' : 'WITH ';
        $entries = [];
        foreach ($component->ctes as $cte) {
            $entries[] = $this->dialect->renderCte($cte);
        }

        return $keyword . implode(', ', $entries) . ' ';
    }

    protected function renderSelectClause(Select $component): string
    {
        $columns = $this->renderProjections($component->columns->toArray()) ?: '*';

        return sprintf('SELECT%s %s', $this->renderDistinct($component), $columns);
    }

    /**
     * The modifier after `SELECT`: ` DISTINCT ON (...)`, ` DISTINCT` or nothing. `DISTINCT ON`
     * renders alone beside `DISTINCT`, as the rows it keeps are already distinct and PostgreSQL
     * rejects the two together.
     */
    protected function renderDistinct(Select $component): string
    {
        if ($component->distinctOn->isEmpty()) {
            return $component->distinct ? ' DISTINCT' : '';
        }

        $expressions = [];
        foreach ($component->distinctOn as $expression) {
            $expressions[] = $this->dialect->renderExpression($expression);
        }

        return ' DISTINCT ON (' . implode(', ', $expressions) . ')';
    }

    protected function renderFrom(Select $component): string
    {
        if ($component->from === null) {
            return '';
        }

        return ' FROM ' . $this->dialect->renderTableReference($component->from);
    }

    protected function renderJoins(Select $component): string
    {
        $rendered = [];
        foreach ($component->joins as $join) {
            $rendered[] = $this->dialect->renderJoin($join);
        }

        return Str::joinNatural($rendered, ' ', ' ');
    }

    protected function renderWhere(Select $component): string
    {
        if ($component->where === null) {
            return '';
        }

        return ' WHERE ' . $this->dialect->renderExpression($component->where);
    }

    protected function renderGroupBy(Select $component): string
    {
        $rendered = [];
        foreach ($component->groupBy as $expression) {
            $rendered[] = $this->dialect->renderExpression($expression);
        }

        return Str::joinNatural($rendered, ', ', ' GROUP BY ');
    }

    protected function renderHaving(Select $component): string
    {
        if ($component->having === null) {
            return '';
        }

        return ' HAVING ' . $this->dialect->renderExpression($component->having);
    }

    protected function renderOrderBy(Select $component): string
    {
        $rendered = [];
        foreach ($component->orderBy as $order) {
            $rendered[] = $this->dialect->renderOrder($order);
        }

        return Str::joinNatural($rendered, ', ', ' ORDER BY ');
    }

    /** Render LIMIT and OFFSET; an OFFSET given alone gets the dialect's unbounded LIMIT first. */
    protected function renderLimitOffset(Select $component): string
    {
        $limit = $component->limit ?? ($component->offset === null ? null : $this->dialect->unboundedLimit());

        return Str::wrap((string) $limit, ' LIMIT ')
             . Str::wrap((string) $component->offset, ' OFFSET ');
    }

    /**
     * Render the locking clause: its strength, the tables after `OF`, then `NOWAIT` or
     * `SKIP LOCKED`. It goes after LIMIT and OFFSET, the one place MariaDB takes it, and a place
     * PostgreSQL takes it too.
     */
    protected function renderLock(Select $component): string
    {
        $lock = $component->lock;
        if ($lock === null) {
            return '';
        }

        $tables = array_map($this->dialect->quoteIdentifier(...), $lock->tables);

        return ' ' . $this->renderLockStrength($lock->strength)
            . Str::wrap(implode(', ', $tables), ' OF ')
            . Str::wrap($lock->wait->value, ' ');
    }

    /** The keywords of a lock's strength: `FOR UPDATE` or `FOR SHARE`. */
    protected function renderLockStrength(Strength $strength): string
    {
        return $strength->value;
    }

    /**
     * Render each select-list item as a projection, so its alias renders and nothing nested in it
     * carries one.
     *
     * @param iterable<ExpressionInterface> $expressions
     */
    private function renderProjections(iterable $expressions): string
    {
        $parts = [];
        foreach ($expressions as $expression) {
            $parts[] = $this->dialect->renderProjection($expression);
        }

        return implode(', ', $parts);
    }
}
