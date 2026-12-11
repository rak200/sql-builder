<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL table renderer.
 *
 * Refuses an index inside `CREATE TABLE` or `ALTER TABLE`: PostgreSQL has no index definition in
 * either statement, and creates an index only with a `CREATE INDEX` of its own. Build that with
 * {@see Index::create()} and render it after the table.
 *
 * Refuses a rename beside another operation: PostgreSQL 17 takes `RENAME COLUMN` and `RENAME TO` only
 * as the one operation of their ALTER TABLE.
 *
 * Translates `modifyColumn()`, whose MODIFY COLUMN PostgreSQL has no form of, into ALTER COLUMN.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer extends BaseTableRenderer
{
    /**
     * Refuse the index, which PostgreSQL creates only with a statement of its own.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderIndexDefinition(Table $table, Index $index): string
    {
        throw new UnsupportedFeatureException(
            "PostgreSQL has no index inside CREATE or ALTER TABLE; create {$index->name} with Index::create() instead."
        );
    }

    /**
     * Render ALTER TABLE, refusing a rename beside another operation.
     *
     * @throws UnsupportedFeatureException when a rename is not the only operation
     */
    protected function renderAlter(Table $component): string
    {
        $operations = array_column($component->alterOperations, 'type');

        if (count($operations) > 1 && array_intersect(['RENAME COLUMN', 'RENAME TO'], $operations) !== []) {
            throw new UnsupportedFeatureException(
                'PostgreSQL takes a rename only as the one operation of its ALTER TABLE; give it a Table::alter() of its own.'
            );
        }

        return parent::renderAlter($component);
    }

    /**
     * Render one ALTER TABLE operation, translating MODIFY COLUMN into ALTER COLUMN.
     *
     * @param AlterOperation $operation
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        return $operation['type'] === 'MODIFY COLUMN'
            ? $this->renderColumnChange($operation['column'])
            : parent::renderAlterOperation($table, $operation);
    }

    /**
     * MariaDB's MODIFY COLUMN redefines a column whole, and PostgreSQL has no such form, so it
     * becomes the three ALTER COLUMN changes that redefine the same properties: the type, NOT NULL
     * set or dropped, and the default set or dropped, as MODIFY COLUMN drops a default it does not
     * restate. A type PostgreSQL cannot cast to automatically needs a `USING` clause, which this
     * does not render. Making the column an identity or a primary key is refused, as each is an
     * operation of its own there.
     */
    private function renderColumnChange(Column $column): string
    {
        if ($column->autoIncrement || $column->primaryKey) {
            throw new UnsupportedFeatureException("PostgreSQL cannot make {$column->name} an identity or a primary key through ALTER COLUMN.");
        }

        $alter = 'ALTER COLUMN ' . $this->dialect->quoteIdentifier($column->name);

        return implode(', ', [
            $alter . ' TYPE ' . $this->dialect->columnType($column),
            $alter . ($column->nullable ? ' DROP NOT NULL' : ' SET NOT NULL'),
            $column->default === null
                ? $alter . ' DROP DEFAULT'
                : $alter . ' SET DEFAULT ' . $this->dialect->renderExpression($column->default),
        ]);
    }
}
