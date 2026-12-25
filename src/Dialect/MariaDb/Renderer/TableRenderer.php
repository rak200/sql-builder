<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Constraint;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL Table renderer.
 *
 * Inherits CREATE / ALTER / DROP unchanged and overrides TRUNCATE to reject
 * PostgreSQL-only modifiers: `RESTART IDENTITY` / `CONTINUE IDENTITY` and
 * `CASCADE` / `RESTRICT` are not part of the MariaDB `TRUNCATE TABLE`
 * syntax.
 *
 * A table's comment is refused where MariaDB would not keep it as it is written, as a column's is
 * (see {@see ColumnRenderer}): past 2048 characters, the most MariaDB keeps on a table, and with a
 * character beyond U+FFFF, which the utf8mb3 it keeps a comment in has none of.
 *
 * A primary key given to `Table::dropConstraint()` drops with `DROP PRIMARY KEY`: MariaDB names every
 * primary key `PRIMARY`, whatever name it was given, so `DROP CONSTRAINT` by that name finds none. A
 * foreign key given to it drops with `DROP FOREIGN KEY`: in an ALTER TABLE that copies the table, as
 * dropping its primary key, changing a column's type or adding a foreign key does, `DROP CONSTRAINT`
 * keeps a foreign key in place and enforced, without a word, from 10.4 to 13.1 (MDEV-28904,
 * MDEV-32270). A constraint dropped by its name keeps `DROP CONSTRAINT`, as nothing says what kind it
 * is.
 *
 * Refuses a constraint added with `notValid()`, and the validation of one: MariaDB checks every row
 * the table holds as it adds a constraint, and has no form that leaves the check for later.
 *
 * An operation MariaDB refuses beside one before it in the same ALTER TABLE starts the next one, which
 * {@see Table::toStatements()} gives it, and `toSql()` refuses: a change to a column, or its drop,
 * beside its rename, which MariaDB refuses by either name and in either order, from 10.5 to 13.1;
 * and a `CHECK` or a foreign key added by the name of a foreign key the statement drops, which MariaDB
 * holds until the statement ends (MDEV-30416). From 12.1 a foreign key takes the name there, where
 * `DROP FOREIGN KEY` drops the one that had it.
 *
 * A name alone does not say what `dropConstraint()` drops, so the dialect takes it for one of the kind
 * added. A foreign key after it goes apart on every version, as `DROP CONSTRAINT` holds the name from
 * 12.1 on too. A `CHECK` after it stays, as MariaDB changes one in a single ALTER TABLE, which leaves
 * the table the `CHECK` it had where a row breaks the new one.
 *
 * A rename of the table beside any other operation is refused there too, though MariaDB runs it. Where
 * one ALTER TABLE renames the table and copies it, MariaDB, from 10.4 to 13.1, drops the table's
 * foreign keys, and leaves the ones that reference the table naming it as it was, both without a word
 * (MDEV-25885). Whether it copies the table depends on the table too, which the builder does not hold,
 * so {@see Table::toStatements()} gives every rename an ALTER TABLE of its own, after the others.
 *
 * `ALGORITHM=COPY` makes any ALTER TABLE copy the table, so under it a rename loses the foreign keys
 * even by itself, and `DROP CONSTRAINT` keeps the foreign key it names: both are refused there, the
 * second unless the constraint itself is given, which says its kind. A rename is refused under
 * `LOCK=NONE` and `LOCK=SHARED` too, as MariaDB renames a table only under `LOCK=EXCLUSIVE`, and would
 * say so once the statements ahead of the rename had run.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-import-type AlterOperation from Table
 */
