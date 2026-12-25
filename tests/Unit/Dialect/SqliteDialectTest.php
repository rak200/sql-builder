<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as BaseInsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as BaseSetRenderer;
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
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Tests\Fixtures\Status;
use Rak200\SqlBuilder\Tests\Fixtures\StringableDate;
use Stringable;

/**
 * SQLite's quoting, queries and statements; its DDL is in {@see SqliteDdlTest}.
 *
 * Each form was executed against SQLite 3.40, 3.46 and 3.54 when it was written (#72), and each
 * refusal is a syntax error there, but for ORDER BY and LIMIT on UPDATE and DELETE, which depend on
 * how SQLite was built. `tests/Integration/PdoSmokeTest.php` executes the forms on every run.
 *
 * @internal
 */
#[CoversClass(SqliteDialect::class)]
#[CoversClass(BinaryExpressionRenderer::class)]
#[CoversClass(DeleteRenderer::class)]
#[CoversClass(GroupingExpressionRenderer::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(JoinRenderer::class)]
#[CoversClass(MergeRenderer::class)]
#[CoversClass(NextValueExpressionRenderer::class)]
#[CoversClass(SetRenderer::class)]
#[CoversClass(UnaryExpressionRenderer::class)]
#[CoversClass(UpdateRenderer::class)]
#[CoversClass(BaseInsertRenderer::class)]
#[CoversClass(BaseSetRenderer::class)]
final class SqliteDialectTest extends TestCase
{
    public function testIdentifiersKeepTheDefaultBackticks(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('`users`.`id`', $dialect->quoteIdentifier('users.id'));
        $this->assertSame('`a``b`', $dialect->quoteIdentifier('a`b'));
        $this->assertSame('`u`.*', $dialect->quoteIdentifier('u.*'));
        $this->assertSame('`rep.ix`', $dialect->quoteSingleIdentifier('rep.ix'));
    }

    public function testAStringEscapesOnlyTheSingleQuote(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame("'it''s'", $dialect->quoteValue("it's"));
        $this->assertSame("'C:\\dir'", $dialect->quoteValue('C:\dir'));
    }

    public function testAStringLosesWhatIsNotUtf8(): void
    {
        $this->assertSame("'a?b'", new SqliteDialect()->quoteValue("a\xFFb"));
    }

