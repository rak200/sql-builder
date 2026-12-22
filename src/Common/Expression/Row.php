<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A row value, `(a, b)`: a list of expressions that compares with another row of the same length
 * item by item, in order, as keyset pagination does with `(created_at, id) > (?, ?)`.
 *
 * PostgreSQL, MariaDB and SQLite compare two rows with `=`, `<>`, `<`, `<=`, `>` and `>=`, and
 * test one against a list of rows with `IN`. {@see Expr::row()} builds one.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Row extends Expr
{
    /**
     * The items, in order.
     *
     * @var list<ExpressionInterface>
     */
    public readonly array $items;

    /**
     * Make a row of one or more expressions.
     *
     * @throws InvalidArgumentException when no item is given, as `()` is no row
     */
    public function __construct(ExpressionInterface ...$items)
    {
        if ($items === []) {
            throw new InvalidArgumentException('A row takes at least one item.');
        }

        $this->items = array_values($items);
    }
}
