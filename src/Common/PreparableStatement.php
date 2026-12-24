<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * A {@see Statement} that also renders with its values apart from its SQL, to be bound: a
 * {@see Select}, a {@see Set}, an {@see Insert}, an {@see Update}, a {@see Delete} or a {@see Merge}.
 *
 * Run what {@see prepare()} gives. {@see Statement::toSql()} and {@see Statement::toStatements()}
 * write each value into the SQL, which is for reading.
 *
 * A DDL builder is not one. PostgreSQL and SQLite bind no value in a definition, and MariaDB only in
 * parts of one, such as a column's default, so a DDL builder always writes its values inline.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface PreparableStatement extends Statement
{
    /**
     * Render this statement in bind mode for the given dialect: its SQL with a `?` in place of each
     * value, and the values in order.
     *
     * @throws UnsupportedFeatureException where the dialect's engine lacks what this asks for
     * @throws InvalidArgumentException    where the builder lacks what the statement needs, such as its
     *                                     table, or holds a value no placeholder can carry
     */
    public function prepare(Dialect $dialect): PreparedStatement;
}