    public function testQuoteValueQuotesAStringableAsAString(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return "it's C:\\dir";
            }
        };

        $this->assertSame("'it''s C:\\dir'", new SqliteDialect()->quoteValue($value));
    }

    public function testQuoteValueRendersTheOtherScalars(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('1', $dialect->quoteValue(true));
        $this->assertSame('0', $dialect->quoteValue(false));
        $this->assertSame('NULL', $dialect->quoteValue(null));
        $this->assertSame('7', $dialect->quoteValue(7));
        $this->assertSame('1.5', $dialect->quoteValue(1.5));
        $this->assertSame('2.0', $dialect->quoteValue(2.0));
    }

    public function testADateWithAStringOfItsOwnIsStillWrittenAsADate(): void
    {
        $at = new StringableDate('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

        $this->assertSame("'2026-12-16 10:00:00'", new SqliteDialect()->quoteValue($at));
    }

    public function testQuoteValueRefusesWhatItCannotQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type array.');

        new SqliteDialect()->quoteValue(['a']);
    }

    public function testQuoteValueQuotesABackedEnumsValueAsASqliteString(): void
    {
        $this->assertSame("'it''s C:\\dir'", new SqliteDialect()->quoteValue(Status::Escaped));
    }

    public function testADateAndTimeIsWrittenWithoutAnOffset(): void
    {
        $this->assertSame("'2026-12-16 10:00:00'", new SqliteDialect()->quoteValue(new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'))));
    }

    public function testSetOperandsRenderWithoutParentheses(): void
    {
        $set = Set::create(self::ids('a'))->union(self::ids('b'))->except(self::ids('c'))->orderBy('id')->limit(5);

        $this->assertSame('SELECT `id` FROM `a` UNION SELECT `id` FROM `b` EXCEPT SELECT `id` FROM `c` ORDER BY `id` ASC LIMIT 5', $set->toSql(new SqliteDialect()));
    }

    /** SQLite already evaluates a chain left to right, and rejects the parentheses other engines need before an INTERSECT. */
    public function testAChainRendersAsWritten(): void
    {
        $set = Set::create(self::ids('a'))->union(self::ids('b'))->intersect(self::ids('c'));

        $this->assertSame('SELECT `id` FROM `a` UNION SELECT `id` FROM `b` INTERSECT SELECT `id` FROM `c`', $set->toSql(new SqliteDialect()));
    }

    /** @param Closure(): Select $operand */
    #[DataProvider('wrappedOperandProvider')]
    public function testASetOperandWithClausesOfItsOwnIsWrapped(Closure $operand, string $sql): void
    {
        $this->assertSame("SELECT * FROM ({$sql}) UNION SELECT `id` FROM `b`", Set::create($operand())->union(self::ids('b'))->toSql(new SqliteDialect()));
        $this->assertSame("SELECT `id` FROM `b` UNION SELECT * FROM ({$sql})", Set::create(self::ids('b'))->union($operand())->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{Closure(): Select, string}> */
    public static function wrappedOperandProvider(): array
    {
        return [
            'WITH' => [static fn (): Select => self::ids('c')->with('c', self::ids('a')), 'WITH `c` AS (SELECT `id` FROM `a`) SELECT `id` FROM `c`'],
            'ORDER BY' => [static fn (): Select => self::ids('a')->orderBy('id'), 'SELECT `id` FROM `a` ORDER BY `id` ASC'],
            'LIMIT' => [static fn (): Select => self::ids('a')->limit(3), 'SELECT `id` FROM `a` LIMIT 3'],
            'OFFSET' => [static fn (): Select => self::ids('a')->offset(2), 'SELECT `id` FROM `a` LIMIT -1 OFFSET 2'],
        ];
    }

    public function testAWrappedOperandBindsItsValuesOnce(): void
    {
        $operand = self::ids('a')->where(Expression::eq('x', 1))->limit(3);
        $prepared = Set::create($operand)->union(self::ids('b')->where(Expression::eq('y', 2)))->prepare(new SqliteDialect());

        $this->assertSame('SELECT * FROM (SELECT `id` FROM `a` WHERE (`x` = ?) LIMIT 3) UNION SELECT `id` FROM `b` WHERE (`y` = ?)', $prepared->sql);
        $this->assertSame([1, 2], $prepared->parameters);
    }

    /** @param Closure(): Insert $insert */
    #[DataProvider('sourceProvider')]
    public function testAConflictAfterASelectGetsAWhereBeforeIt(Closure $insert, string $sql): void
    {
        $this->assertSame('INSERT INTO `t` (`id`) ' . $sql, $insert()->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{Closure(): Insert, string}> */
    public static function sourceProvider(): array
    {
        $insert = static fn (): Insert => Insert::create()->into('t')->columns('id');

        return [
            'a SELECT, with a conflict' => [
                static fn (): Insert => $insert()->select(self::ids('a'))->onConflict('id')->doNothing(),
                'SELECT `id` FROM `a` WHERE TRUE ON CONFLICT (`id`) DO NOTHING',
            ],
            'a SELECT with clauses after the WHERE' => [
                static fn (): Insert => $insert()->select(self::ids('a')->groupBy('id')->limit(3))->onConflict('id')->doNothing(),
                'SELECT `id` FROM `a` WHERE TRUE GROUP BY `id` LIMIT 3 ON CONFLICT (`id`) DO NOTHING',
            ],
            'a SELECT that has a WHERE' => [
                static fn (): Insert => $insert()->select(self::ids('a')->where(Expression::eq('x', 1)))->onConflict('id')->doNothing(),
                'SELECT `id` FROM `a` WHERE (`x` = 1) ON CONFLICT (`id`) DO NOTHING',
            ],
            'a SELECT, without a conflict' => [static fn (): Insert => $insert()->select(self::ids('a')), 'SELECT `id` FROM `a`'],
            'VALUES, with a conflict' => [
                static fn (): Insert => $insert()->values(1)->onConflict('id')->doNothing(),
                'VALUES (1) ON CONFLICT (`id`) DO NOTHING',
            ],
        ];
    }

    public function testTheWhereStaysOutOfTheSelectItself(): void
    {
        $select = self::ids('a');
        Insert::create()->into('t')->columns('id')->select($select)->onConflict('id')->doNothing()->toSql(new SqliteDialect());

        $this->assertNull($select->where);
    }

    public function testNullSafeComparisonsAreIsAndIsNot(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('(`a` IS `b`)', Expression::binary('a', BinaryOperator::NullSafeEq, Expression::ref('b'))->toSql($dialect));
        $this->assertSame('(`a` IS NOT `b`)', Expression::binary('a', BinaryOperator::NullSafeNe, Expression::ref('b'))->toSql($dialect));
        $this->assertSame('(`a` IS NULL)', Expression::binary('a', BinaryOperator::NullSafeEq, null)->toSql($dialect));
        $this->assertSame('(`a` IS 1)', Expression::binary('a', BinaryOperator::NullSafeEq, true)->toSql($dialect));
    }

    public function testTheOtherOperatorsKeepTheirText(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('(`a` <> 1)', Expression::ne('a', 1)->toSql($dialect));
        $this->assertSame('(`a` IS TRUE)', Expression::binary('a', BinaryOperator::Is, true)->toSql($dialect));
        $this->assertSame('NOT (`a`)', Expression::not(Expression::ref('a'))->toSql($dialect));
    }

    public function testTheStatementsRenderAsTheDefaultDialectRendersThem(): void
    {
        $sqlite = new SqliteDialect();
        $default = new DefaultDialect();

        $insert = Insert::create()->into('t')->columns('id')->values(1)->onConflict('id')->doUpdate(['n' => Expression::raw('EXCLUDED.n')])->returning('id');
        $update = Update::create()->table('t', 'u')->set('n', Expression::ref('s.n'))->from('s')->where(Expression::eqColumn('s.id', 'u.id'))->returning('id');
        $delete = Delete::create()->from('t')->where(Expression::eq('id', 1))->returning('id');
        $select = Select::create()->select('t.id')->from('t')->fullJoin('s', null, Expression::eqColumn('s.id', 't.id'))->offset(2);

        $this->assertSame($insert->toSql($default), $insert->toSql($sqlite));
        $this->assertSame($update->toSql($default), $update->toSql($sqlite));
        $this->assertSame($delete->toSql($default), $delete->toSql($sqlite));
        $this->assertSame($select->toSql($default), $select->toSql($sqlite));
    }

    /** The tables of a DELETE ... USING go into an EXISTS that holds the WHERE (#80). */
    public function testADeleteThatReadsOtherTablesDeletesWhereARowOfThemExists(): void
    {
        $delete = Delete::create()->from('users', 'u')->using('audit', 'a')->using('logs')
            ->where(Expression::eq('a.user_id', Expression::ref('u.id')))->returning('id')
        ;

        $this->assertSame(
            'DELETE FROM `users` AS `u` WHERE EXISTS (SELECT 1 FROM `audit` AS `a`, `logs` WHERE (`a`.`user_id` = `u`.`id`)) RETURNING `id`',
            $delete->toSql(new SqliteDialect())
        );
    }

    /** Without a WHERE the EXISTS asks only that the other tables have a row, as USING does. */
    public function testADeleteThatReadsOtherTablesWithoutAWhereNeedsOnlyTheirRows(): void
    {
        $this->assertSame('DELETE FROM `t` WHERE EXISTS (SELECT 1 FROM `s`)', Delete::create()->from('t')->using('s')->toSql(new SqliteDialect()));
    }

    public function testTheValuesOfADeleteThatReadsOtherTablesBindInOrder(): void
    {
        $prepared = Delete::create()->from('t')->using('s')->where(Expression::eq('s.id', 1))->returning(Expression::val('x'))->prepare(new SqliteDialect());

        $this->assertSame('DELETE FROM `t` WHERE EXISTS (SELECT 1 FROM `s` WHERE (`s`.`id` = ?)) RETURNING ?', $prepared->sql);
        $this->assertSame([1, 'x'], $prepared->parameters);
    }

    /** The tables inside the EXISTS are written by the dialect in use, so one that extends SQLite's resolves their names. */
    public function testADeleteThatReadsOtherTablesResolvesTheirNamesThroughTheDialect(): void
    {
        $dialect = new class extends SqliteDialect {
            public function resolveTableName(string $name): string
            {
                return 'app_' . $name;
            }
        };

        $this->assertSame(
            'DELETE FROM `app_users` WHERE EXISTS (SELECT 1 FROM `app_audit` AS `a` WHERE (`a`.`user_id` = `users`.`id`))',
            Delete::create()->from('users')->using('audit', 'a')->where(Expression::eqColumn('a.user_id', 'users.id'))->toSql($dialect)
        );
    }

    /** @param Closure(Dialect): string $render */
    #[DataProvider('refusalProvider')]
    public function testWhatSqliteHasNoFormOfIsRefused(Closure $render, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $render(new SqliteDialect());
    }

    /** @return array<string, array{Closure(Dialect): string, string}> */
    public static function refusalProvider(): array
    {
        $update = static fn (): Update => Update::create()->table('t')->set('n', 1);
        $delete = static fn (): Delete => Delete::create()->from('t');
        $grouped = static fn (ExpressionInterface $grouping): Select => Select::create()->from('t')->groupBy($grouping);
        $limited = 'SQLite does not support ORDER BY or LIMIT on %s, except in a build that enables them.';
        $quantified = 'SQLite does not support %s; compare with a subquery that selects a MIN() or a MAX().';

        return [
            'ON DUPLICATE KEY UPDATE' => [
                static fn (Dialect $d): string => Insert::create()->into('t')->columns('id')->values(1)->onDuplicateKeyUpdate('id', Expression::raw('1'))->toSql($d),
                'SQLite does not support ON DUPLICATE KEY UPDATE; use onConflict().',
            ],
            'ORDER BY on UPDATE' => [static fn (Dialect $d): string => $update()->orderBy('id')->toSql($d), sprintf($limited, 'UPDATE')],
            'LIMIT on UPDATE' => [static fn (Dialect $d): string => $update()->limit(1)->toSql($d), sprintf($limited, 'UPDATE')],
            'ORDER BY on DELETE' => [static fn (Dialect $d): string => $delete()->orderBy('id')->toSql($d), sprintf($limited, 'DELETE')],
            'LIMIT on DELETE' => [static fn (Dialect $d): string => $delete()->limit(1)->toSql($d), sprintf($limited, 'DELETE')],
            'ORDER BY on DELETE ... USING' => [static fn (Dialect $d): string => $delete()->using('s')->orderBy('id')->toSql($d), sprintf($limited, 'DELETE')],
            'MERGE' => [
                static fn (Dialect $d): string => Merge::create()->into('t')->using('s')->on(Expression::raw('TRUE'))->whenMatchedDelete()->toSql($d),
                'SQLite does not support MERGE; use Insert::onConflict() instead.',
            ],
            'LATERAL' => [
                static fn (Dialect $d): string => Select::create()->from('t')->lateralJoin(self::ids('s'), 's', Expression::raw('TRUE'))->toSql($d),
                'SQLite does not support LATERAL joins.',
            ],
            'ROLLUP' => [static fn (Dialect $d): string => $grouped(Expression::rollup('a'))->toSql($d), 'SQLite does not support ROLLUP.'],
            'CUBE' => [static fn (Dialect $d): string => $grouped(Expression::cube('a'))->toSql($d), 'SQLite does not support CUBE.'],
            'GROUPING SETS' => [static fn (Dialect $d): string => $grouped(Expression::groupingSets(['a'], []))->toSql($d), 'SQLite does not support GROUPING SETS.'],
            'ANY' => [static fn (Dialect $d): string => Expression::unary(UnaryOperator::Any, self::ids('s'))->toSql($d), sprintf($quantified, 'ANY')],
            'SOME' => [static fn (Dialect $d): string => Expression::unary(UnaryOperator::Some, self::ids('s'))->toSql($d), sprintf($quantified, 'SOME')],
            'ALL' => [static fn (Dialect $d): string => Expression::unary(UnaryOperator::All, self::ids('s'))->toSql($d), sprintf($quantified, 'ALL')],
            'the next value of a sequence' => [
                static fn (Dialect $d): string => Select::create()->select(Sequence::create('s')->nextVal())->toSql($d),
                'SQLite has no sequences; use autoIncrement() on the primary key instead.',
            ],
        ];
    }

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('sqliteAccessorProvider')]
    public function testEachSqliteAccessorBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends SqliteDialect {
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
    public static function sqliteAccessorProvider(): array
    {
        return [
            'setRenderer' => ['setRenderer', SetRenderer::class],
            'insertRenderer' => ['insertRenderer', InsertRenderer::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer::class],
            'mergeRenderer' => ['mergeRenderer', MergeRenderer::class],
            'tableRenderer' => ['tableRenderer', TableRenderer::class],
            'columnRenderer' => ['columnRenderer', ColumnRenderer::class],
            'viewRenderer' => ['viewRenderer', ViewRenderer::class],
            'sequenceRenderer' => ['sequenceRenderer', SequenceRenderer::class],
            'enumTypeRenderer' => ['enumTypeRenderer', EnumTypeRenderer::class],
            'privilegeRenderer' => ['privilegeRenderer', PrivilegeRenderer::class],
            'indexRenderer' => ['indexRenderer', IndexRenderer::class],
            'schemaRenderer' => ['schemaRenderer', SchemaRenderer::class],
            'uniqueKeyRenderer' => ['uniqueKeyRenderer', UniqueKeyRenderer::class],
            'foreignKeyRenderer' => ['foreignKeyRenderer', ForeignKeyRenderer::class],
            'binaryExpressionRenderer' => ['binaryExpressionRenderer', BinaryExpressionRenderer::class],
            'regexpExpressionRenderer' => ['regexpExpressionRenderer', RegexpExpressionRenderer::class],
            'unaryExpressionRenderer' => ['unaryExpressionRenderer', UnaryExpressionRenderer::class],
            'groupingExpressionRenderer' => ['groupingExpressionRenderer', GroupingExpressionRenderer::class],
            'nextValueExpressionRenderer' => ['nextValueExpressionRenderer', NextValueExpressionRenderer::class],
            'joinRenderer' => ['joinRenderer', JoinRenderer::class],
            'selectRenderer' => ['selectRenderer', SelectRenderer::class],
            'castExpressionRenderer' => ['castExpressionRenderer', CastExpressionRenderer::class],
            'randomExpressionRenderer' => ['randomExpressionRenderer', RandomExpressionRenderer::class],
            'extractExpressionRenderer' => ['extractExpressionRenderer', ExtractExpressionRenderer::class],
            'dateAddExpressionRenderer' => ['dateAddExpressionRenderer', DateAddExpressionRenderer::class],
            'stringAggExpressionRenderer' => ['stringAggExpressionRenderer', StringAggExpressionRenderer::class],
            'jsonExpressionRenderer' => ['jsonExpressionRenderer', JsonExpressionRenderer::class],
            'jsonTextExpressionRenderer' => ['jsonTextExpressionRenderer', JsonTextExpressionRenderer::class],
            'jsonContainsExpressionRenderer' => ['jsonContainsExpressionRenderer', JsonContainsExpressionRenderer::class],
            'jsonLengthExpressionRenderer' => ['jsonLengthExpressionRenderer', JsonLengthExpressionRenderer::class],
        ];
    }

    /** The ids of a table. */
    private static function ids(string $table): Select
    {
        return Select::create()->select('id')->from($table);
    }
}
