<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres;

use DateTimeInterface;
use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\LikeExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\NextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as DefaultBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer as DefaultConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer as DefaultExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\LikeExpressionRenderer as DefaultLikeExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer as DefaultNextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as DefaultRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as DefaultStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as DefaultUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as DefaultColumnRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as DefaultIndexRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer as DefaultPrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer as DefaultSequenceRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as DefaultTableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer as DefaultUniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer as DefaultViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as DefaultDeleteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as DefaultInsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer as DefaultMergeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer as DefaultSelectRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as DefaultSetRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as DefaultUpdateRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL dialect.
 *
 * Differs from the {@see DefaultDialect} in:
 * - **Identifier quoting** uses double quotes instead of backticks.
 * - **String escaping** only doubles single quotes; backslashes are literal
 *   (PostgreSQL standard-conforming strings).
 * - **ON DUPLICATE KEY UPDATE** is rejected — PostgreSQL uses `ON CONFLICT`.
 * - **What arrived in a version**: `MERGE` and `NULLS [NOT] DISTINCT` render
 *   from 15, `RETURNING` on MERGE and a change to a generated column's
 *   expression from 17, and a virtual generated column from 18 (see
 *   {@see supportedSince()}). Without a version, none of them does;
 *   {@see Postgres15Dialect} renders for 15.
 * - **An index** takes its table's schema, on the table for CREATE and on the index for DROP
 *   (see {@see IndexRenderer}).
 * - **A generated column** is refused as a primary key where it is virtual, and its expression
 *   changes through `SET EXPRESSION` (see {@see ColumnRenderer} and {@see TableRenderer}).
 * - **An `Enum` and a `Set`** are refused: PostgreSQL makes an enumerated type with a `CREATE TYPE` of
 *   its own, which the builder has no form of, and has no set (see {@see columnType()}).
 * - **A column** takes a collation, in a schema where it names one, and neither `UNSIGNED`, a character
 *   set nor `ON UPDATE CURRENT_TIMESTAMP` (see {@see columnAttributes()} and {@see ColumnRenderer}).
 * - **A rename** is the one operation of its ALTER TABLE, and a table's new name takes no schema (see
 *   {@see TableRenderer}).
 * - **The validation of a constraint** is in an ALTER TABLE with other validations alone, as beside
 *   any other operation it blocks writes while it reads the table (see {@see TableRenderer}).
 * - **`LOCK` and `ALGORITHM`** on an ALTER TABLE are refused, as PostgreSQL has neither (see
 *   {@see TableRenderer}).
 * - **A comment** is a `COMMENT ON` of its own, which `Table::toStatements()` gives it; `toSql()`
 *   refuses one (see {@see TableRenderer}).
 * - **A GRANT or a REVOKE** takes no privilege to define a table, and no host in a user's name (see
 *   {@see PrivilegeRenderer}).
 * - **A lock** is refused on a query with GROUP BY, HAVING or DISTINCT, and on an operand of a set
 *   operation, as PostgreSQL rejects both (see {@see SelectRenderer} and {@see SetRenderer}).
 * - **Functions** cast the first part of a concatenation and the value of `STRING_AGG()` to `TEXT`,
 *   which PostgreSQL's `||` and `STRING_AGG()` require, and round `EXTRACT`'s second down to the
 *   whole second (see {@see ConcatExpressionRenderer}).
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
    /**
     * The version of PostgreSQL from which this dialect renders a feature.
     *
     * Each version is the first of the releases measured, 14 to 18, that runs the feature.
     *
     * @return bool|string true for every version, false for none, or the first version that has it
     */
    public function supportedSince(Feature $feature): bool|string
    {
        return match ($feature) {
            Feature::Merge, Feature::NullsDistinct => '15',
            Feature::MergeReturning, Feature::ModifyGeneratedColumn => '17',
            Feature::VirtualGeneratedColumn => '18',
            Feature::OnDuplicateKeyUpdate, Feature::OnConflictUpdateWithoutTarget, Feature::UpdateOrderByLimit,
            Feature::DeleteOrderByLimit, Feature::UpdateFromOrderBy, Feature::DeleteUsingOrderByLimit, Feature::IndexInTable,
            Feature::RenameWithOtherChanges, Feature::CommentInTable, Feature::ViewIfNotExists, Feature::LockWithGrouping,
            Feature::LockInSetOperation, Feature::AlterLockAlgorithm, Feature::DefinitionPrivileges, Feature::UserHost,
            Feature::EnumColumn, Feature::UnsignedColumn, Feature::ColumnCharset, Feature::TableCharset, Feature::OnUpdateCurrentTimestamp => false,
            default => parent::supportedSince($feature),
        };
    }

    /** Quote an identifier in double quotes, each part of a qualified name on its own, a double quote inside a part doubled. */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->quoteParts($identifier, '"');
    }

    /** Quote one identifier whole in double quotes, a dot in it kept as part of the name and a double quote doubled. */
    public function quoteSingleIdentifier(string $identifier): string
    {
        return $this->quotePart($identifier, '"');
    }

    /** Quote a string escaping only the single quote, as a standard Postgres string does, and any other value as the default dialect does. */
    public function quoteValue(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . str_replace("'", "''", mb_convert_encoding($value, 'UTF-8', 'UTF-8')) . "'";
        }

        return parent::quoteValue($value);
    }

    /**
     * The default text, then the value's UTC offset: a `TIMESTAMPTZ` column needs it to store the
     * instant the value names, and a `TIMESTAMP` column, which keeps no time zone, ignores it.
     *
     * @param DateTimeInterface $value the date and time to write
     */
    public function dateTimeLiteral(DateTimeInterface $value): string
    {
        return parent::dateTimeLiteral($value) . $value->format('P');
    }

    /** None: PostgreSQL takes an OFFSET alone, and rejects both `-1` and the largest unsigned BIGINT. */
    public function unboundedLimit(): ?string
    {
        return null;
    }

    /**
     * The type a column renders with, in PostgreSQL's names.
     *
     * PostgreSQL has no `TINYINT`, `MEDIUMINT`, `YEAR`, `DATETIME`, `DOUBLE`, sized text or blob
     * types, so each maps to the type that holds its values: `SMALLINT`, `INT`, `SMALLINT`,
     * `TIMESTAMP`, `DOUBLE PRECISION`, `TEXT` and `BYTEA`; `FLOAT` becomes `REAL`, as a bare `FLOAT`
     * there means double precision. A size renders only where PostgreSQL takes a modifier
     * (`CHAR`, `VARCHAR`, `DECIMAL`, `TIME`, `TIMESTAMP` and `TIMESTAMPTZ`), and is refused on any
     * other type, as PostgreSQL 17 rejects `INT(11)` and `TEXT(10)`.
     *
     * @throws UnsupportedFeatureException for an `Enum` or a `Set`, when a size is set on a type that takes none here, or where {@see columnAttributes()} refuses an attribute
     * @throws InvalidArgumentException    where {@see columnSize()} refuses the size, or {@see columnAttributes()} an attribute
     */
    public function columnType(Column $column): string
    {
        $type = match ($column->type) {
            DataType::TinyInt, DataType::Year => 'SMALLINT',
            DataType::MediumInt => 'INT',
            DataType::Float => 'REAL',
            DataType::Double => 'DOUBLE PRECISION',
            DataType::TinyText, DataType::MediumText, DataType::LongText => 'TEXT',
            DataType::TinyBlob, DataType::Blob, DataType::MediumBlob, DataType::LongBlob => 'BYTEA',
            DataType::DateTime => 'TIMESTAMP',
            DataType::Enum, DataType::Set => throw new UnsupportedFeatureException("PostgreSQL has no {$column->type->value} in a column's definition; make {$column->name} a VARCHAR, and give the table a Check of its values."),
            default => $column->type->value,
        };

        $size = $this->columnSize($column);
        $attributes = $this->columnAttributes($column);
        if ($size === '') {
            return $type . $attributes;
        }

        $sized = [DataType::Char, DataType::VarChar, DataType::Decimal, DataType::Time, DataType::Timestamp, DataType::TimestampTz, DataType::DateTime];
        if (!in_array($column->type, $sized, true)) {
            throw new UnsupportedFeatureException("PostgreSQL takes no length on {$type}; drop the length of {$column->name}.");
        }

        return $type . $size . $attributes;
    }

    /**
     * The collation alone, refusing `UNSIGNED` and a character set, which PostgreSQL has none of.
     *
     * @throws UnsupportedFeatureException for an unsigned column, or one with a character set
     * @throws InvalidArgumentException    for a collation on a type that has none
     */
    protected function columnAttributes(Column $column): string
    {
        if ($column->unsigned) {
            throw new UnsupportedFeatureException("PostgreSQL has no unsigned number; drop unsigned() from {$column->name}, and give it a larger type or a Check.");
        }

        if ($column->charset !== null) {
            throw new UnsupportedFeatureException("PostgreSQL has one character set for the whole database; drop charset() from {$column->name}.");
        }

        return parent::columnAttributes($column);
    }

    protected function insertRenderer(): DefaultInsertRenderer
    {
        return $this->insertRenderer ??= new InsertRenderer($this);
    }

    protected function uniqueKeyRenderer(): DefaultUniqueKeyRenderer
    {
        return $this->uniqueKeyRenderer ??= new UniqueKeyRenderer($this);
    }

    protected function columnRenderer(): DefaultColumnRenderer
    {
        return $this->columnRenderer ??= new ColumnRenderer($this);
    }

    protected function tableRenderer(): DefaultTableRenderer
    {
        return $this->tableRenderer ??= new TableRenderer($this);
    }

    protected function indexRenderer(): DefaultIndexRenderer
    {
        return $this->indexRenderer ??= new IndexRenderer($this);
    }

    protected function mergeRenderer(): DefaultMergeRenderer
    {
        return $this->mergeRenderer ??= new MergeRenderer($this);
    }

    protected function selectRenderer(): DefaultSelectRenderer
    {
        return $this->selectRenderer ??= new SelectRenderer($this);
    }

    protected function setRenderer(): DefaultSetRenderer
    {
        return $this->setRenderer ??= new SetRenderer($this);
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

    protected function sequenceRenderer(): DefaultSequenceRenderer
    {
        return $this->sequenceRenderer ??= new SequenceRenderer($this);
    }

    protected function privilegeRenderer(): DefaultPrivilegeRenderer
    {
        return $this->privilegeRenderer ??= new PrivilegeRenderer($this);
    }

    protected function uuidInputExpressionRenderer(): DefaultUuidInputExpressionRenderer
    {
        return $this->uuidInputExpressionRenderer ??= new UuidInputExpressionRenderer($this);
    }

    protected function nextValueExpressionRenderer(): DefaultNextValueExpressionRenderer
    {
        return $this->nextValueExpressionRenderer ??= new NextValueExpressionRenderer($this);
    }

    protected function binaryExpressionRenderer(): DefaultBinaryExpressionRenderer
    {
        return $this->binaryExpressionRenderer ??= new BinaryExpressionRenderer($this);
    }

    protected function likeExpressionRenderer(): DefaultLikeExpressionRenderer
    {
        return $this->likeExpressionRenderer ??= new LikeExpressionRenderer($this);
    }

    protected function regexpExpressionRenderer(): DefaultRegexpExpressionRenderer
    {
        return $this->regexpExpressionRenderer ??= new RegexpExpressionRenderer($this);
    }

    protected function concatExpressionRenderer(): DefaultConcatExpressionRenderer
    {
        return $this->concatExpressionRenderer ??= new ConcatExpressionRenderer($this);
    }

    protected function extractExpressionRenderer(): DefaultExtractExpressionRenderer
    {
        return $this->extractExpressionRenderer ??= new ExtractExpressionRenderer($this);
    }

    protected function stringAggExpressionRenderer(): DefaultStringAggExpressionRenderer
    {
        return $this->stringAggExpressionRenderer ??= new StringAggExpressionRenderer($this);
    }
}
