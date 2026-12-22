<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

/**
 * DDL Schema builder.
 *
 * Builds `CREATE SCHEMA`, `DROP SCHEMA` and `ALTER SCHEMA ... RENAME TO`
 * statements. Schemas are a first-class namespace inside a database on
 * PostgreSQL; on MariaDB/MySQL they are interchangeable with databases, so
 * the {@see MariaDbDialect} emits
 * `CREATE DATABASE` / `DROP DATABASE` and rejects schema-only options
 * (AUTHORIZATION, RESTRICT, RENAME TO).
 *
 * Usage example:
 * ```php
 * echo Schema::create('reporting')->ifNotExists()->authorization('analytics');
 * // CREATE SCHEMA IF NOT EXISTS `reporting` AUTHORIZATION `analytics`
 *
 * echo Schema::drop('legacy')->ifExists()->cascade();
 * // DROP SCHEMA IF EXISTS `legacy` CASCADE
 *
 * echo Schema::alter('old_name')->renameTo('new_name');
 * // ALTER SCHEMA `old_name` RENAME TO `new_name`
 * ```
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Schema implements Reversible
{
    /** Builds `CREATE SCHEMA`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `DROP SCHEMA`. */
    public const string MODE_DROP = 'DROP';

    /** Builds `ALTER SCHEMA`. */
    public const string MODE_ALTER = 'ALTER';

    /** Which statement this builds: one of the `MODE_*` constants. */
    public private(set) string $mode = self::MODE_CREATE;

    /** Whether `CREATE SCHEMA` carries `IF NOT EXISTS`. */
    public private(set) bool $ifNotExists = false;

    /** Whether `DROP SCHEMA` carries `IF EXISTS`. */
    public private(set) bool $ifExists = false;

    /** The owner named by `AUTHORIZATION`, or null for none. */
    public private(set) ?string $authorization = null;

    /** Whether `DROP SCHEMA` carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /** Whether `DROP SCHEMA` carries `RESTRICT`. */
    public private(set) bool $restrict = false;

    /** The name an `ALTER SCHEMA` renames to, or null. */
    public private(set) ?string $renameTo = null;

    /**
     * Name the schema a statement acts on.
     *
     * @param string $name schema name
     */
    public function __construct(
        /** The schema name. */
        public private(set) string $name
    ) {}

    /**
     * Create a new CREATE SCHEMA builder.
     */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /**
     * Create a new DROP SCHEMA builder.
     */
    public static function drop(string $name): static
    {
        $schema = new static($name);
        $schema->mode = self::MODE_DROP;

        return $schema;
    }

    /**
     * Create a new ALTER SCHEMA builder.
     */
    public static function alter(string $name): static
    {
        $schema = new static($name);
        $schema->mode = self::MODE_ALTER;

        return $schema;
    }

    /** Rename the schema (does not change the rendered statement type). */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Add `IF NOT EXISTS` to a CREATE SCHEMA statement.
     */
    public function ifNotExists(bool $ifNotExists = true): static
    {
        $this->ifNotExists = $ifNotExists;

        return $this;
    }

    /**
     * Add `IF EXISTS` to a DROP SCHEMA statement.
     */
    public function ifExists(bool $ifExists = true): static
    {
        $this->ifExists = $ifExists;

        return $this;
    }

    /**
     * Set the owner via `AUTHORIZATION` on CREATE SCHEMA (PostgreSQL).
     */
    public function authorization(string $owner): static
    {
        $this->authorization = $owner;

        return $this;
    }

    /**
     * Append `CASCADE` to DROP SCHEMA. Clears any prior `RESTRICT`.
     */
    public function cascade(): static
    {
        $this->cascade = true;
        $this->restrict = false;

        return $this;
    }

    /**
     * Append `RESTRICT` to DROP SCHEMA. Clears any prior `CASCADE`.
     */
    public function restrict(): static
    {
        $this->restrict = true;
        $this->cascade = false;

        return $this;
    }

    /**
     * Rename the schema in ALTER mode.
     *
     * @throws InvalidArgumentException if not in ALTER mode
     */
    public function renameTo(string $newName): static
    {
        if ($this->mode !== self::MODE_ALTER) {
            throw new InvalidArgumentException('renameTo() is only available in ALTER mode. Use Schema::alter().');
        }
        $this->renameTo = $newName;

        return $this;
    }

    /**
     * Render this schema statement with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderSchema($this);
    }

    /**
     * The statement that undoes this one, as a new schema; this one is left as it was.
     *
     * CREATE SCHEMA reverses to DROP SCHEMA, with `IF EXISTS` where it had `IF NOT EXISTS`, and a
     * rename to the rename back. An ALTER SCHEMA with no rename reverses to one with none, which
     * renders as it does.
     *
     * @throws IrreversibleException for DROP SCHEMA, which holds no definition of the schema
     */
    public function reverse(): static
    {
        return match (true) {
            $this->mode === self::MODE_CREATE => static::drop($this->name)->ifExists($this->ifNotExists),
            $this->mode === self::MODE_DROP => throw new IrreversibleException("DROP SCHEMA holds no definition of {$this->name}, so it cannot be reversed."),
            $this->renameTo === null => static::alter($this->name),
            default => static::alter($this->renameTo)->renameTo($this->name),
        };
    }

    /** Render this schema statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSchema($this);
    }
}
