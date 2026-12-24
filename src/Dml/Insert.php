<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * SQL INSERT statement builder.
 *
 * Supports literal VALUES (single or multi-row), `INSERT ... SELECT`, a row of defaults, plus
 * dialect extensions:
 * - **ON DUPLICATE KEY UPDATE** (MySQL / MariaDB) for upserts
 * - **RETURNING** (PostgreSQL, MariaDB, SQLite) to read inserted rows
 *
 * Rendering is delegated to a {@see Dialect}; per-vendor variations (e.g.
 * PostgreSQL rejecting `ON DUPLICATE KEY UPDATE`) live in dialect overrides.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Insert implements PreparableStatement
{
    use Composable;
    use SingleStatement;

    /** The refusal of a row source or a column list beside DEFAULT VALUES. */
    private const string DEFAULT_VALUES_ALONE = 'INSERT DEFAULT VALUES takes no columns, VALUES or SELECT.';

    /**
     * Target table name.
     */
    public private(set) string $table = '';

    /**
     * Optional explicit column list.
     *
     * @var string[]
     */
    public private(set) array $columns = [];

    /**
     * VALUES rows; each row is a list of normalised expressions.
     *
     * @var array<int, ExpressionInterface[]>
     */
    public private(set) array $rows = [];

    /**
     * The SELECT, or the set operation, whose rows an `INSERT ... SELECT` inserts; never beside VALUES
     * rows or DEFAULT VALUES.
     */
    public private(set) Select|Set|null $select = null;

    /**
     * Whether the statement inserts one row of every column's default, by {@see defaultValues()}.
     */
    public private(set) bool $defaultValues = false;

    /**
     * ON DUPLICATE KEY UPDATE assignments.
     *
     * @var array<string, ExpressionInterface>
     */
    public private(set) array $onDuplicateKey = [];

    /**
     * Portable upsert target columns, or null when neither `onConflict()` nor
     * `onConflictConstraint()` was called.
     *
     * Empty array means "no conflict columns": no target at all, or the constraint in
     * {@see $conflictConstraint}. MariaDB ignores the target entirely.
     *
     * @var null|string[]
     */
    public private(set) ?array $conflictColumns = null;

    /**
     * The constraint `onConflictConstraint()` named as the conflict target, or null.
     */
    public private(set) ?string $conflictConstraint = null;

    /**
     * DO UPDATE SET assignments, or null for DO NOTHING.
     *
     * @var null|array<string, ExpressionInterface>
     */
    public private(set) ?array $conflictUpdates = null;

    /**
     * Whether onConflict() resolved to DO NOTHING.
     */
    public private(set) bool $conflictDoNothing = false;

    /**
     * Optional WHERE predicate on the DO UPDATE action (Postgres-only).
     */
    public private(set) ?ExpressionInterface $conflictWhere = null;

    /**
     * RETURNING expressions.
     *
     * @var ExpressionInterface[]
     */
    public private(set) array $returning = [];

    /** Create a new empty INSERT builder. */
    public static function create(): self
    {
        return new self();
    }

    /** Set the target table name. */
    public function into(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Declare the column list, fixing the row arity for subsequent `values()` calls.
     *
     * @throws InvalidArgumentException when the statement inserts DEFAULT VALUES
     */
    public function columns(string ...$names): static
    {
        $this->refuseBesideDefaultValues();
        $this->columns = $names;

        return $this;
    }

    /**
     * Append one tuple to the `VALUES` clause.
     *
     * Scalars are wrapped in {@see Expression::val()}; pre-built
     * `ExpressionInterface` instances pass through.
     *
     * The values are positional. A named argument is refused: PHP hands named arguments over in
     * the order they are written, so none would be matched to its column.
     *
     * @throws InvalidArgumentException when the statement already has a SELECT
     *                                  source or DEFAULT VALUES, when a value is passed by name,
     *                                  or when the row arity disagrees with the declared columns /
     *                                  earlier rows
     */
    public function values(mixed ...$row): static
    {
        if (!array_is_list($row)) {
            throw new InvalidArgumentException('INSERT values() takes its values in column order; a named argument would not be matched to its column.');
        }

        if ($this->select !== null) {
            throw new InvalidArgumentException('INSERT cannot mix VALUES and SELECT.');
        }

        $this->refuseBesideDefaultValues();

        $expected = $this->expectedRowSize();
        if ($expected !== null && count($row) !== $expected) {
            throw new InvalidArgumentException(sprintf(
                'INSERT row has %d values, expected %d.',
                count($row),
                $expected
            ));
        }

        $this->rows[] = array_map(
            static fn (mixed $value): ExpressionInterface => $value instanceof ExpressionInterface ? $value : Expression::val($value),
            $row
        );

        return $this;
    }

    /**
     * Append one `VALUES` row for each record, a map of column to value, taking the columns from
     * the keys rather than from the order of the values.
     *
     * The first record sets the column list when the statement has none, in the order of its keys.
     * Every record must then hold exactly the listed columns, in any order, and its values go in
     * the list's order, so that two records whose keys come in different orders still fill the same
     * columns. Each value is read as {@see values()} reads one. No record adds no row, and a record
     * it refuses leaves the statement as it was, the records before it included.
     *
     * The keys are names, which a request may not choose: a record built from one inserts
     * whatever columns it names.
     *
     * @param iterable<array<string, mixed>> $records each row to insert, keyed by column
     *
     * @throws InvalidArgumentException when a record is empty, has a key that is not a column's
     *                                  name, or holds other columns than the list; when earlier rows
     *                                  were given by position with no column list; or wherever
     *                                  {@see values()} refuses a row
     */
    public function rows(iterable $records): static
    {
        $columns = $this->columns;
        $rows = [];

        foreach ($records as $record) {
            if ($record === []) {
                throw new InvalidArgumentException('rows() takes each record as a map of column to value, and one is empty: defaultValues() inserts a row of every column\'s default.');
            }

            foreach (array_keys($record) as $key) {
                if (!is_string($key)) {
                    throw new InvalidArgumentException("rows() takes each record as a map of column to value, and key {$key} is not a column's name.");
                }
            }

            if ($columns === []) {
                if ($this->rows !== []) {
                    throw new InvalidArgumentException('rows() takes the columns from the keys, and the statement already has rows given by position with no column list: name the columns with columns() first.');
                }

                $columns = array_keys($record);
            }

            $held = array_keys($record);
            $listed = $columns;
            sort($held);
            sort($listed);
            if ($held !== $listed) {
                throw new InvalidArgumentException(sprintf(
                    'A record holds %s, and the statement inserts %s: rows() takes every record with exactly those columns, in any order.',
                    implode(', ', array_keys($record)),
                    implode(', ', $columns)
                ));
            }

            $rows[] = array_map(static fn (string $column): mixed => $record[$column], $columns);
        }

        foreach ($rows as $row) {
            $this->values(...$row);
        }
        $this->columns = $columns;

        return $this;
    }

    /**
     * Set a SELECT statement, or a set operation, as the row source (`INSERT INTO ... SELECT ...`).
     *
     * @throws InvalidArgumentException when the statement already has VALUES rows or DEFAULT VALUES
     */
    public function select(Select|Set $query): static
    {
        if ($this->rows !== []) {
            throw new InvalidArgumentException('INSERT cannot mix VALUES and SELECT.');
        }

        $this->refuseBesideDefaultValues();
        $this->select = $query;

        return $this;
    }

    /**
     * Insert one row of every column's default: `DEFAULT VALUES`, or `() VALUES ()` on MariaDB,
     * which has no `DEFAULT VALUES`.
     *
     * @throws InvalidArgumentException when the statement already has a column list, VALUES rows
     *                                  or a SELECT source
     */
    public function defaultValues(): static
    {
        if ($this->columns !== [] || $this->rows !== [] || $this->select !== null) {
            throw new InvalidArgumentException(self::DEFAULT_VALUES_ALONE);
        }

        $this->defaultValues = true;

        return $this;
    }

    /**
     * Add a `ON DUPLICATE KEY UPDATE column = value` clause (MySQL / MariaDB).
     *
     * For portable upsert behaviour use {@see onConflict()} instead — the
     * MariaDB dialect translates that to this syntax automatically.
     */
    public function onDuplicateKeyUpdate(string $column, mixed $value): static
    {
        $this->onDuplicateKey[$column] = $value instanceof ExpressionInterface
            ? $value
            : Expression::val($value);

        return $this;
    }

    /**
     * Declare the conflict target for a portable upsert.
     *
     * Follow with {@see doUpdate()} or {@see doNothing()} to specify the
     * resolution. Render-time the dialect translates to its native form:
     * `ON CONFLICT (...) DO UPDATE` on Postgres/default, `ON DUPLICATE KEY
     * UPDATE` on MariaDB / MySQL.
     *
     * @param string|string[] $columns conflict target column(s); pass `[]` to
     *                                 omit the target list (Postgres infers a
     *                                 primary-key conflict)
     */
    public function onConflict(array|string $columns = []): static
    {
        $this->conflictColumns = is_array($columns) ? array_values($columns) : [$columns];
        $this->conflictConstraint = null;

        return $this;
    }

    /**
     * Declare a named constraint as the conflict target: `ON CONFLICT ON CONSTRAINT name`.
     *
     * Follow with {@see doUpdate()} or {@see doNothing()}, as after {@see onConflict()}. Only
     * PostgreSQL names a constraint there; the MariaDB and SQLite dialects refuse it with
     * `UnsupportedFeatureException`.
     *
     * @param string $name the constraint's name, quoted whole as one identifier
     */
    public function onConflictConstraint(string $name): static
    {
        $this->conflictColumns = [];
        $this->conflictConstraint = $name;

        return $this;
    }

    /**
     * Resolve a previously-declared `onConflict()` to a SET-based update.
     *
     * @param array<string, mixed> $assignments column-to-value map; scalars
     *                                          are wrapped in {@see Expression::val()}
     *
     * @throws InvalidArgumentException when called before {@see onConflict()} or
     *                                  {@see onConflictConstraint()}
     */
    public function doUpdate(array $assignments): static
    {
        if ($this->conflictColumns === null) {
            throw new InvalidArgumentException('doUpdate() requires a prior onConflict() or onConflictConstraint() call.');
        }
        $this->conflictDoNothing = false;
        $this->conflictUpdates = [];
        foreach ($assignments as $column => $value) {
            $this->conflictUpdates[$column] = $value instanceof ExpressionInterface
                ? $value
                : Expression::val($value);
        }

        return $this;
    }

    /**
     * Resolve a previously-declared `onConflict()` to ignore the conflicting row.
     *
     * Renders `ON CONFLICT ... DO NOTHING`. MariaDB has none, and is given an `ON DUPLICATE KEY
     * UPDATE` that sets one column to itself, which leaves the existing row as it was.
     *
     * @throws InvalidArgumentException when called before {@see onConflict()} or
     *                                  {@see onConflictConstraint()}
     */
    public function doNothing(): static
    {
        if ($this->conflictColumns === null) {
            throw new InvalidArgumentException('doNothing() requires a prior onConflict() or onConflictConstraint() call.');
        }
        $this->conflictDoNothing = true;
        $this->conflictUpdates = null;

        return $this;
    }

    /**
     * Filter the `DO UPDATE` action by a predicate (Postgres-only).
     *
     * @throws InvalidArgumentException when called outside a `doUpdate()` chain
     */
    public function onConflictWhere(ExpressionInterface $condition): static
    {
        if ($this->conflictUpdates === null || $this->conflictDoNothing) {
            throw new InvalidArgumentException('onConflictWhere() applies only to doUpdate() resolutions.');
        }
        $this->conflictWhere = $condition;

        return $this;
    }

    /**
     * Append `RETURNING` expressions (PostgreSQL, MariaDB ≥ 10.5, SQLite ≥ 3.35).
     *
     * Strings become column expressions; pre-built expressions pass through.
     */
    public function returning(ExpressionInterface|string ...$expressions): static
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression instanceof ExpressionInterface
                ? $expression
                : Expression::col($expression);
        }

        return $this;
    }

    /**
     * Split the `VALUES` rows into statements of at most `$rows` rows each, for an insert too large
     * for one: each is a copy of this statement with its share of the rows, in order, and a statement
     * with no row gives none.
     *
     * A prepared statement binds one placeholder for each value, and an engine takes only so many
     * in one: 65,535 on PostgreSQL and on MariaDB when PDO prepares on the server, and as many as
     * SQLite was built for. PDO's emulated prepares send the values inline, which bounds them by the
     * size of the statement instead.
     *
     * @param int $rows the most rows a statement holds, from 1
     *
     * @return list<static>
     *
     * @throws InvalidArgumentException when `$rows` is below 1, or when the statement inserts the
     *                                  rows of a SELECT or DEFAULT VALUES, which hold no rows to split
     */
    public function chunk(int $rows): array
    {
        if ($rows < 1) {
            throw new InvalidArgumentException('A chunk holds 1 row or more.');
        }

        if ($this->select !== null) {
            throw new InvalidArgumentException('chunk() splits VALUES rows, and the statement inserts the rows of a SELECT.');
        }

        if ($this->defaultValues) {
            throw new InvalidArgumentException('chunk() splits VALUES rows, and the statement inserts DEFAULT VALUES.');
        }

        $chunks = [];
        foreach (array_chunk($this->rows, $rows) as $share) {
            $chunk = clone $this;
            $chunk->rows = $share;
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * Render this statement with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderInsert($this);
    }

    /**
     * Render this statement in bind mode for the given dialect.
     *
     * @param Dialect $dialect the dialect to render with
     */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderInsert($this), $dialect);
    }

    /**
     * Refuse a row source or a column list once the statement inserts DEFAULT VALUES.
     *
     * @throws InvalidArgumentException when it does
     */
    private function refuseBesideDefaultValues(): void
    {
        if ($this->defaultValues) {
            throw new InvalidArgumentException(self::DEFAULT_VALUES_ALONE);
        }
    }

    /** @return null|int Expected number of values per row, or null when neither columns nor prior rows are set. */
    private function expectedRowSize(): ?int
    {
        if ($this->columns !== []) {
            return count($this->columns);
        }
        if ($this->rows !== []) {
            return count($this->rows[0]);
        }

        return null;
    }

    /**
     * Render this statement in the default dialect.
     *
     * @throws InvalidArgumentException when the target table or value source is missing
     */
    public function __toString(): string
    {
        return Dialect::default()->renderInsert($this);
    }
}
