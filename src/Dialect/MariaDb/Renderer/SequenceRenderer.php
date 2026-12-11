<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer as BaseSequenceRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB sequence renderer.
 *
 * Writes `noCache()` and `noCycle()` as `NOCACHE` and `NOCYCLE`: MariaDB 11.8 and 13.1 take
 * `NO MINVALUE` and `NO MAXVALUE` in two words, and reject `NO CACHE` and `NO CYCLE`. Refuses
 * `CASCADE` and `RESTRICT` on DROP SEQUENCE, which they reject as syntax errors too.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SequenceRenderer extends BaseSequenceRenderer
{
    /** Render DROP SEQUENCE, refusing CASCADE and RESTRICT. */
    protected function renderDrop(Sequence $component): string
    {
        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException('MariaDB DROP SEQUENCE does not support CASCADE / RESTRICT.');
        }

        return parent::renderDrop($component);
    }

    /** `NOCACHE`, in one word. */
    protected function renderNoCache(): string
    {
        return 'NOCACHE';
    }

    /** `NOCYCLE`, in one word. */
    protected function renderNoCycle(): string
    {
        return 'NOCYCLE';
    }
}
