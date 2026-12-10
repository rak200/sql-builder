<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\UuidOutput as UuidOutputExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidOutputExpressionRenderer as BaseUuidOutputExpressionRenderer;

/**
 * MariaDB / MySQL UUID output renderer.
 *
 * Decodes the 16 bytes a `BINARY(16)` column stores back to the text form, in lower case and
 * hyphenated: `HEX()` gives the 32 digits and `INSERT()` puts a hyphen after the 8th, 12th, 16th
 * and 20th. MariaDB has no `BIN_TO_UUID()`, which is MySQL's (MDEV-15854); the bytes are read in
 * the order {@see UuidInputExpressionRenderer} writes them.
 *
 * Projected, the decoded column keeps a name, as it does unwrapped on the other dialects: the
 * wrapper's alias, else the column's alias, else the last part of the column's name. A result
 * column is otherwise named after the text of its expression, which here is the decoding.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UuidOutputExpressionRenderer extends BaseUuidOutputExpressionRenderer
{
    /** The decoding, around the rendered inner expression. */
    private const DECODED = "LOWER(INSERT(INSERT(INSERT(INSERT(HEX(%s), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-'))";

    /** Decode the stored bytes to a text UUID, under the column's own name when it is projected. */
    public function render(UuidOutputExpression $component): string
    {
        $sql = sprintf(self::DECODED, $this->dialect->renderExpression($component->inner));
        $name = $this->dialect->isProjection($component) ? $component->alias ?? $this->columnName($component->inner) : null;

        return $name === null ? $sql : $sql . ' AS ' . $this->dialect->quoteIdentifier($name);
    }

    /** The name a column goes by: its alias, else the last part of its name; null for any other expression. */
    private function columnName(ExpressionInterface $inner): ?string
    {
        if ($inner instanceof ColumnExpression && $inner->alias !== null) {
            return $inner->alias;
        }

        if (!$inner instanceof ColumnExpression && !$inner instanceof ColumnReference) {
            return null;
        }

        $dot = strrpos($inner->name, '.');

        return $dot === false ? $inner->name : substr($inner->name, $dot + 1);
    }
}
