<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\Utils\Str;

/**
 * Renders a {@see Table} as `CREATE TABLE`, `ALTER TABLE`, `DROP TABLE`
 * or `TRUNCATE TABLE` based on the builder's mode.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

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

        $sql = sprintf(
            'CREATE TABLE %s (%s)',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name)),
            implode(', ', $parts)
        );

        $indexes = [];
        foreach ($component->indexes as $index) {
            $indexes[] = $this->dialect->renderIndex($index);
        }
        $sql .= Str::joinNatural($indexes, ' ', ' ');

        return $sql;
    }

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
            fn (array $operation) => $this->renderAlterOperation($operation),
            $component->alterOperations
        );

        return $sql . ' ' . implode(', ', $operations);
    }

    /**
     * Render one queued ALTER TABLE operation.
     *
     * @param AlterOperation $operation
     */
    protected function renderAlterOperation(array $operation): string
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
            'ADD INDEX' => sprintf('ADD %s', $this->dialect->renderIndex($operation['index'])),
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
}
