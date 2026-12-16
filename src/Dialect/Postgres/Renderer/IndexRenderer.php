<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL index renderer.
 *
 * PostgreSQL keeps an index in its table's schema. CREATE INDEX takes the index's name without a
 * schema, and rejects one as a syntax error. DROP INDEX names no table, and finds an index by a
 * qualified name or along the search path, where an index of the same name in another schema can be
 * found first. So the schema goes on the table on CREATE and on the index on DROP, whichever of the
 * two it was given on.
 *
 * An index named with another schema than its table's is refused: PostgreSQL cannot create it there,
 * and would drop the index of that name in the other schema.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /** Render CREATE INDEX, with the schema on the table. */
    protected function renderCreate(Index $component): string
    {
        $schema = $this->schema($component);

        if ($schema === null) {
            return parent::renderCreate($component);
        }

        return parent::renderCreate((clone $component)
            ->name(self::unqualified($component->name))
            ->table($schema . '.' . self::unqualified($component->table)));
    }

    /** Render DROP INDEX, with the schema on the index. */
    protected function renderDrop(Index $component): string
    {
        $schema = $this->schema($component);

        if ($schema === null) {
            return parent::renderDrop($component);
        }

        return parent::renderDrop((clone $component)->name($schema . '.' . self::unqualified($component->name)));
    }

    /** The schema the index is in, given on its table or on its own name, or null where neither gives one. */
    private function schema(Index $index): ?string
    {
        $schema = self::qualifier($index->table);
        $named = self::qualifier($index->name);

        if ($named === null) {
            return $schema;
        }

        if ($schema !== null && $schema !== $named) {
            throw new UnsupportedFeatureException(
                "PostgreSQL keeps an index in its table's schema, so {$index->name} cannot index {$index->table}."
            );
        }

        return $named;
    }

    /** What comes before a qualified name's last dot, or null where there is no dot. */
    private static function qualifier(string $name): ?string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? null : substr($name, 0, $dot);
    }

    /** What comes after a qualified name's last dot, or the whole name where there is no dot. */
    private static function unqualified(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, $dot + 1);
    }
}
