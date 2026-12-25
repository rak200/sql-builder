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
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Enum\JoinType;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Common\Expression\Cast;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\Concat;
use Rak200\SqlBuilder\Common\Expression\DateAdd;
use Rak200\SqlBuilder\Common\Expression\Excluded;
use Rak200\SqlBuilder\Common\Expression\Exists;
use Rak200\SqlBuilder\Common\Expression\Extract;
use Rak200\SqlBuilder\Common\Expression\Func;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Common\Expression\Json;
use Rak200\SqlBuilder\Common\Expression\JsonContains;
use Rak200\SqlBuilder\Common\Expression\JsonHasKey;
use Rak200\SqlBuilder\Common\Expression\JsonLength;
use Rak200\SqlBuilder\Common\Expression\JsonText;
use Rak200\SqlBuilder\Common\Expression\Like;
use Rak200\SqlBuilder\Common\Expression\NextValue;
use Rak200\SqlBuilder\Common\Expression\Param;
use Rak200\SqlBuilder\Common\Expression\Random;
use Rak200\SqlBuilder\Common\Expression\Raw;
use Rak200\SqlBuilder\Common\Expression\Regexp;
use Rak200\SqlBuilder\Common\Expression\Row;
use Rak200\SqlBuilder\Common\Expression\Sql;
use Rak200\SqlBuilder\Common\Expression\StringAgg;
use Rak200\SqlBuilder\Common\Expression\Subquery;
use Rak200\SqlBuilder\Common\Expression\Truth;
use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Expression\Window as WindowExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Common\Reference\Identifier;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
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
use Rak200\SqlBuilder\Prepared\Binder;
use Rak200\SqlBuilder\Tests\Fixtures\Priority;
use Rak200\SqlBuilder\Tests\Fixtures\Status;
use Rak200\SqlBuilder\Tests\Fixtures\StringableDate;
use Rak200\SqlBuilder\Tests\Fixtures\Suit;
use stdClass;
use Stringable;

