<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\CastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\EnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\FunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JoinRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\NativeUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\OrderRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\WindowRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as DefaultBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer as DefaultCastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer as DefaultConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer as DefaultDateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExcludedExpressionRenderer as DefaultExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer as DefaultFunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\GroupingExpressionRenderer as DefaultGroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer as DefaultJoinRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer as DefaultJsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer as DefaultJsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer as DefaultJsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer as DefaultJsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\OrderRenderer as DefaultOrderRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer as DefaultRandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as DefaultRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as DefaultStringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as DefaultUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidOutputExpressionRenderer as DefaultUuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\WindowRenderer as DefaultWindowRenderer;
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
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL dialect.
 *
 * Inherits the permissive baseline and adds the vendor-specific overrides:
 *
 * - **Schema simulation**: MariaDB has no schema namespace independent of
 *   the database. Any `schema.table` reference is flattened to
 *   `schema_table` via {@see resolveTableName()} / {@see resolveColumnReference()},
 *   so multi-tenant code that addresses tables with a schema prefix keeps
 *   working without touching the database. With {@see SchemaNames::Database} the
 *   schema is a database instead, and the name is written as it is given. A
 *   table renamed by a name without a schema stays in its own either way (see
 *   {@see TableRenderer}). The `Schema` DDL builder refuses to emit
 *   CREATE/DROP/ALTER SCHEMA (see {@see SchemaRenderer}).
 * - **Null-safe comparison**: rewrites `BinaryOperator::NullSafeEq` /
 *   `NullSafeNe` from the SQL-standard `IS [NOT] DISTINCT FROM` form to
 *   MariaDB's native `<=>` / `NOT (a <=> b)` (see {@see BinaryExpressionRenderer}).
 * - **Indexes**: DROP INDEX requires the parent table (`DROP INDEX name ON
 *   table`) and does not accept `CASCADE`. An index takes no expression as a
 *   key, no `NULLS FIRST` / `NULLS LAST`, no `WHERE` and no `INCLUDE`;
 *   `concurrently()` writes `LOCK=NONE` (see {@see IndexRenderer}).
 * - **Column types**: `Jsonb` is `JSON`, `TimestampTz` is `TIMESTAMP`, and `Uuid` is
 *   `BINARY(16)`, or MariaDB's own `UUID` with {@see UuidStorage::Native} (see
 *   {@see columnType()}).
 * - **A value in `Expr::uuid()`** is refused when it is not a UUID, as MariaDB
 *   would keep NULL or another UUID in its place (see {@see checkUuid()}).
 * - **An `ENUM` or a `SET`** is refused a value that ends with a space, which
 *   MariaDB would drop (see {@see columnValues()}).
 * - **Generated columns** render without `NULL`, which MariaDB takes beside
 *   none, and are refused `NOT NULL` and a primary key (see
 *   {@see ColumnRenderer}).
 * - **Comments** are refused past MariaDB's lengths, 1024 characters on a
 *   column and 2048 on a table, and with a character beyond U+FFFF, as
 *   MariaDB keeps a comment in utf8mb3 (see {@see ColumnRenderer} and
 *   {@see TableRenderer}).
 * - **Sequences** write `NOCACHE` and `NOCYCLE`, and DROP SEQUENCE accepts
 *   neither `CASCADE` nor `RESTRICT` (see {@see SequenceRenderer}).
 * - **A GRANT or a REVOKE** on every table of a schema is on `database.*`, its name
 *   escaped as the pattern MariaDB reads there, and is refused where a schema is a
 *   prefix (see {@see PrivilegeRenderer}).
 * - **TRUNCATE TABLE** rejects PostgreSQL-only `RESTART IDENTITY` /
 *   `CONTINUE IDENTITY` and `CASCADE` / `RESTRICT`.
 * - **What arrived in a version**: `RETURNING` on an UPDATE renders from 13.0
 *   (see {@see supportedSince()}). All else renders from 12.3, the oldest version
 *   the dialect takes.
 * - **Multi-table writes**: `Update::from()` and `Delete::using()` render as
 *   MariaDB's multi-table UPDATE and DELETE, which list the tables after
 *   `UPDATE` and before `FROM`; neither takes `RETURNING`, and the UPDATE
 *   takes no `ORDER BY` (see {@see UpdateRenderer} and {@see DeleteRenderer}).
 * - **What MariaDB has no form of**: `LATERAL` joins, `CUBE`,
 *   `GROUPING SETS`, a window's `GROUPS` frame, a lock that names its tables
 *   (`OF`), temporary views and a constraint added without checking the rows
 *   a table holds (`NOT VALID`) are rejected (see {@see JoinRenderer},
 *   {@see GroupingExpressionRenderer}, {@see WindowRenderer},
 *   {@see SelectRenderer}, {@see ViewRenderer} and {@see TableRenderer}).
 * - **What it runs as something else**: a `FULL` join, which it runs as an
 *   inner join, `SET DEFAULT` on a foreign key, which it runs as `RESTRICT`,
 *   and an index `USING HASH`, which InnoDB builds as a B-tree, are rejected (see
 *   {@see JoinRenderer}, {@see ForeignKeyRenderer} and {@see IndexRenderer}).
 *   So is a table's rename beside another operation in one ALTER TABLE, or
 *   under `ALGORITHM=COPY`, which can lose the table's foreign keys, and a
 *   constraint dropped by its name under `ALGORITHM=COPY`, which keeps a
 *   foreign key (see {@see TableRenderer}).
 * - **What it spells differently**: a GROUP BY that is one `ROLLUP` renders as
 *   `WITH ROLLUP`, and a share lock as `LOCK IN SHARE MODE` (see
 *   {@see SelectRenderer}); `NULLS FIRST` / `NULLS LAST` are emulated with
 *   `expr IS NULL` (see {@see OrderRenderer}).
 * - **Functions** take MariaDB's names: `CONCAT()`, `RAND()`, `DATE_ADD()`,
 *   `GROUP_CONCAT()` and the types its `CAST` takes; an aggregate's `FILTER`
 *   moves into its argument as a `CASE` (see {@see FunctionExpressionRenderer}).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class MariaDbDialect extends DefaultDialect
{
    /** MariaDB 12.3, a long-term release. */
    public const string MINIMUM_VERSION = '12.3';

    /** What the schema in `schema.table` is: a prefix of the table's name, or a database. */
    public private(set) SchemaNames $schemas = SchemaNames::Prefix;

    /** What a UUID is kept in: a `BINARY(16)`, or MariaDB's own `UUID`. */
    public private(set) UuidStorage $uuids = UuidStorage::Binary;

    /**
     * Take the version of MariaDB the dialect renders for, what a schema is, and what a UUID is kept in.
     *
     * @param ?string     $version the server's version, as every dialect takes it
     * @param SchemaNames $schemas What the schema in `schema.table` is. The prefix needs no database but
     *                             the connection's. A program can use both, with a dialect for each.
     * @param UuidStorage $uuids   What a UUID is kept in, for every UUID column that a statement names.
     *                             It has to be what the columns are, as the dialect does not read them.
     *
     * @throws InvalidArgumentException when the version does not start with a digit, or is before 12.3
     */
    public function __construct(?string $version = null, SchemaNames $schemas = SchemaNames::Prefix, UuidStorage $uuids = UuidStorage::Binary)
    {
        parent::__construct($version);

        $this->schemas = $schemas;
        $this->uuids = $uuids;
    }

    /**
     * The version of MariaDB from which this dialect renders a feature.
     *
     * Each version is the first of the releases measured that runs the feature. What the oldest one the
     * dialect takes runs has none.
     *
     * @return bool|string true for every version, false for none, or the first version that has it
     */
    public function supportedSince(Feature $feature): bool|string
    {
        return match ($feature) {
            Feature::UpdateReturning => '13.0',
            Feature::LockOf, Feature::DistinctOn, Feature::OnConflictConstraint, Feature::OnConflictWhere, Feature::UpdateFromOrderBy,
            Feature::UpdateFromReturning, Feature::DeleteUsingReturning,
            Feature::Merge, Feature::MergeReturning, Feature::LateralJoin, Feature::FullJoin, Feature::Cube,
            Feature::GroupingSets, Feature::GroupsFrame, Feature::ForeignKeySetDefault, Feature::NullsDistinct, Feature::TemporaryView,
            Feature::Schemas, Feature::DropSequenceCascade, Feature::EnumTypes, Feature::IndexExpression, Feature::IndexNullsPlacement,
            Feature::PartialIndex, Feature::IndexInclude, Feature::NonBTreeIndex, Feature::NotValidConstraint,
            Feature::FutureTablesPrivileges, Feature::SchemaPrivileges, Feature::SequencePrivileges, Feature::TruncatePrivilege,
            Feature::AllPrivilegesOnColumns, Feature::GrantOptionPerPrivilege, Feature::RevokeAllWithGrantOption, Feature::RevokeCascade => false,
            Feature::AllTablesPrivileges => $this->schemas === SchemaNames::Database,
            default => parent::supportedSince($feature),
        };
    }

    /**
     * Flatten `schema.table` to `schema_table`, or leave it as it is where the schema is a database.
     */
    public function resolveTableName(string $name): string
    {
        return $this->schemas === SchemaNames::Database ? $name : implode('_', Name::parts($name));
    }

    /**
     * Flatten the schema portion of a qualified column reference:
     * `schema.table.column` → `schema_table.column`, or leave it as it is where the schema is a
     * database.
     */
    public function resolveColumnReference(string $name): string
    {
        $parts = Name::parts($name);
        if ($this->schemas === SchemaNames::Database || count($parts) < 3) {
            return $name;
        }
        $column = array_pop($parts);

        return implode('_', $parts) . '.' . $column;
    }

    /**
     * Refuse a value that the server would not read as the UUID it is.
     *
     * `UNHEX()` gives NULL for a text with anything but hexadecimal digits, and the server fills the
     * bytes of a short one up to 16, which is another UUID. It raises no error for either, in strict
     * mode too. `CAST(… AS UUID)` gives NULL for both, and raises an error only where the NULL would be
     * stored, so a search finds nothing. The hyphens are taken where that cast takes them.
     *
     * The message leaves the value out, as it is often request data.
     *
     * @throws InvalidArgumentException when the value is neither NULL nor a text of 32 hexadecimal
     *                                  digits, with or without hyphens between them
     */
    public function checkUuid(bool|float|int|string|null $value): void
    {
        if ($value === null || (is_string($value) && preg_match('/\A[0-9a-f](?:-*[0-9a-f]){31}\z/i', $value) === 1)) {
            return;
        }

        throw new InvalidArgumentException('The value in Expr::uuid() is not a UUID, which is 32 hexadecimal digits with or without hyphens between them; MariaDB can read any other text as NULL or as another UUID, without an error.');
    }

    /**
     * The type a column renders with: the `DataType` case's SQL name, but for two that MariaDB has
     * no name for, and a UUID.
     *
     * `Uuid` is `BINARY(16)`, which a column made before MariaDB 10.7 is, or MariaDB's own `UUID` where
     * the dialect was given {@see UuidStorage::Native}. Neither takes a size.
     *
     * `Jsonb` is `JSON`, which MariaDB stores as text it checks with `JSON_VALID()`. `TimestampTz` is
     * `TIMESTAMP`, the type MariaDB keeps a point in time in, in UTC, and reads in the session's time
     * zone.
     *
     * An `Enum` renders with its values, whether or not it names a type for PostgreSQL.
     *
     * @throws InvalidArgumentException where {@see columnSize()} refuses the size, or {@see columnAttributes()} an attribute
     */
    public function columnType(Column $column): string
    {
        $type = parent::columnType($column->type === DataType::Enum ? (clone $column)->enumType(null) : $column);

        return match ($column->type) {
            DataType::Jsonb => 'JSON' . $this->columnSize($column),
            DataType::TimestampTz => 'TIMESTAMP' . $this->columnSize($column),
            DataType::Uuid => $this->uuids === UuidStorage::Native ? 'UUID' : 'BINARY(16)',
            default => $type,
        };
    }

    /** The largest unsigned BIGINT, which MariaDB reads as no limit; it rejects `-1`. */
    public function unboundedLimit(): string
    {
        return '18446744073709551615';
    }

    /**
     * The values of an `Enum` or a `Set`, refusing one that ends with a space, which MariaDB drops
     * without a warning.
     *
     * @throws UnsupportedFeatureException for a value MariaDB would not keep as it is written
     * @throws InvalidArgumentException    for no value, a value given twice, or a length
     */
    protected function columnValues(Column $column): string
    {
        foreach ($column->values as $value) {
            if (str_ends_with($value, ' ')) {
                throw new UnsupportedFeatureException("MariaDB drops the spaces a value of {$column->type->value} ends with; drop them from '{$value}' in {$column->name}.");
            }
        }

        return parent::columnValues($column);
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

    protected function schemaRenderer(): DefaultSchemaRenderer
    {
        return $this->schemaRenderer ??= new SchemaRenderer($this);
    }

    protected function tableRenderer(): DefaultTableRenderer
    {
        return $this->tableRenderer ??= new TableRenderer($this);
    }

    protected function indexRenderer(): DefaultIndexRenderer
    {
        return $this->indexRenderer ??= new IndexRenderer($this);
    }

    protected function uniqueKeyRenderer(): DefaultUniqueKeyRenderer
    {
        return $this->uniqueKeyRenderer ??= new UniqueKeyRenderer($this);
    }

    protected function mergeRenderer(): DefaultMergeRenderer
    {
        return $this->mergeRenderer ??= new MergeRenderer($this);
    }

    protected function binaryExpressionRenderer(): DefaultBinaryExpressionRenderer
    {
        return $this->binaryExpressionRenderer ??= new BinaryExpressionRenderer($this);
    }

    protected function regexpExpressionRenderer(): DefaultRegexpExpressionRenderer
    {
        return $this->regexpExpressionRenderer ??= new RegexpExpressionRenderer($this);
    }

    protected function columnRenderer(): DefaultColumnRenderer
    {
        return $this->columnRenderer ??= new ColumnRenderer($this);
    }

    protected function uuidInputExpressionRenderer(): DefaultUuidInputExpressionRenderer
    {
        return $this->uuidInputExpressionRenderer ??= $this->uuids === UuidStorage::Native
            ? new NativeUuidInputExpressionRenderer($this)
            : new UuidInputExpressionRenderer($this);
    }

    protected function excludedExpressionRenderer(): DefaultExcludedExpressionRenderer
    {
        return $this->excludedExpressionRenderer ??= new ExcludedExpressionRenderer($this);
    }

    protected function uuidOutputExpressionRenderer(): DefaultUuidOutputExpressionRenderer
    {
        return $this->uuidOutputExpressionRenderer ??= $this->uuids === UuidStorage::Native
            ? new DefaultUuidOutputExpressionRenderer($this)
            : new UuidOutputExpressionRenderer($this);
    }

    protected function selectRenderer(): DefaultSelectRenderer
    {
        return $this->selectRenderer ??= new SelectRenderer($this);
    }

    protected function setRenderer(): DefaultSetRenderer
    {
        return $this->setRenderer ??= new SetRenderer($this);
    }

    protected function joinRenderer(): DefaultJoinRenderer
    {
        return $this->joinRenderer ??= new JoinRenderer($this);
    }

    protected function orderRenderer(): DefaultOrderRenderer
    {
        return $this->orderRenderer ??= new OrderRenderer($this);
    }

    protected function groupingExpressionRenderer(): DefaultGroupingExpressionRenderer
    {
        return $this->groupingExpressionRenderer ??= new GroupingExpressionRenderer($this);
    }

    protected function windowRenderer(): DefaultWindowRenderer
    {
        return $this->windowRenderer ??= new WindowRenderer($this);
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

    protected function foreignKeyRenderer(): DefaultForeignKeyRenderer
    {
        return $this->foreignKeyRenderer ??= new ForeignKeyRenderer($this);
    }

    protected function concatExpressionRenderer(): DefaultConcatExpressionRenderer
    {
        return $this->concatExpressionRenderer ??= new ConcatExpressionRenderer($this);
    }

    protected function castExpressionRenderer(): DefaultCastExpressionRenderer
    {
        return $this->castExpressionRenderer ??= new CastExpressionRenderer($this);
    }

    protected function randomExpressionRenderer(): DefaultRandomExpressionRenderer
    {
        return $this->randomExpressionRenderer ??= new RandomExpressionRenderer($this);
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

    protected function functionExpressionRenderer(): DefaultFunctionExpressionRenderer
    {
        return $this->functionExpressionRenderer ??= new FunctionExpressionRenderer($this);
    }
}
