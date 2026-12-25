<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see EnumType} as `CREATE TYPE … AS ENUM`, `ALTER TYPE` or `DROP TYPE`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class EnumTypeRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a CREATE, ALTER or DROP TYPE statement. */
    public function render(EnumType $component): string
    {
        $name = $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name));

        return match ($component->mode) {
            EnumType::MODE_CREATE => "CREATE TYPE {$name} AS ENUM ({$this->renderValues($component)})",
            EnumType::MODE_ALTER => "ALTER TYPE {$name} {$this->renderChange($component)}",
            default => 'DROP TYPE ' . ($component->ifExists ? 'IF EXISTS ' : '') . $name . match (true) {
                $component->cascade => ' CASCADE',
                $component->restrict => ' RESTRICT',
                default => '',
            },
        };
    }

    /**
     * The values of a type to create, each quoted as any string is.
     *
     * @throws InvalidArgumentException for no value, or a value given twice
     */
    private function renderValues(EnumType $component): string
    {
        if ($component->values === []) {
            throw new InvalidArgumentException("{$component->name} has no values; give it some with values().");
        }

        if ($component->values !== array_unique($component->values)) {
            throw new InvalidArgumentException("{$component->name} is given a value twice in values().");
        }

        return implode(', ', array_map($this->dialect->quoteValue(...), $component->values));
    }

    /**
     * The change of an ALTER TYPE.
     *
     * @throws InvalidArgumentException for an ALTER TYPE without one
     */
    private function renderChange(EnumType $component): string
    {
        $change = $component->change ?? throw new InvalidArgumentException("ALTER TYPE has nothing to change in {$component->name}; give it addValue(), renameValue() or renameTo().");

        return match ($change['type']) {
            'ADD VALUE' => 'ADD VALUE ' . ($change['ifNotExists'] ? 'IF NOT EXISTS ' : '') . $this->dialect->quoteValue($change['value']) . match (true) {
                $change['before'] !== null => ' BEFORE ' . $this->dialect->quoteValue($change['before']),
                $change['after'] !== null => ' AFTER ' . $this->dialect->quoteValue($change['after']),
                default => '',
            },
            'RENAME VALUE' => 'RENAME VALUE ' . $this->dialect->quoteValue($change['old']) . ' TO ' . $this->dialect->quoteValue($change['new']),
            'RENAME TO' => 'RENAME TO ' . $this->dialect->quoteIdentifier($change['name']),
        };
    }
}
