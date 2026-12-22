<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expression\Extract as ExtractExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer as BaseExtractExpressionRenderer;

/**
 * Renders an {@see ExtractExpression} as `EXTRACT(part FROM x)`, and the second as
 * `FLOOR(EXTRACT(SECOND FROM x))`: PostgreSQL gives the second with its fraction, 45.678, where the
 * other engines give the whole second.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExtractExpressionRenderer extends BaseExtractExpressionRenderer
{
    /** `EXTRACT(part FROM x)`, rounded down to the whole second for the second. */
    protected function renderExtract(ExtractExpression $component): string
    {
        $sql = parent::renderExtract($component);

        return $component->part === DatePart::Second ? 'FLOOR(' . $sql . ')' : $sql;
    }
}
