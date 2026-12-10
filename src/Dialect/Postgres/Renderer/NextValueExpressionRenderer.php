<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer as BaseNextValueExpressionRenderer;

/**
 * PostgreSQL next-value renderer.
 *
 * Writes `nextval('"name"')`: PostgreSQL has no `NEXT VALUE FOR`, which 17 rejects as a syntax
 * error, and `nextval()` takes the sequence as a string, which it parses as a possibly quoted and
 * schema-qualified name. So the name is quoted as an identifier, then as a value.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class NextValueExpressionRenderer extends BaseNextValueExpressionRenderer
{
    /** `nextval()` around the quoted name, as a string. */
    protected function renderCall(string $sequence): string
    {
        return 'nextval(' . $this->dialect->quoteValue($sequence) . ')';
    }
}
