<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as BaseColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite column renderer.
 *
 * - **`autoIncrement()`** renders `AUTOINCREMENT`, after the `PRIMARY KEY` it qualifies. SQLite takes
 *   it on an integer column that is the whole primary key and nowhere else, so it is refused on any
 *   other, and beside a DEFAULT, which SQLite would parse and never use.
 * - **A DEFAULT** that is not a literal goes inside the parentheses SQLite requires around one.
 * - **A generated column** is refused as a primary key, which SQLite makes no generated column.
 * - **`ON UPDATE CURRENT_TIMESTAMP`** is refused, which SQLite does with a trigger.
 * - **A comment** is refused, as SQLite keeps none.
 *
 * The types come from {@see SqliteDialect::columnType()}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnRenderer extends BaseColumnRenderer
{
    /** Render a column definition, with AUTOINCREMENT last. */
    public function render(Column $component): string
    {
        return parent::render($component) . ($component->autoIncrement ? ' AUTOINCREMENT' : '');
    }

    /**
     * A generated column, refused as a primary key.
     *
     * @throws UnsupportedFeatureException for a generated column that is the primary key
     */
    protected function renderGenerated(Column $component, ExpressionInterface $expression): string
    {
        if ($component->primaryKey) {
            throw new UnsupportedFeatureException("SQLite has no primary key on a generated column; index {$component->name} as UNIQUE instead.");
        }

        return parent::renderGenerated($component, $expression);
    }

    /**
     * Refuses the comment, which SQLite keeps nowhere.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderComment(Column $component, string $comment): never
    {
        throw new UnsupportedFeatureException("SQLite keeps no comment on a column; drop the comment of {$component->name}.");
    }

    /**
     * Refuses `ON UPDATE CURRENT_TIMESTAMP`, which SQLite has no form of.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderOnUpdate(Column $component): never
    {
        throw new UnsupportedFeatureException("SQLite has no ON UPDATE CURRENT_TIMESTAMP; drop onUpdateCurrentTimestamp() from {$component->name}, and set it in the UPDATE or in a trigger.");
    }

    /** A literal as it is, any other expression in parentheses. */
    protected function renderDefault(ExpressionInterface $default): string
    {
        $sql = parent::renderDefault($default);

        return $default instanceof ValueExpression ? $sql : '(' . $sql . ')';
    }

    /**
     * Nothing where MySQL's `AUTO_INCREMENT` goes, as SQLite's goes after `PRIMARY KEY`.
     *
     * @throws UnsupportedFeatureException where SQLite takes no AUTOINCREMENT, or would ignore a DEFAULT beside it
     */
    protected function renderAutoIncrement(Column $component): string
    {
        if (!$component->primaryKey || $this->dialect->columnType($component) !== 'INTEGER') {
            throw new UnsupportedFeatureException("SQLite auto-increments only an integer column that is the whole primary key, which {$component->name} is not.");
        }

        if ($component->default !== null) {
            throw new UnsupportedFeatureException("SQLite ignores the DEFAULT of an auto-increment column; drop autoIncrement() or the default of {$component->name}.");
        }

        return '';
    }
}
