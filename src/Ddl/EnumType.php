<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL enumerated type builder.
 *
 * Builds `CREATE TYPE … AS ENUM`, `ALTER TYPE` and `DROP TYPE`: a list of values with a name of its own,
 * which PostgreSQL keeps apart from any table. A column is of the type by that name, from
 * {@see Column::enumType()}, and sorts by the order of the list.
 *
 * ```php
 * echo EnumType::create('order_status')->values(['new', 'paid']);
 * // CREATE TYPE `order_status` AS ENUM ('new', 'paid')
 * ```
 *
 * MariaDB keeps the values in each column, from {@see Column::values()}, and SQLite has no such type, so
 * their dialects refuse every statement of this builder.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 *
 * @phpstan-type EnumTypeChange (
 *     array{type: 'ADD VALUE', value: string, before: null|string, after: null|string, ifNotExists: bool}
 *     | array{type: 'RENAME VALUE', old: string, new: string}
 *     | array{type: 'RENAME TO', name: string}
 * )
 */
class EnumType implements Reversible
{
    use SingleStatement;

    /** Builds `CREATE TYPE`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `ALTER TYPE`. */
    public const string MODE_ALTER = 'ALTER';

    /** Builds `DROP TYPE`. */
    public const string MODE_DROP = 'DROP';

    /** Which statement this builds: one of the `MODE_*` constants. */
    public private(set) string $mode = self::MODE_CREATE;

    /**
     * The values a `CREATE TYPE` gives the type, in the order it sorts them by.
     *
     * @var list<string>
     */
    public private(set) array $values = [];

    /**
     * The change an `ALTER TYPE` makes, or null until a method says.
     *
     * @var null|EnumTypeChange
     */
    public private(set) ?array $change = null;

    /** Whether `DROP TYPE` carries `IF EXISTS`. */
    public private(set) bool $ifExists = false;

    /** Whether `DROP TYPE` carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /** Whether `DROP TYPE` carries `RESTRICT`, which is what PostgreSQL does without either. */
    public private(set) bool $restrict = false;

    /**
     * Name the type a statement acts on.
     *
     * @param string $name the type's name, as `schema.type` where it has a schema
     */
    public function __construct(
        /** The type's name. */
        public private(set) string $name
    ) {}

    /** Start a `CREATE TYPE` statement, which {@see values()} gives its values. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /** Start an `ALTER TYPE` statement, which makes one change: {@see addValue()}, {@see renameValue()} or {@see renameTo()}. */
    public static function alter(string $name): static
    {
        $type = new static($name);
        $type->mode = self::MODE_ALTER;

        return $type;
    }

    /** Start a `DROP TYPE` statement, which PostgreSQL refuses while a column is of the type, but for {@see cascade()}. */
    public static function drop(string $name): static
    {
        $type = new static($name);
        $type->mode = self::MODE_DROP;

        return $type;
    }

    /**
     * Set the values of a type to create, in the order it sorts them by.
     *
     * Rendering refuses none, and one given twice. PostgreSQL takes a type with no values, which no row
     * could then use.
     *
     * @param list<string> $values
     *
     * @throws InvalidArgumentException outside CREATE mode
     */
    public function values(array $values): static
    {
        $this->ensureMode(self::MODE_CREATE, __FUNCTION__);
        $this->values = $values;

        return $this;
    }

    /**
     * Add a value to the type (ALTER mode): last, or beside one it has, as a column of the type sorts by
     * that order.
     *
     * PostgreSQL lets no statement use the value until the transaction that adds it has committed. It takes
     * none back from a type, so {@see reverse()} refuses this.
     *
     * @param string  $value       the value to add
     * @param ?string $before      the value it goes before, or null
     * @param ?string $after       the value it goes after, or null
     * @param bool    $ifNotExists whether a type that has the value is left as it is, rather than an error
     *
     * @throws InvalidArgumentException outside ALTER mode, after another change, or given both `$before` and `$after`
     */
    public function addValue(string $value, ?string $before = null, ?string $after = null, bool $ifNotExists = false): static
    {
        if ($before !== null && $after !== null) {
            throw new InvalidArgumentException("addValue() puts {$value} before a value or after one, and is given both.");
        }

        return $this->change(['type' => 'ADD VALUE', 'value' => $value, 'before' => $before, 'after' => $after, 'ifNotExists' => $ifNotExists], __FUNCTION__);
    }

