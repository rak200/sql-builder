<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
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

    public function testBindToCountsPositionsFromOneWhateverTheKeys(): void
    {
        $stmt = new PreparedStatement('SELECT ?, ?', [5 => 'a', 2 => 'b']);
        $statement = self::sqlite()->prepare($stmt->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);

        $stmt->bindTo($statement)->execute();

        $this->assertSame(['a', 'b'], $statement->fetch(PDO::FETCH_NUM));
    }

    /** A date and time with no microseconds, three hours west of UTC. */
    private static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'));
    }

    private static function sqlite(): PDO
    {
        return new PDO('sqlite::memory:');
    }
}
