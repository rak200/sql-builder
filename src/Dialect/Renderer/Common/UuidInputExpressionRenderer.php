<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Param as ParameterExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Default pass-through renderer for {@see UuidInputExpression}.
 *
 * The default dialect is unopinionated about UUID encoding — the inner
 * expression is emitted verbatim. Vendor dialects override to apply
 * `::uuid` casts (PostgreSQL) or the `UNHEX(...)` conversion (MariaDB).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidInputExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a value bound for a UUID column. */
    public function render(UuidInputExpression $component): string
    {
        $sql = $this->renderInner($component->inner);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /**
     * Render the expression in the wrapper, and have the dialect check the UUID it gives: a literal
     * here, and a placeholder's value in the prepared statement, which can be given another. Any other
     * expression has its value on the server alone.
     */
    protected function renderInner(ExpressionInterface $inner): string
    {
        $sql = $this->dialect->renderExpression($inner);
        $binder = $this->dialect->binder;

        if ($inner instanceof ValueExpression) {
            $this->dialect->checkUuid($this->dialect->parameterValue($inner->value));
        } elseif ($inner instanceof ParameterExpression && $binder !== null) {
            $binder->expectUuid($inner->key);
        }

        return $sql;
    }
}
