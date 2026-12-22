<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as BaseColumnRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL column renderer.
 *
 * Remaps the logical {@see DataType::Uuid} to the physical `BINARY(16)`
 * storage type, which every MariaDB and MySQL has; MariaDB's native `UUID`
 * type arrived only in 10.7. The simulation stores UUIDs as 16-byte binary
 * values, converted with `UNHEX()` and `HEX()` at the value and projection
 * boundaries.
 *
 * A generated column renders without `NULL` or `NOT NULL`, which MariaDB rejects beside one on every
 * version from 10.4 to 13.1, before the clause or after it. It holds NULL wherever its expression
 * gives one, so `nullable(false)` on it is refused, as is a primary key on it, which MariaDB makes
 * no generated column.
 *
 * A comment is refused where MariaDB would not keep it as it is written. It keeps 1024 characters on
 * a column, rejecting a longer comment in strict mode and cutting it short outside it, and it keeps
 * a comment in utf8mb3, which has no character beyond U+FFFF: over a utf8mb4 connection it writes
 * `?` for one, such as an emoji, without a warning, on every version from 10.4 to 13.1.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnRenderer extends BaseColumnRenderer
{
    /**
     * Nothing for a generated column, refusing `NOT NULL` on it; the declared nullability for any other.
     *
     * @throws UnsupportedFeatureException for a generated column that is not nullable
     */
    protected function renderNullability(Column $component): string
    {
        if ($component->generatedAs === null) {
            return parent::renderNullability($component);
        }

        if (!$component->nullable) {
            throw new UnsupportedFeatureException("MariaDB has no NOT NULL on a generated column, which holds NULL wherever its expression gives one; drop nullable(false) from {$component->name}.");
        }

        return '';
    }

    /**
     * A generated column, refused as a primary key.
     *
     * @throws UnsupportedFeatureException for a generated column that is the primary key
     */
    protected function renderGenerated(Column $component, ExpressionInterface $expression): string
    {
        if ($component->primaryKey) {
            throw new UnsupportedFeatureException("MariaDB has no primary key on a generated column; index {$component->name} as UNIQUE instead.");
        }

        return parent::renderGenerated($component, $expression);
    }

    /**
     * The comment, refused past 1024 characters or with a character beyond U+FFFF.
     *
     * @throws UnsupportedFeatureException for a comment MariaDB would not keep as it is written
     */
    protected function renderComment(Column $component, string $comment): string
    {
        if (mb_strlen($comment) > 1024) {
            throw new UnsupportedFeatureException('MariaDB keeps a column comment of up to 1024 characters, and the comment of ' . $component->name . ' has ' . mb_strlen($comment) . '.');
        }

        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $comment) === 1) {
            throw new UnsupportedFeatureException("MariaDB keeps a comment in utf8mb3, which has no character beyond U+FFFF, such as an emoji; drop it from the comment of {$component->name}.");
        }

        return parent::renderComment($component, $comment);
    }

    /** The column's type, `BINARY(16)` for a UUID, whose size is checked all the same and then dropped. */
    protected function renderType(Column $component): string
    {
        $type = parent::renderType($component);

        return $component->type === DataType::Uuid ? 'BINARY(16)' : $type;
    }
}
