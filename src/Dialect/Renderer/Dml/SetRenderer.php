<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * Renders a {@see Set} (UNION/EXCEPT/INTERSECT) statement with optional
 * ORDER BY, LIMIT and OFFSET on the combined result.
 *
 * A chain is evaluated left to right. The standard, PostgreSQL and MariaDB give `INTERSECT` and
 * `INTERSECT ALL` precedence over `UNION` and `EXCEPT`, with or without `ALL`, and the parentheses
 * around each operand do not change that, so the running result goes in parentheses of its own before
 * an `INTERSECT` that follows either of them.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SetRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a set operation: UNION, INTERSECT or EXCEPT. */
    public function render(Set $component): string
    {
        if ($component->operations === []) {
            throw new InvalidArgumentException('Set operation must have at least one query.');
        }

        $sql = $this->renderOperations($component);
        $sql .= $this->renderOrderBy($component);
        $sql .= $this->renderLimitOffset($component);

        return $sql;
    }

    /** The operands joined by their operators, the running result grouped before an INTERSECT that would bind tighter. */
    protected function renderOperations(Set $component): string
    {
        $sql = '';
        $loose = false; // whether the running result has a UNION or an EXCEPT outside parentheses

        foreach ($component->operations as $operation) {
            $query = $operation['query'] instanceof Set
                ? $this->renderSetOperand($operation['query'])
                : $this->renderOperand($operation['query']);
            $type = $operation['type'];

            if ($type === null) { // the first operand, which no operator precedes
                $sql = $query;

                continue;
            }

            if ($type !== Set::INTERSECT && $type !== Set::INTERSECT_ALL) {
                $loose = true;
            } elseif ($loose) {
                $sql = $this->renderRunningResult($sql);
                $loose = false;
            }

            $sql .= ' ' . $this->renderOperator($type) . ' ' . $query;
        }

        return $sql;
    }

    /** The keywords of one operator: `UNION`, `EXCEPT` or `INTERSECT`, each with or without `ALL`. */
    protected function renderOperator(string $type): string
    {
        return $type;
    }

    /** The running result in parentheses, so the INTERSECT that follows applies to all of it. */
    protected function renderRunningResult(string $sql): string
    {
        return '(' . $sql . ')';
    }

    /** One operand, in parentheses, which keep its own ORDER BY and LIMIT apart from the set's. */
    protected function renderOperand(Select $query): string
    {
        return '(' . $this->dialect->renderSelect($query) . ')';
    }

    /**
     * An operand that is a set operation of its own, in parentheses, which keep it one operand: the
     * operators around it apply to its result, whatever precedence they have.
     */
    protected function renderSetOperand(Set $query): string
    {
        return '(' . $this->dialect->renderSet($query) . ')';
    }

    protected function renderOrderBy(Set $component): string
    {
        if (count($component->orderBy) === 0) {
            return '';
        }

        $rendered = [];
        foreach ($component->orderBy as $order) {
            $rendered[] = $this->dialect->renderOrder($order);
        }

        return ' ORDER BY ' . implode(', ', $rendered);
    }

    /** Render LIMIT and OFFSET; an OFFSET given alone gets the dialect's unbounded LIMIT first. */
    protected function renderLimitOffset(Set $component): string
    {
        $limit = $component->limit ?? ($component->offset === null ? null : $this->dialect->unboundedLimit());
        $sql = $limit !== null ? ' LIMIT ' . $limit : '';

        if ($component->offset !== null) {
            $sql .= ' OFFSET ' . $component->offset;
        }

        return $sql;
    }
}
