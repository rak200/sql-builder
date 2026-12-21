<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as BaseSetRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * SQLite set operation renderer.
 *
 * Renders each operand without the parentheses other engines take, which SQLite rejects as a syntax
 * error. An operand with a WITH, an ORDER BY, a LIMIT or an OFFSET of its own needs something in
 * their place, as SQLite takes those only once, around the whole set: it becomes
 * `SELECT * FROM (…)`.
 *
 * An operand that is a set operation of its own becomes `SELECT * FROM (…)` as well. Written bare, it
 * would join the chain around it and be evaluated as part of it.
 *
 * SQLite gives the three operators one precedence and evaluates a chain left to right, so the running
 * result needs no parentheses before an `INTERSECT`, and SQLite would reject them.
 *
 * SQLite has no `EXCEPT ALL` or `INTERSECT ALL`. Numbering the copies of each row in both operands
 * with `ROW_NUMBER() OVER (PARTITION BY` every column`)` makes each copy distinct, so the plain
 * operator keeps or removes each copy as the `ALL` form would.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SetRenderer extends BaseSetRenderer
{
    /** One operand, bare, or inside a SELECT that carries its own clauses. */
    protected function renderOperand(Select $query): string
    {
        $sql = $this->dialect->renderSelect($query);
        $bare = $query->ctes->isEmpty() && $query->orderBy->isEmpty() && $query->limit === null && $query->offset === null;

        return $bare ? $sql : 'SELECT * FROM (' . $sql . ')';
    }

    /** An operand that is a set operation of its own, inside a SELECT that keeps it one operand. */
    protected function renderSetOperand(Set $query): string
    {
        return 'SELECT * FROM (' . $this->dialect->renderSet($query) . ')';
    }

    /** The running result as it is, as SQLite already evaluates the chain left to right. */
    protected function renderRunningResult(string $sql): string
    {
        return $sql;
    }

    /** The operator, refusing `EXCEPT ALL` and `INTERSECT ALL`. */
    protected function renderOperator(string $type): string
    {
        if ($type === Set::EXCEPT_ALL || $type === Set::INTERSECT_ALL) {
            $plain = $type === Set::EXCEPT_ALL ? Set::EXCEPT : Set::INTERSECT;

            throw new UnsupportedFeatureException("SQLite does not support {$type}; number the copies of each row in both operands with ROW_NUMBER() OVER (PARTITION BY every column), and use {$plain}.");
        }

        return parent::renderOperator($type);
    }
}
