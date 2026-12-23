<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Index builder.
 *
 * Builds `CREATE INDEX` and `DROP INDEX` statements. The MariaDB dialect
 * needs the parent table to emit `DROP INDEX name ON table`, so `table` is
 * preserved on DROP-mode indexes too.
 *
 * An index lives in its table's schema, so its name is one identifier: a dot in it is part of the
 * name, never the end of a schema. The schema goes on {@see table()}, and each dialect writes it where
 * its engine takes it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Index implements ExpressionInterface
{
    /** Builds `CREATE INDEX`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `DROP INDEX`. */
    public const string MODE_DROP = 'DROP';

    /** Which statement this builds: one of the `MODE_*` constants. */
    public private(set) string $mode = self::MODE_CREATE;

    /** Whether `DROP INDEX` carries `IF EXISTS`. */
    public private(set) bool $ifExists = false;

    /** Whether `CREATE INDEX` carries `IF NOT EXISTS`. */
    public private(set) bool $ifNotExists = false;

    /** Whether `DROP INDEX` carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /**
     * Define an index; {@see create()} and {@see drop()} are the fluent ways in.
     *
     * @param string             $name    index name, one identifier whatever it holds
     * @param string             $table   table the index belongs to
     * @param array<int, string> $columns column names included in the index
     * @param bool               $unique  whether the index is unique
     */
    public function __construct(
        /** The index name. */
        public private(set) string $name,
        /** The table the index belongs to. */
        public private(set) string $table = '',
        /** The indexed columns, in order. */
        public private(set) array $columns = [],
        /** Whether the index is `UNIQUE`. */
        public private(set) bool $unique = false
    ) {}

    /** Start a `CREATE INDEX` statement. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /** Start a `DROP INDEX` statement. */
    public static function drop(string $name): static
    {
        $index = new static($name);
        $index->mode = self::MODE_DROP;

        return $index;
    }

    /** Rename the index. */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** Set the parent table, schema included (required by `CREATE INDEX` and by `DROP INDEX` on MariaDB). */
    public function table(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Set the indexed columns.
     *
     * @param array<int, string> $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /** Mark the index as `UNIQUE`. */
    public function unique(): static
    {
        $this->unique = true;

        return $this;
    }

    /** `IF EXISTS` guard for `DROP INDEX`. */
    public function ifExists(bool $ifExists = true): static
    {
        $this->ifExists = $ifExists;

        return $this;
    }

    /**
     * `IF NOT EXISTS` guard for `CREATE INDEX`, which `DROP INDEX` ignores.
     *
     * The engine looks at the name alone, so an index of the name on other columns stays as it is. On
     * PostgreSQL and SQLite, where an index's name is unique in its schema, an index of the name on
     * another table is reason enough to create none, where MariaDB looks only at the index's own
     * table. Inside `CREATE TABLE`, where an index is as new as its table, the guard writes nothing,
     * as MariaDB rejects it there; `ALTER TABLE … ADD` writes it.
     */
    public function ifNotExists(bool $ifNotExists = true): static
    {
        $this->ifNotExists = $ifNotExists;

        return $this;
    }

    /** `CASCADE` modifier (DROP). */
    public function cascade(): static
    {
        $this->cascade = true;

        return $this;
    }

    /** Render this index with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderIndex($this);
    }

    /** Render this index statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderIndex($this);
    }
}
