<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Random as RandomExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see RandomExpression} as `RANDOM()`, which PostgreSQL takes.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RandomExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the random number, and the alias where the expression is projected. */
    public function render(RandomExpression $component): string
    {
        $sql = $this->renderRandom();

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `RANDOM()`. */
    protected function renderRandom(): string
    {
        return 'RANDOM()';
    }
}
