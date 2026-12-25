<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\Renderer\Common\WindowRenderer as BaseWindowRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB window renderer.
 *
 * Refuses a `GROUPS` frame, from {@see Window::groups()}: MariaDB has no such frame, and reads the
 * keyword as a syntax error, from 10.4 to 13.1. A frame given whole to {@see Window::frame()} is
 * written as it is.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class WindowRenderer extends BaseWindowRenderer
{
    /** Render a window specification, refusing a `GROUPS` frame and naming the form MariaDB runs. */
    public function render(Window $component): string
    {
        if ($component->groups) {
            throw new UnsupportedFeatureException(
                'MariaDB does not support GROUPS frames; number the groups with DENSE_RANK() over the same '
                . 'PARTITION BY and ORDER BY in a derived table, and use range() over that number.'
            );
        }

        return parent::render($component);
    }
}
