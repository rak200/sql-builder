<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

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
     * One, here and on any dialect whose engine takes an index inside the table and an ALTER TABLE
     * operation beside any other. A dialect whose engine does not says so through
     * {@see indexesApart()} and {@see standsAlone()}. An index then becomes a `CREATE INDEX` of its
     * own, after the table it is part of, or in its place among the operations of an ALTER TABLE, and
     * it carries the table's `IF NOT EXISTS`. An operation that stands alone gets an ALTER TABLE of its
     * own, and the operations keep their order. A statement after a rename of the table names it as
     * renamed, in the schema it was in.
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
            'CREATE TABLE%s %s (%s)',
            $component->ifNotExists ? ' IF NOT EXISTS' : '',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name)),
            implode(', ', $parts)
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

    /** Whether the engine creates an index only with a `CREATE INDEX` of its own, never inside a table. */
    protected function indexesApart(): bool
    {
        return false;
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
     * Render ALTER TABLE, its operations in the order they were queued.
     *
     * A statement that adds an index `concurrently()` ends with `, LOCK=NONE`, the form MariaDB takes
     * it in, as it takes the index inside the table. It holds for the whole statement: MariaDB makes
     * every change of it while the table takes writes, or fails rather than lock the table.
     */
    protected function renderAlter(Table $component): string
    {
        if ($component->alterOperations === []) {
            throw new InvalidArgumentException('No ALTER TABLE operations defined.');
        }

        $sql = sprintf(
            'ALTER TABLE %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name))
        );
        $operations = array_map(
            fn (array $operation) => $this->renderAlterOperation($component, $operation),
            $component->alterOperations
        );

        return $sql . ' ' . implode(', ', $operations) . (self::addsConcurrently($component) ? ', LOCK=NONE' : '');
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
            'ADD CONSTRAINT' => sprintf('ADD %s', $this->dialect->renderExpression($operation['constraint'])),
            'DROP CONSTRAINT' => sprintf('DROP CONSTRAINT %s', $this->dialect->quoteIdentifier($operation['name'])),
            'ADD INDEX' => sprintf('ADD %s', $this->renderIndexDefinition($table, $operation['index'])),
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

    /**
     * CREATE TABLE, followed by a CREATE INDEX for each index where the engine takes none inside it.
     *
     * Each index is as new as its table, so it is built as it would be inside it: without
     * `CONCURRENTLY`, which PostgreSQL refuses inside a transaction, where the statements may run.
     *
     * @return list<string>
     */
    private function createStatements(Table $table): array
    {
        if (!$this->indexesApart()) {
            return [$this->render($table)];
        }

        $statements = [$this->render(new Table($table->name, $table->columns, null, $table->constraints)->ifNotExists($table->ifNotExists))];
        foreach ($table->indexes as $index) {
            $statements[] = $this->dialect->renderIndex(
                $this->indexOn($table, $table->name, $index)->ifNotExists($index->ifNotExists || $table->ifNotExists)->concurrently(false)
            );
        }

        return $statements;
    }

    /**
     * ALTER TABLE, split where the engine takes an index or an operation only in a statement of its
     * own.
     *
     * @return list<string>
     */
    private function alterStatements(Table $table): array
    {
        if ($table->alterOperations === []) {
            return [$this->render($table)];
        }

        $pieces = [];
        $name = $table->name;
        $group = null;
        foreach ($table->alterOperations as $operation) {
            if ($operation['type'] === 'ADD INDEX' && $this->indexesApart()) {
                $pieces[] = $this->indexOn($table, $name, $operation['index']);
                $group = null;
            } elseif ($this->standsAlone($operation)) {
                $pieces[] = $this->queue(Table::alter($name), $operation);
                $group = null;
            } elseif ($group === null) {
                $group = $this->queue(Table::alter($name), $operation);
                $pieces[] = $group;
            } else {
                $this->queue($group, $operation);
            }

            if ($operation['type'] === 'RENAME TO') {
                $name = $this->renamed($name, $operation['name']);
            }
        }

        return array_map(
            fn (Index|Table $piece): string => $piece instanceof Index ? $this->dialect->renderIndex($piece) : $this->render($piece),
            $pieces
        );
    }

    /**
     * The table's name after a rename. A new name that names no schema keeps the table in the one it
     * was in, as PostgreSQL keeps it in its schema and SQLite in its database.
     */
    private function renamed(string $name, string $new): string
    {
        $dot = strrpos($name, '.');

        return $dot === false || str_contains($new, '.') ? $new : substr($name, 0, $dot + 1) . $new;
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
            'MODIFY COLUMN' => $table->modifyColumn($operation['column']),
            'ADD INDEX' => $table->index($operation['index']),
            'ADD CONSTRAINT' => $table->constraint($operation['constraint']),
            'DROP COLUMN' => $table->dropColumn($operation['name']),
            'DROP CONSTRAINT' => $table->dropConstraint($operation['name']),
            'RENAME TO' => $table->renameTo($operation['name']),
            'RENAME COLUMN' => $table->renameColumn($operation['old'], $operation['new']),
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

    /** Whether an ALTER TABLE adds an index while the table takes writes. */
    private static function addsConcurrently(Table $table): bool
    {
        foreach ($table->alterOperations as $operation) {
            if ($operation['type'] === 'ADD INDEX' && $operation['index']->concurrently) {
                return true;
            }
        }

        return false;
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
        if ($index->table !== '' && $index->table !== $table->name) {
            throw new InvalidArgumentException(
                "Index {$index->name} belongs to table {$index->table}, not to {$table->name}."
            );
        }
    }
}
