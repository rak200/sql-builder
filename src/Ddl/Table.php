<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Table builder.
 *
 * Builds SQL `CREATE TABLE`, `ALTER TABLE`, `DROP TABLE` and `TRUNCATE TABLE`
 * statements using a fluent interface. CREATE-mode columns, indexes, and
 * constraints are stored in vectors; ALTER mode collects an ordered list of
 * operations; DROP and TRUNCATE carry the relevant SQL modifiers
 * (`IF EXISTS`, `CASCADE`/`RESTRICT`, `RESTART IDENTITY`).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 *
 * @phpstan-type AlterOperation (
 *     array{type: 'ADD COLUMN', column: Column}
 *     | array{type: 'MODIFY COLUMN', column: Column}
 *     | array{type: 'ADD INDEX', index: Index}
 *     | array{type: 'ADD CONSTRAINT', constraint: ExpressionInterface}
 *     | array{type: 'DROP COLUMN', name: string}
 *     | array{type: 'DROP CONSTRAINT', name: string}
 *     | array{type: 'RENAME TO', name: string}
 *     | array{type: 'RENAME COLUMN', old: string, new: string}
 * )
 */
class Table implements ExpressionInterface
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
     * `IF EXISTS` modifier (DROP) / `IF NOT EXISTS` (reserved for CREATE).
     */
    public private(set) bool $ifExists = false;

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
     */
    public function __construct(
        /** The table name. */
        public private(set) string $name,
        ?Vector $columns = null,
        ?Vector $indexes = null,
        ?Vector $constraints = null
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

    /** Queue a `DROP COLUMN` (ALTER mode only). */
    public function dropColumn(string $columnName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'DROP COLUMN', 'name' => $columnName];

        return $this;
    }

    /** Queue a `MODIFY COLUMN` with a new column definition (ALTER mode only). */
    public function modifyColumn(Column $column): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'MODIFY COLUMN', 'column' => $column];

        return $this;
    }

    /** Queue a `RENAME COLUMN old TO new` (ALTER mode only). */
    public function renameColumn(string $oldName, string $newName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'RENAME COLUMN', 'old' => $oldName, 'new' => $newName];

        return $this;
    }

    /** Queue a `RENAME TO new_name` for the whole table (ALTER mode only). */
    public function renameTo(string $newName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'RENAME TO', 'name' => $newName];

        return $this;
    }

    /** Add a constraint (PK/UK/FK/CHECK). In ALTER mode queues `ADD CONSTRAINT`. */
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

    /** Queue a `DROP CONSTRAINT name` (ALTER mode only). */
    public function dropConstraint(string $constraintName): static
    {
        $this->ensureMode(self::MODE_ALTER, 'alter');
        $this->alterOperations[] = ['type' => 'DROP CONSTRAINT', 'name' => $constraintName];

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
