<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer;

/**
 * DDL Table builder.
 *
 * Builds SQL `CREATE TABLE`, `ALTER TABLE`, `DROP TABLE` and `TRUNCATE TABLE`
 * statements using a fluent interface. CREATE-mode columns, indexes, and
 * constraints are stored in vectors; ALTER mode collects an ordered list of
 * operations; DROP and TRUNCATE carry the relevant SQL modifiers
 * (`IF EXISTS`, `CASCADE`/`RESTRICT`, `RESTART IDENTITY`).
 *
 * {@see toSql()} renders one statement, and {@see toStatements()} the statements the table takes on a
 * dialect whose engine creates an index, keeps a comment, or runs an ALTER TABLE operation, only in
 * one of its own. {@see reverse()} gives the statement that undoes this one.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 *
 * @phpstan-type AlterOperation (
 *     array{type: 'ADD COLUMN', column: Column}
 *     | array{type: 'MODIFY COLUMN', column: Column, from?: Column}
 *     | array{type: 'ADD INDEX', index: Index}
 *     | array{type: 'ADD CONSTRAINT', constraint: ExpressionInterface}
 *     | array{type: 'DROP COLUMN', name: string, column?: Column}
 *     | array{type: 'DROP CONSTRAINT', name: string, constraint?: Constraint}
 *     | array{type: 'VALIDATE CONSTRAINT', name: string}
 *     | array{type: 'DROP INDEX', name: string, index?: Index}
 *     | array{type: 'RENAME TO', name: string}
 *     | array{type: 'RENAME COLUMN', old: string, new: string}
 *     | array{type: 'COMMENT', comment: string, from?: string}
 *     | array{type: 'CHARSET', charset: string, collation: null|string, from: null|string, fromCollation: null|string}
 * )
 */
class Table implements Reversible
{
    /** Builds `CREATE TABLE`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `ALTER TABLE`. */
    public const string MODE_ALTER = 'ALTER';

    /** Builds `DROP TABLE`. */
    public const string MODE_DROP = 'DROP';

    /** Builds `TRUNCATE TABLE`. */
    public const string MODE_TRUNCATE = 'TRUNCATE';

    /**
     * The statement mode (CREATE/ALTER/DROP/TRUNCATE).
     */
    public private(set) string $mode = self::MODE_CREATE;

    /**
     * ALTER TABLE operations, in the order they were queued.
     *
     * @var list<AlterOperation>
     */
    public private(set) array $alterOperations = [];

    /** The lock the ALTER TABLE holds while it runs, from {@see lock()}, or null to leave it to the engine. */
    public private(set) ?AlterLock $lock = null;

    /** The table's default character set (CREATE mode), from {@see charset()}, or null for its database's. */
    public private(set) ?string $charset = null;

    /** The table's default collation (CREATE mode), from {@see charset()}, or null for the one its character set has. */
    public private(set) ?string $collation = null;

    /** How the engine makes the changes of the ALTER TABLE, from {@see algorithm()}, or null to leave it to the engine. */
    public private(set) ?AlterAlgorithm $algorithm = null;

    /**
     * Table columns (CREATE mode).
     *
     * @var Vector<Column>
     */
    public readonly Vector $columns;

    /**
     * Table indexes (CREATE mode).
     *
     * @var Vector<Index>
     */
    public readonly Vector $indexes;

    /**
     * Table constraints (CREATE mode).
     *
     * @var Vector<ExpressionInterface>
     */
    public readonly Vector $constraints;

    /**
     * `IF EXISTS` modifier (DROP).
     */
    public private(set) bool $ifExists = false;

    /**
     * `IF NOT EXISTS` modifier (CREATE).
     */
    public private(set) bool $ifNotExists = false;

    /**
     * `CASCADE` modifier (DROP / TRUNCATE).
     */
    public private(set) bool $cascade = false;

    /**
     * `RESTRICT` modifier (DROP / TRUNCATE).
     */
    public private(set) bool $restrict = false;

    /**
     * `RESTART IDENTITY` modifier (TRUNCATE).
     */
    public private(set) bool $restartIdentity = false;

