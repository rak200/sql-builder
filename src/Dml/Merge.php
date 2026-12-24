<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Truth;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * SQL:2003 `MERGE` statement builder.
 *
 * Fluent shape:
 *
 * ```
 * Merge::create()
 *     ->into('target', 't')
 *     ->using('source', 's')               // or ->using($selectQuery, 's')
 *     ->on(Expr::binary('t.id', Binary::Eq, Expr::ref('s.id')))
 *     ->whenMatchedUpdate(['col' => Expr::ref('s.col')])
 *     ->whenNotMatchedInsert(['id', 'col'], [Expr::ref('s.id'), Expr::ref('s.col')]);
 * ```
 *
 * Branches are emitted in declaration order; each may carry an `AND predicate`
 * filter. Render-time validation requires a target, a source, an `ON`
 * condition, and at least one `WHEN` branch.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Merge implements PreparableStatement
{
    use Composable;
    use SingleStatement;

    /**
     * Target table.
     */
    public private(set) ?TableReference $target = null;

    /**
     * Source table or subquery.
     */
    public private(set) ?TableReference $source = null;

    /**
     * Join predicate.
     */
    public private(set) ?ExpressionInterface $on = null;

    /**
     * Ordered WHEN clauses.
     *
     * @var MergeClause[]
     */
    public private(set) array $clauses = [];

    /**
     * RETURNING expressions (Postgres 15+ / Snowflake).
     *
     * @var ExpressionInterface[]
     */
    public private(set) array $returning = [];

    /** Start a MERGE statement. */
    public static function create(): self
    {
        return new self();
    }

    /** Set the target table, optionally under an alias: `MERGE INTO t`. */
    public function into(string $table, ?string $alias = null): static
    {
        $this->target = new TableReference($table, $alias);

        return $this;
    }

    /** Set the source, a table or a subquery, optionally under an alias: `USING s`. */
    public function using(Select|Set|string $source, ?string $alias = null): static
    {
        $this->source = new TableReference($source, $alias);

        return $this;
    }

    /**
     * Set the predicate that pairs source rows with target rows: `ON ...`.
     *
     * @throws InvalidArgumentException when the condition holds for every row, as an
     *                                  {@see Expression::and()} of no terms does, which would pair every
     *                                  source row with every target row
     */
    public function on(ExpressionInterface $condition): static
    {
        if ($condition instanceof Truth && $condition->holds) {
            throw new InvalidArgumentException('The condition holds for every row, as an Expr::and() of no terms does, and as the ON of a MERGE would pair every source row with every target row.');
        }
        $this->on = $condition;

        return $this;
    }

    /**
     * Append a `WHEN MATCHED [AND predicate] THEN UPDATE SET …` branch.
     *
     * @param array<string, mixed> $assignments
     */
    public function whenMatchedUpdate(array $assignments, ?ExpressionInterface $predicate = null): static
    {
        $this->clauses[] = new MergeClause(
            kind: 'update',
            matched: true,
            predicate: $predicate,
            updates: $this->normalizeAssignments($assignments),
        );

        return $this;
    }

    /** Append a `WHEN MATCHED [AND predicate] THEN DELETE` branch. */
    public function whenMatchedDelete(?ExpressionInterface $predicate = null): static
    {
        $this->clauses[] = new MergeClause(kind: 'delete', matched: true, predicate: $predicate);

        return $this;
    }

    /**
     * Append a `WHEN NOT MATCHED [AND predicate] THEN INSERT (…) VALUES (…)` branch.
     *
     * Pass `[]` for both arrays to emit `INSERT DEFAULT VALUES`.
     *
     * @param string[] $columns
     * @param mixed[]  $values  scalars are wrapped in {@see Expression::val()}
     */
    public function whenNotMatchedInsert(array $columns, array $values, ?ExpressionInterface $predicate = null): static
    {
        $this->clauses[] = new MergeClause(
            kind: 'insert',
            matched: false,
            predicate: $predicate,
            insertColumns: array_values($columns),
            insertValues: array_map(
                static fn ($value): ExpressionInterface => $value instanceof ExpressionInterface
                    ? $value
                    : Expression::val($value),
                array_values($values)
            ),
        );

        return $this;
    }

    /** Append a `WHEN [NOT] MATCHED [AND predicate] THEN DO NOTHING` branch. */
    public function whenDoNothing(bool $matched, ?ExpressionInterface $predicate = null): static
    {
        $this->clauses[] = new MergeClause(kind: 'nothing', matched: $matched, predicate: $predicate);

        return $this;
    }

    /** Append RETURNING expressions; strings become column expressions. */
    public function returning(ExpressionInterface|string ...$expressions): static
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression instanceof ExpressionInterface
                ? $expression
                : Expression::col($expression);
        }

        return $this;
    }

    /** Render this statement with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderMerge($this);
    }

    /** Render this statement in bind mode for the given dialect. */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderMerge($this), $dialect);
    }

    /**
     * @param array<string, mixed> $assignments
     *
     * @return array<string, ExpressionInterface>
     */
    private function normalizeAssignments(array $assignments): array
    {
        $normalized = [];
        foreach ($assignments as $column => $value) {
            $normalized[$column] = $value instanceof ExpressionInterface
                ? $value
                : Expression::val($value);
        }

        return $normalized;
    }

    /** Render this statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderMerge($this);
    }
}
