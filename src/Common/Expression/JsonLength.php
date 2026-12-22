<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * The number of elements of a JSON array: {@see Expr::jsonLength()}.
 *
 * Anything that is not an array gives NULL, on every engine. Left to themselves the engines disagree
 * there: MariaDB counts an object's members and gives 1 for a scalar, SQLite gives 0, and PostgreSQL
 * raises an error, which would end a query over a column that holds both. So each dialect tests the
 * type first.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class JsonLength extends Expr
{
    /** Count the elements of the array at a document's path. */
    public function __construct(
        /** The document, and the path of the array. */
        public readonly Json $json
    ) {}
}