    /**
     * `CONTINUE IDENTITY` modifier (TRUNCATE).
     */
    public private(set) bool $continueIdentity = false;

    /**
     * Define a table; {@see create()}, {@see alter()}, {@see drop()} and {@see truncate()} are the fluent ways in.
     *
     * @param string                           $name        table name
     * @param null|Vector<Column>              $columns     initial columns
     * @param null|Vector<Index>               $indexes     initial indexes
     * @param null|Vector<ExpressionInterface> $constraints initial constraints
     * @param null|string                      $comment     the table's comment, or null for none
     */
    public function __construct(
        /** The table name. */
        public private(set) string $name,
        ?Vector $columns = null,
        ?Vector $indexes = null,
        ?Vector $constraints = null,
        /** The table's comment (CREATE mode), or null for none. */
        public private(set) ?string $comment = null
    ) {
        $this->columns = $columns ?? Vector::of(Column::class);
        $this->indexes = $indexes ?? Vector::of(Index::class);
        $this->constraints = $constraints ?? Vector::of(ExpressionInterface::class);
    }

    /** Start a `CREATE TABLE` statement. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /** Start an `ALTER TABLE` statement. */
    public static function alter(string $name): static
    {
        $table = new static($name);
        $table->mode = self::MODE_ALTER;

        return $table;
    }

    /** Start a `DROP TABLE` statement. */
    public static function drop(string $name): static
    {
        $table = new static($name);
        $table->mode = self::MODE_DROP;

        return $table;
    }

    /** Start a `TRUNCATE TABLE` statement. */
    public static function truncate(string $name): static
    {
        $table = new static($name);
        $table->mode = self::MODE_TRUNCATE;

        return $table;
    }

    /** Rename the table (does not change the rendered statement type). */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** Add a column. In `CREATE` mode it is appended to the column list; in `ALTER` mode it queues an `ADD COLUMN`. */
    public function column(Column $column): static
    {
        if ($this->mode === self::MODE_ALTER) {
            $this->alterOperations[] = ['type' => 'ADD COLUMN', 'column' => $column];

            return $this;
        }

        $this->columns[] = $column;

        return $this;
    }

    /** Add multiple columns at once (see {@see column()}). */
    public function columns(Column ...$columns): static
    {
        foreach ($columns as $column) {
            $this->column($column);
        }

        return $this;
    }

    /** Add an inline index. In `ALTER` mode it queues `ADD INDEX`. */
    public function index(Index $index): static
    {
        if ($this->mode === self::MODE_ALTER) {
            $this->alterOperations[] = ['type' => 'ADD INDEX', 'index' => $index];

            return $this;
        }

        $this->indexes[] = $index;

        return $this;
    }

    /** Add multiple indexes at once. */
    public function indexes(Index ...$indexes): static
    {
        foreach ($indexes as $index) {
            $this->index($index);
        }

        return $this;
    }

