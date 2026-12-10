<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as DefaultBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as DefaultUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as DefaultTableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer as DefaultUniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer as DefaultViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as DefaultDeleteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as DefaultInsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer as DefaultMergeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as DefaultUpdateRenderer;
use Stringable;

/**
 * PostgreSQL dialect.
 *
 * Differs from the {@see DefaultDialect} in:
 * - **Identifier quoting** uses double quotes instead of backticks.
 * - **String escaping** only doubles single quotes; backslashes are literal
 *   (PostgreSQL standard-conforming strings).
 * - **ON DUPLICATE KEY UPDATE** is rejected — PostgreSQL uses `ON CONFLICT`.
 *
 * Placeholders are the default binder's `?`, which `pdo_pgsql` rewrites into
 * PostgreSQL's own `$1`, `$2`, … before preparing on the server.
 *
 * Postgres-only multi-table forms (`UPDATE ... FROM`, `DELETE ... USING`) and
 * `RETURNING` are inherited from the permissive default.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PostgresDialect extends DefaultDialect
{
    /** Quote an identifier in double quotes, each part of a qualified name on its own, a double quote inside a part doubled. */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->quoteParts($identifier, '"');
    }

    /** Quote a value, escaping only the single quote, as a standard Postgres string does. */
    public function quoteValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            is_float($value) => (string) $value,
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_string($value), $value instanceof Stringable => "'" . str_replace(
                "'",
                "''",
                mb_convert_encoding((string) $value, 'UTF-8', 'UTF-8')
            ) . "'",
            default => throw new InvalidArgumentException(
                'Cannot quote a value of type ' . get_debug_type($value) . '.'
            ),
        };
    }

    /** None: PostgreSQL takes an OFFSET alone, and rejects both `-1` and the largest unsigned BIGINT. */
    public function unboundedLimit(): ?string
    {
        return null;
    }

    protected function insertRenderer(): DefaultInsertRenderer
    {
        return $this->insertRenderer ??= new InsertRenderer($this);
    }

    protected function uniqueKeyRenderer(): DefaultUniqueKeyRenderer
    {
        return $this->uniqueKeyRenderer ??= new UniqueKeyRenderer($this);
    }

    protected function tableRenderer(): DefaultTableRenderer
    {
        return $this->tableRenderer ??= new TableRenderer($this);
    }

    protected function mergeRenderer(): DefaultMergeRenderer
    {
        return $this->mergeRenderer ??= new MergeRenderer($this);
    }

    protected function updateRenderer(): DefaultUpdateRenderer
    {
        return $this->updateRenderer ??= new UpdateRenderer($this);
    }

    protected function deleteRenderer(): DefaultDeleteRenderer
    {
        return $this->deleteRenderer ??= new DeleteRenderer($this);
    }

    protected function viewRenderer(): DefaultViewRenderer
    {
        return $this->viewRenderer ??= new ViewRenderer($this);
    }

    protected function uuidInputExpressionRenderer(): DefaultUuidInputExpressionRenderer
    {
        return $this->uuidInputExpressionRenderer ??= new UuidInputExpressionRenderer($this);
    }

    protected function binaryExpressionRenderer(): DefaultBinaryExpressionRenderer
    {
        return $this->binaryExpressionRenderer ??= new BinaryExpressionRenderer($this);
    }
}