class TableRenderer extends BaseTableRenderer
{
    /**
     * The table's comment, refused past 2048 characters or with a character beyond U+FFFF.
     *
     * @throws UnsupportedFeatureException for a comment MariaDB would not keep as it is written
     */
    protected function renderComment(Table $table, string $comment): string
    {
        if (mb_strlen($comment) > 2048) {
            throw new UnsupportedFeatureException('MariaDB keeps a table comment of up to 2048 characters, and the comment of ' . $table->name . ' has ' . mb_strlen($comment) . '.');
        }

        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $comment) === 1) {
            throw new UnsupportedFeatureException("MariaDB keeps a comment in utf8mb3, which has no character beyond U+FFFF, such as an emoji; drop it from the comment of {$table->name}.");
        }

        return parent::renderComment($table, $comment);
    }

    /**
     * Render one ALTER TABLE operation, a primary key's drop as `DROP PRIMARY KEY`, a foreign key's as
     * `DROP FOREIGN KEY`, and a rename of the table by its whole new name: one given without a schema
     * takes the schema the table is in. MariaDB would leave its prefix out, or, where the schema is a
     * database, move the table to the current one. A column is renamed from 10.5, which brought
     * `RENAME COLUMN`: before it, `CHANGE COLUMN` renames one and restates its whole definition, which
     * a rename does not hold.
     *
     * @param AlterOperation $operation
     *
     * @throws UnsupportedFeatureException for a column renamed before 10.5, for a constraint added `NOT VALID`, or validated, for a rename under a lock
     *                                     that is not exclusive or an algorithm that copies the table, and for a
     *                                     constraint dropped by its name alone under that algorithm
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        $constraint = $operation['type'] === 'DROP CONSTRAINT' ? $operation['constraint'] ?? null : null;
        $copies = $table->algorithm === AlterAlgorithm::Copy;

        return match (true) {
            $operation['type'] === 'RENAME COLUMN' && !$this->dialect->supports(Feature::RenameColumn) => throw UnsupportedFeatureException::forVersion($this->dialect, Feature::RenameColumn, 'MariaDB', 'RENAME COLUMN'),
            $operation['type'] === 'RENAME TO' && ($table->lock === AlterLock::None || $table->lock === AlterLock::Shared) => throw new UnsupportedFeatureException("MariaDB renames a table only under LOCK=EXCLUSIVE, not LOCK={$table->lock->value}; rename {$table->name} in a Table::alter() of its own, without lock()."),
            $operation['type'] === 'RENAME TO' && $copies => throw new UnsupportedFeatureException("MariaDB loses a table's foreign keys to a rename under ALGORITHM=COPY; rename {$table->name} in a Table::alter() of its own, without algorithm()."),
            $operation['type'] === 'DROP CONSTRAINT' && $constraint === null && $copies => throw new UnsupportedFeatureException("MariaDB keeps a foreign key that DROP CONSTRAINT names under ALGORITHM=COPY; give dropConstraint() the constraint {$operation['name']} itself, not its name."),
            $operation['type'] === 'ADD CONSTRAINT' && self::isNotValid($operation['constraint']) => throw new UnsupportedFeatureException("MariaDB has no NOT VALID: it checks every row of {$table->name} as it adds a constraint."),
            $operation['type'] === 'VALIDATE CONSTRAINT' => throw new UnsupportedFeatureException("MariaDB has no VALIDATE CONSTRAINT: it checks every row of {$table->name} as it adds a constraint, such as {$operation['name']}."),
            $constraint instanceof PrimaryKey => 'DROP PRIMARY KEY',
            $constraint instanceof ForeignKey => 'DROP FOREIGN KEY ' . $this->dialect->quoteIdentifier($constraint->name),
            $operation['type'] === 'RENAME TO' => parent::renderAlterOperation($table, ['type' => 'RENAME TO', 'name' => $this->renamed($table->name, $operation['name'])]),
            default => parent::renderAlterOperation($table, $operation),
        };
    }

    /**
     * Whether the operation starts the next ALTER TABLE, given those queued before it in this one: a
     * change to a column, or its drop, beside its rename; a constraint added by the name of a foreign key
     * dropped, where MariaDB still holds it; and any operation beside a rename of the table.
     *
     * @param list<AlterOperation> $queued
     * @param AlterOperation       $operation
     */
    protected function apartFrom(array $queued, array $operation): bool
    {
        return $this->refusal($queued, $operation) !== null;
    }

    /**
     * The operations with a change of the table's character set before all the others, and a rename of
     * the table after them.
     *
     * The others so share an ALTER TABLE as they would without the rename: MariaDB refuses to drop an index that a foreign key needs, or the primary
     * key of an AUTO_INCREMENT column, in a statement that does not replace it.
     *
     * A column added or redefined without a character set takes the table's as its ALTER TABLE leaves
     * it, so in one that ran before the change it would take the one the table had.
     *
     * The others then run on the table by the name it had, as they do in one ALTER TABLE that renames
     * it. A foreign key that references the table by the name a rename gave it is given the name it
     * had, and follows the rename. Two renames are one, to the name the table has after both, as nothing
     * runs between them.
     *
     * @return list<AlterOperation>
     */
    protected function inOrder(Table $table): array
    {
        $name = $table->name;
        [$charset, $others, $rename] = [[], [], []];
        foreach ($table->alterOperations as $operation) {
            if ($operation['type'] === 'RENAME TO') {
                $name = $this->renamed($name, $operation['name']);
                $rename = [['type' => 'RENAME TO', 'name' => $name]];
            } elseif ($operation['type'] === 'CHARSET') {
                $charset[] = $operation;
            } elseif ($operation['type'] === 'ADD CONSTRAINT' && $operation['constraint'] instanceof ForeignKey && $this->references($operation['constraint'], $name)) {
                $key = $operation['constraint'];
                $others[] = ['type' => 'ADD CONSTRAINT', 'constraint' => (clone $key)->references($table->name, $key->referenceColumns)];
            } else {
                $others[] = $operation;
            }
        }

        return [...$charset, ...$others, ...$rename];
    }

    /**
     * Render ALTER TABLE, refusing an operation that cannot stand beside one before it.
     *
     * @throws UnsupportedFeatureException for an operation {@see Table::toStatements()} gives an ALTER TABLE of its own
     */
    protected function renderAlter(Table $component): string
    {
        $queued = [];
        foreach ($component->alterOperations as $operation) {
            $refusal = $this->refusal($queued, $operation);
            if ($refusal !== null) {
                throw new UnsupportedFeatureException($refusal . ' Table::toStatements() gives it an ALTER TABLE of its own.');
            }

            $queued[] = $operation;
        }

        return parent::renderAlter($component);
    }

    protected function renderTruncate(Table $component): string
    {
        if ($component->restartIdentity || $component->continueIdentity) {
            throw new UnsupportedFeatureException(
                'MariaDB TRUNCATE TABLE does not support RESTART IDENTITY / CONTINUE IDENTITY; '
                . 'AUTO_INCREMENT is always reset by TRUNCATE.'
            );
        }

        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException(
                'MariaDB TRUNCATE TABLE does not support CASCADE / RESTRICT.'
            );
        }

        return sprintf(
            'TRUNCATE TABLE %s',
            $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name))
        );
    }

    /**
     * Whether a foreign key references the table of that name, by the names the dialect writes for both:
     * where the key's is of no database, MariaDB looks for it in the table's own.
     */
    private function references(ForeignKey $key, string $table): bool
    {
        $written = $this->dialect->resolveTableName($table);

        return $this->renamed($written, $this->dialect->resolveTableName($key->referenceTable)) === $written;
    }

    /**
     * Why the operation cannot stand beside one queued before it in the same ALTER TABLE, or null where
     * it can.
     *
     * @param list<AlterOperation> $queued
     * @param AlterOperation       $operation
     */
    private function refusal(array $queued, array $operation): ?string
    {
        foreach ($queued as $before) {
            if ($before['type'] === 'RENAME TO' || $operation['type'] === 'RENAME TO') {
                return "MariaDB can lose a table's foreign keys to its rename beside another operation in one ALTER TABLE.";
            }

            $column = self::changedBesideRename($before, $operation);
            if ($column !== null) {
                return "MariaDB takes no change to column {$column} beside its rename in one ALTER TABLE.";
            }

            $held = $this->heldName($before, $operation);
            if ($held !== null) {
                return $held;
            }
        }

        return null;
    }

    /**
     * Why the constraint the second operation adds cannot take its name yet, or null where it can: the
     * first drops the foreign key that has it, by its definition, or by the name alone where the one
     * added is a foreign key.
     *
     * @param AlterOperation $drop
     * @param AlterOperation $add
     */
    private function heldName(array $drop, array $add): ?string
    {
        if ($drop['type'] !== 'DROP CONSTRAINT' || $add['type'] !== 'ADD CONSTRAINT') {
            return null;
        }

        $dropped = $drop['constraint'] ?? null;
        $added = $add['constraint'];
        if (!$added instanceof Constraint || $added->name !== $drop['name']) {
            return null;
        }

        return match (true) {
            $added instanceof Check && $dropped instanceof ForeignKey => "MariaDB takes no CHECK {$added->name} beside the drop of the foreign key by that name in one ALTER TABLE.",
            !$added instanceof ForeignKey, $dropped !== null && !$dropped instanceof ForeignKey => null,
            !$this->dialect->supports(Feature::RedefineForeignKey) => UnsupportedFeatureException::forVersion(
                $this->dialect,
                Feature::RedefineForeignKey,
                'MariaDB',
                "foreign key {$added->name} dropped and added again in one ALTER TABLE"
            )->getMessage(),
            $dropped === null => "MariaDB takes no foreign key added by the name of one that DROP CONSTRAINT drops in the same ALTER TABLE; give dropConstraint() the foreign key {$added->name} itself, not its name.",
            default => null,
        };
    }

    /**
     * The column one of two operations changes or drops, where the other renames it, by either name
     * and whichever comes first; null where it does not, or the two are not a rename and a change.
     *
     * @param AlterOperation $one
     * @param AlterOperation $other
     */
    private static function changedBesideRename(array $one, array $other): ?string
    {
        [$rename, $change] = $one['type'] === 'RENAME COLUMN' ? [$one, $other] : [$other, $one];
        if ($rename['type'] !== 'RENAME COLUMN') {
            return null;
        }

        $column = match ($change['type']) {
            'MODIFY COLUMN' => $change['column']->name,
            'DROP COLUMN' => $change['name'],
            default => null,
        };

        return in_array($column, [$rename['old'], $rename['new']], true) ? $column : null;
    }
}
