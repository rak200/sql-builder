<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Reference\Identifier as SimpleIdentifier;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see SimpleIdentifier} (unqualified column name, used in USING).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SimpleIdentifierRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render an unqualified identifier, the only kind a USING list takes. */
    public function render(SimpleIdentifier $component): string
    {
        return $this->dialect->quoteIdentifier($component->name);
    }
}
