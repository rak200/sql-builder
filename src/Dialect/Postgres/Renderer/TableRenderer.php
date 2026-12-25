<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL table renderer.
 *
 * Refuses an index inside `CREATE TABLE` or `ALTER TABLE`, through {@see IndexRenderer}: PostgreSQL
 * has no index definition in either statement, and creates an index only with a `CREATE INDEX` of its
 * own, which {@see Table::toStatements()} gives it. It refuses a drop of one inside `ALTER TABLE` too,
 * which takes a `DROP INDEX` of its own.
 *
 * Refuses a rename beside another operation: PostgreSQL takes `RENAME COLUMN` and `RENAME TO` only
 * as the one operation of their ALTER TABLE, which {@see Table::toStatements()} gives each.
 *
 * Refuses a schema in a table's new name, even the table's own: PostgreSQL renames a table inside its
 * schema, and takes the new name alone. It moves a table to another schema with `SET SCHEMA`, which the
 * builder has no form of.
 *
 * Refuses the validation of a constraint beside another operation, which PostgreSQL takes and runs
 * under the lock of the other: the table then takes no write while every row is read. By itself in its
 * ALTER TABLE, which {@see Table::toStatements()} gives it, a validation lets the table be written.
 *
 * Refuses a table's default character set and collation, as PostgreSQL has neither on a table.
 *
 * Refuses the lock and the algorithm of an ALTER TABLE: PostgreSQL has no clause for either.
 *
 * Translates `modifyColumn()`, whose MODIFY COLUMN PostgreSQL has no form of, into ALTER COLUMN, and a
 * generated column's into `SET EXPRESSION`. A column that becomes of an enumerated type gets a `USING`,
 * as PostgreSQL casts nothing to one by itself. The type and the expression are left out where the
 * definition the column had says they stay the same, as PostgreSQL takes either for a change. Refuses
 * there what no ALTER COLUMN does, by that definition: a column made an identity or a primary key, or
 * changed between written, stored and virtual.
 *
 * Refuses a comment inside either statement: PostgreSQL keeps a comment only through a `COMMENT ON` of
 * its own, `COMMENT ON TABLE` and `COMMENT ON COLUMN`, which {@see Table::toStatements()} gives it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer extends BaseTableRenderer
{
    /** True: PostgreSQL creates an index only with a `CREATE INDEX` of its own. */
    protected function indexesApart(): bool
    {
        return true;
    }

    /**
     * Refuses the drop of an index inside ALTER TABLE, which PostgreSQL takes only in a `DROP INDEX` of
     * its own.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderIndexDrop(Table $table, string $name, ?Index $index): never
    {
        throw new UnsupportedFeatureException("PostgreSQL has no DROP INDEX inside ALTER TABLE; toStatements() gives {$name} a DROP INDEX of its own.");
    }

    /** True: PostgreSQL keeps a comment only through a `COMMENT ON` of its own. */
    protected function commentsApart(): bool
    {
        return true;
    }

    /**
     * Refuses the comment, which PostgreSQL takes in neither CREATE TABLE nor ALTER TABLE.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderComment(Table $table, string $comment): never
    {
        throw new UnsupportedFeatureException("PostgreSQL takes a comment only in a COMMENT ON of its own, which Table::toStatements() gives the comment of {$table->name}.");
    }

    /**
     * Refuses the character set, as PostgreSQL has one for the whole database.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderCharset(Table $table, string $charset, ?string $collation): never
    {
        throw new UnsupportedFeatureException("PostgreSQL has one character set for the whole database, and a collation on each column; drop charset() from {$table->name}.");
    }

    /**
     * Whether the operation is a rename, which PostgreSQL takes only as the one operation of its
     * ALTER TABLE.
     *
     * @param AlterOperation $operation
     */
    protected function standsAlone(array $operation): bool
    {
        return $operation['type'] === 'RENAME COLUMN' || $operation['type'] === 'RENAME TO';
    }

    /**
     * Whether one of the operation and those before it validates a constraint and the other does not, so
     * that a validation shares its ALTER TABLE with validations alone.
     *
     * @param list<AlterOperation> $queued
     * @param AlterOperation       $operation
     */
    protected function apartFrom(array $queued, array $operation): bool
    {
        return array_any($queued, static fn (array $before): bool => ($before['type'] === 'VALIDATE CONSTRAINT') !== ($operation['type'] === 'VALIDATE CONSTRAINT'));
    }

    /**
     * Refuses a lock and an algorithm, as PostgreSQL has no clause for either.
     *
     * @throws UnsupportedFeatureException for an ALTER TABLE that names one
     */
    protected function checkClauses(Table $table): void
    {
        if ($table->lock !== null || $table->algorithm !== null) {
            throw new UnsupportedFeatureException("PostgreSQL has neither LOCK nor ALGORITHM on ALTER TABLE; drop lock() and algorithm() from the one of {$table->name}.");
        }
    }

    /**
     * Render ALTER TABLE, refusing a rename beside another operation, and a validation beside one that
     * is not.
     *
     * @throws UnsupportedFeatureException when a rename is not the only operation, or a validation is beside another kind of one
     */
    protected function renderAlter(Table $component): string
    {
        if (count($component->alterOperations) > 1 && array_filter($component->alterOperations, $this->standsAlone(...)) !== []) {
            throw new UnsupportedFeatureException(
                'PostgreSQL takes a rename only as the one operation of its ALTER TABLE; toStatements() gives it one of its own.'
            );
        }

        if (array_any($component->alterOperations, fn (array $operation): bool => $this->apartFrom($component->alterOperations, $operation))) {
            throw new UnsupportedFeatureException(
                'PostgreSQL validates a constraint without blocking writes only in an ALTER TABLE that does nothing else; toStatements() gives it one of its own.'
            );
        }

        return parent::renderAlter($component);
    }

    /**
     * Two ALTER TABLE where the operations change the type of a column and the expression of a generated
     * one, the same column or another, and one for any others.
     *
     * PostgreSQL fails to run `SET EXPRESSION` beside a change of type where the column of that type
     * has an index or a constraint: `cache lookup failed for index`, an internal error. It puts back
     * what depends on the column once after the types and again after the expressions, and the second
     * time looks for what the first replaced.
     *
     * The first holds what PostgreSQL runs before an expression, whatever the order it was queued in:
     * drops, types and added columns. The second holds the expressions and the constraints added, which
     * may be on a value only the new expression gives. A generated column's `NOT NULL` goes with its
     * expression, as its values may be `NULL` under one and not under the other.
     *
     * @return list<string>
     */
    protected function renderAlterTables(Table $alter): array
    {
        $first = $second = [];
        $types = $expressions = false;

        foreach ($alter->alterOperations as $operation) {
            $changes = $operation['type'] === 'MODIFY COLUMN'
                ? $this->columnChanges($operation['column'], $operation['from'] ?? null)
                : [$operation['type'] => $this->renderAlterOperation($alter, $operation)];
            $late = match (true) {
                isset($changes['ADD CONSTRAINT']) => $changes,
                isset($changes['expression']) => array_diff_key($changes, ['type' => null]),
                default => [],
            };
            array_push($first, ...array_values(array_diff_key($changes, $late)));
            array_push($second, ...array_values($late));
            $types = $types || isset($changes['type']);
            $expressions = $expressions || isset($changes['expression']);
        }

        return $types && $expressions
            ? [$this->renderChanges($alter, $first), $this->renderChanges($alter, $second)]
            : parent::renderAlterTables($alter);
    }

    /**
     * Render one ALTER TABLE operation, translating MODIFY COLUMN into ALTER COLUMN.
     *
     * @param AlterOperation $operation
     *
     * @throws UnsupportedFeatureException for a new name of the table with a schema
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        if ($operation['type'] === 'RENAME TO' && Name::isQualified($operation['name'])) {
            throw new UnsupportedFeatureException("PostgreSQL renames a table inside its own schema, and moves it to another with SET SCHEMA; name {$operation['name']} without the schema, or write \\. for a dot that is part of the name.");
        }

        return $operation['type'] === 'MODIFY COLUMN'
            ? implode(', ', $this->columnChanges($operation['column'], $operation['from'] ?? null))
            : parent::renderAlterOperation($table, $operation);
    }

    /**
     * MariaDB's MODIFY COLUMN redefines a column whole, and PostgreSQL has no such form, so it
     * becomes the three ALTER COLUMN changes that redefine the same properties: the type, NOT NULL
     * set or dropped, and the default set or dropped, as MODIFY COLUMN drops a default it does not
     * restate. A type PostgreSQL cannot cast to automatically needs a `USING` clause, which this
     * renders for an enumerated type alone ({@see typeChange()}). Making the column an identity or a
     * primary key is refused, as each is an operation of its own there. A column that is an identity,
     * and was one by the definition the change holds of it as it was, stays one: its change sets NOT
     * NULL, as an identity is whatever the column declares, and leaves out the default, which
     * PostgreSQL refuses to set or drop on an identity. One that was an identity and is not is
     * refused, as ending one is an operation of its own too.
     *
     * The type holds the column's collation, `TYPE VARCHAR(20) COLLATE "C"`, so a change of either writes
     * both, and one that names no collation puts back the type's own.
     *
     * The type is left out where the definition the column had writes the same one, which PostgreSQL
     * takes for a change of type all the same. It refuses one where a view, a generated column, a
     * trigger or a row security policy uses the column. Where none does, it drops the column's statistics, builds its partial indexes and those on an
     * expression again, and reads the table to set NOT NULL even where a valid CHECK proves it. The
     * other changes are written whatever the column was: PostgreSQL reads no row for one that changes
     * nothing, and the column then ends as its new definition says.
     *
     * A generated column has no default, and PostgreSQL rejects `DROP DEFAULT` on one, so its third
     * change is `SET EXPRESSION AS (expr)`. It changes the expression of a column that is generated
     * already, and keeps it stored or virtual, as it was, so a change between the two is refused ({@see
     * checkKind()}). It is left out as the type is, as PostgreSQL writes a table with a stored column
     * again even for the same expression.
     *
     * A comment is not among the properties redefined. MODIFY COLUMN drops one it does not restate, and
     * PostgreSQL keeps it, as it keeps a comment apart from the definition: {@see Table::toStatements()}
     * gives the column's a `COMMENT ON` after the ALTER TABLE, and here it is refused.
     *
     * @return array{'old default'?: string, type?: string, nullability: string, expression?: string, default?: string} each change, by what it changes
     *
     * @throws UnsupportedFeatureException for an identity made or ended, a primary key, a column changed between written, stored and virtual, an `ON UPDATE`, or a comment
     * @throws InvalidArgumentException    for a generated column with a default
     */
    private function columnChanges(Column $column, ?Column $from): array
    {
        $identity = $column->autoIncrement && $from?->autoIncrement === true;
        if (($column->autoIncrement && !$identity) || $column->primaryKey) {
            throw new UnsupportedFeatureException("PostgreSQL cannot make {$column->name} an identity or a primary key through ALTER COLUMN.");
        }

        if (!$column->autoIncrement && $from?->autoIncrement === true) {
            throw new UnsupportedFeatureException("PostgreSQL cannot end the identity of {$column->name} through ALTER COLUMN.");
        }

        if ($from !== null) {
            $this->checkKind($column, $from);
        }

        if ($column->comment !== null) {
            throw new UnsupportedFeatureException("PostgreSQL takes a comment only in a COMMENT ON of its own, which Table::toStatements() gives the comment of {$column->name}.");
        }

        if ($column->onUpdateCurrentTimestamp) {
            throw new UnsupportedFeatureException("PostgreSQL has no ON UPDATE CURRENT_TIMESTAMP; drop onUpdateCurrentTimestamp() from {$column->name}, and set it in the UPDATE or in a trigger.");
        }

        $type = $this->dialect->columnType($column);
        $changes = [
            ...self::stays($from, fn (Column $was): bool => $this->dialect->columnType($was) === $type) ? [] : $this->typeChange($column, $type, $from),
            'nullability' => $column->nullable && !$identity ? 'DROP NOT NULL' : 'SET NOT NULL',
            ...match (true) {
                $column->generatedAs !== null => $this->expressionChange($column, $column->generatedAs, $from),
                $identity => [],
                $column->default === null => ['default' => 'DROP DEFAULT'],
                default => ['default' => 'SET DEFAULT ' . $this->dialect->renderExpression($column->default)],
            },
        ];

        $alter = 'ALTER COLUMN ' . $this->dialect->quoteIdentifier($column->name);

        return array_map(static fn (string $change): string => "{$alter} {$change}", $changes);
    }

    /**
     * The change to a type, `TYPE name`, and what else PostgreSQL needs for an enumerated one. It casts
     * no value to one by itself, so a `USING` does. It does not cast the column's default either, so
     * that is dropped here, and the change of the default sets the new one.
     *
     * The values go through `TEXT`, as neither a `CHAR` nor another enumerated type casts to one
     * without it. Where no `$from` says what the column was, it may be of the type already, and going
     * through `TEXT` would write the whole table again. The cast there is a direct one, which takes a
     * `VARCHAR` or a `TEXT`, and leaves a column of the type as it is.
     *
     * A generated column gets the type alone, as PostgreSQL refuses a `USING` and a default on one.
     *
     * @return array{'old default'?: string, type: string} each change, by what it changes
     */
    private function typeChange(Column $column, string $type, ?Column $from): array
    {
        if ($column->enumType === null || $column->generatedAs !== null) {
            return ['type' => "TYPE {$type}"];
        }

        $value = $this->dialect->quoteIdentifier($column->name);
        $value = $from === null ? $value : "CAST({$value} AS TEXT)";

        return [
            ...$column->default === null ? [] : ['old default' => 'DROP DEFAULT'],
            'type' => "TYPE {$type} USING CAST({$value} AS {$type})",
        ];
    }

    /**
     * Refuse a column that was written, stored or virtual and becomes another of the three, which
     * PostgreSQL has no ALTER COLUMN for. It rejects an expression set on a written column and a default
     * on a generated one, and runs `SET EXPRESSION` on a column said to be of the other kind without an
     * error, leaving it as it was.
     *
     * @throws UnsupportedFeatureException for a column that changes between the three
     */
    private function checkKind(Column $column, Column $from): void
    {
        [$was, $is] = array_map(static fn (Column $column): string => match (true) {
            $column->generatedAs === null => 'written',
            $column->stored => 'stored',
            default => 'virtual',
        }, [$from, $column]);

        if ($was !== $is) {
            throw new UnsupportedFeatureException(
                "PostgreSQL cannot make {$column->name} {$is} through ALTER COLUMN, as it was {$was}" . ($is === 'written' ? '.' : '; drop the column and add it again.')
            );
        }
    }

    /**
     * `SET EXPRESSION AS (expr)`, or nothing for a column that was generated from the same expression.
     * A default beside the expression is refused, whether it changes or not.
     *
     * @return array{expression?: string}
     *
     * @throws InvalidArgumentException for a generated column with a default
     */
    private function expressionChange(Column $column, ExpressionInterface $expression, ?Column $from): array
    {
        if ($column->default !== null) {
            throw new InvalidArgumentException("A generated column takes no default; drop the default of {$column->name} or its generatedAs().");
        }

        $sql = $this->dialect->renderExpression($expression);
        $stays = self::stays($from, fn (Column $was): bool => $was->generatedAs !== null && $this->dialect->renderExpression($was->generatedAs) === $sql);

        return $stays ? [] : ['expression' => "SET EXPRESSION AS ({$sql})"];
    }
}
