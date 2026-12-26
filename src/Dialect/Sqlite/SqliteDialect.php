<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as DefaultBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer as DefaultCastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer as DefaultDateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer as DefaultExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\GroupingExpressionRenderer as DefaultGroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer as DefaultJoinRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer as DefaultJsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer as DefaultJsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer as DefaultJsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer as DefaultJsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer as DefaultNextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer as DefaultRandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as DefaultRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as DefaultStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UnaryExpressionRenderer as DefaultUnaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as DefaultColumnRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\EnumTypeRenderer as DefaultEnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ForeignKeyRenderer as DefaultForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as DefaultIndexRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer as DefaultPrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SchemaRenderer as DefaultSchemaRenderer;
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
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\CastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\DateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\EnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JoinRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\NextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\RandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\UnaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite dialect, for SQLite 3.39 and later.
 *
 * Differs from the {@see DefaultDialect} in:
 * - **String escaping** only doubles single quotes: a backslash is an ordinary character in a
 *   SQLite string, so escaping one stores two.
 * - **Booleans** render as `1` and `0`, the values SQLite stores for them.
 * - **Set operations** put no parentheses around their operands, and an INSERT from a SELECT that
 *   has an ON CONFLICT gets a WHERE when the SELECT has none (see {@see SetRenderer} and
 *   {@see InsertRenderer}).
 * - **Null-safe comparison** is `IS` and `IS NOT` (see {@see BinaryExpressionRenderer}).
 * - **DDL** takes SQLite's own forms: `INTEGER PRIMARY KEY AUTOINCREMENT`, `NOT NULL` on each column
 *   that a primary key constraint names, parentheses around a DEFAULT that is not a literal, and
 *   `DELETE FROM` for TRUNCATE (see {@see ColumnRenderer} and {@see TableRenderer}).
 * - **What SQLite has no form of** is refused: MERGE, sequences, schemas, `LATERAL`, `ROLLUP` and
 *   its kin, `ANY` and `ALL`, `ON DUPLICATE KEY UPDATE`, row locks (see {@see SelectRenderer}),
 *   `EXCEPT ALL` and `INTERSECT ALL` (see {@see SetRenderer}), a primary key on a generated column
 *   (see {@see ColumnRenderer}), an `ENUM` and a `SET` (see {@see columnType()}), an unsigned number and a character set (see {@see columnAttributes()}),
 *   `ON UPDATE CURRENT_TIMESTAMP`, a comment on a table or a column, and most of ALTER TABLE, its
 *   `LOCK` and `ALGORITHM` included (see {@see TableRenderer}).
 * - **`DELETE … USING`** becomes `WHERE EXISTS`, a subquery over the other tables that holds the
 *   statement's WHERE (see {@see DeleteRenderer}).
 * - **Functions** take SQLite's forms: `DATE()`, `DATETIME()` and `TIME()` for a cast to a date or a
 *   time, `STRFTIME()` for `EXTRACT`, `DATETIME()` for a moved date, held to the last day of a month
 *   (see {@see DateAddExpressionRenderer}), a scaled `RANDOM()`, and `GROUP_CONCAT()`.
 *
 * Identifiers keep the default dialect's backticks. SQLite reads the standard double quotes too, but
 * it takes a double-quoted name that matches no column for a string, so a misspelled column would
 * compare as a constant instead of failing. In backticks a name is never anything else.
 *
 * A qualified name passes through, because SQLite addresses an attached database that way:
 * `rep.events` is the table `events` of the database attached as `rep`.
 *
 * The dialect gates nothing on its version. 3.39 is where the newest syntax it renders arrived, RIGHT
 * and FULL JOIN, and an older SQLite rejects what it lacks as a syntax error. The one exception is an
 * ordered {@see Expr::stringAgg()}, whose `ORDER BY` inside the aggregate SQLite takes from 3.44 (see
 * {@see StringAggExpressionRenderer}).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SqliteDialect extends DefaultDialect
{
    /**
     * The version of SQLite from which this dialect renders a feature, which is never a version.
     *
     * Every feature it renders runs from 3.39, and what it refuses no release measured runs, except a
     * regular-expression match that ignores case: `REGEXP` calls the application's `regexp()`
     * function, and only that function knows how a pattern says so.
     *
     * @return bool|string true for every version, false for none, or the first version that has it
     */
    public function supportedSince(Feature $feature): bool|string
    {
        return match ($feature) {
            Feature::OnDuplicateKeyUpdate, Feature::OnConflictConstraint, Feature::UpdateOrderByLimit, Feature::DeleteOrderByLimit,
            Feature::UpdateFromOrderBy, Feature::DeleteUsingOrderByLimit, Feature::Merge, Feature::MergeReturning, Feature::LateralJoin,
            Feature::Rollup, Feature::Cube, Feature::GroupingSets, Feature::CaseInsensitiveRegexp, Feature::IndexInTable,
            Feature::ModifyColumn, Feature::RenameWithOtherChanges, Feature::RedefineForeignKey, Feature::NullsDistinct, Feature::Schemas,
            Feature::Sequences, Feature::DropSequenceCascade, Feature::EnumTypes, Feature::RowLocking, Feature::LockSkipLocked, Feature::LockOf,
            Feature::LockWithGrouping, Feature::LockInSetOperation, Feature::ExceptAll, Feature::IntersectAll,
            Feature::DistinctOn, Feature::IndexNullsPlacement, Feature::IndexInclude, Feature::NonBTreeIndex,
            Feature::ConcurrentIndex, Feature::ModifyGeneratedColumn, Feature::Comments, Feature::CommentInTable, Feature::NotValidConstraint,
            Feature::AlterLockAlgorithm, Feature::Privileges, Feature::AllTablesPrivileges, Feature::FutureTablesPrivileges,
            Feature::SchemaPrivileges, Feature::SequencePrivileges, Feature::TruncatePrivilege, Feature::DefinitionPrivileges,
            Feature::AllPrivilegesOnColumns, Feature::GrantOptionPerPrivilege, Feature::RevokeAllWithGrantOption, Feature::RevokeCascade,
            Feature::UserHost, Feature::EnumColumn, Feature::UnsignedColumn, Feature::ColumnCharset, Feature::TableCharset, Feature::OnUpdateCurrentTimestamp => false,
            default => parent::supportedSince($feature),
        };
    }

    /**
     * Quote a value, escaping only the single quote, and writing a boolean as `1` or `0`.
     *
     * `TRUE` is a keyword SQLite also takes, but on the right of `IS` it asks whether the left side
     * is true rather than whether it equals 1, so the null-safe `x IS TRUE` would match a 5.
     */
    public function quoteValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_string($value) => "'" . str_replace("'", "''", mb_convert_encoding($value, 'UTF-8', 'UTF-8')) . "'",
            default => parent::quoteValue($value),
        };
    }

    /**
     * The type a column renders with: the `DataType` case's SQL name, but for three kinds of column.
     *
     * SQLite takes any type name, and reads from it how the column converts what it stores. An
     * auto-increment integer is `INTEGER`, the only name AUTOINCREMENT goes with. JSON, in either
     * case, and UUID are `TEXT`, because SQLite reads their own names as numeric: the JSON text
     * `1.10` would come back as the number 1.1, and a UUID of 32 decimal digits as a float.
     *
     * Those names take no size, and the size is checked all the same, so that a column is refused
     * here as on every other dialect.
     *
     * @throws UnsupportedFeatureException for an `Enum` or a `Set`, or where {@see columnAttributes()} refuses an attribute SQLite has none of
     * @throws InvalidArgumentException    where {@see columnSize()} refuses the size, or {@see columnAttributes()} an attribute
     */
    public function columnType(Column $column): string
    {
        if ($column->type === DataType::Enum || $column->type === DataType::Set) {
            throw new UnsupportedFeatureException("SQLite has no {$column->type->value}; make {$column->name} a VARCHAR, and give the table a Check of its values.");
        }

        $type = parent::columnType($column);
        $integers = [DataType::TinyInt, DataType::SmallInt, DataType::MediumInt, DataType::Int, DataType::BigInt];

        return match (true) {
            $column->autoIncrement && in_array($column->type, $integers, true) => 'INTEGER',
            $column->type === DataType::Json, $column->type === DataType::Jsonb, $column->type === DataType::Uuid => 'TEXT',
            default => $type,
        };
    }

    /**
     * The collation alone, refusing `UNSIGNED` and a character set, which SQLite has none of.
     *
     * @throws UnsupportedFeatureException for an unsigned column, or one with a character set
     * @throws InvalidArgumentException    for a collation on a type that has none
     */
    protected function columnAttributes(Column $column): string
    {
        if ($column->unsigned) {
            throw new UnsupportedFeatureException("SQLite has no unsigned number, and would store a negative one in {$column->name}; drop unsigned(), and give the table a Check.");
        }

        if ($column->charset !== null) {
            throw new UnsupportedFeatureException("SQLite has one character set for the whole database; drop charset() from {$column->name}.");
        }

        return parent::columnAttributes($column);
    }

    protected function selectRenderer(): DefaultSelectRenderer
    {
        return $this->selectRenderer ??= new SelectRenderer($this);
    }

    protected function setRenderer(): DefaultSetRenderer
    {
        return $this->setRenderer ??= new SetRenderer($this);
    }

    protected function insertRenderer(): DefaultInsertRenderer
    {
        return $this->insertRenderer ??= new InsertRenderer($this);
    }

    protected function updateRenderer(): DefaultUpdateRenderer
    {
        return $this->updateRenderer ??= new UpdateRenderer($this);
    }

    protected function deleteRenderer(): DefaultDeleteRenderer
    {
        return $this->deleteRenderer ??= new DeleteRenderer($this);
    }

    protected function mergeRenderer(): DefaultMergeRenderer
    {
        return $this->mergeRenderer ??= new MergeRenderer($this);
    }

    protected function tableRenderer(): DefaultTableRenderer
    {
        return $this->tableRenderer ??= new TableRenderer($this);
    }

    protected function columnRenderer(): DefaultColumnRenderer
    {
        return $this->columnRenderer ??= new ColumnRenderer($this);
    }

    protected function viewRenderer(): DefaultViewRenderer
    {
        return $this->viewRenderer ??= new ViewRenderer($this);
    }

    protected function sequenceRenderer(): DefaultSequenceRenderer
    {
        return $this->sequenceRenderer ??= new SequenceRenderer($this);
    }

    protected function enumTypeRenderer(): DefaultEnumTypeRenderer
    {
        return $this->enumTypeRenderer ??= new EnumTypeRenderer($this);
    }

    protected function privilegeRenderer(): DefaultPrivilegeRenderer
    {
        return $this->privilegeRenderer ??= new PrivilegeRenderer($this);
    }

    protected function indexRenderer(): DefaultIndexRenderer
    {
        return $this->indexRenderer ??= new IndexRenderer($this);
    }

    protected function schemaRenderer(): DefaultSchemaRenderer
    {
        return $this->schemaRenderer ??= new SchemaRenderer($this);
    }

    protected function uniqueKeyRenderer(): DefaultUniqueKeyRenderer
    {
        return $this->uniqueKeyRenderer ??= new UniqueKeyRenderer($this);
    }

    protected function foreignKeyRenderer(): DefaultForeignKeyRenderer
    {
        return $this->foreignKeyRenderer ??= new ForeignKeyRenderer($this);
    }

    protected function binaryExpressionRenderer(): DefaultBinaryExpressionRenderer
    {
        return $this->binaryExpressionRenderer ??= new BinaryExpressionRenderer($this);
    }

    protected function regexpExpressionRenderer(): DefaultRegexpExpressionRenderer
    {
        return $this->regexpExpressionRenderer ??= new RegexpExpressionRenderer($this);
    }

    protected function unaryExpressionRenderer(): DefaultUnaryExpressionRenderer
    {
        return $this->unaryExpressionRenderer ??= new UnaryExpressionRenderer($this);
    }

    protected function groupingExpressionRenderer(): DefaultGroupingExpressionRenderer
    {
        return $this->groupingExpressionRenderer ??= new GroupingExpressionRenderer($this);
    }

    protected function nextValueExpressionRenderer(): DefaultNextValueExpressionRenderer
    {
        return $this->nextValueExpressionRenderer ??= new NextValueExpressionRenderer($this);
    }

    protected function joinRenderer(): DefaultJoinRenderer
    {
        return $this->joinRenderer ??= new JoinRenderer($this);
    }

    protected function castExpressionRenderer(): DefaultCastExpressionRenderer
    {
        return $this->castExpressionRenderer ??= new CastExpressionRenderer($this);
    }

    protected function randomExpressionRenderer(): DefaultRandomExpressionRenderer
    {
        return $this->randomExpressionRenderer ??= new RandomExpressionRenderer($this);
    }

    protected function extractExpressionRenderer(): DefaultExtractExpressionRenderer
    {
        return $this->extractExpressionRenderer ??= new ExtractExpressionRenderer($this);
    }

    protected function dateAddExpressionRenderer(): DefaultDateAddExpressionRenderer
    {
        return $this->dateAddExpressionRenderer ??= new DateAddExpressionRenderer($this);
    }

    protected function stringAggExpressionRenderer(): DefaultStringAggExpressionRenderer
    {
        return $this->stringAggExpressionRenderer ??= new StringAggExpressionRenderer($this);
    }

    protected function jsonExpressionRenderer(): DefaultJsonExpressionRenderer
    {
        return $this->jsonExpressionRenderer ??= new JsonExpressionRenderer($this);
    }

    protected function jsonTextExpressionRenderer(): DefaultJsonTextExpressionRenderer
    {
        return $this->jsonTextExpressionRenderer ??= new JsonTextExpressionRenderer($this);
    }

    protected function jsonContainsExpressionRenderer(): DefaultJsonContainsExpressionRenderer
    {
        return $this->jsonContainsExpressionRenderer ??= new JsonContainsExpressionRenderer($this);
    }

    protected function jsonLengthExpressionRenderer(): DefaultJsonLengthExpressionRenderer
    {
        return $this->jsonLengthExpressionRenderer ??= new JsonLengthExpressionRenderer($this);
    }
}
