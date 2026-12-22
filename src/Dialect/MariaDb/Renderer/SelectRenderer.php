<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Enum\Lock\Strength;
use Rak200\SqlBuilder\Common\Enum\Lock\WaitPolicy;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer as BaseSelectRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * MariaDB SELECT renderer.
 *
 * Renders a GROUP BY that is one `ROLLUP` over plain expressions in MariaDB's own form,
 * `GROUP BY a, b WITH ROLLUP`, which groups by the same prefixes. Any other grouping extension
 * reaches {@see GroupingExpressionRenderer}, which refuses it: `WITH ROLLUP` covers the whole
 * clause, so it cannot say `GROUP BY x, ROLLUP (a)`, nor roll a composite `(a, b)` up as one.
 *
 * MariaDB refuses `ORDER BY` beside `WITH ROLLUP`, with *Incorrect usage of CUBE/ROLLUP and
 * ORDER BY* on 11.8 and 13.1, so that pair is refused here, where the reason can be named.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SelectRenderer extends BaseSelectRenderer
{
    /** The modifier after `SELECT`, refusing `DISTINCT ON`, which MariaDB has no form of. */
    protected function renderDistinct(Select $component): string
    {
        if (!$component->distinctOn->isEmpty()) {
            throw new UnsupportedFeatureException('MariaDB does not support DISTINCT ON; number the rows of each group with ROW_NUMBER() OVER (PARTITION BY the DISTINCT ON expressions ORDER BY the rest of the ORDER BY) in a derived table, and keep the rows numbered 1.');
        }

        return parent::renderDistinct($component);
    }

    /**
     * Render the locking clause, refusing one that names its tables, which MariaDB has no form of,
     * and `SKIP LOCKED` before 10.6.
     */
    protected function renderLock(Select $component): string
    {
        $lock = $component->lock;

        if ($lock !== null && $lock->tables !== []) {
            throw new UnsupportedFeatureException('MariaDB does not support a lock that names its tables (FOR UPDATE OF); it locks the rows of every table the query reads.');
        }

        if ($lock?->wait === WaitPolicy::SkipLocked && !$this->dialect->supports(Feature::LockSkipLocked)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::LockSkipLocked, 'MariaDB', 'SKIP LOCKED');
        }

        return parent::renderLock($component);
    }

    /** `LOCK IN SHARE MODE` for a share lock, the one form of it MariaDB parses, and `FOR UPDATE`. */
    protected function renderLockStrength(Strength $strength): string
    {
        return $strength === Strength::Share ? 'LOCK IN SHARE MODE' : parent::renderLockStrength($strength);
    }

    protected function renderGroupBy(Select $component): string
    {
        $items = $this->soleRollupItems($component);
        if ($items === null) {
            return parent::renderGroupBy($component);
        }

        if (!$component->orderBy->isEmpty()) {
            throw new UnsupportedFeatureException(
                'MariaDB refuses ORDER BY on a statement grouped WITH ROLLUP; order the rows in an outer query.'
            );
        }

        $rendered = array_map(
            fn (ExpressionInterface $item): string => $this->dialect->renderExpression($item),
            $items
        );

        return ' GROUP BY ' . implode(', ', $rendered) . ' WITH ROLLUP';
    }

    /**
     * The items of the ROLLUP that is the whole GROUP BY, or null when the clause is anything else.
     *
     * @return null|list<ExpressionInterface>
     */
    private function soleRollupItems(Select $component): ?array
    {
        if ($component->groupBy->count() !== 1) {
            return null;
        }

        $only = $component->groupBy->get(0);
        if (!$only instanceof Grouping || $only->mode !== GroupingMode::Rollup) {
            return null;
        }

        $items = [];
        foreach ($only->items as $item) {
            if (is_array($item)) {
                return null;
            }
            $items[] = $item;
        }

        return $items === [] ? null : $items;
    }
}
