<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL Table renderer.
 *
 * Inherits CREATE / ALTER / DROP unchanged and overrides TRUNCATE to reject
 * PostgreSQL-only modifiers: `RESTART IDENTITY` / `CONTINUE IDENTITY` and
 * `CASCADE` / `RESTRICT` are not part of the MariaDB `TRUNCATE TABLE`
 * syntax.
 *
 * A table's comment is refused where MariaDB would not keep it as it is written, as a column's is
 * (see {@see ColumnRenderer}): past 2048 characters, the most MariaDB keeps on a table, and with a
 * character beyond U+FFFF, which the utf8mb3 it keeps a comment in has none of.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class TableRenderer extends BaseTableRenderer
{
    /**
     * The table's comment, refused past 2048 characters or with a character beyond U+FFFF.
     *
     * @throws UnsupportedFeatureException for a comment MariaDB would not keep as it is written
     */
    protected function renderComment(Table $table, string $comment): string
    {
        if (mb_strlen($comment) > 2048) {
            throw new UnsupportedFeatureException('MariaDB keeps a table comment of up to 2048 characters, and the comment of ' . $table->name . ' has ' . mb_strlen($comment) . '.');
        }

        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $comment) === 1) {
            throw new UnsupportedFeatureException("MariaDB keeps a comment in utf8mb3, which has no character beyond U+FFFF, such as an emoji; drop it from the comment of {$table->name}.");
        }

        return parent::renderComment($table, $comment);
    }

    protected function renderTruncate(Table $component): string
    {
        if ($component->restartIdentity || $component->continueIdentity) {
            throw new UnsupportedFeatureException(
                'MariaDB TRUNCATE TABLE does not support RESTART IDENTITY / CONTINUE IDENTITY; '
                . 'AUTO_INCREMENT is always reset by TRUNCATE.'
            );
        }

        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException(
                'MariaDB TRUNCATE TABLE does not support CASCADE / RESTRICT.'
            );
        }

        return sprintf(
            'TRUNCATE TABLE %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name))
        );
    }
}
