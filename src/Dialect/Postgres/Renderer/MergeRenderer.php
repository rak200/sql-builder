<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer as BaseMergeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Merge;

/**
 * PostgreSQL MERGE renderer.
 *
 * Reads from the dialect's version what PostgreSQL added later: `MERGE` itself, from 15, and
 * `RETURNING` on it, from 17. Each is refused for an earlier version or none; before 15,
 * `Insert::onConflict()` is the upsert PostgreSQL has.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class MergeRenderer extends BaseMergeRenderer
{
    /** Render a MERGE, for a version of PostgreSQL that has the statement. */
    public function render(Merge $component): string
    {
        if (!$this->dialect->supports(Feature::Merge)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::Merge, 'PostgreSQL', 'MERGE');
        }

        return parent::render($component);
    }

    protected function renderReturning(Merge $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::MergeReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::MergeReturning, 'PostgreSQL', 'RETURNING on MERGE');
        }

        return parent::renderReturning($component);
    }
}
