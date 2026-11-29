<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Reference;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * SQL table or subquery reference with optional alias for use in FROM and JOIN clauses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Table implements ExpressionInterface
{
    /**
     * Reference a table by name, or a subquery under the alias it must carry.
     *
     * @param Select|string $source table name or SELECT subquery
     * @param null|string   $alias  optional alias; required when source is a subquery
     *
     * @throws InvalidArgumentException if a subquery is provided without an alias
     */
    public function __construct(
        /** The table name, or the SELECT read as a table. */
        public readonly Select|string $source,
        /** The alias, required when the source is a subquery. */
        public readonly ?string $alias = null
    ) {
        if ($source instanceof Select && $alias === null) {
            throw new InvalidArgumentException('Subqueries in FROM must have an alias.');
        }
    }

    /** Render this reference with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderTableReference($this);
    }

    /** Render this reference in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderTableReference($this);
    }
}
