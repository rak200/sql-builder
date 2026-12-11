<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ForeignKeyRenderer as BaseForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL foreign key renderer.
 *
 * Refuses `SET DEFAULT` as an action. MariaDB 11.8 and 13.1 take it with no error and no warning and
 * record `RESTRICT` in its place, so the table is created and the first delete or update the action
 * was for is what fails.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ForeignKeyRenderer extends BaseForeignKeyRenderer
{
    /** Render a FOREIGN KEY constraint, refusing SET DEFAULT. */
    public function render(ForeignKey $component): string
    {
        if ($component->onDelete === ForeignKeyAction::SET_DEFAULT || $component->onUpdate === ForeignKeyAction::SET_DEFAULT) {
            throw new UnsupportedFeatureException('MariaDB does not support SET DEFAULT on a foreign key; it would run it as RESTRICT.');
        }

        return parent::render($component);
    }
}
