<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * A change to a schema, written once as the statements that apply it, which derives the statements
 * that undo it.
 *
 * A migration extends this class and gives {@see up()}. {@see down()} reverses each of its
 * statements, the last first, so that what was created last, and may depend on what came before it,
 * goes first. A migration whose `up()` holds a statement that cannot be reversed, such as a
 * `DROP TABLE`, overrides `down()` to write it by hand.
 *
 * {@see upStatements()} and {@see downStatements()} render either list for a dialect, statement by
 * statement, in the order they run; running them, and recording which migrations ran, is left to
 * the application.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
abstract class Migration
{
    /**
     * The statements that apply the migration, in the order they run.
     *
     * @return list<Reversible>
     */
    abstract public function up(): array;

    /**
     * The statements that undo the migration: each statement of {@see up()} reversed, the last first.
     *
     * @return list<Reversible>
     *
     * @throws IrreversibleException where `up()` holds a statement that cannot be reversed
     */
    public function down(): array
    {
        return array_map(static fn (Reversible $statement): Reversible => $statement->reverse(), array_reverse($this->up()));
    }

    /**
     * The SQL of {@see up()} on the dialect, in the order it runs.
     *
     * @return list<string>
     */
    public function upStatements(Dialect $dialect): array
    {
        return self::render($this->up(), $dialect);
    }

    /**
     * The SQL of {@see down()} on the dialect, in the order it runs.
     *
     * @return list<string>
     *
     * @throws IrreversibleException where `up()` holds a statement that cannot be reversed, and `down()` is not written by hand
     */
    public function downStatements(Dialect $dialect): array
    {
        return self::render($this->down(), $dialect);
    }

    /**
     * Each statement's SQL, in order: a table's through {@see Table::toStatements()}, as it may take
     * more than one, and any other's through `toSql()`.
     *
     * @param list<Reversible> $statements
     *
     * @return list<string>
     */
    private static function render(array $statements, Dialect $dialect): array
    {
        $sql = [];
        foreach ($statements as $statement) {
            array_push($sql, ...($statement instanceof Table ? $statement->toStatements($dialect) : [$statement->toSql($dialect)]));
        }

        return $sql;
    }
}
