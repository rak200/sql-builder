<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Reference;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * SQL column or table-qualified column reference for use in expressions.
 *
 * Represents an identifier (e.g. `column` or `table.column`) that cannot
 * carry an alias. Use this in binary conditions, unary operators, ORDER BY,
 * GROUP BY, and similar non-projection contexts. For SELECT-list columns
 * with an alias, use {@see \Rak200\SqlBuilder\Common\Expression\Column}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Column implements ExpressionInterface
{
    /**
     * Reference a column by name.
     *
     * @param string $name Column name, optionally qualified (`table.column`,
     *                     `schema.table.column`).
     */
    public function __construct(
        /** The column name, possibly qualified as `table.column`. */
        public readonly string $name
    ) {}

    /** Render this reference with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderColumnReference($this);
    }

    /** Render this reference in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderColumnReference($this);
    }
}
