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

    protected function renderOperations(Set $component): string
    {
        $sql = '';

        foreach ($component->operations as $index => $operation) {
            $query = $this->renderOperand($operation['query']);
            $sql .= $index === 0 ? $query : ' ' . $operation['type'] . ' ' . $query;
        }

        return $sql;
    }

    /** One operand, in parentheses, which keep its own ORDER BY and LIMIT apart from the set's. */
    protected function renderOperand(Select $query): string
    {
        return '(' . $this->dialect->renderSelect($query) . ')';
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