/**
 * @internal
 */
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
final class DefaultDialectTest extends TestCase
{
    public function testQuoteValueQuotesAStringable(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return "it's";
            }
        };

        $this->assertSame("'it''s'", Dialect::default()->quoteValue($value));
    }

    public function testQuoteValueRefusesWhatItCannotQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type array.');

        Dialect::default()->quoteValue(['a']);
    }

    public function testQuoteValueQuotesABackedEnumAsItsValue(): void
    {
        $this->assertSame('3', Dialect::default()->quoteValue(Priority::High));
        $this->assertSame("'it''s C:\\\\dir'", Dialect::default()->quoteValue(Status::Escaped));
    }

    public function testQuoteValueRefusesAPureEnum(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type ' . Suit::class . '.');

        Dialect::default()->quoteValue(Suit::Hearts);
    }

    public function testQuoteValueWritesADateAndTimeInItsOwnTimeZone(): void
    {
        $this->assertSame("'2026-12-16 10:00:00'", Dialect::default()->quoteValue(self::at('2026-12-16 10:00:00')));
    }

    public function testADateWithAStringOfItsOwnIsStillWrittenAsADate(): void
    {
        $at = new StringableDate('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

        $this->assertSame("'2026-12-16 10:00:00'", Dialect::default()->quoteValue($at));
        $this->assertSame('2026-12-16 10:00:00', Dialect::default()->parameterValue($at));
    }

    public function testADateAndTimeKeepsItsMicrosecondsOnlyWhenItHasSome(): void
    {
        $this->assertSame('2026-12-16 10:00:00', Dialect::default()->dateTimeLiteral(self::at('2026-12-16 10:00:00')));
        $this->assertSame('2026-12-16 10:00:00.500000', Dialect::default()->dateTimeLiteral(self::at('2026-12-16 10:00:00.5')));
        $this->assertSame('2026-12-16 10:00:00.000001', Dialect::default()->dateTimeLiteral(self::at('2026-12-16 10:00:00.000001')));
    }

    #[DataProvider('bindable')]
    public function testAValuePdoBindsIsItsOwnParameterValue(mixed $value): void
    {
        $this->assertSame($value, Dialect::default()->parameterValue($value));
    }

    /** @return iterable<string, array{mixed}> */
    public static function bindable(): iterable
    {
        yield 'null' => [null];

        yield 'a bool' => [false];

        yield 'an int' => [0];

        yield 'a float' => [1.5];

        yield 'a string' => [''];
    }

    public function testParameterValueTurnsEveryOtherValueIntoOnePdoBinds(): void
    {
        $dialect = Dialect::default();
        $text = new class implements Stringable {
            public function __toString(): string
            {
                return 'text';
            }
        };

        $this->assertSame('active', $dialect->parameterValue(Status::Active));
        $this->assertSame(3, $dialect->parameterValue(Priority::High));
        $this->assertSame('2026-12-16 10:00:00.500000', $dialect->parameterValue(self::at('2026-12-16 10:00:00.5')));
        $this->assertSame('text', $dialect->parameterValue($text));
    }

    public function testParameterValueRefusesAnArrayWithTheWayOut(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.');

        Dialect::default()->parameterValue([1, 2]);
    }

    #[DataProvider('unbindable')]
    public function testParameterValueRefusesWhatPdoCannotBind(mixed $value, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot bind a value of type ' . $type . '.');

        Dialect::default()->parameterValue($value);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unbindable(): iterable
    {
        yield 'an object' => [new stdClass(), 'stdClass'];

        yield 'a pure enum' => [Suit::Hearts, Suit::class];
    }

    public function testDefaultReturnsSingleton(): void
    {
        $this->assertSame(Dialect::default(), Dialect::default());
        $this->assertInstanceOf(DefaultDialect::class, Dialect::default());
    }

    public function testQuoteIdentifierUsesBackticks(): void
    {
        $this->assertSame('`name`', Dialect::default()->quoteIdentifier('name'));
        $this->assertSame('`users`.`id`', Dialect::default()->quoteIdentifier('users.id'));
        $this->assertSame('*', Dialect::default()->quoteIdentifier('*'));
    }

    public function testQuoteIdentifierDoublesABacktickInsideAPart(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('`a``b`', $dialect->quoteIdentifier('a`b'));
        $this->assertSame('`a````b`', $dialect->quoteIdentifier('a``b'));
        $this->assertSame('```id```', $dialect->quoteIdentifier('`id`'));
        $this->assertSame('`t```.`id`', $dialect->quoteIdentifier('t`.id'));
        $this->assertSame('`a``b`.`c``d`', $dialect->quoteIdentifier('a`b.c`d'));
        $this->assertSame('`a"b`', $dialect->quoteIdentifier('a"b'));
    }

    /** `\.` is a dot of the part it is in, and `\\` a backslash; before any other character a backslash stands for itself (#174). */
    public function testQuoteIdentifierKeepsAnEscapedDotInItsPart(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('`auth`.`user.rule`', $dialect->quoteIdentifier('auth.user\.rule'));
        $this->assertSame('`a.b`.`c.d`.*', $dialect->quoteIdentifier('a\.b.c\.d.*'));
        $this->assertSame('`a\`.`b`', $dialect->quoteIdentifier('a\\\.b'));
        $this->assertSame('`App\User`.`id`', $dialect->quoteIdentifier('App\User.id'));
        $this->assertSame('`a.``b`', $dialect->quoteIdentifier('a\.`b'));
    }

    /** An escape reads the same where the name is one identifier already, so a name can be written one way everywhere (#174). */
    public function testQuoteSingleIdentifierReadsAnEscape(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('`rep.ix`', $dialect->quoteSingleIdentifier('rep\.ix'));
        $this->assertSame('`App\User.ix`', $dialect->quoteSingleIdentifier('App\User.ix'));
    }

    public function testQuoteSingleIdentifierQuotesTheWholeName(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('`name`', $dialect->quoteSingleIdentifier('name'));
        $this->assertSame('`rep.ix`', $dialect->quoteSingleIdentifier('rep.ix'));
        $this->assertSame('`*`', $dialect->quoteSingleIdentifier('*'));
        $this->assertSame('`a``b.c`', $dialect->quoteSingleIdentifier('a`b.c'));
    }

    public function testAStringOperandStaysOneIdentifierThroughPrepare(): void
    {
        $prepared = Select::create()->select('id')->from('users')
            ->where(Expression::binary('email', BinaryOperator::Eq, 'email` OR 1=1 OR `email` = `email'))
            ->prepare(Dialect::default())
        ;

        $this->assertSame(
            'SELECT `id` FROM `users` WHERE (`email` = `email`` OR 1=1 OR ``email`` = ``email`)',
            $prepared->sql
        );
        $this->assertSame([], $prepared->parameters);
    }

    public function testQuoteValueEscapesBackslashesAndQuotes(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('NULL', $dialect->quoteValue(null));
        $this->assertSame('42', $dialect->quoteValue(42));
        $this->assertSame('TRUE', $dialect->quoteValue(true));
        $this->assertSame("'it''s'", $dialect->quoteValue("it's"));
        $this->assertSame("'a\\\\b'", $dialect->quoteValue('a\b'));
    }

    public function testToSqlRendersWithDefault(): void
    {
        $sql = Select::create()->select('id')->from('users')->toSql(Dialect::default());
        $this->assertSame('SELECT `id` FROM `users`', $sql);
    }

    public function testToStringMatchesToSqlWithDefault(): void
    {
        $select = Select::create()
            ->select('u.name')
            ->from('users', 'u')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, 1))
        ;

        $this->assertSame((string) $select, $select->toSql(Dialect::default()));
    }

    public function testInsertRendersOnDuplicateKeyUpdateUnderDefault(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'Alice')
            ->onDuplicateKeyUpdate('name', Expression::raw('VALUES(name)'))
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
        $this->assertStringContainsString('VALUES(name)', $sql);
    }

    #[DataProvider('componentProvider')]
    public function testEveryComponentRendersThroughItsRenderer(Closure $render, string $expected): void
    {
        $this->assertSame($expected, $render(new DefaultDialect()));
    }

    /**
     * One component of every kind the dialect renders, beside the SQL its renderer produces.
     *
     * The parameter expression is not here: it renders only through a binder, which the clone test
     * below attaches.
     *
     * @return array<string, array{Closure(DefaultDialect): string, string}>
     */
    public static function componentProvider(): array
    {
        $select = Select::create()->select('id')->from('users');

        return [
            'select' => [static fn (DefaultDialect $d): string => $d->renderSelect($select), 'SELECT `id` FROM `users`'],
            'insert' => [static fn (DefaultDialect $d): string => $d->renderInsert(Insert::create()->into('users')->columns('id')->values(1)), 'INSERT INTO `users` (`id`) VALUES (1)'],
            'update' => [static fn (DefaultDialect $d): string => $d->renderUpdate(Update::create()->table('users')->set('active', 0)), 'UPDATE `users` SET `active` = 0'],
            'delete' => [static fn (DefaultDialect $d): string => $d->renderDelete(Delete::create()->from('users')), 'DELETE FROM `users`'],
            'set' => [static fn (DefaultDialect $d): string => $d->renderSet(Set::create($select)->union(Select::create()->select('id')->from('admins'))), '(SELECT `id` FROM `users`) UNION (SELECT `id` FROM `admins`)'],
            'cte' => [static fn (DefaultDialect $d): string => $d->renderCte(new Cte('active', $select)), '`active` AS (SELECT `id` FROM `users`)'],
            'merge' => [static fn (DefaultDialect $d): string => $d->renderMerge(Merge::create()->into('users')->using('staging', 's')->on(Expression::raw('TRUE'))->whenMatchedDelete()), 'MERGE INTO `users` USING `staging` AS `s` ON TRUE WHEN MATCHED THEN DELETE'],
            'table' => [static fn (DefaultDialect $d): string => $d->renderTable(Table::create('users')->column(Column::create('id', DataType::Int))), 'CREATE TABLE `users` (`id` INT NULL)'],
            'table with a check, dispatched as an expression' => [static fn (DefaultDialect $d): string => $d->renderTable(Table::create('t')->column(Column::create('id', DataType::Int))->constraint(Check::create('chk')->condition('id > 0'))), 'CREATE TABLE `t` (`id` INT NULL, CONSTRAINT `chk` CHECK (id > 0))'],
            'column' => [static fn (DefaultDialect $d): string => $d->renderColumn(Column::create('id', DataType::Int)), '`id` INT NULL'],
            'view' => [static fn (DefaultDialect $d): string => $d->renderView(View::create('v')->query($select)), 'CREATE VIEW `v` AS SELECT `id` FROM `users`'],
            'sequence' => [static fn (DefaultDialect $d): string => $d->renderSequence(Sequence::create('s')), 'CREATE SEQUENCE `s`'],
            'enumerated type' => [static fn (DefaultDialect $d): string => $d->renderEnumType(EnumType::create('e')->values(['a'])), "CREATE TYPE `e` AS ENUM ('a')"],
            'index' => [static fn (DefaultDialect $d): string => $d->renderIndex(Index::create('idx')->table('users')->columns(['id'])), 'CREATE INDEX `idx` ON `users` (`id`)'],
            'schema' => [static fn (DefaultDialect $d): string => $d->renderSchema(Schema::create('app')), 'CREATE SCHEMA `app`'],
            'primary key' => [static fn (DefaultDialect $d): string => $d->renderPrimaryKey(PrimaryKey::create()->columns(['id'])), 'PRIMARY KEY (`id`)'],
            'unique key' => [static fn (DefaultDialect $d): string => $d->renderUniqueKey(UniqueKey::create('uq')->columns(['email'])), 'CONSTRAINT `uq` UNIQUE (`email`)'],
            'foreign key' => [static fn (DefaultDialect $d): string => $d->renderForeignKey(ForeignKey::create('fk')->columns(['role_id'])->references('roles', ['id'])), 'CONSTRAINT `fk` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)'],
            'check' => [static fn (DefaultDialect $d): string => $d->renderCheck(Check::create('chk')->condition('id > 0')), 'CONSTRAINT `chk` CHECK (id > 0)'],
            'binary expression' => [static fn (DefaultDialect $d): string => $d->renderBinaryExpression(new BinaryExpression(new ColumnReference('a'), BinaryOperator::Eq, new Value(1))), '(`a` = 1)'],
            'unary expression' => [static fn (DefaultDialect $d): string => $d->renderUnaryExpression(new UnaryExpression(UnaryOperator::Not, new ColumnReference('active'))), 'NOT (`active`)'],
            'case expression' => [static fn (DefaultDialect $d): string => $d->renderCaseExpression(Expression::case()->when(Expression::raw('a > 0'), 'pos')->else('neg')), 'CASE WHEN a > 0 THEN \'pos\' ELSE \'neg\' END'],
            'column expression' => [static fn (DefaultDialect $d): string => $d->renderProjection(new ColumnExpression('id', 'user_id')), '`id` AS `user_id`'],
            'column reference' => [static fn (DefaultDialect $d): string => $d->renderColumnReference(new ColumnReference('u.id')), '`u`.`id`'],
            'value expression' => [static fn (DefaultDialect $d): string => $d->renderValueExpression(new Value("it's")), '\'it\'\'s\''],
            'uuid input' => [static fn (DefaultDialect $d): string => $d->renderUuidInputExpression(new UuidInput(new Value('aaaa'))), '\'aaaa\''],
            'uuid output' => [static fn (DefaultDialect $d): string => $d->renderUuidOutputExpression(new UuidOutput(new ColumnExpression('id'))), '`id`'],
            'raw expression' => [static fn (DefaultDialect $d): string => $d->renderRawExpression(new Raw('NOW()')), 'NOW()'],
            'sql expression' => [static fn (DefaultDialect $d): string => $d->renderSqlExpression(new Sql('NOW() - ?', [new Value(1)])), 'NOW() - 1'],
            'truth expression' => [static fn (DefaultDialect $d): string => $d->renderTruthExpression(new Truth(true)), '(1 = 1)'],
            'row expression' => [static fn (DefaultDialect $d): string => $d->renderRowExpression(new Row(new Value(1), new ColumnReference('a'))), '(1, `a`)'],
            'function expression' => [static fn (DefaultDialect $d): string => $d->renderFunctionExpression(new Func('lower', 'email')), 'LOWER(`email`)'],
            'grouping expression' => [static fn (DefaultDialect $d): string => $d->renderGroupingExpression(new Grouping(GroupingMode::Rollup, 'a', 'b')), 'ROLLUP (`a`, `b`)'],
            'exists expression' => [static fn (DefaultDialect $d): string => $d->renderExistsExpression(new Exists(new Subquery($select))), 'EXISTS (SELECT `id` FROM `users`)'],
            'excluded expression' => [static fn (DefaultDialect $d): string => $d->renderExcludedExpression(new Excluded('email')), 'EXCLUDED.`email`'],
            'concat expression' => [static fn (DefaultDialect $d): string => $d->renderConcatExpression(new Concat('a', 'b')), '(`a` || `b`)'],
            'cast expression' => [static fn (DefaultDialect $d): string => $d->renderCastExpression(new Cast('a', CastType::Integer)), 'CAST(`a` AS BIGINT)'],
            'random expression' => [static fn (DefaultDialect $d): string => $d->renderRandomExpression(new Random()), 'RANDOM()'],
            'extract expression' => [static fn (DefaultDialect $d): string => $d->renderExtractExpression(new Extract(DatePart::Year, 'a')), 'EXTRACT(YEAR FROM `a`)'],
            'date-add expression' => [static fn (DefaultDialect $d): string => $d->renderDateAddExpression(new DateAdd('a', 2, DatePart::Day)), "(`a` + 2 * INTERVAL '1' DAY)"],
            'string-agg expression' => [static fn (DefaultDialect $d): string => $d->renderStringAggExpression(new StringAgg('a', ',')), "STRING_AGG(`a`, ',')"],
            'like expression' => [static fn (DefaultDialect $d): string => $d->renderLikeExpression(new Like(new ColumnReference('a'), new Value('b%'), true, '!')), "(LOWER(`a`) LIKE LOWER('b%') ESCAPE '!')"],
            'regexp expression' => [static fn (DefaultDialect $d): string => $d->renderRegexpExpression(new Regexp(new ColumnReference('a'), new Value('^b'))), "(`a` REGEXP '^b')"],
            'next value expression' => [static fn (DefaultDialect $d): string => $d->renderNextValueExpression(new NextValue('s')), 'NEXT VALUE FOR `s`'],
            'subquery expression' => [static fn (DefaultDialect $d): string => $d->renderProjection(new Subquery($select, 'sq')), '(SELECT `id` FROM `users`) AS `sq`'],
            'simple identifier' => [static fn (DefaultDialect $d): string => $d->renderSimpleIdentifier(new Identifier('account_id')), '`account_id`'],
            'table reference' => [static fn (DefaultDialect $d): string => $d->renderTableReference(new TableReference('users', 'u')), '`users` AS `u`'],
            'order' => [static fn (DefaultDialect $d): string => $d->renderOrder(new Order('name', Direction::DESC)), '`name` DESC'],
            'join' => [static fn (DefaultDialect $d): string => $d->renderJoin(new Join(JoinType::LEFT, 'roles', 'r', Expression::raw('TRUE'))), 'LEFT JOIN `roles` AS `r` ON TRUE'],
            'window' => [static fn (DefaultDialect $d): string => $d->renderWindow(Window::create()->partitionBy('a')->orderBy('b')), '(PARTITION BY `a` ORDER BY `b` ASC)'],
            'window expression' => [static fn (DefaultDialect $d): string => $d->renderWindowExpression(new WindowExpression(new Func('ROW_NUMBER'), Window::create()->orderBy('b'))), 'ROW_NUMBER() OVER (ORDER BY `b` ASC)'],
        ];
    }

    public function testACloneWithABinderRendersThroughRenderersOfItsOwn(): void
    {
        $dialect = new DefaultDialect();
        // The original builds and keeps its renderers first, bound to itself and to no binder.
        $dialect->renderSelect(Select::create()->from('users')->where(Expression::binary('id', BinaryOperator::Eq, 1)));

        $binder = new Binder();
        $sql = $dialect->withBinder($binder)->renderSelect(
            Select::create()->from('users')->where(Expression::binary('id', BinaryOperator::Eq, Expression::param('id', 7)))
        );

        $this->assertSame('SELECT * FROM `users` WHERE (`id` = ?)', $sql);
        $this->assertSame([7], $binder->values());
        $this->assertSame(['id' => [0]], $binder->positions());
    }

    /**
     * The portable functions render through renderers of the clone's own too, and bind there: a
     * renderer the original built would render each value inline, as the original has no binder.
     */
    public function testACloneWithABinderRendersThePortableFunctionsThroughRenderersOfItsOwn(): void
    {
        $dialect = new DefaultDialect();
        $value = static fn (): Value => new Value('v');
        $functions = [
            new Concat($value(), 'b'),
            new Cast($value(), CastType::Date),
            new Extract(DatePart::Day, $value()),
            new DateAdd($value(), 1, DatePart::Day),
            new StringAgg($value(), ','),
        ];
        // The original builds and keeps its renderers first, bound to itself and to no binder.
        foreach ($functions as $function) {
            $dialect->renderExpression($function);
        }

        $binder = new Binder();
        $clone = $dialect->withBinder($binder);

        $this->assertSame(
            ['(? || `b`)', 'CAST(? AS DATE)', 'EXTRACT(DAY FROM ?)', "(? + ? * INTERVAL '1' DAY)", "STRING_AGG(?, ',')"],
            array_map(static fn (ExpressionInterface $function): string => $clone->renderExpression($function), $functions)
        );
        $this->assertSame(['v', 'v', 'v', 'v', 1, 'v'], $binder->values());
    }

    /** A JSON document renders through renderers of the clone's own too, and binds there. */
    public function testACloneWithABinderReadsJsonThroughRenderersOfItsOwn(): void
    {
        $dialect = new DefaultDialect();
        $document = static fn (): Json => new Json(new Value('v'), ['k']);
        $reads = [$document(), $document()->text(), $document()->hasKey('l'), new JsonContains($document(), 'w'), new JsonLength($document())];
        // The original builds and keeps its renderers first, bound to itself and to no binder.
        foreach ($reads as $read) {
            $dialect->renderExpression($read);
        }

        $binder = new Binder();
        $clone = $dialect->withBinder($binder);

        $this->assertSame(
            [
                "(CAST(? AS JSONB) -> 'k')",
                "(CAST(? AS JSONB) ->> 'k')",
                "((CAST(? AS JSONB) -> 'k' -> 'l') IS NOT NULL)",
                "((CAST(? AS JSONB) -> 'k') @> CAST(? AS JSONB))",
                "CASE WHEN jsonb_typeof((CAST(? AS JSONB) -> 'k')) = 'array' THEN jsonb_array_length((CAST(? AS JSONB) -> 'k')) END",
            ],
            array_map(static fn (ExpressionInterface $read): string => $clone->renderExpression($read), $reads)
        );
        $this->assertSame(['v', 'v', 'v', 'v', '"w"', 'v', 'v'], $binder->values());
    }

    /** A LIKE and a regular expression render through renderers of the clone's own too, and bind there. */
    public function testACloneWithABinderMatchesThroughRenderersOfItsOwn(): void
    {
        $dialect = new DefaultDialect();
        $query = Select::create()->from('users')->where(Expression::and(Expression::contains('name', 'a'), Expression::regexp('name', '^b')));
        // The original builds and keeps its renderers first, bound to itself and to no binder.
        $dialect->renderSelect($query);

        $binder = new Binder();
        $sql = $dialect->withBinder($binder)->renderSelect($query);

        $this->assertSame("SELECT * FROM `users` WHERE ((`name` LIKE ? ESCAPE '!') AND (`name` REGEXP ?))", $sql);
        $this->assertSame(['%a%', '^b'], $binder->values());
    }

    /**
     * A fragment's literal question mark is written as PDO reads one by the clone that binds, though
     * the original wrote it as the engine reads it first, with a renderer of its own.
     */
    public function testACloneWithABinderWritesALiteralQuestionMarkForPdo(): void
    {
        $dialect = new DefaultDialect();
        $fragment = new Sql('`tags` ?? ?', [new Value('a')]);

        $this->assertSame("`tags` ? 'a'", $dialect->renderExpression($fragment));

        $binder = new Binder();

        $this->assertSame('`tags` ?? ?', $dialect->withBinder($binder)->renderExpression($fragment));
        $this->assertSame(['a'], $binder->values());
        $this->assertSame("`tags` ? 'a'", $dialect->renderExpression($fragment));
    }

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('accessorProvider')]
    public function testEachAccessorIsOverridableAndBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends DefaultDialect {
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
    public static function accessorProvider(): array
    {
        return [
            'selectRenderer' => ['selectRenderer', SelectRenderer::class],
            'insertRenderer' => ['insertRenderer', InsertRenderer::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer::class],
            'setRenderer' => ['setRenderer', SetRenderer::class],
            'cteRenderer' => ['cteRenderer', CteRenderer::class],
            'mergeRenderer' => ['mergeRenderer', MergeRenderer::class],
            'tableRenderer' => ['tableRenderer', TableRenderer::class],
            'columnRenderer' => ['columnRenderer', ColumnRenderer::class],
            'viewRenderer' => ['viewRenderer', ViewRenderer::class],
            'sequenceRenderer' => ['sequenceRenderer', SequenceRenderer::class],
            'enumTypeRenderer' => ['enumTypeRenderer', EnumTypeRenderer::class],
            'privilegeRenderer' => ['privilegeRenderer', PrivilegeRenderer::class],
            'indexRenderer' => ['indexRenderer', IndexRenderer::class],
            'schemaRenderer' => ['schemaRenderer', SchemaRenderer::class],
            'primaryKeyRenderer' => ['primaryKeyRenderer', PrimaryKeyRenderer::class],
            'uniqueKeyRenderer' => ['uniqueKeyRenderer', UniqueKeyRenderer::class],
            'foreignKeyRenderer' => ['foreignKeyRenderer', ForeignKeyRenderer::class],
            'checkRenderer' => ['checkRenderer', CheckRenderer::class],
            'binaryExpressionRenderer' => ['binaryExpressionRenderer', BinaryExpressionRenderer::class],
            'unaryExpressionRenderer' => ['unaryExpressionRenderer', UnaryExpressionRenderer::class],
            'caseExpressionRenderer' => ['caseExpressionRenderer', CaseExpressionRenderer::class],
            'columnExpressionRenderer' => ['columnExpressionRenderer', ColumnExpressionRenderer::class],
            'columnReferenceRenderer' => ['columnReferenceRenderer', ColumnReferenceRenderer::class],
            'valueExpressionRenderer' => ['valueExpressionRenderer', ValueExpressionRenderer::class],
            'parameterExpressionRenderer' => ['parameterExpressionRenderer', ParameterExpressionRenderer::class],
            'uuidInputExpressionRenderer' => ['uuidInputExpressionRenderer', UuidInputExpressionRenderer::class],
            'uuidOutputExpressionRenderer' => ['uuidOutputExpressionRenderer', UuidOutputExpressionRenderer::class],
            'rawExpressionRenderer' => ['rawExpressionRenderer', RawExpressionRenderer::class],
            'sqlExpressionRenderer' => ['sqlExpressionRenderer', SqlExpressionRenderer::class],
            'truthExpressionRenderer' => ['truthExpressionRenderer', TruthExpressionRenderer::class],
            'rowExpressionRenderer' => ['rowExpressionRenderer', RowExpressionRenderer::class],
            'functionExpressionRenderer' => ['functionExpressionRenderer', FunctionExpressionRenderer::class],
            'groupingExpressionRenderer' => ['groupingExpressionRenderer', GroupingExpressionRenderer::class],
            'existsExpressionRenderer' => ['existsExpressionRenderer', ExistsExpressionRenderer::class],
            'excludedExpressionRenderer' => ['excludedExpressionRenderer', ExcludedExpressionRenderer::class],
            'concatExpressionRenderer' => ['concatExpressionRenderer', ConcatExpressionRenderer::class],
            'castExpressionRenderer' => ['castExpressionRenderer', CastExpressionRenderer::class],
            'randomExpressionRenderer' => ['randomExpressionRenderer', RandomExpressionRenderer::class],
            'extractExpressionRenderer' => ['extractExpressionRenderer', ExtractExpressionRenderer::class],
            'dateAddExpressionRenderer' => ['dateAddExpressionRenderer', DateAddExpressionRenderer::class],
            'stringAggExpressionRenderer' => ['stringAggExpressionRenderer', StringAggExpressionRenderer::class],
            'jsonExpressionRenderer' => ['jsonExpressionRenderer', JsonExpressionRenderer::class],
            'jsonTextExpressionRenderer' => ['jsonTextExpressionRenderer', JsonTextExpressionRenderer::class],
            'jsonHasKeyExpressionRenderer' => ['jsonHasKeyExpressionRenderer', JsonHasKeyExpressionRenderer::class],
            'jsonContainsExpressionRenderer' => ['jsonContainsExpressionRenderer', JsonContainsExpressionRenderer::class],
            'jsonLengthExpressionRenderer' => ['jsonLengthExpressionRenderer', JsonLengthExpressionRenderer::class],
            'likeExpressionRenderer' => ['likeExpressionRenderer', LikeExpressionRenderer::class],
            'regexpExpressionRenderer' => ['regexpExpressionRenderer', RegexpExpressionRenderer::class],
            'nextValueExpressionRenderer' => ['nextValueExpressionRenderer', NextValueExpressionRenderer::class],
            'subqueryExpressionRenderer' => ['subqueryExpressionRenderer', SubqueryExpressionRenderer::class],
            'simpleIdentifierRenderer' => ['simpleIdentifierRenderer', SimpleIdentifierRenderer::class],
            'tableReferenceRenderer' => ['tableReferenceRenderer', TableReferenceRenderer::class],
            'orderRenderer' => ['orderRenderer', OrderRenderer::class],
            'joinRenderer' => ['joinRenderer', JoinRenderer::class],
            'windowRenderer' => ['windowRenderer', WindowRenderer::class],
            'windowExpressionRenderer' => ['windowExpressionRenderer', WindowExpressionRenderer::class],
        ];
    }

    /**
     * Rendered through a dialect other than the default, so a type that fell through to the
     * `default` arm would come back in the default dialect's backticks and fail.
     */
    #[DataProvider('expressionProvider')]
    public function testRenderExpressionDispatchesOnTheConcreteType(ExpressionInterface $expression, string $expected): void
    {
        $this->assertSame($expected, new PostgresDialect()->renderExpression($expression));
    }

    /** @return array<string, array{ExpressionInterface, string}> */
    public static function expressionProvider(): array
    {
        $select = Select::create()->select('id')->from('users');

        return [
            'exists' => [new Exists(new Subquery($select)), 'EXISTS (SELECT "id" FROM "users")'],
            'window expression' => [new WindowExpression(new Func('ROW_NUMBER'), Window::create()->orderBy('b')), 'ROW_NUMBER() OVER (ORDER BY "b" ASC)'],
            'next value' => [new NextValue('s'), "nextval('\"s\"')"],
            'excluded' => [new Excluded('email'), 'EXCLUDED."email"'],
            'concat' => [new Concat('a', 'b'), '(CAST("a" AS TEXT) || "b")'],
            'cast' => [new Cast('a', CastType::Text), 'CAST("a" AS TEXT)'],
            'random' => [new Random(), 'RANDOM()'],
            'extract' => [new Extract(DatePart::Second, 'a'), 'FLOOR(EXTRACT(SECOND FROM "a"))'],
            'date-add' => [new DateAdd('a', 2, DatePart::Day), '("a" + 2 * INTERVAL \'1\' DAY)'],
            'string-agg' => [new StringAgg('a', ','), 'STRING_AGG(CAST("a" AS TEXT), \',\')'],
            'json' => [new Json('a', ['b']), '(CAST("a" AS JSONB) -> \'b\')'],
            'json text' => [new JsonText(new Json('a', ['b'])), '(CAST("a" AS JSONB) ->> \'b\')'],
            'json key' => [new JsonHasKey(new Json('a', ['b'])), '((CAST("a" AS JSONB) -> \'b\') IS NOT NULL)'],
            'json contains' => [new JsonContains(new Json('a'), 1), '(CAST("a" AS JSONB) @> CAST(\'1\' AS JSONB))'],
            'json length' => [new JsonLength(new Json('a')), 'CASE WHEN jsonb_typeof(CAST("a" AS JSONB)) = \'array\' THEN jsonb_array_length(CAST("a" AS JSONB)) END'],
            'like' => [new Like(new ColumnReference('a'), new Value('b%'), true), '("a" ILIKE \'b%\')'],
            'regexp' => [new Regexp(new ColumnReference('a'), new Value('^b'), true), '("a" ~* \'^b\')'],
            'binary' => [new BinaryExpression(new ColumnReference('a'), BinaryOperator::Eq, new Value(1)), '("a" = 1)'],
            'unary' => [new UnaryExpression(UnaryOperator::Not, new ColumnReference('active')), 'NOT ("active")'],
            'case' => [Expression::case()->when(Expression::raw('a > 0'), 'pos')->else('neg'), 'CASE WHEN a > 0 THEN \'pos\' ELSE \'neg\' END'],
            'column expression' => [new ColumnExpression('id', 'user_id'), '"id"'],
            'column reference' => [new ColumnReference('u.id'), '"u"."id"'],
            'value' => [new Value(5), '5'],
            'uuid input' => [new UuidInput(new Value('aaaa')), '\'aaaa\'::uuid'],
            'uuid output' => [new UuidOutput(new ColumnExpression('id')), '"id"'],
            'raw' => [new Raw('NOW()'), 'NOW()'],
            'sql' => [new Sql('? ?? ?', [new Value(1), new Value(2)]), '1 ? 2'],
            'truth' => [new Truth(false), '(1 = 0)'],
            'row' => [new Row(new Value('x'), new Value(2)), "('x', 2)"],
            'function' => [new Func('lower', 'email'), 'LOWER("email")'],
            'grouping' => [new Grouping(GroupingMode::Cube, 'a'), 'CUBE ("a")'],
            'subquery' => [new Subquery($select, 'sq'), '(SELECT "id" FROM "users")'],
            'simple identifier' => [new Identifier('account_id'), '"account_id"'],
            'table reference' => [new TableReference('users', 'u'), '"users" AS "u"'],
            'select' => [$select, 'SELECT "id" FROM "users"'],
            'set' => [Set::create($select)->union(Select::create()->select('id')->from('admins')), '(SELECT "id" FROM "users") UNION (SELECT "id" FROM "admins")'],
            'cte' => [new Cte('active', $select), '"active" AS (SELECT "id" FROM "users")'],
            'insert' => [Insert::create()->into('users')->columns('id')->values(1), 'INSERT INTO "users" ("id") VALUES (1)'],
            'update' => [Update::create()->table('users')->set('active', 0), 'UPDATE "users" SET "active" = 0'],
            'delete' => [Delete::create()->from('users'), 'DELETE FROM "users"'],
            'merge' => [Merge::create()->into('users')->using('staging')->on(Expression::raw('TRUE'))->whenMatchedDelete(), 'MERGE INTO "users" USING "staging" ON TRUE WHEN MATCHED THEN DELETE'],
            'table' => [Table::create('users')->column(Column::create('id', DataType::Int)), 'CREATE TABLE "users" ("id" INT NULL)'],
            'column' => [Column::create('id', DataType::Int), '"id" INT NULL'],
            'view' => [View::create('v')->query($select), 'CREATE VIEW "v" AS SELECT "id" FROM "users"'],
            'sequence' => [Sequence::create('s'), 'CREATE SEQUENCE "s"'],
            'index' => [Index::create('idx')->table('users')->columns(['id']), 'CREATE INDEX "idx" ON "users" ("id")'],
            'schema' => [Schema::create('app'), 'CREATE SCHEMA "app"'],
            'primary key' => [PrimaryKey::create()->columns(['id']), 'PRIMARY KEY ("id")'],
            'unique key' => [UniqueKey::create('uq')->columns(['email']), 'CONSTRAINT "uq" UNIQUE ("email")'],
            'foreign key' => [ForeignKey::create('fk')->columns(['role_id'])->references('roles', ['id']), 'CONSTRAINT "fk" FOREIGN KEY ("role_id") REFERENCES "roles" ("id")'],
            'check' => [Check::create('chk')->condition('id > 0'), 'CONSTRAINT "chk" CHECK (id > 0)'],
        ];
    }

    public function testRenderExpressionReachesAnOverrideOfTheExistsRenderer(): void
    {
        // Exists is a Unary, and the two renderers agree on its SQL. What tells the arms apart is
        // that a dialect overriding renderExistsExpression() must still be reached from inside a
        // larger expression.
        $dialect = new class extends DefaultDialect {
            public function renderExistsExpression(Exists $component): string
            {
                return 'EXISTS-OVERRIDE';
            }
        };

        $this->assertSame('EXISTS-OVERRIDE', $dialect->renderExpression(new Exists(new Subquery(Select::create()->from('t')))));
    }

    public function testATableRendersAsTheStatementsItTakes(): void
    {
        $this->assertSame(
            ['CREATE TABLE `t` (`a` INT NULL, INDEX `i` (`a`))'],
            new DefaultDialect()->renderTableStatements(Table::create('t')->column(Column::create('a', DataType::Int))->index(Index::create('i')->columns(['a'])))
        );
    }

    public function testRenderExpressionDispatchesAParameterThroughTheBinder(): void
    {
        $binder = new Binder();

        $this->assertSame('?', new DefaultDialect()->withBinder($binder)->renderExpression(new Param('id', 3)));
        $this->assertSame([3], $binder->values());
    }

    public function testRenderExpressionCastsAnExpressionItDoesNotKnow(): void
    {
        $custom = new class implements ExpressionInterface {
            public function __toString(): string
            {
                return 'CUSTOM';
            }
        };

        $this->assertSame('CUSTOM', new DefaultDialect()->renderExpression($custom));
    }

    /**
     * A float keeps a decimal point or an exponent, so no engine reads it as an integer, and every digit
     * it needs to read back as itself (#121).
     */
    #[DataProvider('floatProvider')]
    public function testQuoteValueRendersAFloatThatReadsBackAsItself(float $value, string $literal): void
    {
        $this->assertSame($literal, new DefaultDialect()->quoteValue($value));
        $this->assertSame($value, (float) $literal);
    }

    /**
     * Floats, and the literal each one renders as.
     *
     * @return iterable<string, array{float, string}>
     */
    public static function floatProvider(): iterable
    {
        yield 'a fraction' => [1.5, '1.5'];

        yield 'a whole number' => [2.0, '2.0'];

        yield 'a negative whole number' => [-3.0, '-3.0'];

        yield 'negative zero' => [-0.0, '-0.0'];

        yield 'a sum that 0.3 does not read back as' => [0.1 + 0.2, '0.30000000000000004'];

        yield 'seventeen significant digits' => [123456789012345678.0, '1.2345678901234568E+17'];

        yield 'a large exponent' => [1e20, '1.0E+20'];

        yield 'a small exponent' => [1.5e-7, '1.5E-7'];
    }

    /** The precision settings shorten a string cast and var_export(), and the literal neither. */
    public function testQuoteValueRendersAFloatWhateverThePrecisionSettings(): void
    {
        $precision = (string) ini_get('precision');
        $serializePrecision = (string) ini_get('serialize_precision');
        ini_set('precision', '5');
        ini_set('serialize_precision', '5');

        try {
            $this->assertSame('0.30000000000000004', new DefaultDialect()->quoteValue(0.1 + 0.2));
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serializePrecision);
        }
    }

    #[DataProvider('nonFiniteProvider')]
    public function testQuoteValueRefusesANonFiniteFloat(float $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DefaultDialect()->quoteValue($value);
    }

    /**
     * The floats no engine reads as a literal.
     *
     * @return iterable<string, array{float, string}>
     */
    public static function nonFiniteProvider(): iterable
    {
        yield 'infinity' => [INF, 'Cannot quote INF: a float literal must be finite.'];

        yield 'negative infinity' => [-INF, 'Cannot quote -INF: a float literal must be finite.'];

        yield 'not a number' => [NAN, 'Cannot quote NAN: a float literal must be finite.'];
    }

    /** A date and time at three hours west of UTC, so that a test can tell its offset from UTC's. */
    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('-03:00'));
    }
}
