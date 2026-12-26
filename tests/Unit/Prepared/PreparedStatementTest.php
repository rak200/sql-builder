<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\SqlBuilder\Tests\Fixtures\Priority;
use Rak200\SqlBuilder\Tests\Fixtures\Status;
use stdClass;

/**
 * @internal
 */
#[CoversClass(PreparedStatement::class)]
final class PreparedStatementTest extends TestCase
{
    public function testExposesSqlParametersAndPositions(): void
    {
        $stmt = new PreparedStatement('SELECT * FROM `t` WHERE `id` = ?', [42], ['id' => [0]]);

        $this->assertSame('SELECT * FROM `t` WHERE `id` = ?', $stmt->sql);
        $this->assertSame([42], $stmt->parameters);
        $this->assertSame(['id' => [0]], $stmt->positions);
    }

    public function testParametersAndPositionsDefaultToEmpty(): void
    {
        $stmt = new PreparedStatement('SELECT 1');

        $this->assertSame([], $stmt->parameters);
        $this->assertSame([], $stmt->positions);
    }

    public function testBindChangesEveryPlaceholderOfTheKeyAndNoOther(): void
    {
        $stmt = new PreparedStatement('… ? … ? … ?', [7, 'x', 7], ['uid' => [0, 2], 'tag' => [1]]);

        $this->assertSame($stmt, $stmt->bind('uid', 42));
        $this->assertSame([42, 'x', 42], $stmt->parameters);
    }

    public function testBindTakesAnIntegerKey(): void
    {
        $stmt = new PreparedStatement('… ? … ?', [1, 1], [0 => [0, 1]]);

        $this->assertSame([5, 5], $stmt->bind(0, 5)->parameters);
    }

