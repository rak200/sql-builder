<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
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
 * foreign key given to it drops with `DROP FOREIGN KEY`: in an ALTER TABLE that rebuilds the table,
 * as dropping its primary key, changing a column's type or adding a foreign key does, `DROP
 * CONSTRAINT` keeps a foreign key in place and enforced, without a word, from 10.4 to 13.1
 * (MDEV-28904, MDEV-32270), and 10.4 keeps one in its dictionary, under the old name, when the
 * statement renames the table too. A constraint dropped by its name keeps `DROP CONSTRAINT`, as
 * nothing says what kind it is.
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
     * Render one ALTER TABLE operation, a primary key's drop as `DROP PRIMARY KEY` and a foreign key's
     * as `DROP FOREIGN KEY`.
     *
     * @param AlterOperation $operation
     */
    protected function renderAlterOperation(Table $table, array $operation): string
    {
        $constraint = $operation['type'] === 'DROP CONSTRAINT' ? $operation['constraint'] ?? null : null;

        return match (true) {
            $constraint instanceof PrimaryKey => 'DROP PRIMARY KEY',
            $constraint instanceof ForeignKey => 'DROP FOREIGN KEY ' . $this->dialect->quoteIdentifier($constraint->name),
            default => parent::renderAlterOperation($table, $operation),
        };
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
}
