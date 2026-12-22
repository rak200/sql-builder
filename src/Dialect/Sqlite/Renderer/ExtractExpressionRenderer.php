<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expression\Extract as ExtractExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer as BaseExtractExpressionRenderer;

/**
 * Renders an {@see ExtractExpression} as `CAST(STRFTIME('%Y', x) AS INTEGER)`: SQLite has no
 * `EXTRACT`, and `STRFTIME()` gives the part as text, with its leading zero.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExtractExpressionRenderer extends BaseExtractExpressionRenderer
{
    /** `CAST(STRFTIME(format, x) AS INTEGER)`. */
    protected function renderExtract(ExtractExpression $component): string
    {
        $format = match ($component->part) {
            DatePart::Year => '%Y',
            DatePart::Month => '%m',
            DatePart::Day => '%d',
            DatePart::Hour => '%H',
            DatePart::Minute => '%M',
            DatePart::Second => '%S',
        };

        return 'CAST(STRFTIME(' . $this->dialect->quoteValue($format) . ', ' . $this->dialect->renderExpression($component->expression) . ') AS INTEGER)';
    }
}
