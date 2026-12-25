<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as BaseSetRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * MariaDB / MySQL set operation renderer.
 *
 * MariaDB parses no WITH inside a parenthesized set operand, wherever the operand stands in the set.
 * An operand with a WITH of its own is read from a derived table instead, which MariaDB parses and
 * requires to be named: `(SELECT * FROM (WITH … SELECT …) AS operand)`. A derived table needs distinct
 * column names, so such an operand cannot select two columns of one name.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SetRenderer extends BaseSetRenderer
{
    /** One operand in parentheses, read from a named derived table when it has a WITH of its own. */
    protected function renderOperand(Select $query): string
    {
        if ($query->ctes->isEmpty()) {
            return parent::renderOperand($query);
        }

        return '(SELECT * FROM (' . $this->dialect->renderSelect($query) . ') AS ' . $this->dialect->quoteSingleIdentifier('operand') . ')';
    }
}