    /**
     * Rename one of the type's values (ALTER mode), which every row that holds it then has under the new name.
     *
     * @throws InvalidArgumentException outside ALTER mode, or after another change
     */
    public function renameValue(string $oldValue, string $newValue): static
    {
        return $this->change(['type' => 'RENAME VALUE', 'old' => $oldValue, 'new' => $newValue], __FUNCTION__);
    }

    /**
     * Rename the type (ALTER mode), inside its own schema. The columns of the type follow it.
     *
     * @param string $newName the new name, with no schema; a dot that is part of it is written `\.` ({@see Name})
     *
     * @throws InvalidArgumentException outside ALTER mode, after another change, or for a name with a schema
     */
    public function renameTo(string $newName): static
    {
        if (Name::isQualified($newName)) {
            throw new InvalidArgumentException("A type is renamed inside its own schema; name {$newName} without the schema, or write \\. for a dot that is part of the name.");
        }

        return $this->change(['type' => 'RENAME TO', 'name' => $newName], __FUNCTION__);
    }

    /**
     * `IF EXISTS` guard for `DROP TYPE`.
     *
     * @throws InvalidArgumentException outside DROP mode
     */
    public function ifExists(bool $ifExists = true): static
    {
        $this->ensureMode(self::MODE_DROP, __FUNCTION__);
        $this->ifExists = $ifExists;

        return $this;
    }

    /**
     * `CASCADE` on `DROP TYPE`, which drops every column of the type with it, and what each one holds.
     * Clears any prior `RESTRICT`.
     *
     * @throws InvalidArgumentException outside DROP mode
     */
    public function cascade(): static
    {
        $this->ensureMode(self::MODE_DROP, __FUNCTION__);
        $this->cascade = true;
        $this->restrict = false;

        return $this;
    }

    /**
     * `RESTRICT` on `DROP TYPE`, which refuses to drop a type that a column is of. Clears any prior
     * `CASCADE`.
     *
     * @throws InvalidArgumentException outside DROP mode
     */
    public function restrict(): static
    {
        $this->ensureMode(self::MODE_DROP, __FUNCTION__);
        $this->restrict = true;
        $this->cascade = false;

        return $this;
    }

    /** Render this type with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderEnumType($this);
    }

    /**
     * The statement that undoes this one, as a new type; this one is left as it was.
     *
     * CREATE TYPE reverses to DROP TYPE, and a rename, of a value or of the type, to the rename back.
     *
     * @throws IrreversibleException for a value added, which no statement takes back, and for DROP TYPE,
     *                               which does not hold the type's values
     */
    public function reverse(): static
    {
        return match (true) {
            $this->mode === self::MODE_CREATE => static::drop($this->name),
            $this->mode === self::MODE_DROP => throw new IrreversibleException("DROP TYPE holds no values of {$this->name}, so it cannot be reversed."),
            $this->change === null => static::alter($this->name),
            $this->change['type'] === 'ADD VALUE' => throw new IrreversibleException("No statement takes a value back from a type, so adding {$this->change['value']} to {$this->name} cannot be reversed."),
            $this->change['type'] === 'RENAME VALUE' => static::alter($this->name)->renameValue($this->change['new'], $this->change['old']),
            default => static::alter((Name::isQualified($this->name) ? Name::qualifier($this->name) . '.' : '') . $this->change['name'])->renameTo(Name::unqualified($this->name)),
        };
    }

    /**
     * Take the one change of an ALTER TYPE, which PostgreSQL makes one at a time.
     *
     * @param EnumTypeChange $change
     *
     * @throws InvalidArgumentException outside ALTER mode, or after another change
     */
    private function change(array $change, string $method): static
    {
        $this->ensureMode(self::MODE_ALTER, $method);
        if ($this->change !== null) {
            throw new InvalidArgumentException("ALTER TYPE makes one change; build another for the next one of {$this->name}.");
        }

        $this->change = $change;

        return $this;
    }

    /** Refuse a method of another of the three statements, which would change nothing in this one. */
    private function ensureMode(string $mode, string $method): void
    {
        if ($this->mode !== $mode) {
            throw new InvalidArgumentException("{$method}() is only available in {$mode} mode. Use EnumType::" . strtolower($mode) . '().');
        }
    }

    /** Render this type in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderEnumType($this);
    }
}
