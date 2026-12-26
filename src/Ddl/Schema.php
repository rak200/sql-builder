<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Closure;
use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnRef;
use Rak200\SqlBuilder\Common\SingleStatement;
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
 * {@see diff()} works out the ALTER TABLE between two definitions of a table, which a migration
 * then runs and reverses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Schema implements Reversible
{
    use SingleStatement;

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
     * The ALTER TABLE that turns one definition of a table into another, worked out from the two
     * definitions alone, with no database to read.
     *
     * It drops the indexes, the constraints and the columns that go, adds those that come, and
     * changes a column, or the table's comment or character set, that both define but differently; an
     * index or a constraint that changes is dropped and added again. What goes is dropped first, under the names
     * the table has, and what comes is added last, under the names it gets, which renaming the table
     * and the columns `$renamedColumns` names gives it in between. Each operation holds what undoing
     * it takes, so {@see Table::reverse()} turns the ALTER TABLE back. Where the two define the same
     * table, the ALTER TABLE has no operation, and rendering it throws, as it does for any ALTER TABLE
     * without one.
     *
     * A column, an index and a named constraint are the same in both under the same name; the diff
     * never guesses a rename, so a column renamed outside `$renamedColumns` is dropped, with its data,
     * and another added. A key on a renamed column follows it, as the engine moves it, and so does a
     * foreign key that references the table; a key that is an expression, and a CHECK, name the
     * column as they are written, and are dropped and added again. A constraint with no name is the
     * same as one that renders alike. A column of the primary key is compared, and changed, as NOT
     * NULL, which every engine makes it, and without its `primaryKey()` mark, as the key stays. A
     * column keeps its place, and one added goes last.
     *
     * Where the table's character set or collation differs, each text column that names neither is
     * changed too, even where both definitions write it alike, as it takes the table's in each.
     *
     * @param Table                     $before         the table as it is, from {@see Table::create()}
     * @param Table                     $after          the table as it will be, from {@see Table::create()}
     * @param array<int|string, string> $renamedColumns each column renamed, by its name in `$before`, to its name in
     *                                                  `$after`; PHP makes a name of digits alone an integer key
     *
     * @throws InvalidArgumentException for a definition that is not from `Table::create()`, a table that
     *                                  moves to another schema, a rename of a column either table
     *                                  lacks or to a name `$before` has or another rename takes, a
     *                                  character set that `$after` leaves out and `$before` has, a
     *                                  constraint with no name that goes, which nothing could drop,
     *                                  and a column that gains or loses its `primaryKey()` mark,
     *                                  which names no key to drop
     */
    public static function diff(Table $before, Table $after, array $renamedColumns = []): Table
    {
        self::checkDefinitions($before, $after);
        $old = self::columnsOf($before);
        $new = self::columnsOf($after);
        $renames = self::renames($renamedColumns, $before, $after, $old, $new);
        $follow = static fn (string $name): string => $renames[$name] ?? $name;
        $alter = Table::alter($before->name);

        [$oldIndexes, $newIndexes] = [[], []];
        foreach ($before->indexes as $index) {
            $oldIndexes[Name::unescape($index->name)] = self::followedIndex($index, $follow);
        }

        foreach ($after->indexes as $index) {
            $newIndexes[Name::unescape($index->name)] = $index;
        }

        foreach ($before->indexes as $index) {
            $name = Name::unescape($index->name);
            if (!self::sameIndex($oldIndexes[$name], $newIndexes[$name] ?? null)) {
                $alter->dropIndex((clone $index)->table(''));
            }
        }

        $followed = static fn (ExpressionInterface $constraint): ExpressionInterface => self::followed($constraint, $follow, $before->name, $after->name);
        [$oldNamed, $oldNameless] = self::constraintsOf($before, $followed);
        [$newNamed, $newNameless] = self::constraintsOf($after, static fn (ExpressionInterface $constraint): ExpressionInterface => $constraint);
        foreach ($before->constraints as $constraint) {
            $sql = Dialect::default()->renderExpression($followed($constraint));
            if (!$constraint instanceof Constraint || $constraint->name === '') {
                if (!in_array($sql, $newNameless, true)) {
                    throw new InvalidArgumentException("diff() would drop {$sql} from {$before->name}, which has no name to drop it by; name it in both definitions.");
                }
            } elseif (($newNamed[$constraint->name] ?? null) !== $sql) {
                $alter->dropConstraint(clone $constraint);
            }
        }

        $kept = [];
        foreach ($old as $column) {
            if (isset($new[$follow($column->name)])) {
                $kept[$follow($column->name)] = $column;
            } else {
                $alter->dropColumn(clone $column);
            }
        }

        if ($before->name !== $after->name) {
            $alter->renameTo(Name::unqualified($after->name));
        }

        foreach ($renames as $from => $to) {
            $alter->renameColumn((string) $from, $to);
        }

        $recharset = [$before->charset, $before->collation] !== [$after->charset, $after->collation];
        if ($recharset) {
            if ($after->charset === null) {
                throw new InvalidArgumentException("diff() would take the character set {$before->charset} off {$after->name}, and no definition says which one its database gives it; name it with charset() in both.");
            }

            $alter->charset($after->charset, $after->collation, $before->charset, $before->collation);
        }

        [$oldKey, $newKey] = [self::keyColumns($before), self::keyColumns($after)];
        foreach ($new as $column) {
            $was = $kept[$column->name] ?? null;
            $change = $was === null ? null : self::change($was, $column, in_array($was->name, $oldKey, true), in_array($column->name, $newKey, true), $recharset && self::takesTheTables($column));
            if ($change !== null) {
                $alter->modifyColumn($change[1], $change[0]);
            }
        }

        foreach ($new as $column) {
            if (!isset($kept[$column->name])) {
                $alter->addColumn(clone $column);
            }
        }

        foreach ($after->constraints as $constraint) {
            $sql = Dialect::default()->renderExpression($constraint);
            $added = $constraint instanceof Constraint && $constraint->name !== ''
                ? ($oldNamed[$constraint->name] ?? null) !== $sql
                : !in_array($sql, $oldNameless, true);
            if ($added) {
                $alter->constraint(clone $constraint);
            }
        }

        foreach ($after->indexes as $index) {
            if (!self::sameIndex($index, $oldIndexes[Name::unescape($index->name)] ?? null)) {
                $alter->index((clone $index)->table(''));
            }
        }

        if (($before->comment ?? '') !== ($after->comment ?? '')) {
            $alter->comment($after->comment ?? '', $before->comment ?? '');
        }

        return $alter;
    }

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

    /**
     * Refuse what is not two definitions of one table in one schema.
     *
     * @throws InvalidArgumentException for a definition that is not from `Table::create()`, or a table that moves to another schema
     */
    private static function checkDefinitions(Table $before, Table $after): void
    {
        foreach ([$before, $after] as $table) {
            if ($table->mode !== Table::MODE_CREATE) {
                throw new InvalidArgumentException('diff() compares two definitions from Table::create(), and the one of ' . $table->name . ' is from Table::' . strtolower($table->mode) . '().');
            }
        }

        if (Name::qualifier($before->name) !== Name::qualifier($after->name)) {
            throw new InvalidArgumentException("diff() renames {$before->name} within its schema, and {$after->name} is in another.");
        }
    }

    /**
     * The renames, each checked against the two definitions.
     *
     * @param array<int|string, string> $renamedColumns
     * @param array<string, Column>     $old
     * @param array<string, Column>     $new
     *
     * @return array<int|string, string>
     *
     * @throws InvalidArgumentException for a rename of a column either table lacks, or to a name `$before` has or another rename takes
     */
    private static function renames(array $renamedColumns, Table $before, Table $after, array $old, array $new): array
    {
        $renames = [];
        foreach ($renamedColumns as $from => $to) {
            $problem = match (true) {
                !isset($old[$from]) => "{$before->name} has no column {$from}",
                !isset($new[$to]) => "{$after->name} has no column {$to}",
                isset($old[$to]) => "{$before->name} has a column {$to} already",
                in_array($to, $renames, true) => "another column is renamed to {$to}",
                default => null,
            };
            if ($problem !== null) {
                throw new InvalidArgumentException("diff() renames {$from} to {$to}, and {$problem}.");
            }

            $renames[$from] = $to;
        }

        return $renames;
    }

    /**
     * The table's columns, by name.
     *
     * @return array<string, Column>
     */
    private static function columnsOf(Table $table): array
    {
        $columns = [];
        foreach ($table->columns as $column) {
            $columns[$column->name] = $column;
        }

        return $columns;
    }

    /**
     * The names of the columns of the table's primary key: those marked `primaryKey()`, and those of a
     * `PrimaryKey` among its constraints.
     *
     * @return list<string>
     */
    private static function keyColumns(Table $table): array
    {
        $names = [];
        foreach ($table->columns as $column) {
            if ($column->primaryKey) {
                $names[] = $column->name;
            }
        }

        foreach ($table->constraints as $constraint) {
            if ($constraint instanceof PrimaryKey) {
                array_push($names, ...$constraint->columns);
            }
        }

        return $names;
    }

    /**
     * The column as it was and as it will be, under its new name, each as the engine keeps it, where
     * the two differ; null where they do not.
     *
     * A comment one of them has and the other lacks is an empty one on the other, which removes it
     * where the engine keeps a comment apart from the definition, as PostgreSQL does. The values are
     * compared apart, as the default dialect writes an `Enum` that names its type by that name alone.
     *
     * @param bool $recharset whether the column takes its table's character set, which changes, so that the two
     *                        differ even where they are written alike
     *
     * @return null|array{Column, Column}
     *
     * @throws InvalidArgumentException for a column that gains or loses its `primaryKey()` mark
     */
    private static function change(Column $was, Column $column, bool $wasKeyed, bool $keyed, bool $recharset): ?array
    {
        if ($was->primaryKey !== $column->primaryKey) {
            throw new InvalidArgumentException("diff() would change the primary key of {$column->name} through its primaryKey() mark, which names no key to drop; give the table a PrimaryKey with a name.");
        }

        [$from, $to] = [self::settled($was, $column->name, $wasKeyed), self::settled($column, $column->name, $keyed)];
        if (!$recharset && $from->values === $to->values && self::columnSql($from) === self::columnSql($to)) {
            return null;
        }

        if (($from->comment ?? '') !== ($to->comment ?? '')) {
            $from->comment($from->comment ?? '');
            $to->comment($to->comment ?? '');
        }

        return [$from, $to];
    }

    /**
     * A copy of the column as the engine keeps it, under the name given: without its `primaryKey()`
     * mark, which a change leaves out, as the key stays, and NOT NULL in the primary key.
     */
    private static function settled(Column $column, string $name, bool $keyed): Column
    {
        $settled = (clone $column)->name($name)->primaryKey(false);

        return $keyed ? $settled->nullable(false) : $settled;
    }

    /** Whether the column is a text that takes the character set and the collation of its table. */
    private static function takesTheTables(Column $column): bool
    {
        return $column->type->isText() && $column->charset === null && $column->collation === null;
    }

    /** The column's definition, as the default dialect renders it, an empty comment as none. */
    private static function columnSql(Column $column): string
    {
        return Dialect::default()->renderColumn($column->comment === '' ? (clone $column)->comment(null) : $column);
    }

    /**
     * The table's constraints, each as `$as` gives it, as the default dialect renders them: by name
     * those with one, and in a list those without.
     *
     * @param Closure(ExpressionInterface): ExpressionInterface $as
     *
     * @return array{array<string, string>, list<string>}
     */
    private static function constraintsOf(Table $table, Closure $as): array
    {
        [$named, $nameless] = [[], []];
        foreach ($table->constraints as $constraint) {
            $sql = Dialect::default()->renderExpression($as($constraint));
            if ($constraint instanceof Constraint && $constraint->name !== '') {
                $named[$constraint->name] = $sql;
            } else {
                $nameless[] = $sql;
            }
        }

        return [$named, $nameless];
    }

    /**
     * The constraint as the engine keeps it once the table and its columns are renamed: a key on the
     * columns' new names, and a foreign key that references the table, on the table's new name.
     *
     * @param Closure(string): string $follow
     */
    private static function followed(ExpressionInterface $constraint, Closure $follow, string $table, string $renamed): ExpressionInterface
    {
        if ($constraint instanceof ForeignKey) {
            $key = (clone $constraint)->columns(self::followedNames($follow, $constraint->columns));

            return $constraint->referenceTable === $table ? $key->references($renamed, self::followedNames($follow, $constraint->referenceColumns)) : $key;
        }

        return $constraint instanceof PrimaryKey || $constraint instanceof UniqueKey
            ? (clone $constraint)->columns(self::followedNames($follow, $constraint->columns))
            : $constraint;
    }

    /**
     * A copy of the index with its keys on the columns' new names: a column, and an `Order` on one.
     * A key that is an expression names the column as it is written.
     *
     * @param Closure(string): string $follow
     */
    private static function followedIndex(Index $index, Closure $follow): Index
    {
        return (clone $index)
            ->columns(array_map(
                static fn (ExpressionInterface|Order|string $key): ExpressionInterface|Order|string => match (true) {
                    is_string($key) => $follow($key),
                    $key instanceof Order && $key->expression instanceof ColumnRef => new Order($follow($key->expression->name), $key->direction, $key->nullsPlacement),
                    default => $key,
                },
                $index->columns
            ))
            ->include(array_map($follow, $index->include))
        ;
    }

    /**
     * The names, each as the renames leave it, in their order.
     *
     * @param Closure(string): string $follow
     * @param array<string>           $names
     *
     * @return list<string>
     */
    private static function followedNames(Closure $follow, array $names): array
    {
        $followed = [];
        foreach ($names as $name) {
            $followed[] = $follow($name);
        }

        return $followed;
    }

    /**
     * Whether an index is the same as another, if there is one: whether the default dialect renders
     * the two alike, each as the statement of the first takes it, on its table, guarded and built as
     * its statement says.
     */
    private static function sameIndex(Index $index, ?Index $other): bool
    {
        return $other !== null
            && Dialect::default()->renderIndex($index) === Dialect::default()->renderIndex((clone $other)->table($index->table)->ifNotExists($index->ifNotExists)->concurrently($index->concurrently));
    }

    /** Render this schema statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSchema($this);
    }
}