    /** Queue an `ADD COLUMN` (ALTER mode only). */
    public function addColumn(Column $column): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'ADD COLUMN', 'column' => $column];

        return $this;
    }

    /**
     * Queue a `DROP COLUMN` (ALTER mode only), of the column named or of the one given.
     *
     * Given the column's definition, the drop holds what it takes to add the column back, so
     * {@see reverse()} can undo it; given only the name, it cannot.
     *
     * @param Column|string $columnName the column's name, or its definition
     */
    public function dropColumn(Column|string $columnName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = $columnName instanceof Column
            ? ['type' => 'DROP COLUMN', 'name' => $columnName->name, 'column' => $columnName]
            : ['type' => 'DROP COLUMN', 'name' => $columnName];

        return $this;
    }

    /**
     * Queue a `MODIFY COLUMN` with a new column definition (ALTER mode only).
     *
     * Given the definition the column had, under the same name, the change holds what it takes to
     * change the column back, so {@see reverse()} can undo it; without it, it cannot.
     * {@see Schema::diff()} gives every change it makes the definition it had.
     *
     * The PostgreSQL dialect reads that definition too, and leaves the column's type, and a generated
     * column's expression, out of a change that keeps them. PostgreSQL would take either for a change,
     * and refuse the type where a view uses the column, or write the table again for the expression.
     * It refuses by it what PostgreSQL has no `ALTER COLUMN` for: an identity ended, and a column
     * changed between written, stored and virtual.
     *
     * @param Column      $column the column as it will be
     * @param null|Column $from   the column as it was, under the same name
     *
     * @throws InvalidArgumentException for a definition it had under another name
     */
    public function modifyColumn(Column $column, ?Column $from = null): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        if ($from !== null && $from->name !== $column->name) {
            throw new InvalidArgumentException("modifyColumn() changes {$column->name} by its name, and the definition it had is named {$from->name}.");
        }

        $this->alterOperations[] = $from === null
            ? ['type' => 'MODIFY COLUMN', 'column' => $column]
            : ['type' => 'MODIFY COLUMN', 'column' => $column, 'from' => $from];

        return $this;
    }

    /** Queue a `RENAME COLUMN old TO new` (ALTER mode only). */
    public function renameColumn(string $oldName, string $newName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'RENAME COLUMN', 'old' => $oldName, 'new' => $newName];

        return $this;
    }

    /**
     * Queue a `RENAME TO new_name` for the whole table (ALTER mode only).
     *
     * A new name without a schema keeps the table in the one it is in. The PostgreSQL and SQLite
     * dialects refuse one with a schema, as those engines rename a table inside its own. A dot that is
     * part of the new name is written `\.`, so that it ends no schema ({@see Name}).
     */
    public function renameTo(string $newName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'RENAME TO', 'name' => $newName];

        return $this;
    }

    /**
     * Add a constraint (PK/UK/FK/CHECK). In ALTER mode queues `ADD CONSTRAINT`, which checks every row
     * the table holds unless a foreign key or a CHECK is `notValid()`.
     */
    public function constraint(ExpressionInterface $constraint): static
    {
        if ($this->mode === self::MODE_ALTER) {
            $this->alterOperations[] = ['type' => 'ADD CONSTRAINT', 'constraint' => $constraint];

            return $this;
        }

        $this->constraints[] = $constraint;

        return $this;
    }

    /** Add multiple constraints at once. */
    public function constraints(ExpressionInterface ...$constraints): static
    {
        foreach ($constraints as $constraint) {
            $this->constraint($constraint);
        }

        return $this;
    }

    /**
     * Queue a `DROP CONSTRAINT name` (ALTER mode only), of the constraint named or of the one given.
     *
     * Given the constraint's definition, the drop holds what it takes to add the constraint back, so
     * {@see reverse()} can undo it, and the dialect knows its kind: MariaDB's drops a primary key with
     * `DROP PRIMARY KEY`, as MariaDB names every one `PRIMARY`, and a foreign key with `DROP FOREIGN
     * KEY`, as its `DROP CONSTRAINT` keeps one in an ALTER TABLE that copies the table. A constraint
     * is dropped by its name, so the one given needs one.
     *
     * @param Constraint|string $constraintName the constraint's name, or its definition
     *
     * @throws InvalidArgumentException for a constraint with no name
     */
    public function dropConstraint(Constraint|string $constraintName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        if ($constraintName instanceof Constraint && $constraintName->name === '') {
            throw new InvalidArgumentException('dropConstraint() drops a constraint by its name, and the one given has none.');
        }

        $this->alterOperations[] = $constraintName instanceof Constraint
            ? ['type' => 'DROP CONSTRAINT', 'name' => $constraintName->name, 'constraint' => $constraintName]
            : ['type' => 'DROP CONSTRAINT', 'name' => $constraintName];

        return $this;
    }

    /**
     * Queue a `VALIDATE CONSTRAINT name` (ALTER mode only), which checks the rows that a foreign key or
     * a CHECK added with `notValid()` left unchecked, and fails on one that breaks it.
     *
     * PostgreSQL reads the whole table for it, and lets it be written meanwhile where the ALTER TABLE
     * does nothing else. Beside another operation it holds that one's lock while it reads, so the
     * PostgreSQL dialect refuses it there, and {@see toStatements()} gives a table's validations an
     * ALTER TABLE of their own. The locks of a transaction last until it ends, so the constraint is
     * added in one transaction and validated in a later one.
     */
    public function validateConstraint(string $constraintName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'VALIDATE CONSTRAINT', 'name' => $constraintName];

        return $this;
    }

    /**
     * Queue a `DROP INDEX` (ALTER mode only), of the index named or of the one given.
     *
     * Given the index, the drop takes its `ifExists()` and its `concurrently()`. Given it as created,
     * through `Index::create()`, the drop holds what it takes to create the index again, so
     * {@see reverse()} can undo it; given only the name, or an index made by `Index::drop()`, it
     * cannot. MariaDB takes the drop inside ALTER TABLE; PostgreSQL and SQLite take it only in a
     * `DROP INDEX` of its own, which {@see toStatements()} gives it.
     *
     * @param Index|string $index the index's name, or the index
     */
    public function dropIndex(Index|string $index): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = $index instanceof Index
            ? ['type' => 'DROP INDEX', 'name' => $index->name, 'index' => $index]
            : ['type' => 'DROP INDEX', 'name' => $index];

        return $this;
    }

    /**
     * Name the lock the ALTER TABLE holds while it runs, MariaDB's `LOCK` (ALTER mode only); null names
     * none.
     *
     * Under `AlterLock::None`, MariaDB refuses the ALTER TABLE, before it changes anything, where it
     * cannot make a change of it while the table is written. PostgreSQL and SQLite have no such clause,
     * and their dialects refuse it.
     *
     * Every statement of {@see toStatements()} carries the clause, and {@see reverse()} keeps it. A
     * table is renamed only under a lock that holds back its reads and writes, so the MariaDB dialect
     * refuses `None` and `Shared` beside {@see renameTo()}, before the changes ahead of the rename run.
     * An index added or dropped `concurrently()` is `LOCK=NONE` too, and takes no other lock beside it.
     */
    public function lock(?AlterLock $lock): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->lock = $lock;

        return $this;
    }

    /**
     * Name how the engine makes the changes of the ALTER TABLE, MariaDB's `ALGORITHM` (ALTER mode only);
     * null names nothing.
     *
     * Under `AlterAlgorithm::Instant`, `NoCopy` or `Inplace`, MariaDB refuses the ALTER TABLE, before it
     * changes anything, where a change of it takes more work than that. PostgreSQL and SQLite have no
     * such clause, and their dialects refuse it.
     *
     * Every statement of {@see toStatements()} carries the clause, and {@see reverse()} keeps it. Under
     * `AlterAlgorithm::Copy`, MariaDB copies the table whatever the changes are, and gets two of them
     * wrong without a word: it loses the foreign keys of a table it renames, and keeps one that
     * {@see dropConstraint()} drops by its name. The MariaDB dialect refuses both there.
     */
    public function algorithm(?AlterAlgorithm $algorithm): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->algorithm = $algorithm;

        return $this;
    }

    /**
     * Set the character set and the collation that a text column of the table takes where it names none,
     * the character set's own collation where none is given. In `CREATE` mode they are the table's; in
     * `ALTER` mode it queues a change to them, which holds them as they were where `$from`, and
     * `$fromCollation` beside it, say so. The other statements ignore it.
     *
     * The change is for the columns to come, and for those the same ALTER TABLE adds or redefines
     * without a character set of their own, whatever the order of the two. Any other column keeps what it
     * had. {@see Schema::diff()} redefines each column that takes the table's.
     *
     * MariaDB alone has them on a table. PostgreSQL and SQLite have one character set for the whole
     * database, and their dialects refuse this.
     *
     * @param string      $charset       the character set, such as `utf8mb4`
     * @param null|string $collation     the collation, such as `utf8mb4_bin`, or null for the character set's own
     * @param null|string $from          the character set the table had, for {@see reverse()}
     * @param null|string $fromCollation the collation the table had, or null for that character set's own
     */
    public function charset(string $charset, ?string $collation = null, ?string $from = null, ?string $fromCollation = null): static
    {
        if ($this->mode === self::MODE_ALTER) {
            $this->alterOperations[] = ['type' => 'CHARSET', 'charset' => $charset, 'collation' => $collation, 'from' => $from, 'fromCollation' => $fromCollation];

            return $this;
        }

        $this->charset = $charset;
        $this->collation = $collation;

        return $this;
    }

    /**
     * Describe the table with a comment. In `CREATE` mode it is the table's comment; in `ALTER` mode it
     * queues a change to it, and an empty comment, `''`, removes the one the table has. The other
     * statements ignore it.
     *
     * MariaDB takes it as a table option, `COMMENT 'text'`, up to 2048 characters and none beyond
     * U+FFFF. PostgreSQL takes it in a `COMMENT ON TABLE` of its own, which {@see toStatements()} gives
     * it. SQLite keeps no comment.
     */
    public function comment(string $comment, ?string $from = null): static
    {
        if ($this->mode === self::MODE_ALTER) {
            $this->alterOperations[] = $from === null
                ? ['type' => 'COMMENT', 'comment' => $comment]
                : ['type' => 'COMMENT', 'comment' => $comment, 'from' => $from];

            return $this;
        }

        $this->comment = $comment;

        return $this;
    }

    /**
     * `IF EXISTS` guard for `DROP TABLE`.
     */
    public function ifExists(bool $ifExists = true): static
    {
        $this->ifExists = $ifExists;

        return $this;
    }

    /**
     * `IF NOT EXISTS` guard for `CREATE TABLE`, which the other statements ignore.
     *
     * An index of the table carries the guard too where it is a statement of its own, so that running
     * the statements of {@see toStatements()} again creates nothing twice. Where the table exists, an
     * engine that takes the index inside the table creates none of them, and one that takes it apart
     * creates any that is missing. A comment that is a statement of its own, as on PostgreSQL, takes no
     * guard: it runs on the table that exists, and gives it the comment.
     */
    public function ifNotExists(bool $ifNotExists = true): static
    {
        $this->ifNotExists = $ifNotExists;

        return $this;
    }

    /**
     * `CASCADE` modifier (DROP / TRUNCATE). Clears any prior `RESTRICT`.
     */
    public function cascade(): static
    {
        $this->cascade = true;
        $this->restrict = false;

        return $this;
    }

    /**
     * `RESTRICT` modifier (DROP / TRUNCATE). Clears any prior `CASCADE`.
     */
    public function restrict(): static
    {
        $this->restrict = true;
        $this->cascade = false;

        return $this;
    }

    /**
     * Append `RESTART IDENTITY` to a `TRUNCATE TABLE` statement.
     * Mutually exclusive with {@see continueIdentity()}.
     */
    public function restartIdentity(): static
    {
        $this->restartIdentity = true;
        $this->continueIdentity = false;

        return $this;
    }

    /**
     * Append `CONTINUE IDENTITY` to a `TRUNCATE TABLE` statement.
     * Mutually exclusive with {@see restartIdentity()}.
     */
    public function continueIdentity(): static
    {
        $this->continueIdentity = true;
        $this->restartIdentity = false;

        return $this;
    }

    /** Render this statement with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderTable($this);
    }

    /**
     * The statement that undoes this one, as a new table; this one is left as it was.
     *
     * CREATE TABLE reverses to DROP TABLE, with `IF EXISTS` where it had `IF NOT EXISTS`, which drops
     * its indexes and comments with it. ALTER TABLE reverses to an ALTER TABLE of the table by the
     * name its renames leave it with, with its {@see lock()} and its {@see algorithm()}, which undoes
     * each operation, the last first:
     *
     * - an added column, index or constraint is dropped, holding its definition;
     * - a column, index or constraint dropped with its definition is added back. A column added
     *   back goes last among the table's columns, wherever it was before;
     * - a renamed column or table is renamed back. The table is renamed to the name it had, with its
     *   schema where the rename gave the new name one, and without where it did not.
     * - a modified column, or the table's comment or character set, is changed back, where the change holds what it was;
     * - a constraint validated is validated again, which does nothing to a valid one: PostgreSQL has no
     *   statement that takes a validation back, and a constraint stays as strict without one.
     *
     * @throws IrreversibleException for DROP TABLE and TRUNCATE TABLE, which hold neither the
     *                               table's definition nor its rows; for an ALTER TABLE that
     *                               modifies a column or changes the comment or the character set without what it was,
     *                               which it then holds only as they will be; for a drop given only
     *                               a name; and for a constraint added with no name to drop it by
     */
    public function reverse(): static
    {
        return match ($this->mode) {
            self::MODE_CREATE => static::drop($this->name)->ifExists($this->ifNotExists),
            self::MODE_ALTER => $this->reverseAlter(),
            self::MODE_DROP => throw new IrreversibleException("DROP TABLE holds no definition of {$this->name}, so it cannot be reversed."),
            default => throw new IrreversibleException("TRUNCATE TABLE holds none of the rows it removes from {$this->name}, so it cannot be reversed."),
        };
    }

    /**
     * Render the statements the table takes on a dialect, in the order they run.
     *
     * They are one where the engine takes the whole table in one statement, as MariaDB does a CREATE
     * TABLE. The PostgreSQL and SQLite dialects create each index after the table, with a `CREATE
     * INDEX` of its own, and give an ALTER TABLE operation a statement of its own where the engine
     * takes it in no other: a rename on PostgreSQL, every operation on SQLite. PostgreSQL gives each
     * comment a `COMMENT ON` of its own, after the statement that defines what it describes, and the
     * validations beside each other an ALTER TABLE of their own, which lets the table be written. A
     * change of a column's type and one of a generated column's expression get an ALTER TABLE each, as
     * PostgreSQL can fail to run the two in one, and the constraints added go with the expression. A
     * column that changes there in its comment alone, by the definition it had, gets no ALTER TABLE.
     * MariaDB's starts a new ALTER TABLE at an operation MariaDB refuses beside one before it, and
     * renames the table last, in one of its own, as MariaDB can lose the table's foreign keys
     * otherwise. An operation after a table's rename names the table as renamed, in the schema it was in.
     *
     * @return list<string>
     */
    public function toStatements(Dialect $dialect): array
    {
        return $dialect->renderTableStatements($this);
    }

    /**
     * The ALTER TABLE that undoes this one: each operation undone, the last first, on the table by
     * the name this one leaves it with.
     */
    private function reverseAlter(): static
    {
        $name = $this->name;
        $undone = [];
        foreach ($this->alterOperations as $operation) {
            $undone[] = self::undo($operation, $name);
            if ($operation['type'] === 'RENAME TO') {
                $name = self::renamed($name, $operation['name']);
            }
        }

        // A table checks an index that names its table against its own name before any rename, and
        // the reverse starts where this one leaves the table: an index named for it moves with it.
        foreach ($undone as $operation) {
            if (isset($operation['index']) && $operation['index']->table !== '') {
                $operation['index']->table($name);
            }
        }

        $reversed = static::alter($name)->lock($this->lock)->algorithm($this->algorithm);
        $reversed->alterOperations = array_reverse($undone);

        return $reversed;
    }

    /**
     * The operation that undoes one, on the table by the name it has before it.
     *
     * @param AlterOperation $operation
     *
     * @return (
     *     array{type: 'ADD COLUMN', column: Column}
     *     | array{type: 'DROP COLUMN', name: string, column: Column}
     *     | array{type: 'ADD INDEX', index: Index}
     *     | array{type: 'DROP INDEX', name: string, index: Index}
     *     | array{type: 'ADD CONSTRAINT', constraint: Constraint}
     *     | array{type: 'DROP CONSTRAINT', name: string, constraint: Constraint}
     *     | array{type: 'VALIDATE CONSTRAINT', name: string}
     *     | array{type: 'RENAME COLUMN', old: string, new: string}
     *     | array{type: 'RENAME TO', name: string}
     *     | array{type: 'MODIFY COLUMN', column: Column, from: Column}
     *     | array{type: 'COMMENT', comment: string, from: string}
     *     | array{type: 'CHARSET', charset: string, collation: null|string, from: string, fromCollation: null|string}
     * )
     *
     * @throws IrreversibleException where the operation does not hold what undoing it takes
     */
    private static function undo(array $operation, string $name): array
    {
        return match ($operation['type']) {
            'ADD COLUMN' => ['type' => 'DROP COLUMN', 'name' => $operation['column']->name, 'column' => clone $operation['column']],
            'DROP COLUMN' => isset($operation['column'])
                ? ['type' => 'ADD COLUMN', 'column' => clone $operation['column']]
                : throw new IrreversibleException("dropColumn() holds no definition of {$operation['name']} to add it back; give it the Column."),
            'ADD INDEX' => ['type' => 'DROP INDEX', 'name' => $operation['index']->name, 'index' => self::flipped($operation['index'])],
            'DROP INDEX' => isset($operation['index']) && $operation['index']->mode === Index::MODE_CREATE
                ? ['type' => 'ADD INDEX', 'index' => self::flipped($operation['index'])]
                : throw new IrreversibleException("dropIndex() holds no definition of {$operation['name']} to create it again; give it the Index, from Index::create()."),
            'ADD CONSTRAINT' => $operation['constraint'] instanceof Constraint && $operation['constraint']->name !== ''
                ? ['type' => 'DROP CONSTRAINT', 'name' => $operation['constraint']->name, 'constraint' => clone $operation['constraint']]
                : throw new IrreversibleException("A constraint added to {$name} with no name cannot be dropped by one; name it."),
            'DROP CONSTRAINT' => isset($operation['constraint'])
                ? ['type' => 'ADD CONSTRAINT', 'constraint' => clone $operation['constraint']]
                : throw new IrreversibleException("dropConstraint() holds no definition of {$operation['name']} to add it back; give it the constraint."),
            'VALIDATE CONSTRAINT' => $operation,
            'RENAME COLUMN' => ['type' => 'RENAME COLUMN', 'old' => $operation['new'], 'new' => $operation['old']],
            'RENAME TO' => ['type' => 'RENAME TO', 'name' => Name::isQualified($operation['name']) ? $name : Name::unqualified($name)],
            'MODIFY COLUMN' => isset($operation['from'])
                ? ['type' => 'MODIFY COLUMN', 'column' => clone $operation['from'], 'from' => clone $operation['column']]
                : throw new IrreversibleException("modifyColumn() holds {$operation['column']->name} as it will be, not as it was, so it cannot be reversed; give it the Column it was, as from."),
            'COMMENT' => isset($operation['from'])
                ? ['type' => 'COMMENT', 'comment' => $operation['from'], 'from' => $operation['comment']]
                : throw new IrreversibleException("comment() holds the comment of {$name} as it will be, not as it was, so it cannot be reversed; give it the comment it was, as from."),
            'CHARSET' => $operation['from'] !== null
                ? ['type' => 'CHARSET', 'charset' => $operation['from'], 'collation' => $operation['fromCollation'], 'from' => $operation['charset'], 'fromCollation' => $operation['collation']]
                : throw new IrreversibleException("charset() holds the character set of {$name} as it will be, not as it was, so it cannot be reversed; give it the one it was, as from."),
        };
    }

    /** A copy of the index with its guard turned the other way: `IF NOT EXISTS` for `IF EXISTS`, and back. */
    private static function flipped(Index $index): Index
    {
        return (clone $index)->ifExists($index->ifNotExists)->ifNotExists($index->ifExists);
    }

    /**
     * The table's name after a rename, by the rule {@see TableRenderer} names it by: a new name that
     * names no schema keeps the table in the one it was in.
     */
    private static function renamed(string $name, string $new): string
    {
        return Name::isQualified($name) && !Name::isQualified($new) ? Name::qualifier($name) . '.' . $new : $new;
    }

    private function ensureMode(string $mode, string $factoryHint): void
    {
        if ($this->mode !== $mode) {
            throw new InvalidArgumentException(
                "This method is only available in {$mode} mode. Use Table::{$factoryHint}()."
            );
        }
    }

    /**
     * Copy the lists along with the builder, so that changing the copy leaves the original alone.
     *
     * The lists are collection objects, which PHP's own clone would share between the two.
     */
    public function __clone(): void
    {
        $this->columns = clone $this->columns;
        $this->indexes = clone $this->indexes;
        $this->constraints = clone $this->constraints;
    }

    /** Render this table statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderTable($this);
    }
}
