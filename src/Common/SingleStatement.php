<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * The {@see Statement::toStatements()} of a builder that renders one statement on every dialect: a
 * list of the one its `toSql()` gives. Every builder but a {@see Table} and a {@see Revoke} takes it,
 * and so can a {@see Statement} written outside this library.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
trait SingleStatement
{
    /** Render this as one statement, with a specific dialect. */
    abstract public function toSql(Dialect $dialect): string;

    /**
     * Render the statements that run this on a dialect: the one {@see toSql()} gives.
     *
     * @return list<string>
     */
    public function toStatements(Dialect $dialect): array
    {
        return [$this->toSql($dialect)];
    }
}
