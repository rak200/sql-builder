<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Common\Expression\CaseWhen as CaseExpression;
use Rak200\SqlBuilder\Common\Expression\Cast as CastExpression;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\Concat as ConcatExpression;
use Rak200\SqlBuilder\Common\Expression\DateAdd as DateAddExpression;
use Rak200\SqlBuilder\Common\Expression\Excluded as ExcludedExpression;
use Rak200\SqlBuilder\Common\Expression\Exists as ExistsExpression;
use Rak200\SqlBuilder\Common\Expression\Extract as ExtractExpression;
use Rak200\SqlBuilder\Common\Expression\Func as FunctionExpression;
use Rak200\SqlBuilder\Common\Expression\Grouping as GroupingExpression;
use Rak200\SqlBuilder\Common\Expression\Json as JsonExpression;
use Rak200\SqlBuilder\Common\Expression\JsonContains as JsonContainsExpression;
use Rak200\SqlBuilder\Common\Expression\JsonHasKey as JsonHasKeyExpression;
use Rak200\SqlBuilder\Common\Expression\JsonLength as JsonLengthExpression;
use Rak200\SqlBuilder\Common\Expression\JsonText as JsonTextExpression;
use Rak200\SqlBuilder\Common\Expression\Like as LikeExpression;
use Rak200\SqlBuilder\Common\Expression\NextValue as NextValueExpression;
use Rak200\SqlBuilder\Common\Expression\Param as ParameterExpression;
use Rak200\SqlBuilder\Common\Expression\Random as RandomExpression;
use Rak200\SqlBuilder\Common\Expression\Raw as RawExpression;
use Rak200\SqlBuilder\Common\Expression\Regexp as RegexpExpression;
use Rak200\SqlBuilder\Common\Expression\Row as RowExpression;
use Rak200\SqlBuilder\Common\Expression\Sql as SqlExpression;
use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Common\Expression\Truth as TruthExpression;
use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Common\Expression\UuidOutput as UuidOutputExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Common\Expression\Window as WindowExpression;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Common\Reference\Identifier as SimpleIdentifier;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CaseExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ColumnExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ColumnReferenceRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExistsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExtractExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonHasKeyExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\LikeExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\OrderRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ParameterExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RawExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RowExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SimpleIdentifierRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SqlExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SubqueryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\TableReferenceRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\TruthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UnaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\WindowExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\WindowRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\CheckRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\EnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrimaryKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\CteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer;
use Rak200\SqlBuilder\Dml\Cte;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Stringable;

