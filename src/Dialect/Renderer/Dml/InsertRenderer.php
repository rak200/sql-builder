<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\Utils\Str;

/**
 * Renders an {@see Insert} statement: INSERT INTO, columns, VALUES, SELECT or DEFAULT VALUES,
 * ON DUPLICATE KEY UPDATE, ON CONFLICT, and RETURNING.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render an INSERT statement. */
    public function render(Insert $component): string
    {
        if ($component->table === '') {
            throw new InvalidArgumentException('INSERT requires a target table; call into().');
        }
        if ($component->rows === [] && $component->select === null && !$component->defaultValues) {
            throw new InvalidArgumentException('INSERT requires VALUES, a SELECT source or DEFAULT VALUES.');
        }
        if ($component->onDuplicateKey !== [] && $component->conflictColumns !== null) {
            throw new InvalidArgumentException(
                'INSERT cannot mix onDuplicateKeyUpdate() and onConflict() on the same statement.'
            );
        }

        $sql = sprintf(
            'INSERT INTO %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->table))
        );
        $sql .= $this->renderColumnList($component);
        $sql .= ' ' . $this->renderSource($component);
        $sql .= $this->renderOnDuplicateKeyUpdate($component);
        $sql .= $this->renderOnConflict($component);
        $sql .= $this->renderReturning($component);

        return $sql;
    }

    protected function renderColumnList(Insert $component): string
    {
        return Str::joinNatural(
            array_map(
                fn (string $name) => $this->dialect->quoteIdentifier($name),
                $component->columns
            ),
            ', ',
            ' (',
            ')'
        );
    }

    /** The rows to insert: the SELECT or set operation that yields them, a row of defaults, or a VALUES list. */
    protected function renderSource(Insert $component): string
    {
        return match (true) {
            $component->select !== null => $this->dialect->renderExpression($component->select),
            $component->defaultValues => 'DEFAULT VALUES',
            default => 'VALUES ' . $this->renderRows($component),
        };
    }

    protected function renderRows(Insert $component): string
    {
        $tuples = array_map(
            fn (array $row): string => '(' . implode(', ', array_map(
                fn ($value) => $this->dialect->renderExpression($value),
                $row
            )) . ')',
            $component->rows
        );

        return implode(', ', $tuples);
    }

    protected function renderOnDuplicateKeyUpdate(Insert $component): string
    {
        if ($component->onDuplicateKey === []) {
            return '';
        }

        $parts = [];
        foreach ($component->onDuplicateKey as $column => $value) {
            $parts[] = sprintf(
                '%s = %s',
                $this->dialect->quoteIdentifier($column),
                $this->dialect->renderExpression($value)
            );
        }

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $parts);
    }

    protected function renderOnConflict(Insert $component): string
    {
        if ($component->conflictColumns === null) {
            return '';
        }

        $target = match (true) {
            $component->conflictConstraint !== null => ' ON CONSTRAINT ' . $this->dialect->quoteSingleIdentifier($component->conflictConstraint),
            $component->conflictColumns === [] => '',
            default => ' (' . implode(', ', array_map(
                fn (string $name) => $this->dialect->quoteIdentifier($name),
                $component->conflictColumns
            )) . ')',
        };

        if ($component->conflictDoNothing) {
            return ' ON CONFLICT' . $target . ' DO NOTHING';
        }

        $assignments = [];
        foreach ($component->conflictUpdates ?? [] as $column => $value) {
            $assignments[] = sprintf(
                '%s = %s',
                $this->dialect->quoteIdentifier($column),
                $this->dialect->renderExpression($value)
            );
        }
        $sql = ' ON CONFLICT' . $target . ' DO UPDATE SET ' . implode(', ', $assignments);

        if ($component->conflictWhere !== null) {
            $sql .= ' WHERE ' . $this->dialect->renderExpression($component->conflictWhere);
        }

        return $sql;
    }

    protected function renderReturning(Insert $component): string
    {
        $rendered = array_map(
            fn ($expression) => $this->dialect->renderProjection($expression),
            $component->returning
        );

        return Str::joinNatural($rendered, ', ', ' RETURNING ');
    }
}
