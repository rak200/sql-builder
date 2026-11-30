<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Internal value object for a single `WHEN [NOT] MATCHED ... THEN ...` branch
 * of a {@see Merge} statement.
 *
 * Kind discriminates between the four supported actions: `update`, `delete`,
 * `insert`, `nothing` (`DO NOTHING`). Field semantics depend on kind:
 *
 * - `matched`         — true → `WHEN MATCHED`; false → `WHEN NOT MATCHED`.
 * - `predicate`       — optional `AND predicate` filter on the branch.
 * - `updates`         — column → expression map for `kind = update`.
 * - `insertColumns`   — explicit column list for `kind = insert`; may be empty.
 * - `insertValues`    — list of expressions matching `insertColumns` for
 *                       `kind = insert`; renderers emit `DEFAULT VALUES` when
 *                       both lists are empty.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class MergeClause
{
    /**
     * Describe one `WHEN [NOT] MATCHED` branch of a MERGE.
     *
     * @param 'delete'|'insert'|'nothing'|'update' $kind
     * @param array<string, ExpressionInterface>   $updates
     * @param string[]                             $insertColumns
     * @param ExpressionInterface[]                $insertValues
     *
     * @throws InvalidArgumentException if the insert columns and values differ in count
     */
    public function __construct(
        /** The action: `update`, `delete`, `insert` or `nothing`. */
        public readonly string $kind,
        /** True for `WHEN MATCHED`, false for `WHEN NOT MATCHED`. */
        public readonly bool $matched,
        /** An extra `AND` condition on the branch, or null for none. */
        public readonly ?ExpressionInterface $predicate = null,
        /** The column-to-expression assignments of an `update` branch. */
        public readonly array $updates = [],
        /** The column list of an `insert` branch, which may be empty. */
        public readonly array $insertColumns = [],
        /** The values of an `insert` branch, in the order of its columns. */
        public readonly array $insertValues = [],
    ) {
        if (count($insertColumns) !== count($insertValues)) {
            throw new InvalidArgumentException('MERGE INSERT: column and value lists must have equal length.');
        }
    }
}
