<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use Rak200\SqlBuilder\Ddl\Schema;

/**
 * A name as the builder reads one: parts with a dot between each two, such as `schema.table`,
 * `table.column` or `schema.table.column`.
 *
 * `\.` is a dot of the part itself, and `\\` a backslash. Before any other character a backslash
 * stands for itself. {@see escape()} writes a text as one part, whatever it holds.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Name
{
    /**
     * Escape a text so that it is one part of a name, whatever it holds: `user.rule` is `user\.rule`.
     *
     * It is for a name held in a variable, such as one read from a database's catalog. The dialect
     * quotes every name, escaped or not, so what this decides is which name is written.
     *
     * A backslash is escaped only where it would read as an escape. `App\User` stays as it is, as a
     * definition written by hand has it, and {@see Schema::diff()} finds one column in the two.
     *
     * @param string $text the name as the engine keeps it, such as a table's without its schema
     */
    public static function escape(string $text): string
    {
        return preg_replace('/\.|\\\(?=[.\\\]|\z)/', '\\\$0', $text) ?? '';
    }

    /** The text a part stands for, its escapes read: `user\.rule` is `user.rule`. */
    public static function unescape(string $part): string
    {
        return strtr($part, ['\\\\' => '\\', '\.' => '.']);
    }

    /**
     * The parts of a name, each as it is written, its escapes included, so that joined with dots, or
     * with what a dialect writes in their place, they are a name again. The pattern steps over each
     * escape, and splits at the dots left.
     *
     * @return list<string>
     */
    public static function parts(string $name): array
    {
        return preg_split('/\\\[.\\\](*SKIP)(*FAIL)|\./', $name) ?: [];
    }

    /** Whether the name has more than one part, as a table's with its schema has. */
    public static function isQualified(string $name): bool
    {
        return count(self::parts($name)) > 1;
    }

    /** What qualifies the name, every part but the last as it is written, or the empty string for none. */
    public static function qualifier(string $name): string
    {
        return implode('.', array_slice(self::parts($name), 0, -1));
    }

    /** The last part of the name, as it is written: a table's name without its schema. */
    public static function unqualified(string $name): string
    {
        return implode('', array_slice(self::parts($name), -1));
    }
}
