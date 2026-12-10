<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see BinaryExpression} as `(left op right)` with optional alias.
 *
 * Three kinds of operator shape their right operand, inline and in bind mode alike:
 *
 * - `IS` and `IS NOT` write a `null`, `true` or `false` value as the keyword, never as a
 *   placeholder, because MariaDB and PostgreSQL reject `IS ?`. Any other right operand renders as
 *   usual: SQLite compares any two values with `IS`.
 * - `IN` and `NOT IN` render a value holding a PHP array as a list, each item a value of its own,
 *   so bind mode emits one placeholder per item. An empty list renders `(1 = 0)` or `(1 = 1)`,
 *   because only SQLite parses `IN ()`; the left operand is then not rendered, so it binds nothing.
 * - `BETWEEN` and `NOT BETWEEN` render an `AND` of the two bounds without its parentheses, which
 *   would make the bounds one boolean.
 *
 * The left operand always renders before the right one, as a binder records placeholders in the
 * order they are rendered.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class BinaryExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render two operands joined by an operator. */
    public function render(BinaryExpression $component): string
    {
        $sql = $this->renderEmptyList($component) ?? sprintf(
            '(%s %s %s)',
            $this->dialect->renderExpression($component->left),
            $this->renderOperator($component),
            $this->renderRight($component)
        );

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** The operator as this dialect spells it: its SQL text by default. */
    protected function renderOperator(BinaryExpression $component): string
    {
        return $component->operator->value;
    }

    /**
     * The items of an `IN` or `NOT IN` list given as a PHP array, or null for any other right operand.
     *
     * @return null|array<mixed>
     */
    private function listItems(BinaryExpression $component): ?array
    {
        $right = $component->right;
        $membership = $component->operator === BinaryOperator::In || $component->operator === BinaryOperator::NotIn;

        return $membership && $right instanceof ValueExpression && is_array($right->value) ? $right->value : null;
    }

    /** What an `IN` or `NOT IN` over an empty list amounts to, or null for any other expression. */
    private function renderEmptyList(BinaryExpression $component): ?string
    {
        if ($this->listItems($component) !== []) {
            return null;
        }

        return $component->operator === BinaryOperator::In ? '(1 = 0)' : '(1 = 1)';
    }

    /** The right operand, shaped by the operator it follows. */
    private function renderRight(BinaryExpression $component): string
    {
        $right = $component->right;
        $items = $this->listItems($component);
        $range = ($component->operator === BinaryOperator::Between || $component->operator === BinaryOperator::NotBetween)
            && $right instanceof BinaryExpression
            && $right->operator === BinaryOperator::And;

        return match (true) {
            $items !== null => '(' . implode(', ', array_map($this->renderItem(...), $items)) . ')',
            $range => $this->dialect->renderExpression($right->left) . ' AND ' . $this->dialect->renderExpression($right->right),
            $component->operator === BinaryOperator::Is, $component->operator === BinaryOperator::IsNot => $this->renderKeyword($right),
            default => $this->dialect->renderExpression($right),
        };
    }

    /** One item of an `IN` list: an expression as it is, anything else as a value. */
    private function renderItem(mixed $item): string
    {
        return $this->dialect->renderExpression($item instanceof ExpressionInterface ? $item : new ValueExpression($item));
    }

    /** The right operand of `IS` or `IS NOT`: a null or boolean value as its keyword, anything else as usual. */
    private function renderKeyword(ExpressionInterface $right): string
    {
        if ($right instanceof ValueExpression) {
            $keyword = match ($right->value) {
                null => 'NULL',
                true => 'TRUE',
                false => 'FALSE',
                default => null,
            };

            if ($keyword !== null) {
                return $keyword;
            }
        }

        return $this->dialect->renderExpression($right);
    }
}
