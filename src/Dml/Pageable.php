<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;

/**
 * A page of a statement's rows, and the statements that count them and test whether there are
 * any, all from one definition. {@see Select} and {@see Set} take it.
 *
 * The count and the test read a copy of the statement without its `ORDER BY`, `LIMIT` and
 * `OFFSET`, which divide the result into pages, so they see the rows every page together holds. A
 * query's lock is left out of the copy too, as neither result is a row to update. Each is a
 * statement of its own, made when it is asked for, and later changes to the statement
 * leave it alone.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
trait Pageable
{
    /**
     * Set the `LIMIT` and `OFFSET` of one page: page 1 holds the first `$perPage` rows, page 2 the
     * next `$perPage`, and so on.
     *
     * @param int $page    the page, counted from 1
     * @param int $perPage the most rows a page holds, from 1
     *
     * @throws InvalidArgumentException when the page or its size is below 1, or when the page would
     *                                  start past the largest offset an integer holds
     */
    public function page(int $page, int $perPage): static
    {
        if ($page < 1) {
            throw new InvalidArgumentException('The page must be 1 or greater.');
        }

        if ($perPage < 1) {
            throw new InvalidArgumentException('The page size must be 1 or greater.');
        }

        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('The page would start past the largest offset an integer holds.');
        }

        return $this->limit($perPage)->offset(($page - 1) * $perPage);
    }

    /**
     * A statement that counts this one's rows: `SELECT COUNT(*) AS COUNT FROM (...) AS counted`.
     *
     * The count reads the statement as a derived table, which keeps it right whatever the
     * statement does: a `GROUP BY` counts its groups, a `DISTINCT` its distinct rows, and a set
     * operation the rows of its result.
     */
    public function toCount(): Select
    {
        return Select::create()->select(Expr::count())->from($this->unpaged(), 'counted');
    }

    /**
     * A statement that tests whether this one returns any row: `SELECT EXISTS (...) AS EXISTS`.
     *
     * PostgreSQL returns a boolean, and MariaDB and SQLite return `1` or `0`, which PHP's `(bool)`
     * reads alike.
     */
    public function toExists(): Select
    {
        return Select::create()->select(Expr::exists($this->unpaged())->as('EXISTS'));
    }

    /** Set the `LIMIT`. */
    abstract public function limit(int $limit): static;

    /** Set the `OFFSET`. */
    abstract public function offset(int $offset): static;

    /** A copy of the statement without its `ORDER BY`, `LIMIT`, `OFFSET` and lock. */
    abstract private function unpaged(): Select|Set;
}
