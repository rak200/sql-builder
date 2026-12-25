<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite table renderer.
 *
 * - **CREATE TABLE** declares the columns of a primary key as {@see ColumnRenderer} declares a column
 *   that is one. {@see IndexRenderer} refuses an index inside it, which SQLite creates only with a
 *   statement of its own.
 * - **ALTER TABLE** takes one operation in SQLite, out of four: add, rename or drop a column, and
 *   rename the table. Any other is refused: SQLite's way there is to build a new table and copy the
 *   rows. So are a lock and an algorithm, as SQLite has no clause for either.
 * - **{@see Table::toStatements()}** gives an index a `CREATE INDEX` of its own, its drop a
 *   `DROP INDEX` of its own, and each operation an ALTER TABLE of its own. A drop of an index inside
 *   ALTER TABLE is refused.
 * - **A comment** is refused, as SQLite keeps none, and so is a character set, as it has one for the
 *   whole database.
 * - **DROP TABLE** takes neither `CASCADE` nor `RESTRICT`.
 * - **TRUNCATE TABLE** is `DELETE FROM`, which SQLite runs without visiting each row. It fires the
 *   triggers and foreign key actions of a DELETE and keeps the AUTOINCREMENT counter, so
 *   `restartIdentity()` is refused.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer extends BaseTableRenderer
{
    /** Render CREATE TABLE, with the primary key declared in SQLite's terms. */
    protected function renderCreate(Table $component): string
    {
        return parent::renderCreate($this->withKeyColumns($component));
    }

    /** True: SQLite creates an index only with a `CREATE INDEX` of its own. */
    protected function indexesApart(): bool
    {
        return true;
    }

    /**
     * True: SQLite takes one operation per ALTER TABLE.
     *
     * @param AlterOperation $operation
     */
    protected function standsAlone(array $operation): bool
    {
        return true;
    }

    /**
     * Refuses a lock and an algorithm, as SQLite has no clause for either.
     *
     * @throws UnsupportedFeatureException for an ALTER TABLE that names one
     */
    protected function checkClauses(Table $table): void
    {
        if ($table->lock !== null || $table->algorithm !== null) {
            throw new UnsupportedFeatureException("SQLite has neither LOCK nor ALGORITHM on ALTER TABLE; drop lock() and algorithm() from the one of {$table->name}.");
        }
    }

    /**
     * Render ALTER TABLE, refusing more than one operation.
     *
     * @throws UnsupportedFeatureException when there is more than one
     */
    protected function renderAlter(Table $component): string
    {
        if (count($component->alterOperations) > 1) {
            throw new UnsupportedFeatureException('SQLite takes one operation per ALTER TABLE; toStatements() gives each one of its own.');
        }

        return parent::renderAlter($component);
    }

    /**
     * Render the ALTER TABLE operation, refusing what SQLite has no form of.
     *
     * @param AlterOperation $operation
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        $refusal = match (true) {
            $operation['type'] === 'MODIFY COLUMN',
            $operation['type'] === 'ADD CONSTRAINT',
            $operation['type'] === 'DROP CONSTRAINT' => "SQLite has no ALTER TABLE ... {$operation['type']}; build a new table and copy the rows instead.",
            $operation['type'] === 'VALIDATE CONSTRAINT' => 'SQLite has no ALTER TABLE ... VALIDATE CONSTRAINT, as it adds no constraint NOT VALID.',
            $operation['type'] === 'ADD COLUMN' && $operation['column']->primaryKey => "SQLite cannot add a primary key to a table; declare {$operation['column']->name} in CREATE TABLE.",
            $operation['type'] === 'RENAME TO' && Name::isQualified($operation['name']) => "SQLite renames a table inside its own database; name {$operation['name']} without the schema, or write \\. for a dot that is part of the name.",
            default => null,
        };

        if ($refusal !== null) {
            throw new UnsupportedFeatureException($refusal);
        }

        return parent::renderAlterOperation($table, $operation);
    }

    /**
     * Refuses the drop of an index inside ALTER TABLE, which SQLite takes only in a `DROP INDEX` of its
     * own.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderIndexDrop(Table $table, string $name, ?Index $index): never
    {
        throw new UnsupportedFeatureException("SQLite has no DROP INDEX inside ALTER TABLE; toStatements() gives {$name} a DROP INDEX of its own.");
    }

    /**
     * Refuses the comment, which SQLite keeps nowhere.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderComment(Table $table, string $comment): never
    {
        throw new UnsupportedFeatureException("SQLite keeps no comment on a table; drop the comment of {$table->name}.");
    }

    /**
     * Refuses the character set, as SQLite has one for the whole database.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderCharset(Table $table, string $charset, ?string $collation): never
    {
        throw new UnsupportedFeatureException("SQLite has one character set for the whole database; drop charset() from {$table->name}.");
    }

    /** Render DROP TABLE, refusing CASCADE and RESTRICT. */
    protected function renderDrop(Table $component): string
    {
        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException('SQLite DROP TABLE does not support CASCADE / RESTRICT.');
        }

        return parent::renderDrop($component);
    }

    /** Render TRUNCATE TABLE as the DELETE that empties the table. */
    protected function renderTruncate(Table $component): string
    {
        if ($component->restartIdentity) {
            throw new UnsupportedFeatureException('SQLite empties a table with DELETE, which does not support RESTART IDENTITY; delete its row from sqlite_sequence as well.');
        }

        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException('SQLite empties a table with DELETE, which does not support CASCADE / RESTRICT.');
        }

        return 'DELETE FROM ' . $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name));
    }

    /**
     * The table, with the columns that a PRIMARY KEY constraint names declared as the key they are.
     *
     * Each becomes NOT NULL. A key that is one auto-increment column moves into that column, the
     * only place SQLite takes AUTOINCREMENT in, and leaves its name behind, which SQLite never shows.
     */
    private function withKeyColumns(Table $table): Table
    {
        $columns = $table->columns->toArray();
        $constraints = $table->constraints->toArray();

        foreach ($constraints as $position => $constraint) {
            if (!$constraint instanceof PrimaryKey) {
                continue;
            }

            foreach ($columns as $index => $column) {
                if (!in_array($column->name, $constraint->columns, true)) {
                    continue;
                }

                $columns[$index] = (clone $column)->nullable(false);

                if ($column->autoIncrement && count($constraint->columns) === 1) {
                    $columns[$index]->primaryKey();
                    unset($constraints[$position]);
                }
            }
        }

        return self::charsetOf($table, new Table($table->name, Vector::of(Column::class, $columns), $table->indexes, Vector::of(ExpressionInterface::class, $constraints), $table->comment)->ifNotExists($table->ifNotExists));
    }
}