/**
 * Permissive baseline dialect.
 *
 * Permits every feature the builders expose. Serves as the default for
 * `__toString()` and as the inheritance root for vendor- or version-specific
 * dialects. Renderers are lazily instantiated so subclasses can swap any one
 * of them by overriding its `xxxRenderer()` accessor.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DefaultDialect extends Dialect
{
    // --- Common renderers ---------------------------------------------------
    protected ?BinaryExpressionRenderer $binaryExpressionRenderer = null;
    protected ?UnaryExpressionRenderer $unaryExpressionRenderer = null;
    protected ?CaseExpressionRenderer $caseExpressionRenderer = null;
    protected ?ColumnExpressionRenderer $columnExpressionRenderer = null;
    protected ?ColumnReferenceRenderer $columnReferenceRenderer = null;
    protected ?ValueExpressionRenderer $valueExpressionRenderer = null;
    protected ?ParameterExpressionRenderer $parameterExpressionRenderer = null;
    protected ?UuidInputExpressionRenderer $uuidInputExpressionRenderer = null;
    protected ?UuidOutputExpressionRenderer $uuidOutputExpressionRenderer = null;
    protected ?RawExpressionRenderer $rawExpressionRenderer = null;
    protected ?SqlExpressionRenderer $sqlExpressionRenderer = null;
    protected ?TruthExpressionRenderer $truthExpressionRenderer = null;
    protected ?RowExpressionRenderer $rowExpressionRenderer = null;
    protected ?FunctionExpressionRenderer $functionExpressionRenderer = null;
    protected ?GroupingExpressionRenderer $groupingExpressionRenderer = null;
    protected ?NextValueExpressionRenderer $nextValueExpressionRenderer = null;

    protected ?ExcludedExpressionRenderer $excludedExpressionRenderer = null;

    protected ?ConcatExpressionRenderer $concatExpressionRenderer = null;

    protected ?CastExpressionRenderer $castExpressionRenderer = null;

    protected ?RandomExpressionRenderer $randomExpressionRenderer = null;

    protected ?ExtractExpressionRenderer $extractExpressionRenderer = null;

    protected ?DateAddExpressionRenderer $dateAddExpressionRenderer = null;

    protected ?StringAggExpressionRenderer $stringAggExpressionRenderer = null;
    protected ?JsonExpressionRenderer $jsonExpressionRenderer = null;
    protected ?JsonTextExpressionRenderer $jsonTextExpressionRenderer = null;
    protected ?JsonHasKeyExpressionRenderer $jsonHasKeyExpressionRenderer = null;
    protected ?JsonContainsExpressionRenderer $jsonContainsExpressionRenderer = null;
    protected ?JsonLengthExpressionRenderer $jsonLengthExpressionRenderer = null;
    protected ?LikeExpressionRenderer $likeExpressionRenderer = null;
    protected ?RegexpExpressionRenderer $regexpExpressionRenderer = null;
    protected ?ExistsExpressionRenderer $existsExpressionRenderer = null;
    protected ?SubqueryExpressionRenderer $subqueryExpressionRenderer = null;
    protected ?SimpleIdentifierRenderer $simpleIdentifierRenderer = null;
    protected ?TableReferenceRenderer $tableReferenceRenderer = null;
    protected ?OrderRenderer $orderRenderer = null;
    protected ?JoinRenderer $joinRenderer = null;
    protected ?WindowRenderer $windowRenderer = null;
    protected ?WindowExpressionRenderer $windowExpressionRenderer = null;

    // --- DML renderers ------------------------------------------------------
    protected ?SelectRenderer $selectRenderer = null;
    protected ?InsertRenderer $insertRenderer = null;
    protected ?UpdateRenderer $updateRenderer = null;
    protected ?DeleteRenderer $deleteRenderer = null;
    protected ?SetRenderer $setRenderer = null;
    protected ?CteRenderer $cteRenderer = null;
    protected ?MergeRenderer $mergeRenderer = null;

    // --- DDL renderers ------------------------------------------------------
    protected ?TableRenderer $tableRenderer = null;
    protected ?ColumnRenderer $columnRenderer = null;
    protected ?ViewRenderer $viewRenderer = null;
    protected ?SequenceRenderer $sequenceRenderer = null;
    protected ?EnumTypeRenderer $enumTypeRenderer = null;
    protected ?IndexRenderer $indexRenderer = null;
    protected ?SchemaRenderer $schemaRenderer = null;

    protected ?PrivilegeRenderer $privilegeRenderer = null;
    protected ?PrimaryKeyRenderer $primaryKeyRenderer = null;
    protected ?UniqueKeyRenderer $uniqueKeyRenderer = null;
    protected ?ForeignKeyRenderer $foreignKeyRenderer = null;
    protected ?CheckRenderer $checkRenderer = null;

    /** Quote an identifier in backticks, each part of a qualified name on its own, a backtick inside a part doubled. */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->quoteParts($identifier, '`');
    }

    /** Quote one identifier whole in backticks, a dot in it kept as part of the name and a backtick doubled. */
    public function quoteSingleIdentifier(string $identifier): string
    {
        return $this->quotePart($identifier, '`');
    }

    /**
     * Quote a value, escaping backslashes as well as single quotes.
     *
     * A float keeps a decimal point or an exponent, so no engine reads it as an integer, and as many
     * digits as it takes to read back as the same double. INF and NAN have no literal, and are refused.
     * A backed enum is quoted as its value, a date and time as the text {@see dateTimeLiteral()}
     * writes, and a Stringable as its string, in that order, so that a date class with a string of
     * its own is still written as a date. Each is quoted by calling this method again, so that a
     * dialect that overrides only the quoting of a string quotes all of them its own way.
     */
    public function quoteValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            is_float($value) => self::quoteFloat($value),
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            $value instanceof BackedEnum => $this->quoteValue($value->value),
            $value instanceof DateTimeInterface => $this->quoteValue($this->dateTimeLiteral($value)),
            $value instanceof Stringable => $this->quoteValue((string) $value),
            is_string($value) => "'" . str_replace(
                ['\\', "'"],
                ['\\\\', "''"],
                mb_convert_encoding($value, 'UTF-8', 'UTF-8')
            ) . "'",
            default => throw new InvalidArgumentException(
                'Cannot quote a value of type ' . get_debug_type($value) . '.'
            ),
        };
    }

    // --- DML --------------------------------------------------------------

    /** Render a SELECT statement through {@see selectRenderer()}, which a dialect overrides to change it. */
    public function renderSelect(Select $component): string
    {
        return $this->selectRenderer()->render($component);
    }

    /** Render an INSERT statement through {@see insertRenderer()}, which a dialect overrides to change it. */
    public function renderInsert(Insert $component): string
    {
        return $this->insertRenderer()->render($component);
    }

    /** Render an UPDATE statement through {@see updateRenderer()}, which a dialect overrides to change it. */
    public function renderUpdate(Update $component): string
    {
        return $this->updateRenderer()->render($component);
    }

    /** Render a DELETE statement through {@see deleteRenderer()}, which a dialect overrides to change it. */
    public function renderDelete(Delete $component): string
    {
        return $this->deleteRenderer()->render($component);
    }

    /** Render a set operation: UNION, INTERSECT or EXCEPT through {@see setRenderer()}, which a dialect overrides to change it. */
    public function renderSet(Set $component): string
    {
        return $this->setRenderer()->render($component);
    }

    /** Render one entry of a WITH clause through {@see cteRenderer()}, which a dialect overrides to change it. */
    public function renderCte(Cte $component): string
    {
        return $this->cteRenderer()->render($component);
    }

    /** Render a MERGE statement through {@see mergeRenderer()}, which a dialect overrides to change it. */
    public function renderMerge(Merge $component): string
    {
        return $this->mergeRenderer()->render($component);
    }

    // --- DDL --------------------------------------------------------------

    /** Render a CREATE, ALTER, DROP or TRUNCATE TABLE statement through {@see tableRenderer()}, which a dialect overrides to change it. */
    public function renderTable(Table $component): string
    {
        return $this->tableRenderer()->render($component);
    }

    /**
     * Render the statements a table takes through {@see tableRenderer()}, which a dialect overrides to change them.
     *
     * @return list<string>
     */
    public function renderTableStatements(Table $component): array
    {
        return $this->tableRenderer()->renderStatements($component);
    }

    /** Render a column definition through {@see columnRenderer()}, which a dialect overrides to change it. */
    public function renderColumn(Column $component): string
    {
        return $this->columnRenderer()->render($component);
    }

    /** Render a CREATE or DROP VIEW statement through {@see viewRenderer()}, which a dialect overrides to change it. */
    public function renderView(View $component): string
    {
        return $this->viewRenderer()->render($component);
    }

    /** Render a CREATE, ALTER or DROP SEQUENCE statement through {@see sequenceRenderer()}, which a dialect overrides to change it. */
    public function renderSequence(Sequence $component): string
    {
        return $this->sequenceRenderer()->render($component);
    }

    /** Render a CREATE, ALTER or DROP TYPE statement through {@see enumTypeRenderer()}, which a dialect overrides to change it. */
    public function renderEnumType(EnumType $component): string
    {
        return $this->enumTypeRenderer()->render($component);
    }

    /** Render a CREATE or DROP INDEX statement through {@see indexRenderer()}, which a dialect overrides to change it. */
    public function renderIndex(Index $component): string
    {
        return $this->indexRenderer()->render($component);
    }

    /** Render an index as part of its table's definition through {@see indexRenderer()}, as its CREATE INDEX renders. */
    public function renderIndexDefinition(Index $component, Table $table): string
    {
        return $this->indexRenderer()->renderDefinition($component, $table);
    }

    /** Render a CREATE, ALTER or DROP SCHEMA statement through {@see schemaRenderer()}, which a dialect overrides to change it. */
    public function renderSchema(Schema $component): string
    {
        return $this->schemaRenderer()->render($component);
    }

    /** Render a GRANT through {@see privilegeRenderer()}, which a dialect overrides to change it. */
    public function renderGrant(Grant $component): string
    {
        return $this->privilegeRenderer()->renderGrant($component);
    }

    /** Render a REVOKE through {@see privilegeRenderer()}, which a dialect overrides to change it. */
    public function renderRevoke(Revoke $component): string
    {
        return $this->privilegeRenderer()->renderRevoke($component);
    }

    /**
     * Render the statements a REVOKE takes through {@see privilegeRenderer()}, which a dialect overrides to change them.
     *
     * @return list<string>
     */
    public function renderRevokeStatements(Revoke $component): array
    {
        return $this->privilegeRenderer()->renderRevokeStatements($component);
    }

    /** Render a PRIMARY KEY constraint through {@see primaryKeyRenderer()}, which a dialect overrides to change it. */
    public function renderPrimaryKey(PrimaryKey $component): string
    {
        return $this->primaryKeyRenderer()->render($component);
    }

    /** Render a UNIQUE constraint through {@see uniqueKeyRenderer()}, which a dialect overrides to change it. */
    public function renderUniqueKey(UniqueKey $component): string
    {
        return $this->uniqueKeyRenderer()->render($component);
    }

    /** Render a FOREIGN KEY constraint through {@see foreignKeyRenderer()}, which a dialect overrides to change it. */
    public function renderForeignKey(ForeignKey $component): string
    {
        return $this->foreignKeyRenderer()->render($component);
    }

    /** Render a CHECK constraint through {@see checkRenderer()}, which a dialect overrides to change it. */
    public function renderCheck(Check $component): string
    {
        return $this->checkRenderer()->render($component);
    }

    // --- Common -----------------------------------------------------------

    /** Render two operands joined by an operator through {@see binaryExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderBinaryExpression(BinaryExpression $component): string
    {
        return $this->binaryExpressionRenderer()->render($component);
    }

    /** Render a prefix operator and its operand through {@see unaryExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderUnaryExpression(UnaryExpression $component): string
    {
        return $this->unaryExpressionRenderer()->render($component);
    }

    /** Render a CASE expression through {@see caseExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderCaseExpression(CaseExpression $component): string
    {
        return $this->caseExpressionRenderer()->render($component);
    }

    /** Render a projected column, with its alias through {@see columnExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderColumnExpression(ColumnExpression $component): string
    {
        return $this->columnExpressionRenderer()->render($component);
    }

    /** Render a column reference through {@see columnReferenceRenderer()}, which a dialect overrides to change it. */
    public function renderColumnReference(ColumnReference $component): string
    {
        return $this->columnReferenceRenderer()->render($component);
    }

    /** Render a literal, quoted through {@see valueExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderValueExpression(ValueExpression $component): string
    {
        return $this->valueExpressionRenderer()->render($component);
    }

    /** Render a placeholder, binding its value when a binder is attached through {@see parameterExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderParameterExpression(ParameterExpression $component): string
    {
        return $this->parameterExpressionRenderer()->render($component);
    }

    /** Render a value bound for a UUID column through {@see uuidInputExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderUuidInputExpression(UuidInputExpression $component): string
    {
        return $this->uuidInputExpressionRenderer()->render($component);
    }

    /** Render a UUID column read back as text through {@see uuidOutputExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderUuidOutputExpression(UuidOutputExpression $component): string
    {
        return $this->uuidOutputExpressionRenderer()->render($component);
    }

    /** Render raw SQL, verbatim through {@see rawExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderRawExpression(RawExpression $component): string
    {
        return $this->rawExpressionRenderer()->render($component);
    }

    /** Render raw SQL that takes values through {@see sqlExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderSqlExpression(SqlExpression $component): string
    {
        return $this->sqlExpressionRenderer()->render($component);
    }

    /** Render a condition that holds for every row or for none through {@see truthExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderTruthExpression(TruthExpression $component): string
    {
        return $this->truthExpressionRenderer()->render($component);
    }

    /** Render a row value through {@see rowExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderRowExpression(RowExpression $component): string
    {
        return $this->rowExpressionRenderer()->render($component);
    }

    /** Render a function call through {@see functionExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderFunctionExpression(FunctionExpression $component): string
    {
        return $this->functionExpressionRenderer()->render($component);
    }

    /** Render a ROLLUP, CUBE or GROUPING SETS expression through {@see groupingExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderGroupingExpression(GroupingExpression $component): string
    {
        return $this->groupingExpressionRenderer()->render($component);
    }

    /** Render an EXISTS test through {@see existsExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderExistsExpression(ExistsExpression $component): string
    {
        return $this->existsExpressionRenderer()->render($component);
    }

    /** Render the next value of a sequence through {@see nextValueExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderNextValueExpression(NextValueExpression $component): string
    {
        return $this->nextValueExpressionRenderer()->render($component);
    }

    /** Render a column of the row an upsert tried to insert through {@see excludedExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderExcludedExpression(ExcludedExpression $component): string
    {
        return $this->excludedExpressionRenderer()->render($component);
    }

    /** Render text joined end to end through {@see concatExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderConcatExpression(ConcatExpression $component): string
    {
        return $this->concatExpressionRenderer()->render($component);
    }

    /** Render a value converted to a type through {@see castExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderCastExpression(CastExpression $component): string
    {
        return $this->castExpressionRenderer()->render($component);
    }

    /** Render a random number through {@see randomExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderRandomExpression(RandomExpression $component): string
    {
        return $this->randomExpressionRenderer()->render($component);
    }

    /** Render a part of a date or time through {@see extractExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderExtractExpression(ExtractExpression $component): string
    {
        return $this->extractExpressionRenderer()->render($component);
    }

    /** Render a date moved by an amount of a unit through {@see dateAddExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderDateAddExpression(DateAddExpression $component): string
    {
        return $this->dateAddExpressionRenderer()->render($component);
    }

    /** Render the values of a group joined into one text through {@see stringAggExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderStringAggExpression(StringAggExpression $component): string
    {
        return $this->stringAggExpressionRenderer()->render($component);
    }

    /** Render the JSON at a path in a document through {@see jsonExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderJsonExpression(JsonExpression $component): string
    {
        return $this->jsonExpressionRenderer()->render($component);
    }

    /** Render the value at a path in a JSON document, as text, through {@see jsonTextExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderJsonTextExpression(JsonTextExpression $component): string
    {
        return $this->jsonTextExpressionRenderer()->render($component);
    }

    /** Render whether a JSON document has a value at a path through {@see jsonHasKeyExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderJsonHasKeyExpression(JsonHasKeyExpression $component): string
    {
        return $this->jsonHasKeyExpressionRenderer()->render($component);
    }

    /** Render whether a JSON document holds a scalar through {@see jsonContainsExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderJsonContainsExpression(JsonContainsExpression $component): string
    {
        return $this->jsonContainsExpressionRenderer()->render($component);
    }

    /** Render the number of elements of a JSON array through {@see jsonLengthExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderJsonLengthExpression(JsonLengthExpression $component): string
    {
        return $this->jsonLengthExpressionRenderer()->render($component);
    }

    /** Render a LIKE match through {@see likeExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderLikeExpression(LikeExpression $component): string
    {
        return $this->likeExpressionRenderer()->render($component);
    }

    /** Render a regular-expression match through {@see regexpExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderRegexpExpression(RegexpExpression $component): string
    {
        return $this->regexpExpressionRenderer()->render($component);
    }

    /** Render a subquery used as an expression through {@see subqueryExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderSubqueryExpression(SubqueryExpression $component): string
    {
        return $this->subqueryExpressionRenderer()->render($component);
    }

    /** Render an unqualified identifier, the only kind a USING list takes through {@see simpleIdentifierRenderer()}, which a dialect overrides to change it. */
    public function renderSimpleIdentifier(SimpleIdentifier $component): string
    {
        return $this->simpleIdentifierRenderer()->render($component);
    }

    /** Render a table reference, or a subquery under its alias through {@see tableReferenceRenderer()}, which a dialect overrides to change it. */
    public function renderTableReference(TableReference $component): string
    {
        return $this->tableReferenceRenderer()->render($component);
    }

    /** Render an ORDER BY entry through {@see orderRenderer()}, which a dialect overrides to change it. */
    public function renderOrder(Order $component): string
    {
        return $this->orderRenderer()->render($component);
    }

    /** Render a JOIN clause through {@see joinRenderer()}, which a dialect overrides to change it. */
    public function renderJoin(Join $component): string
    {
        return $this->joinRenderer()->render($component);
    }

    /** Render a window specification through {@see windowRenderer()}, which a dialect overrides to change it. */
    public function renderWindow(Window $component): string
    {
        return $this->windowRenderer()->render($component);
    }

    /** Render a function evaluated over a window through {@see windowExpressionRenderer()}, which a dialect overrides to change it. */
    public function renderWindowExpression(WindowExpression $component): string
    {
        return $this->windowExpressionRenderer()->render($component);
    }

    /**
     * Quote each part of a name in `$quote` through {@see quotePart()}, a dot between each two, and
     * leave a part that is exactly `*` bare.
     */
    protected function quoteParts(string $identifier, string $quote): string
    {
        return implode('.', array_map(
            fn (string $part): string => $part === '*' ? $part : $this->quotePart($part, $quote),
            Name::parts($identifier)
        ));
    }

    /**
     * Quote one identifier in `$quote`, whatever it holds, dots included, its escapes read by
     * {@see Name::unescape()}.
     *
     * The quote character inside it is doubled, the escape every engine here reads, so the identifier
     * is quoted as the text it holds and cannot end its own quoting. Collapsing a doubled quote
     * instead, to accept a name that arrived already quoted, is what let a string operand close its
     * identifier and carry SQL through a prepared statement with nothing bound.
     */
    protected function quotePart(string $identifier, string $quote): string
    {
        return $quote . str_replace($quote, $quote . $quote, Name::unescape($identifier)) . $quote;
    }

    // --- Renderer factories (override-points) -----------------------------

    protected function selectRenderer(): SelectRenderer
    {
        return $this->selectRenderer ??= new SelectRenderer($this);
    }

    protected function insertRenderer(): InsertRenderer
    {
        return $this->insertRenderer ??= new InsertRenderer($this);
    }

    protected function updateRenderer(): UpdateRenderer
    {
        return $this->updateRenderer ??= new UpdateRenderer($this);
    }

    protected function deleteRenderer(): DeleteRenderer
    {
        return $this->deleteRenderer ??= new DeleteRenderer($this);
    }

    protected function setRenderer(): SetRenderer
    {
        return $this->setRenderer ??= new SetRenderer($this);
    }

    protected function cteRenderer(): CteRenderer
    {
        return $this->cteRenderer ??= new CteRenderer($this);
    }

    protected function mergeRenderer(): MergeRenderer
    {
        return $this->mergeRenderer ??= new MergeRenderer($this);
    }

    protected function tableRenderer(): TableRenderer
    {
        return $this->tableRenderer ??= new TableRenderer($this);
    }

    protected function columnRenderer(): ColumnRenderer
    {
        return $this->columnRenderer ??= new ColumnRenderer($this);
    }

    protected function viewRenderer(): ViewRenderer
    {
        return $this->viewRenderer ??= new ViewRenderer($this);
    }

    protected function sequenceRenderer(): SequenceRenderer
    {
        return $this->sequenceRenderer ??= new SequenceRenderer($this);
    }

    protected function enumTypeRenderer(): EnumTypeRenderer
    {
        return $this->enumTypeRenderer ??= new EnumTypeRenderer($this);
    }

    protected function indexRenderer(): IndexRenderer
    {
        return $this->indexRenderer ??= new IndexRenderer($this);
    }

    protected function schemaRenderer(): SchemaRenderer
    {
        return $this->schemaRenderer ??= new SchemaRenderer($this);
    }

    protected function privilegeRenderer(): PrivilegeRenderer
    {
        return $this->privilegeRenderer ??= new PrivilegeRenderer($this);
    }

    protected function primaryKeyRenderer(): PrimaryKeyRenderer
    {
        return $this->primaryKeyRenderer ??= new PrimaryKeyRenderer($this);
    }

    protected function uniqueKeyRenderer(): UniqueKeyRenderer
    {
        return $this->uniqueKeyRenderer ??= new UniqueKeyRenderer($this);
    }

    protected function foreignKeyRenderer(): ForeignKeyRenderer
    {
        return $this->foreignKeyRenderer ??= new ForeignKeyRenderer($this);
    }

    protected function checkRenderer(): CheckRenderer
    {
        return $this->checkRenderer ??= new CheckRenderer($this);
    }

    protected function binaryExpressionRenderer(): BinaryExpressionRenderer
    {
        return $this->binaryExpressionRenderer ??= new BinaryExpressionRenderer($this);
    }

    protected function unaryExpressionRenderer(): UnaryExpressionRenderer
    {
        return $this->unaryExpressionRenderer ??= new UnaryExpressionRenderer($this);
    }

    protected function caseExpressionRenderer(): CaseExpressionRenderer
    {
        return $this->caseExpressionRenderer ??= new CaseExpressionRenderer($this);
    }

    protected function columnExpressionRenderer(): ColumnExpressionRenderer
    {
        return $this->columnExpressionRenderer ??= new ColumnExpressionRenderer($this);
    }

    protected function columnReferenceRenderer(): ColumnReferenceRenderer
    {
        return $this->columnReferenceRenderer ??= new ColumnReferenceRenderer($this);
    }

    protected function valueExpressionRenderer(): ValueExpressionRenderer
    {
        return $this->valueExpressionRenderer ??= new ValueExpressionRenderer($this);
    }

    protected function parameterExpressionRenderer(): ParameterExpressionRenderer
    {
        return $this->parameterExpressionRenderer ??= new ParameterExpressionRenderer($this);
    }

    protected function uuidInputExpressionRenderer(): UuidInputExpressionRenderer
    {
        return $this->uuidInputExpressionRenderer ??= new UuidInputExpressionRenderer($this);
    }

    protected function uuidOutputExpressionRenderer(): UuidOutputExpressionRenderer
    {
        return $this->uuidOutputExpressionRenderer ??= new UuidOutputExpressionRenderer($this);
    }

    protected function rawExpressionRenderer(): RawExpressionRenderer
    {
        return $this->rawExpressionRenderer ??= new RawExpressionRenderer($this);
    }

    protected function sqlExpressionRenderer(): SqlExpressionRenderer
    {
        return $this->sqlExpressionRenderer ??= new SqlExpressionRenderer($this);
    }

    protected function truthExpressionRenderer(): TruthExpressionRenderer
    {
        return $this->truthExpressionRenderer ??= new TruthExpressionRenderer($this);
    }

    protected function rowExpressionRenderer(): RowExpressionRenderer
    {
        return $this->rowExpressionRenderer ??= new RowExpressionRenderer($this);
    }

    protected function functionExpressionRenderer(): FunctionExpressionRenderer
    {
        return $this->functionExpressionRenderer ??= new FunctionExpressionRenderer($this);
    }

    protected function groupingExpressionRenderer(): GroupingExpressionRenderer
    {
        return $this->groupingExpressionRenderer ??= new GroupingExpressionRenderer($this);
    }

    protected function existsExpressionRenderer(): ExistsExpressionRenderer
    {
        return $this->existsExpressionRenderer ??= new ExistsExpressionRenderer($this);
    }

    protected function nextValueExpressionRenderer(): NextValueExpressionRenderer
    {
        return $this->nextValueExpressionRenderer ??= new NextValueExpressionRenderer($this);
    }

    protected function excludedExpressionRenderer(): ExcludedExpressionRenderer
    {
        return $this->excludedExpressionRenderer ??= new ExcludedExpressionRenderer($this);
    }

    protected function concatExpressionRenderer(): ConcatExpressionRenderer
    {
        return $this->concatExpressionRenderer ??= new ConcatExpressionRenderer($this);
    }

    protected function castExpressionRenderer(): CastExpressionRenderer
    {
        return $this->castExpressionRenderer ??= new CastExpressionRenderer($this);
    }

    protected function randomExpressionRenderer(): RandomExpressionRenderer
    {
        return $this->randomExpressionRenderer ??= new RandomExpressionRenderer($this);
    }

    protected function extractExpressionRenderer(): ExtractExpressionRenderer
    {
        return $this->extractExpressionRenderer ??= new ExtractExpressionRenderer($this);
    }

    protected function dateAddExpressionRenderer(): DateAddExpressionRenderer
    {
        return $this->dateAddExpressionRenderer ??= new DateAddExpressionRenderer($this);
    }

    protected function stringAggExpressionRenderer(): StringAggExpressionRenderer
    {
        return $this->stringAggExpressionRenderer ??= new StringAggExpressionRenderer($this);
    }

    protected function jsonExpressionRenderer(): JsonExpressionRenderer
    {
        return $this->jsonExpressionRenderer ??= new JsonExpressionRenderer($this);
    }

    protected function jsonTextExpressionRenderer(): JsonTextExpressionRenderer
    {
        return $this->jsonTextExpressionRenderer ??= new JsonTextExpressionRenderer($this);
    }

    protected function jsonHasKeyExpressionRenderer(): JsonHasKeyExpressionRenderer
    {
        return $this->jsonHasKeyExpressionRenderer ??= new JsonHasKeyExpressionRenderer($this);
    }

    protected function jsonContainsExpressionRenderer(): JsonContainsExpressionRenderer
    {
        return $this->jsonContainsExpressionRenderer ??= new JsonContainsExpressionRenderer($this);
    }

    protected function jsonLengthExpressionRenderer(): JsonLengthExpressionRenderer
    {
        return $this->jsonLengthExpressionRenderer ??= new JsonLengthExpressionRenderer($this);
    }

    protected function likeExpressionRenderer(): LikeExpressionRenderer
    {
        return $this->likeExpressionRenderer ??= new LikeExpressionRenderer($this);
    }

    protected function regexpExpressionRenderer(): RegexpExpressionRenderer
    {
        return $this->regexpExpressionRenderer ??= new RegexpExpressionRenderer($this);
    }

    protected function subqueryExpressionRenderer(): SubqueryExpressionRenderer
    {
        return $this->subqueryExpressionRenderer ??= new SubqueryExpressionRenderer($this);
    }

    protected function simpleIdentifierRenderer(): SimpleIdentifierRenderer
    {
        return $this->simpleIdentifierRenderer ??= new SimpleIdentifierRenderer($this);
    }

    protected function tableReferenceRenderer(): TableReferenceRenderer
    {
        return $this->tableReferenceRenderer ??= new TableReferenceRenderer($this);
    }

    protected function orderRenderer(): OrderRenderer
    {
        return $this->orderRenderer ??= new OrderRenderer($this);
    }

    protected function joinRenderer(): JoinRenderer
    {
        return $this->joinRenderer ??= new JoinRenderer($this);
    }

    protected function windowRenderer(): WindowRenderer
    {
        return $this->windowRenderer ??= new WindowRenderer($this);
    }

    protected function windowExpressionRenderer(): WindowExpressionRenderer
    {
        return $this->windowExpressionRenderer ??= new WindowExpressionRenderer($this);
    }

    /**
     * The shortest literal that reads back as the float. A string cast stops at `precision` digits and
     * drops a zero fraction; `%H` with a precision of -1 does neither, and reads no locale.
     */
    private static function quoteFloat(float $value): string
    {
        if (!is_finite($value)) {
            // var_export(), as interpolating NAN warns from PHP 8.5.
            throw new InvalidArgumentException('Cannot quote ' . var_export($value, true) . ': a float literal must be finite.');
        }

        $literal = sprintf('%.*H', -1, $value);

        return str_contains($literal, '.') ? $literal : $literal . '.0';
    }

    /**
     * Reset cached renderer instances so a cloned dialect (e.g. via
     * {@see withBinder()}) gets renderers whose back-reference points at
     * the clone, not the source dialect.
     */
    public function __clone(): void
    {
        // Common renderers
        $this->binaryExpressionRenderer = null;
        $this->unaryExpressionRenderer = null;
        $this->caseExpressionRenderer = null;
        $this->columnExpressionRenderer = null;
        $this->columnReferenceRenderer = null;
        $this->valueExpressionRenderer = null;
        $this->parameterExpressionRenderer = null;
        $this->uuidInputExpressionRenderer = null;
        $this->uuidOutputExpressionRenderer = null;
        $this->rawExpressionRenderer = null;
        $this->sqlExpressionRenderer = null;
        $this->truthExpressionRenderer = null;
        $this->rowExpressionRenderer = null;
        $this->functionExpressionRenderer = null;
        $this->groupingExpressionRenderer = null;
        $this->existsExpressionRenderer = null;
        $this->nextValueExpressionRenderer = null;
        $this->excludedExpressionRenderer = null;
        $this->concatExpressionRenderer = null;
        $this->castExpressionRenderer = null;
        $this->randomExpressionRenderer = null;
        $this->extractExpressionRenderer = null;
        $this->dateAddExpressionRenderer = null;
        $this->stringAggExpressionRenderer = null;
        $this->jsonExpressionRenderer = null;
        $this->jsonTextExpressionRenderer = null;
        $this->jsonHasKeyExpressionRenderer = null;
        $this->jsonContainsExpressionRenderer = null;
        $this->jsonLengthExpressionRenderer = null;
        $this->likeExpressionRenderer = null;
        $this->regexpExpressionRenderer = null;
        $this->subqueryExpressionRenderer = null;
        $this->simpleIdentifierRenderer = null;
        $this->tableReferenceRenderer = null;
        $this->orderRenderer = null;
        $this->joinRenderer = null;
        $this->windowRenderer = null;
        $this->windowExpressionRenderer = null;
        // DML renderers
        $this->selectRenderer = null;
        $this->insertRenderer = null;
        $this->updateRenderer = null;
        $this->deleteRenderer = null;
        $this->setRenderer = null;
        $this->cteRenderer = null;
        $this->mergeRenderer = null;
        // DDL renderers
        $this->tableRenderer = null;
        $this->columnRenderer = null;
        $this->viewRenderer = null;
        $this->sequenceRenderer = null;
        $this->enumTypeRenderer = null;
        $this->indexRenderer = null;
        $this->schemaRenderer = null;
        $this->privilegeRenderer = null;
        $this->primaryKeyRenderer = null;
        $this->uniqueKeyRenderer = null;
        $this->foreignKeyRenderer = null;
        $this->checkRenderer = null;
    }
}
