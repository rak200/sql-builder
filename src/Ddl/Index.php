<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Index builder.
 *
 * Builds `CREATE INDEX` and `DROP INDEX` statements. The MariaDB dialect
 * needs the parent table to emit `DROP INDEX name ON table`, so `table` is
 * preserved on DROP-mode indexes too.
 *
 * An index lives in its table's schema, so its name is one identifier: a dot in it is part of the
 * name, escaped or not, never the end of a schema. The schema goes on {@see table()}, and each dialect
 * writes it where its engine takes it.
 *
 * Its keys are columns, expressions, or either in an {@see Order}. It can index part of the table's
 * rows ({@see where()}), name the structure it is built as ({@see using()}), store columns beside its
 * keys ({@see include()}), and be built without blocking writes ({@see concurrently()}). A dialect
 * refuses each of them where its engine has no form of it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Index implements Reversible
{
    use SingleStatement;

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

    /** The condition a row matches to be indexed, from {@see where()}, or null to index every row. */
    public private(set) ?ExpressionInterface $where = null;

    /** The structure the index is built as, or null for the engine's default. */
    public private(set) ?IndexMethod $method = null;

    /**
     * The columns the index stores beside its keys, without sorting on them.
     *
     * @var array<int, string>
     */
    public private(set) array $include = [];

    /** Whether the index is built, or dropped, while the table takes writes. */
    public private(set) bool $concurrently = false;

    /**
     * Define an index; {@see create()} and {@see drop()} are the fluent ways in.
     *
     * @param string                                       $name    index name, one identifier whatever it holds
     * @param string                                       $table   table the index belongs to
     * @param array<int, ExpressionInterface|Order|string> $columns the index's keys, as {@see columns()} takes them
     * @param bool                                         $unique  whether the index is unique
     */
    public function __construct(
        /** The index name. */
        public private(set) string $name,
        /** The table the index belongs to. */
        public private(set) string $table = '',
        /** The index's keys, in order: a column's name, an expression, or an `Order` that sorts either. */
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
     * Set the index's keys, in order.
     *
     * A key is a column's name; an expression, such as `Expr::func('LOWER', 'email')`, which renders in
     * parentheses; or an {@see Order} over either, which gives the key its direction and where its
     * NULLs sort. MariaDB takes neither an expression nor a NULLs placement, and a descending key from
     * 10.8; SQLite takes no NULLs placement.
     *
     * @param array<int, ExpressionInterface|Order|string> $columns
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

    /**
     * Index only the rows that match a condition, `WHERE condition`: a partial index.
     *
     * A second call adds its condition with AND, as `Select::where()` does. Its values render inline,
     * as in every DDL statement. MariaDB has no partial index, and its dialect refuses one.
     */
    public function where(ExpressionInterface $condition): static
    {
        $this->where = $this->where === null ? $condition : Expr::and($this->where, $condition);

        return $this;
    }

    /**
     * Build the index as the structure given, `USING method`, or as the engine's default with null.
     *
     * PostgreSQL builds each {@see IndexMethod}. MariaDB builds an InnoDB index as a B-tree alone, and
     * SQLite builds every index as one, so their dialects refuse every other method, and SQLite's
     * writes nothing for a B-tree.
     */
    public function using(?IndexMethod $method): static
    {
        $this->method = $method;

        return $this;
    }

    /**
     * Store columns in the index beside its keys, without sorting on them, `INCLUDE (columns)`, so a
     * query that reads only them and the keys can read the index alone.
     *
     * PostgreSQL has it. MariaDB and SQLite refuse it, and their way is to add the columns to the keys.
     *
     * @param array<int, string> $columns
     */
    public function include(array $columns): static
    {
        $this->include = $columns;

        return $this;
    }

    /**
     * Build or drop the index while the table takes writes: PostgreSQL's `CONCURRENTLY`, and MariaDB's
     * `LOCK=NONE`, which fails rather than lock the table. SQLite refuses it.
     *
     * An index created with its table is as new as the table, so inside `CREATE TABLE`, and in the
     * statements `Table::toStatements()` splits from one, it writes nothing. In MariaDB's `ALTER TABLE`,
     * `LOCK=NONE` holds for the whole statement. PostgreSQL builds an index concurrently only outside a
     * transaction, and drops one that way only without `CASCADE`.
     */
    public function concurrently(bool $concurrently = true): static
    {
        $this->concurrently = $concurrently;

        return $this;
    }

    /** Render this index with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderIndex($this);
    }

    /**
     * The statement that undoes this one, as a new index; this one is left as it was.
     *
     * CREATE INDEX reverses to DROP INDEX, on the same table, with `IF EXISTS` where it had
     * `IF NOT EXISTS`, and `concurrently()` where it was built so.
     *
     * @throws IrreversibleException for DROP INDEX, which holds no definition of the index
     */
    public function reverse(): static
    {
        if ($this->mode === self::MODE_DROP) {
            throw new IrreversibleException("DROP INDEX holds no definition of {$this->name}, so it cannot be reversed.");
        }

        return static::drop($this->name)->table($this->table)->ifExists($this->ifNotExists)->concurrently($this->concurrently);
    }

    /** Render this index statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderIndex($this);
    }
}
