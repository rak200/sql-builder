<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see ColumnReference} (qualified or unqualified, no alias).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnReferenceRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a column reference. */
    public function render(ColumnReference $component): string
    {
        return $this->dialect->quoteIdentifier($this->dialect->resolveColumnReference($component->name));
    }
}
