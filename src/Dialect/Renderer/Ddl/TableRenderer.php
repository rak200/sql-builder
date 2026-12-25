<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use Closure;
use InvalidArgumentException;
use LogicException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Constraint;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * Renders a {@see Table} as `CREATE TABLE`, `ALTER TABLE`, `DROP TABLE`
 * or `TRUNCATE TABLE` based on the builder's mode, and as the statements
 * the table takes ({@see renderStatements()}) where its engine takes it in
 * more than one.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /**
     * Render the statements the table takes, in the order they run.
     *
     * One, here and on any dialect whose engine takes an index and a comment inside the table and an
     * ALTER TABLE operation beside any other. A dialect whose engine does not says so through
     * {@see indexesApart()}, {@see commentsApart()}, {@see standsAlone()} and {@see apartFrom()}. An index then becomes a
     * `CREATE INDEX` of its own, after the table it is part of, or in its place among the operations of
     * an ALTER TABLE, and it carries the table's `IF NOT EXISTS`; an index dropped there becomes a
     * `DROP INDEX` of its own, in its place. A comment becomes a `COMMENT ON` of its own, after the
     * statement that defines what it describes, and before the indexes of a new table. An operation
     * that stands alone gets an ALTER TABLE of its own, and one the engine takes only apart from an
     * operation before it starts the next. The operations keep their order, but where
     * {@see inOrder()} gives them another. A statement after a rename of the table names it as
     * renamed, in the schema it was in. The operations that share an ALTER TABLE render through
     * {@see renderAlterTables()}, which can give one operation to more than one. Each ALTER TABLE carries
     * the table's `lock()` and `algorithm()`, which {@see checkClauses()} refuses first where the engine
     * has neither.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException if an index drops, or belongs to another table, or an ALTER TABLE has no operation
     */
    public function renderStatements(Table $component): array
    {
        return match ($component->mode) {
            Table::MODE_CREATE => $this->createStatements($component),
            Table::MODE_ALTER => $this->alterStatements($component),
            default => [$this->render($component)],
        };
    }

    /** Render a CREATE, ALTER, DROP or TRUNCATE TABLE statement. */
    public function render(Table $component): string
    {
        return match ($component->mode) {
            Table::MODE_CREATE => $this->renderCreate($component),
            Table::MODE_ALTER => $this->renderAlter($component),
            Table::MODE_DROP => $this->renderDrop($component),
            Table::MODE_TRUNCATE => $this->renderTruncate($component),
            default => throw new InvalidArgumentException(
                "Unsupported table mode: {$component->mode}"
            ),
        };
    }

    protected function renderCreate(Table $component): string
    {
        $parts = [];

        foreach ($component->columns as $column) {
            $parts[] = $this->dialect->renderColumn($column);
        }

        foreach ($component->constraints as $constraint) {
            $parts[] = $this->dialect->renderExpression($constraint);
        }

        foreach ($component->indexes as $index) {
            $parts[] = $this->renderIndexDefinition($component, $index);
        }

        return sprintf(
            'CREATE TABLE%s %s (%s)%s%s',
            $component->ifNotExists ? ' IF NOT EXISTS' : '',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name)),
            implode(', ', $parts),
            $component->charset === null ? '' : ' ' . $this->renderCharset($component, $component->charset, $component->collation),
            $component->comment === null ? '' : ' ' . $this->renderComment($component, $component->comment)
        );
    }

    /**
     * Render an index as part of a table definition, through {@see Dialect::renderIndexDefinition()},
     * which renders it as the dialect renders its CREATE INDEX.
     *
     * `CREATE TABLE` and `ALTER TABLE ... ADD` share this form, so a table renders as one statement
     * and its indexes need no `table()` of their own. An index that is not a CREATE, or that names
     * another table, cannot be part of this one.
     *
     * @throws InvalidArgumentException if the index drops, or belongs to another table
     */
    protected function renderIndexDefinition(Table $table, Index $index): string
    {
        $this->checkIndex($table, $index);

        return $this->dialect->renderIndexDefinition($index, $table);
    }

    /**
     * `DROP INDEX [IF EXISTS] name`, the form MariaDB takes among the operations of ALTER TABLE, with
     * the guard of the index given to {@see Table::dropIndex()}, and its name quoted whole.
     *
     * @throws InvalidArgumentException    if the index belongs to another table
     * @throws UnsupportedFeatureException for an index that drops with `CASCADE`, which this form has no room for
     */
    protected function renderIndexDrop(Table $table, string $name, ?Index $index): string
    {
        if ($index !== null) {
            self::checkOwner($table, $index);
        }

        if ($index?->cascade === true) {
            throw new UnsupportedFeatureException("DROP INDEX inside ALTER TABLE takes no CASCADE, so {$name} cannot drop with one.");
        }

        return 'DROP INDEX' . ($index?->ifExists === true ? ' IF EXISTS' : '') . ' ' . $this->dialect->quoteSingleIdentifier($name);
    }

    /** Whether the engine creates an index only with a `CREATE INDEX` of its own, never inside a table. */
    protected function indexesApart(): bool
    {
        return false;
    }

    /** Whether the engine keeps a comment only through a `COMMENT ON` of its own, never inside a table. */
    protected function commentsApart(): bool
    {
        return false;
    }

    /**
     * The table option that gives the table its comment, `COMMENT 'text'`, which MariaDB takes after
     * the definitions of CREATE TABLE and among the operations of ALTER TABLE.
     */
    protected function renderComment(Table $table, string $comment): string
    {
        return 'COMMENT ' . $this->dialect->quoteValue($comment);
    }

    /**
     * The table option that gives the table its default character set and collation, `CHARACTER SET name
     * COLLATE name`, which MariaDB takes where it takes a comment.
     */
    protected function renderCharset(Table $table, string $charset, ?string $collation): string
    {
        return 'CHARACTER SET ' . $this->dialect->quoteSingleIdentifier($charset) . ($collation === null ? '' : ' COLLATE ' . $this->dialect->quoteIdentifier($collation));
    }

    /** The copy of a CREATE TABLE, given the character set and the collation of the one it copies. */
    protected static function charsetOf(Table $table, Table $copy): Table
    {
        return $table->charset === null ? $copy : $copy->charset($table->charset, $table->collation);
    }

    /**
     * Whether the engine takes an ALTER TABLE operation only as the one operation of its statement.
     *
     * @param AlterOperation $operation
     */
    protected function standsAlone(array $operation): bool
    {
        return false;
    }

    /**
     * Whether the engine refuses the operation in one ALTER TABLE beside an operation queued before it
     * there, so that it starts the next ALTER TABLE, which the operations after it join.
     *
     * @param list<AlterOperation> $queued    the operations of the ALTER TABLE so far, in order
     * @param AlterOperation       $operation
     */
    protected function apartFrom(array $queued, array $operation): bool
    {
        return false;
    }

    /**
     * Refuse the `lock()` or the `algorithm()` of an ALTER TABLE where the engine has no such clause.
     *
     * It is asked of the whole ALTER TABLE before it is split, as well as of each one rendered: an
     * index or a comment alone splits into statements that are no ALTER TABLE, and would lose the
     * clause without a word.
     */
    protected function checkClauses(Table $table): void {}

    /**
     * Whether something of a column stays the same through a change of it, as `$same` finds in the
     * definition the column had.
     *
     * A definition the change does not give says nothing of that, and neither does one the dialect
     * refuses to write, such as an `INT(11)` on PostgreSQL. The answer is then no, so that the change is
     * written whole and never refused for what the column was.
     *
     * @param Closure(Column): bool $same
     */
    protected static function stays(?Column $from, Closure $same): bool
    {
        try {
            return $from !== null && $same($from);
        } catch (LogicException|UnsupportedFeatureException) {
            return false;
        }
    }

    /**
     * The operations of an ALTER TABLE in the order its statements run them, which is the order they
     * were queued in.
     *
     * @return list<AlterOperation>
     */
    protected function inOrder(Table $table): array
    {
        return $table->alterOperations;
    }

    /**
     * Render ALTER TABLE, its operations in the order they were queued, and then the clauses that hold
     * for all of them ({@see clauses()}).
     */
    protected function renderAlter(Table $component): string
    {
        $this->checkClauses($component);

        if ($component->alterOperations === []) {
            throw new InvalidArgumentException('No ALTER TABLE operations defined.');
        }

        return $this->renderChanges($component, array_map(
            fn (array $operation) => $this->renderAlterOperation($component, $operation),
            $component->alterOperations
        ));
    }

    /**
     * Render the ALTER TABLE statements of operations that {@see renderStatements()} keeps together, in
     * the order they run: one, unless the engine cannot run in one what the operations change.
     *
     * @return list<string>
     */
    protected function renderAlterTables(Table $alter): array
    {
        return [$this->render($alter)];
    }

    /**
     * Render `ALTER TABLE name` with the changes given, each as it is written there.
     *
     * @param list<string> $changes
     */
    protected function renderChanges(Table $alter, array $changes): string
    {
        return sprintf(
            'ALTER TABLE %s %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($alter->name)),
            implode(', ', [...$changes, ...self::clauses($alter)])
        );
    }

    /**
     * Render one queued ALTER TABLE operation.
     *
     * @param AlterOperation $operation
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        return match ($operation['type']) {
            'ADD COLUMN' => sprintf('ADD COLUMN %s', $this->dialect->renderColumn($operation['column'])),
            'DROP COLUMN' => sprintf('DROP COLUMN %s', $this->dialect->quoteIdentifier($operation['name'])),
            'MODIFY COLUMN' => sprintf('MODIFY COLUMN %s', $this->dialect->renderColumn($operation['column'])),
            'RENAME COLUMN' => sprintf(
                'RENAME COLUMN %s TO %s',
                $this->dialect->quoteIdentifier($operation['old']),
                $this->dialect->quoteIdentifier($operation['new'])
            ),
            'RENAME TO' => sprintf(
                'RENAME TO %s',
                $this->dialect->quoteIdentifier($this->dialect->resolveTableName($operation['name']))
            ),
            'ADD CONSTRAINT' => sprintf('ADD %s%s', $this->dialect->renderExpression($operation['constraint']), self::isNotValid($operation['constraint']) ? ' NOT VALID' : ''),
            'VALIDATE CONSTRAINT' => sprintf('VALIDATE CONSTRAINT %s', $this->dialect->quoteIdentifier($operation['name'])),
            'DROP CONSTRAINT' => sprintf('DROP CONSTRAINT %s', $this->dialect->quoteIdentifier($operation['name'])),
            'ADD INDEX' => sprintf('ADD %s', $this->renderIndexDefinition($table, $operation['index'])),
            'DROP INDEX' => $this->renderIndexDrop($table, $operation['name'], $operation['index'] ?? null),
            'COMMENT' => $this->renderComment($table, $operation['comment']),
            'CHARSET' => $this->renderCharset($table, $operation['charset'], $operation['collation']),
            default => throw new InvalidArgumentException('Unsupported ALTER TABLE operation: ' . $operation['type']),
        };
    }

    protected function renderDrop(Table $component): string
    {
        $ifExists = $component->ifExists ? ' IF EXISTS' : '';
        $sql = sprintf(
            'DROP TABLE%s %s',
            $ifExists,
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name))
        );

        if ($component->cascade) {
            $sql .= ' CASCADE';
        } elseif ($component->restrict) {
            $sql .= ' RESTRICT';
        }

        return $sql;
    }

    protected function renderTruncate(Table $component): string
    {
        $sql = sprintf(
            'TRUNCATE TABLE %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name))
        );

        if ($component->restartIdentity) {
            $sql .= ' RESTART IDENTITY';
        } elseif ($component->continueIdentity) {
            $sql .= ' CONTINUE IDENTITY';
        }

        if ($component->cascade) {
            $sql .= ' CASCADE';
        } elseif ($component->restrict) {
            $sql .= ' RESTRICT';
        }

        return $sql;
    }

    /** Whether a constraint is one an ALTER TABLE adds `NOT VALID`, without checking the rows the table holds. */
    protected static function isNotValid(ExpressionInterface $constraint): bool
    {
        return $constraint instanceof Constraint && $constraint->notValid;
    }

    /**
     * The table's name after a rename. A new name that names no schema keeps the table in the one it
     * was in, as PostgreSQL keeps it in its schema, SQLite in its database, and the MariaDB dialects
     * under its prefix or in its database.
     */
    protected function renamed(string $name, string $new): string
    {
        return Name::isQualified($name) && !Name::isQualified($new) ? Name::qualifier($name) . '.' . $new : $new;
    }

    /**
     * CREATE TABLE, followed by a COMMENT ON for each comment and a CREATE INDEX for each index where
     * the engine takes none inside it.
     *
     * Each index is as new as its table, so it is built as it would be inside it: without
     * `CONCURRENTLY`, which PostgreSQL refuses inside a transaction, where the statements may run.
     *
     * @return list<string>
     */
    private function createStatements(Table $table): array
    {
        if (!$this->indexesApart() && !$this->commentsApart()) {
            return [$this->render($table)];
        }

        $statements = [$this->render(self::charsetOf($table, new Table(
            $table->name,
            $this->commentsApart() ? Vector::of(Column::class, array_map(self::uncommented(...), $table->columns->toArray())) : $table->columns,
            $this->indexesApart() ? null : $table->indexes,
            $table->constraints,
            $this->commentsApart() ? null : $table->comment
        )->ifNotExists($table->ifNotExists)))];

        if ($this->commentsApart()) {
            array_push($statements, ...$this->commentsOn($table->name, $table->comment, $table->columns->toArray()));
        }

        foreach ($this->indexesApart() ? $table->indexes : [] as $index) {
            $statements[] = $this->dialect->renderIndex(
                $this->indexOn($table, $table->name, $index)->ifNotExists($index->ifNotExists || $table->ifNotExists)->concurrently(false)
            );
        }

        return $statements;
    }

    /**
     * ALTER TABLE, split where the engine takes an index, a comment or an operation only in a statement
     * of its own.
     *
     * A comment follows the ALTER TABLE that holds the operation it came with, and that ALTER TABLE goes
     * on taking the operations after it, so that no comment splits one in two. The comment names the
     * table and the column as the operation does, which holds as long as a rename stands alone, as it
     * does on PostgreSQL. A column that changes in its comment alone gets the comment's statement and no
     * ALTER TABLE, which would close the table to its readers for nothing.
     *
     * @return list<string>
     */
    private function alterStatements(Table $table): array
    {
        if ($table->alterOperations === []) {
            return [$this->render($table)];
        }

        $this->checkClauses($table);

        $pieces = [];
        $name = $table->name;
        $group = null;
        foreach ($this->inOrder($table) as $operation) {
            $comments = [];
            if ($this->commentsApart()) {
                $comments = $this->commentsOf($name, $operation);
                $operation = self::withoutComment($operation);
                if ($operation['type'] === 'COMMENT' || ($comments !== [] && $this->keepsDefinition($operation))) {
                    array_push($pieces, ...$comments);

                    continue;
                }
            }

            if ($operation['type'] === 'ADD INDEX' && $this->indexesApart()) {
                $pieces[] = $this->indexOn($table, $name, $operation['index']);
                $group = null;
            } elseif ($operation['type'] === 'DROP INDEX' && $this->indexesApart()) {
                $pieces[] = self::indexDropOn($table, $name, $operation['name'], $operation['index'] ?? null);
                $group = null;
            } elseif ($this->standsAlone($operation)) {
                $pieces[] = $this->queue(self::part($table, $name), $operation);
                $group = null;
            } elseif ($group === null || $this->apartFrom($group->alterOperations, $operation)) {
                $group = $this->queue(self::part($table, $name), $operation);
                $pieces[] = $group;
            } else {
                $this->queue($group, $operation);
            }

            if ($operation['type'] === 'RENAME TO') {
                $name = $this->renamed($name, $operation['name']);
            }

            array_push($pieces, ...$comments);
        }

        return array_merge(...array_map(
            fn (Index|string|Table $piece): array => match (true) {
                $piece instanceof Index => [$this->dialect->renderIndex($piece)],
                $piece instanceof Table => $this->renderAlterTables($piece),
                default => [$piece],
            },
            $pieces
        ));
    }

    /** An ALTER TABLE for some of the table's operations, by the name it has at that point, under its clauses. */
    private static function part(Table $table, string $name): Table
    {
        return Table::alter($name)->lock($table->lock)->algorithm($table->algorithm);
    }

    /**
     * The `COMMENT ON` statements for the comment of the table and those of the columns given, the
     * table's first, each naming the table by the name given.
     *
     * @param array<Column> $columns
     *
     * @return list<string>
     */
    private function commentsOn(string $name, ?string $comment, array $columns): array
    {
        $table = $this->dialect->quoteIdentifier($this->dialect->resolveTableName($name));
        $statements = $comment === null ? [] : ["COMMENT ON TABLE {$table} IS " . $this->dialect->quoteValue($comment)];
        foreach ($columns as $column) {
            if ($column->comment !== null) {
                $statements[] = "COMMENT ON COLUMN {$table}." . $this->dialect->quoteIdentifier($column->name) . ' IS ' . $this->dialect->quoteValue($column->comment);
            }
        }

        return $statements;
    }

    /**
     * The `COMMENT ON` statements an ALTER TABLE operation comes with: the table's, for a change to its
     * comment, and the column's, for one that adds or redefines a column with a comment.
     *
     * @param AlterOperation $operation
     *
     * @return list<string>
     */
    private function commentsOf(string $name, array $operation): array
    {
        return match ($operation['type']) {
            'COMMENT' => $this->commentsOn($name, $operation['comment'], []),
            'ADD COLUMN', 'MODIFY COLUMN' => $this->commentsOn($name, null, [$operation['column']]),
            default => [],
        };
    }

    /**
     * The operation with the comment taken off its column, which a `COMMENT ON` of its own gives it;
     * an operation on no column, as it is.
     *
     * @param AlterOperation $operation
     *
     * @return AlterOperation
     */
    private static function withoutComment(array $operation): array
    {
        return match ($operation['type']) {
            'ADD COLUMN' => ['type' => 'ADD COLUMN', 'column' => self::uncommented($operation['column'])],
            'MODIFY COLUMN' => [...$operation, 'column' => self::uncommented($operation['column'])],
            default => $operation,
        };
    }

    /**
     * Whether an operation whose comment is taken off gives a column the definition it had, as the
     * dialect writes the two.
     *
     * @param AlterOperation $operation
     */
    private function keepsDefinition(array $operation): bool
    {
        return $operation['type'] === 'MODIFY COLUMN' && self::stays(
            $operation['from'] ?? null,
            fn (Column $was): bool => $this->dialect->renderColumn(self::uncommented($was)) === $this->dialect->renderColumn($operation['column'])
        );
    }

    /** A copy of the column without its comment. */
    private static function uncommented(Column $column): Column
    {
        return (clone $column)->comment(null);
    }

    /**
     * Queue an operation on an ALTER TABLE through the method that queues it.
     *
     * @param AlterOperation $operation
     */
    private function queue(Table $table, array $operation): Table
    {
        return match ($operation['type']) {
            'ADD COLUMN' => $table->addColumn($operation['column']),
            'MODIFY COLUMN' => $table->modifyColumn($operation['column'], $operation['from'] ?? null),
            'ADD INDEX' => $table->index($operation['index']),
            'ADD CONSTRAINT' => $table->constraint($operation['constraint']),
            'DROP COLUMN' => $table->dropColumn($operation['column'] ?? $operation['name']),
            'DROP CONSTRAINT' => $table->dropConstraint($operation['constraint'] ?? $operation['name']),
            'VALIDATE CONSTRAINT' => $table->validateConstraint($operation['name']),
            'DROP INDEX' => $table->dropIndex($operation['index'] ?? $operation['name']),
            'RENAME TO' => $table->renameTo($operation['name']),
            'RENAME COLUMN' => $table->renameColumn($operation['old'], $operation['new']),
            'COMMENT' => $table->comment($operation['comment'], $operation['from'] ?? null),
            'CHARSET' => $table->charset($operation['charset'], $operation['collation'], $operation['from'], $operation['fromCollation']),
        };
    }

    /**
     * The index as a statement of its own: a copy, on the table by the name it has at that point.
     *
     * @throws InvalidArgumentException if the index drops, or belongs to another table
     */
    private function indexOn(Table $table, string $name, Index $index): Index
    {
        $this->checkIndex($table, $index);

        return (clone $index)->table($name);
    }

    /**
     * The drop of an index as a statement of its own, on the table by the name it has at that point,
     * with the guard, the `CONCURRENTLY` and the `CASCADE` of the index given.
     *
     * @throws InvalidArgumentException if the index belongs to another table
     */
    private static function indexDropOn(Table $table, string $name, string $index, ?Index $given): Index
    {
        if ($given !== null) {
            self::checkOwner($table, $given);
        }

        $drop = Index::drop($index)->table($name)->ifExists($given?->ifExists === true)->concurrently($given?->concurrently === true);

        return $given?->cascade === true ? $drop->cascade() : $drop;
    }

    /**
     * The clauses that end an ALTER TABLE, in the form MariaDB takes them, and hold for every change of
     * it: `ALGORITHM`, and `LOCK`, which is `NONE` where the statement adds or drops an index
     * `concurrently()`, as MariaDB takes the index inside the table.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException for an index added or dropped `concurrently()` under another lock
     */
    private static function clauses(Table $table): array
    {
        $index = self::concurrentIndex($table);
        if ($index !== null && $table->lock !== null && $table->lock !== AlterLock::None) {
            throw new InvalidArgumentException("Index {$index->name} is concurrently(), which is LOCK=NONE, and lock() names LOCK={$table->lock->value} for the same ALTER TABLE; drop one of the two.");
        }

        $lock = $index === null ? $table->lock : AlterLock::None;

        return [
            ...$table->algorithm === null ? [] : ["ALGORITHM={$table->algorithm->value}"],
            ...$lock === null ? [] : ["LOCK={$lock->value}"],
        ];
    }

    /** The first index an ALTER TABLE adds or drops while the table takes writes, or null for none. */
    private static function concurrentIndex(Table $table): ?Index
    {
        foreach ($table->alterOperations as $operation) {
            $index = match ($operation['type']) {
                'ADD INDEX' => $operation['index'],
                'DROP INDEX' => $operation['index'] ?? null,
                default => null,
            };
            if ($index?->concurrently === true) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Refuse an index that cannot be part of the table: one that drops, or names another table.
     *
     * @throws InvalidArgumentException if the index drops, or belongs to another table
     */
    private function checkIndex(Table $table, Index $index): void
    {
        if ($index->mode !== Index::MODE_CREATE) {
            throw new InvalidArgumentException(
                "Index {$index->name} drops an index, which a table definition cannot hold."
            );
        }

        self::checkOwner($table, $index);
    }

    /**
     * Refuse an index that names another table.
     *
     * @throws InvalidArgumentException if the index belongs to another table
     */
    private static function checkOwner(Table $table, Index $index): void
    {
        if ($index->table !== '' && $index->table !== $table->name) {
            throw new InvalidArgumentException(
                "Index {$index->name} belongs to table {$index->table}, not to {$table->name}."
            );
        }
    }
}
