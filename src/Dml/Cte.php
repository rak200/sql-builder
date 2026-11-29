<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * A single Common Table Expression entry in a `WITH` clause.
 *
 * Carries the CTE name, an optional column list, and the body query
 * (either a {@see Select} or a {@see Set} for UNION/INTERSECT/EXCEPT
 * forms — recursive CTEs always use a `Set` body). The `RECURSIVE`
 * keyword belongs to the enclosing `WITH` clause, not to the individual
 * Cte — it is flagged via {@see Select::withRecursive()} (or its
 * `Set`/`Insert`/... peers when those land).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Cte implements ExpressionInterface
{
    /**
     * Name a query for a WITH clause, optionally with its column list.
     *
     * @param string                  $name    CTE name (referenceable like a table inside the body)
     * @param Select|Set              $query   CTE body
     * @param null|array<int, string> $columns optional explicit column-name list
     */
    public function __construct(
        /** The CTE name, which the statement references like a table. */
        public readonly string $name,
        /** The CTE body: a SELECT, or a set operation for a recursive CTE. */
        public readonly Select|Set $query,
        /** The explicit column names, or null to take them from the body. */
        public readonly ?array $columns = null
    ) {}

    /**
     * Render this CTE entry with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderCte($this);
    }

    /** Render this CTE entry in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderCte($this);
    }
}
