<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use InvalidArgumentException;
use LogicException;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * A whole SQL statement, the type for code that receives a builder it did not build, such as what
 * runs a migration or logs a query, and renders it for the engine at hand.
 *
 * Every builder of a statement is one, and no fragment is: an {@see Expr}, a {@see Join} or a
 * {@see Column} definition renders with `toSql()` too, but is not SQL a server runs by itself. A DML
 * builder is a {@see PreparableStatement} as well, and a DDL builder is {@see Reversible}.
 *
 * Cast to a string, as any {@see ExpressionInterface} is, a statement renders in the default dialect,
 * which is no engine's own.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface Statement extends ExpressionInterface
{
    /**
     * Render this as one statement, with a specific dialect.
     *
     * @throws UnsupportedFeatureException where the dialect's engine lacks what this asks for, or takes
     *                                     it only as several statements, which {@see toStatements()} gives
     * @throws InvalidArgumentException    where the builder lacks what the statement needs, such as its
     *                                     table, or holds a value the dialect cannot write
     * @throws LogicException              where this holds an {@see Expr::param()}, which only
     *                                     {@see PreparableStatement::prepare()} renders
     */
    public function toSql(Dialect $dialect): string;

    /**
     * Render the statements that run this on a dialect, in the order they run, each to be sent to the
     * server on its own.
     *
     * They are one, the one {@see toSql()} renders, for every builder but a {@see Table} and a
     * {@see Revoke}, which an engine may take only as several.
     *
     * @return list<string>
     *
     * @throws UnsupportedFeatureException where the dialect's engine lacks what this asks for
     * @throws InvalidArgumentException    where the builder lacks what the statement needs, such as its
     *                                     table, or holds a value the dialect cannot write
     * @throws LogicException              where this holds an {@see Expr::param()}, which only
     *                                     {@see PreparableStatement::prepare()} renders
     */
    public function toStatements(Dialect $dialect): array;
}
