<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Insert;

/**
 * A column of the row an upsert tried to insert, rendered the way the dialect spells it.
 *
 * The default dialect, PostgreSQL and SQLite write `EXCLUDED.column`, the row the conflict kept
 * out; MariaDB writes `VALUES(column)`, as its `ON DUPLICATE KEY UPDATE` reads that row. Only the
 * update of an upsert reads it: {@see Insert::doUpdate()}, {@see Insert::onConflictWhere()} and
 * {@see Insert::onDuplicateKeyUpdate()}.
 *
 * Use {@see Expr::excluded()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Excluded extends Expr
{
    /**
     * Reference a column of the row an upsert tried to insert.
     *
     * @param string $column the column's name, quoted whole as one identifier
     */
    public function __construct(
        /** The column's name, quoted whole as one identifier. */
        public readonly string $column
    ) {}
}
