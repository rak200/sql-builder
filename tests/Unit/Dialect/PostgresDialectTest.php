<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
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
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Tests\Fixtures\Status;
use Rak200\SqlBuilder\Tests\Fixtures\StringableDate;
use Stringable;

/**
 * @internal
 */
#[CoversClass(PostgresDialect::class)]
#[CoversClass(Postgres15Dialect::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(TableRenderer::class)]
final class PostgresDialectTest extends TestCase
{
    /** A Stringable is a string, so its backslash stays literal where the default dialect doubles it. */
    public function testQuoteValueQuotesAStringable(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return "it's C:\\dir";
            }
        };

        $this->assertSame("'it''s C:\\dir'", new PostgresDialect()->quoteValue($value));
    }

    public function testADateWithAStringOfItsOwnIsStillWrittenAsADate(): void
    {
        $at = new StringableDate('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

        $this->assertSame("'2026-12-16 10:00:00-03:00'", new PostgresDialect()->quoteValue($at));
    }

    public function testQuoteValueRefusesWhatItCannotQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type array.');

        new PostgresDialect()->quoteValue(['a']);
    }

    public function testQuoteValueQuotesABackedEnumsValueAsAPostgresString(): void
    {
        $this->assertSame("'it''s C:\\dir'", new PostgresDialect()->quoteValue(Status::Escaped));
    }

    public function testADateAndTimeCarriesItsUtcOffset(): void
    {
        $at = new DateTimeImmutable('2026-12-16 10:00:00.5', new DateTimeZone('-03:00'));

        $this->assertSame('2026-12-16 10:00:00.500000-03:00', new PostgresDialect()->dateTimeLiteral($at));
        $this->assertSame("'2026-12-16 10:00:00.500000-03:00'", new PostgresDialect()->quoteValue($at));
        $this->assertSame('2026-12-16 10:00:00.500000-03:00', new PostgresDialect()->parameterValue($at));
    }

    public function testIdentifierUsesDoubleQuotes(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame('"name"', $dialect->quoteIdentifier('name'));
        $this->assertSame('"users"."id"', $dialect->quoteIdentifier('users.id'));
        $this->assertSame('*', $dialect->quoteIdentifier('*'));
    }

    public function testIdentifierDoublesADoubleQuoteInsideAPart(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame('"a""b"', $dialect->quoteIdentifier('a"b'));
        $this->assertSame('"a""""b"', $dialect->quoteIdentifier('a""b'));
        $this->assertSame('"""id"""', $dialect->quoteIdentifier('"id"'));
        $this->assertSame('"a""b"."c""d"', $dialect->quoteIdentifier('a"b.c"d'));
        $this->assertSame('"t"""."id"', $dialect->quoteIdentifier('t".id'));
        $this->assertSame('"a`b"', $dialect->quoteIdentifier('a`b'));
        $this->assertSame('"u".*', $dialect->quoteIdentifier('u.*'));
        $this->assertSame('"auth"."user.""rule"', $dialect->quoteIdentifier('auth.user\."rule'));
    }

    public function testASingleIdentifierIsQuotedWhole(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame('"rep.ix"', $dialect->quoteSingleIdentifier('rep.ix'));
        $this->assertSame('"rep.ix"', $dialect->quoteSingleIdentifier('rep\.ix'));
        $this->assertSame('"a""b.c"', $dialect->quoteSingleIdentifier('a"b.c'));
        $this->assertSame('"a`b"', $dialect->quoteSingleIdentifier('a`b'));
    }

    public function testValueOnlyEscapesSingleQuote(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame("'it''s'", $dialect->quoteValue("it's"));
        $this->assertSame("'a\\b'", $dialect->quoteValue('a\b'));
    }

    public function testSelectUsesDoubleQuotedIdentifiers(): void
    {
        $sql = Select::create()
            ->select('id')
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, 1))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('SELECT "id" FROM "users" WHERE ("id" = 1)', $sql);
    }

    public function testInsertRejectsOnDuplicateKeyUpdate(): void
    {
        $insert = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->onDuplicateKeyUpdate('id', Expression::raw('1'))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $insert->toSql(new PostgresDialect());
    }

    public function testCreateTableRefusesAnIndex(): void
    {
        $table = Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('idx_user')->columns(['user_id']))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has no index inside CREATE or ALTER TABLE; toStatements() gives idx_user a CREATE INDEX of its own.');

        $table->toSql(new PostgresDialect());
    }

    public function testAlterTableRefusesAnIndexOnEveryVersion(): void
    {
        $this->expectException(UnsupportedFeatureException::class);

        Table::alter('orders')->index(Index::create('idx_user')->columns(['user_id']))->toSql(new Postgres15Dialect());
    }

    public function testCreateTableWithoutAnIndexStillRenders(): void
    {
        $sql = Table::create('orders')->column(Column::create('user_id', DataType::Int))->toSql(new PostgresDialect());

        $this->assertSame('CREATE TABLE "orders" ("user_id" INT NULL)', $sql);
    }

    public function testTheIndexRendersOnItsOwn(): void
    {
        $sql = Index::create('idx_user')->table('orders')->columns(['user_id'])->toSql(new PostgresDialect());

        $this->assertSame('CREATE INDEX "idx_user" ON "orders" ("user_id")', $sql);
    }

    public function testQuoteValueRendersNull(): void
    {
        $this->assertSame('NULL', new PostgresDialect()->quoteValue(null));
    }

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('postgresAccessorProvider')]
    public function testEachPostgresAccessorBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends PostgresDialect {
            /** @return array{mixed, mixed} */
            public function twice(string $accessor): array
            {
                return [$this->{$accessor}(), $this->{$accessor}()];
            }
        };

        [$first, $second] = $dialect->twice($accessor);

        $this->assertInstanceOf($renderer, $first);
        $this->assertSame($first, $second);
    }

    /** @return array<string, array{string, class-string}> */
    public static function postgresAccessorProvider(): array
    {
        return [
            'binaryExpressionRenderer' => ['binaryExpressionRenderer', BinaryExpressionRenderer::class],
            'likeExpressionRenderer' => ['likeExpressionRenderer', LikeExpressionRenderer::class],
            'regexpExpressionRenderer' => ['regexpExpressionRenderer', RegexpExpressionRenderer::class],
            'insertRenderer' => ['insertRenderer', InsertRenderer::class],
            'uniqueKeyRenderer' => ['uniqueKeyRenderer', UniqueKeyRenderer::class],
            'tableRenderer' => ['tableRenderer', TableRenderer::class],
            'mergeRenderer' => ['mergeRenderer', MergeRenderer::class],
            'nextValueExpressionRenderer' => ['nextValueExpressionRenderer', NextValueExpressionRenderer::class],
            'columnRenderer' => ['columnRenderer', ColumnRenderer::class],
            'uuidInputExpressionRenderer' => ['uuidInputExpressionRenderer', UuidInputExpressionRenderer::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer::class],
            'viewRenderer' => ['viewRenderer', ViewRenderer::class],
            'sequenceRenderer' => ['sequenceRenderer', SequenceRenderer::class],
            'privilegeRenderer' => ['privilegeRenderer', PrivilegeRenderer::class],
            'indexRenderer' => ['indexRenderer', IndexRenderer::class],
            'selectRenderer' => ['selectRenderer', SelectRenderer::class],
            'setRenderer' => ['setRenderer', SetRenderer::class],
            'concatExpressionRenderer' => ['concatExpressionRenderer', ConcatExpressionRenderer::class],
            'extractExpressionRenderer' => ['extractExpressionRenderer', ExtractExpressionRenderer::class],
            'stringAggExpressionRenderer' => ['stringAggExpressionRenderer', StringAggExpressionRenderer::class],
        ];
    }

    public function testThePresetRendersFor15OrForTheLaterVersionItIsGiven(): void
    {
        $this->assertSame('15', new Postgres15Dialect()->version);
        $this->assertSame('16.4', new Postgres15Dialect('16.4 (Debian 16.4-1.pgdg120+2)')->version);
    }

    public function testThePresetRefusesAnEarlierVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Postgres15Dialect renders for PostgreSQL 15 and later, and 14.25 is before it; give PostgresDialect the version instead.');

        new Postgres15Dialect('14.25');
    }

    public function testQuoteValueRendersScalars(): void
    {
        $dialect = new PostgresDialect();

        $this->assertSame('7', $dialect->quoteValue(7));
        $this->assertSame('1.5', $dialect->quoteValue(1.5));
        $this->assertSame('2.0', $dialect->quoteValue(2.0));
        $this->assertSame('TRUE', $dialect->quoteValue(true));
        $this->assertSame('FALSE', $dialect->quoteValue(false));
    }
}
