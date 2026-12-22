<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as BaseSetRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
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
 * `EXCEPT ALL` and `INTERSECT ALL` arrived in 10.5, and 10.4 rejects both as a syntax error.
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

    /** The operator, refusing `EXCEPT ALL` and `INTERSECT ALL` before 10.5. */
    protected function renderOperator(string $type): string
    {
        $feature = match ($type) {
            Set::EXCEPT_ALL => Feature::ExceptAll,
            Set::INTERSECT_ALL => Feature::IntersectAll,
            default => null,
        };

        if ($feature !== null && !$this->dialect->supports($feature)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, $feature, 'MariaDB', $type);
        }

        return parent::renderOperator($type);
    }
}