    public function testBindRefusesAKeyNoPlaceholderCarries(): void
    {
        $stmt = new PreparedStatement('… ?', [1], ['uid' => [0]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("No placeholder carries the key 'nope'.");

        $stmt->bind('nope', 2);
    }

    public function testEveryValueIsOnePdoBinds(): void
    {
        $stmt = new PreparedStatement('… ? ? ?', [Status::Active, Priority::High, self::at()]);

        $this->assertSame(['active', 3, '2026-12-16 10:00:00'], $stmt->parameters);
    }

    public function testTheDialectTheStatementWasPreparedForWritesItsDates(): void
    {
        $stmt = new PreparedStatement('… ?', [self::at()], dialect: new PostgresDialect());

        $this->assertSame(['2026-12-16 10:00:00-03:00'], $stmt->parameters);
    }

    public function testAValuePdoCannotBindIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot bind a value of type stdClass.');

        new PreparedStatement('… ?', [new stdClass()]);
    }

    public function testBindConvertsTheValueAsTheDialectDoes(): void
    {
        $stmt = new PreparedStatement('… ? ?', [null, null], ['status' => [0], 'at' => [1]], new PostgresDialect());

        $stmt->bind('status', Status::Active)->bind('at', self::at());

        $this->assertSame(['active', '2026-12-16 10:00:00-03:00'], $stmt->parameters);
    }

    public function testBindRefusesAnArray(): void
    {
        $stmt = new PreparedStatement('… ?', [1], ['id' => [0]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.');

        $stmt->bind('id', [1, 2]);
    }

    public function testTypesNameThePdoTypeOfEachValueInOrder(): void
    {
        $stmt = new PreparedStatement('… ? ? ? ? ?', [7, false, null, 'x', 1.5]);

        $this->assertSame([PDO::PARAM_INT, PDO::PARAM_BOOL, PDO::PARAM_NULL, PDO::PARAM_STR, PDO::PARAM_STR], $stmt->types());
    }

    public function testTypesAreAListWhateverKeysTheValuesWereGivenWith(): void
    {
        $this->assertSame([PDO::PARAM_STR, PDO::PARAM_INT], new PreparedStatement('… ? ?', [3 => 'x', 9 => 1])->types());
    }

    public function testBindToBindsEachValueWithItsType(): void
    {
        $stmt = new PreparedStatement('SELECT typeof(?), typeof(?), typeof(?), typeof(?), ?', [7, false, null, 'x', false]);
        $statement = self::sqlite()->prepare($stmt->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);

        $this->assertSame($statement, $stmt->bindTo($statement));
        $statement->execute();

        $this->assertSame(['integer', 'integer', 'null', 'text', 0], $statement->fetch(PDO::FETCH_NUM));
    }

    /** PDO writes a float itself with 14 digits, by the `precision` setting, and the engine gets another value (#211). */
    #[DataProvider('floatProvider')]
    public function testBindToWritesAFloatWithEveryDigit(float $value, string $text): void
    {
        $this->assertSame($text, self::bound($value));
    }

    /** @return array<string, array{float, string}> */
    public static function floatProvider(): array
    {
        return [
            'a sum' => [0.1 + 0.2, '0.30000000000000004'],
            'more digits than PDO writes' => [12345678901234.56, '12345678901234.56'],
            'a whole one, with no point' => [-2.0, '-2'],
            'a whole one past 14 digits, with no exponent' => [2.0 ** 53, '9007199254740992'],
            'a whole one of 17 digits, the last with none' => [1.0E+16, '10000000000000000'],
            'a whole one of 18 digits' => [1.0E+17, '1.0E+17'],
            'one with an exponent' => [1.0E-10, '1.0E-10'],
            'INF' => [INF, 'INF'],
            'NAN, which PHP 8.5 warns of where PDO writes it' => [NAN, 'NaN'],
        ];
    }

    public function testTheDigitsOfABoundFloatFollowNoSetting(): void
    {
        $precision = (string) ini_get('precision');
        ini_set('precision', '3');

        try {
            $this->assertSame('1.2345', self::bound(1.2345));
        } finally {
            ini_set('precision', $precision);
        }
    }

    public function testAFloatStaysOneInTheParameters(): void
    {
        $stmt = new PreparedStatement('SELECT ?', [0.1 + 0.2]);

        $this->assertSame([0.1 + 0.2], $stmt->parameters);
        $this->assertSame('{"sql":"SELECT ?","parameters":[0.30000000000000004]}', json_encode($stmt, JSON_THROW_ON_ERROR));
    }

    public function testBindToCountsPositionsFromOneWhateverTheKeys(): void
    {
        $stmt = new PreparedStatement('SELECT ?, ?', [5 => 'a', 2 => 'b']);
        $statement = self::sqlite()->prepare($stmt->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);

        $stmt->bindTo($statement)->execute();

        $this->assertSame(['a', 'b'], $statement->fetch(PDO::FETCH_NUM));
    }

    #[DataProvider('debugRenderings')]
    public function testTheDebugRenderingWritesEachValueAsTheDialectDoes(Dialect $dialect, string $sql): void
    {
        $prepared = Select::create()->select('id')->from('notes')
            ->where(Expr::eq('body', "a\\b 'c' ?"))
            ->andWhere(Expr::eq('done', true))
            ->andWhere(Expr::gt('score', 1.5))
            ->andWhere(Expr::binary('tag', Binary::Eq, Expr::param('tag', null)))
            ->prepare($dialect)
        ;

        $this->assertSame($sql, $prepared->toDebugSql());
    }

    /**
     * Each value is written as the statement's dialect writes one inline: PostgreSQL and SQLite keep
     * a backslash as it is, and SQLite writes a boolean as 1 (#84).
     *
     * @return iterable<string, array{Dialect, string}>
     */
    public static function debugRenderings(): iterable
    {
        $where = ' WHERE ((((`body` = \'a\b \'\'c\'\' ?\') AND (`done` = %s)) AND (`score` > 1.5)) AND (`tag` = NULL))';

        yield 'default' => [new DefaultDialect(), 'SELECT `id` FROM `notes`' . sprintf(str_replace('a\b', 'a\\\b', $where), 'TRUE')];

        yield 'MariaDB' => [new MariaDbDialect(), 'SELECT `id` FROM `notes`' . sprintf(str_replace('a\b', 'a\\\b', $where), 'TRUE')];

        yield 'PostgreSQL' => [new PostgresDialect(), str_replace('`', '"', 'SELECT `id` FROM `notes`' . sprintf($where, 'TRUE'))];

        yield 'SQLite' => [new SqliteDialect(), 'SELECT `id` FROM `notes`' . sprintf($where, '1')];
    }

    /** The values are the current ones, a key rebound included, and an int is written bare. */
    public function testTheDebugRenderingWritesTheCurrentValues(): void
    {
        $prepared = Select::create()->from('t')->where(Expr::eq('id', Expr::param('id', 7)))->orWhere(Expr::eq('parent', Expr::param('id')))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ((`id` = 7) OR (`parent` = 7))', $prepared->toDebugSql());
        $this->assertSame('SELECT * FROM `t` WHERE ((`id` = 9) OR (`parent` = 9))', $prepared->bind('id', 9)->toDebugSql());
    }

    /** A `??` PDO reads as a literal question mark is written as one, before a placeholder or after. */
    public function testTheDebugRenderingWritesALiteralQuestionMarkAsOne(): void
    {
        $prepared = Select::create()->from('t')->where(Expr::sql('?? ? ?? ?', 1, 2))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ?? ? ?? ?', $prepared->sql);
        $this->assertSame('SELECT * FROM `t` WHERE ? 1 ? 2', $prepared->toDebugSql());
    }

    /**
     * A question mark in a name or in a raw fragment is text the statement holds, not a placeholder,
     * so it stays as it is, and the value goes to the placeholder after it.
     */
    public function testTheDebugRenderingLeavesAQuestionMarkThatIsNoPlaceholder(): void
    {
        $prepared = Select::create()->select('why?')->from('t')->where(Expr::raw("note <> '?'"))->andWhere(Expr::eq('id', 5))->prepare(new DefaultDialect());

        $this->assertSame("SELECT `why?` FROM `t` WHERE (note <> '?' AND (`id` = ?))", $prepared->sql);
        $this->assertSame("SELECT `why?` FROM `t` WHERE (note <> '?' AND (`id` = 5))", $prepared->toDebugSql());
    }

    /** Made directly, a statement takes where its placeholders sit, and its values count by position. */
    public function testAStatementMadeDirectlyWritesItsValuesWhereItIsTold(): void
    {
        $statement = new PreparedStatement('SELECT ?, ??, ?', [3 => 'a', 7 => 'b'], [], null, [7, 14], [10]);

        $this->assertSame("SELECT 'a', ?, 'b'", $statement->toDebugSql());
        $this->assertSame('{"sql":"SELECT ?, ??, ?","parameters":["a","b"]}', json_encode($statement));
        $this->assertSame('SELECT 1', new PreparedStatement('SELECT 1')->toDebugSql());
        $this->assertSame('SELECT ?1', new PreparedStatement('SELECT ???', [1], [], null, [9], [7])->toDebugSql(), 'a placeholder right after an escape');
    }

    /** An offset the statement was made with that misses its `?` or `??` is refused, not written over. */
    #[DataProvider('offsetsAmiss')]
    public function testAnOffsetThatMissesItsTextIsRefused(PreparedStatement $statement, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $statement->toDebugSql();
    }

    /** @return iterable<string, array{PreparedStatement, string}> */
    public static function offsetsAmiss(): iterable
    {
        yield 'a placeholder on other text' => [new PreparedStatement('SELECT ?', [1], [], null, [6]), 'The statement records ? at byte 6 of its SQL, which holds no ? of its own there: the offsets it was made with do not match it.'];

        yield 'a placeholder past the end' => [new PreparedStatement('SELECT ?', [1], [], null, [20]), 'The statement records ? at byte 20 of its SQL, which holds no ? of its own there: the offsets it was made with do not match it.'];

        yield 'an escape on other text' => [new PreparedStatement('SELECT ?', [], [], null, [], [6]), 'The statement records ?? at byte 6 of its SQL, which holds no ?? of its own there: the offsets it was made with do not match it.'];

        yield 'a placeholder inside an escape' => [new PreparedStatement('SELECT ???', [1], [], null, [8], [7]), 'The statement records ? at byte 8 of its SQL, which holds no ? of its own there: the offsets it was made with do not match it.'];
    }

    public function testAStatementThatDoesNotKnowWhereItsPlaceholdersSitCannotWriteItsValues(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The statement knows where 1 of its 2 placeholders sit, and toDebugSql() writes a value in place of each. prepare() records where they sit, unless its binder writes its own `?`.');

        new PreparedStatement('SELECT ?, ?', [1, 2], [], null, [7])->toDebugSql();
    }

    /** As JSON, the statement is the SQL and its values apart, as PDO is sent them. */
    public function testItEncodesAsTheSqlAndItsValuesApart(): void
    {
        $prepared = Select::create()->from('t')->where(Expr::eq('name', 'x'))->andWhere(Expr::sql('tags ?? ?', 'php'))->prepare(new PostgresDialect());

        $this->assertSame('{"sql":"SELECT * FROM \"t\" WHERE ((\"name\" = ?) AND tags ?? ?)","parameters":["x","php"]}', json_encode($prepared));
    }

    /** A date and time with no microseconds, three hours west of UTC. */
    private static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'));
    }

    /** What an engine receives for one value that `bindTo()` binds. */
    private static function bound(float $value): mixed
    {
        $stmt = new PreparedStatement('SELECT ?', [$value]);
        $statement = self::sqlite()->prepare($stmt->sql);
        self::assertInstanceOf(PDOStatement::class, $statement);
        $stmt->bindTo($statement)->execute();

        return $statement->fetchColumn();
    }

    private static function sqlite(): PDO
    {
        return new PDO('sqlite::memory:');
    }
}
