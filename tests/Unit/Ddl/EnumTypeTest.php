<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\EnumTypeRenderer as MariaDbEnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\EnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\EnumTypeRenderer as SqliteEnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * An enumerated type apart from any table (#198), as PostgreSQL 14 to 19 take each statement.
 *
 * @internal
 */
#[CoversClass(EnumType::class)]
#[CoversClass(EnumTypeRenderer::class)]
#[CoversClass(MariaDbEnumTypeRenderer::class)]
#[CoversClass(SqliteEnumTypeRenderer::class)]
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class EnumTypeTest extends TestCase
{
    /** @param Closure(): EnumType $type */
    #[DataProvider('statementProvider')]
    public function testEachStatementRenders(Closure $type, string $sql): void
    {
        $this->assertSame($sql, $type()->toSql(new PostgresDialect()));
        $this->assertSame([$sql], $type()->toStatements(new PostgresDialect()));
        $this->assertSame($sql, new PostgresDialect()->renderExpression($type()));
        $this->assertSame(str_replace('"', '`', $sql), (string) $type());
    }

    /** @return array<string, array{Closure(): EnumType, string}> */
    public static function statementProvider(): array
    {
        return [
            'CREATE TYPE' => [static fn (): EnumType => EnumType::create('order_status')->values(['new', 'paid']), "CREATE TYPE \"order_status\" AS ENUM ('new', 'paid')"],
            'in a schema' => [static fn (): EnumType => EnumType::create('app.order_status')->values(['new']), "CREATE TYPE \"app\".\"order_status\" AS ENUM ('new')"],
            'a dot in the name' => [static fn (): EnumType => EnumType::create('app.order\.status')->values(['new']), "CREATE TYPE \"app\".\"order.status\" AS ENUM ('new')"],
            'values that differ in case, or as numbers read alike' => [static fn (): EnumType => EnumType::create('t')->values(['a', 'A', '1', '01', '', "it's"]), "CREATE TYPE \"t\" AS ENUM ('a', 'A', '1', '01', '', 'it''s')"],
            'the last values given' => [static fn (): EnumType => EnumType::create('t')->values(['a'])->values(['b']), "CREATE TYPE \"t\" AS ENUM ('b')"],
            'ADD VALUE, last' => [static fn (): EnumType => EnumType::alter('app.t')->addValue('sent'), "ALTER TYPE \"app\".\"t\" ADD VALUE 'sent'"],
            'ADD VALUE, before another' => [static fn (): EnumType => EnumType::alter('t')->addValue("it's", before: "that's"), "ALTER TYPE \"t\" ADD VALUE 'it''s' BEFORE 'that''s'"],
            'ADD VALUE, after another' => [static fn (): EnumType => EnumType::alter('t')->addValue('sent', after: "that's"), "ALTER TYPE \"t\" ADD VALUE 'sent' AFTER 'that''s'"],
            'ADD VALUE, where the type lacks it' => [static fn (): EnumType => EnumType::alter('t')->addValue('sent', after: 'paid', ifNotExists: true), "ALTER TYPE \"t\" ADD VALUE IF NOT EXISTS 'sent' AFTER 'paid'"],
            'ADD VALUE, beside an empty one' => [static fn (): EnumType => EnumType::alter('t')->addValue('0', before: ''), "ALTER TYPE \"t\" ADD VALUE '0' BEFORE ''"],
            'RENAME VALUE' => [static fn (): EnumType => EnumType::alter('t')->renameValue('void', "can't"), "ALTER TYPE \"t\" RENAME VALUE 'void' TO 'can''t'"],
            'RENAME TO' => [static fn (): EnumType => EnumType::alter('app.t')->renameTo('u'), 'ALTER TYPE "app"."t" RENAME TO "u"'],
            'RENAME TO a name with a dot' => [static fn (): EnumType => EnumType::alter('app.t')->renameTo('u\.v'), 'ALTER TYPE "app"."t" RENAME TO "u.v"'],
            'DROP TYPE' => [static fn (): EnumType => EnumType::drop('app.t'), 'DROP TYPE "app"."t"'],
            'DROP TYPE, with IF EXISTS and CASCADE' => [static fn (): EnumType => EnumType::drop('t')->ifExists()->restrict()->cascade(), 'DROP TYPE IF EXISTS "t" CASCADE'],
            'DROP TYPE, with RESTRICT' => [static fn (): EnumType => EnumType::drop('t')->cascade()->restrict(), 'DROP TYPE "t" RESTRICT'],
            'DROP TYPE, with IF EXISTS taken back' => [static fn (): EnumType => EnumType::drop('t')->ifExists()->ifExists(false), 'DROP TYPE "t"'],
        ];
    }

    /** The two exclude each other, as on every builder that drops, so the last one given is the one kept. */
    public function testCascadeAndRestrictClearEachOther(): void
    {
        $cascade = EnumType::drop('t')->restrict()->cascade();
        $restrict = EnumType::drop('t')->cascade()->restrict();

        $this->assertSame([true, false], [$cascade->cascade, $cascade->restrict]);
        $this->assertSame([false, true], [$restrict->cascade, $restrict->restrict]);
    }

    /** @param Closure(): mixed $build */
    #[DataProvider('refusedProvider')]
    public function testWhatNoTypeCanBeIsRefused(Closure $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    /** @return array<string, array{Closure(): mixed, string}> */
    public static function refusedProvider(): array
    {
        $create = static fn (): EnumType => EnumType::create('t');
        $alter = static fn (): EnumType => EnumType::alter('t');
        $drop = static fn (): EnumType => EnumType::drop('t');
        $one = 'ALTER TYPE makes one change; build another for the next one of t.';

        return [
            'no values' => [static fn (): string => (string) $create(), 't has no values; give it some with values().'],
            'a value twice' => [static fn (): string => (string) $create()->values(['a', 'b', 'a']), 't is given a value twice in values().'],
            'an ALTER TYPE of nothing' => [static fn (): string => (string) $alter(), 'ALTER TYPE has nothing to change in t; give it addValue(), renameValue() or renameTo().'],
            'a place before and after' => [static fn (): EnumType => $alter()->addValue('x', 'a', 'b'), 'addValue() puts x before a value or after one, and is given both.'],
            'a value added after another change' => [static fn (): EnumType => $alter()->renameTo('u')->addValue('x'), $one],
            'a value renamed after another change' => [static fn (): EnumType => $alter()->addValue('x')->renameValue('a', 'b'), $one],
            'the type renamed after another change' => [static fn (): EnumType => $alter()->renameValue('a', 'b')->renameTo('u'), $one],
            'a new name with a schema' => [static fn (): EnumType => $alter()->renameTo('app.u'), 'A type is renamed inside its own schema; name app.u without the schema, or write \. for a dot that is part of the name.'],
            'values on ALTER TYPE' => [static fn (): EnumType => $alter()->values(['a']), 'values() is only available in CREATE mode. Use EnumType::create().'],
            'values on DROP TYPE' => [static fn (): EnumType => $drop()->values(['a']), 'values() is only available in CREATE mode. Use EnumType::create().'],
            'a value added to CREATE TYPE' => [static fn (): EnumType => $create()->addValue('x'), 'addValue() is only available in ALTER mode. Use EnumType::alter().'],
            'a value renamed in CREATE TYPE' => [static fn (): EnumType => $create()->renameValue('a', 'b'), 'renameValue() is only available in ALTER mode. Use EnumType::alter().'],
            'a DROP TYPE renamed' => [static fn (): EnumType => $drop()->renameTo('u'), 'renameTo() is only available in ALTER mode. Use EnumType::alter().'],
            'IF EXISTS on CREATE TYPE' => [static fn (): EnumType => $create()->ifExists(), 'ifExists() is only available in DROP mode. Use EnumType::drop().'],
            'CASCADE on ALTER TYPE' => [static fn (): EnumType => $alter()->cascade(), 'cascade() is only available in DROP mode. Use EnumType::drop().'],
            'RESTRICT on CREATE TYPE' => [static fn (): EnumType => $create()->restrict(), 'restrict() is only available in DROP mode. Use EnumType::drop().'],
        ];
    }

    /** @param Closure(): EnumType $type */
    #[DataProvider('reversedProvider')]
    public function testAStatementReversesFromWhatItHolds(Closure $type, string $reverse): void
    {
        $forward = $type();
        $was = $forward->toSql(new PostgresDialect());

        $this->assertSame($reverse, $forward->reverse()->toSql(new PostgresDialect()));
        $this->assertSame($was, $forward->toSql(new PostgresDialect()));
    }

    /** @return array<string, array{Closure(): EnumType, string}> */
    public static function reversedProvider(): array
    {
        return [
            'CREATE TYPE' => [static fn (): EnumType => EnumType::create('app.t')->values(['a']), 'DROP TYPE "app"."t"'],
            'RENAME VALUE' => [static fn (): EnumType => EnumType::alter('app.t')->renameValue('a', 'b'), "ALTER TYPE \"app\".\"t\" RENAME VALUE 'b' TO 'a'"],
            'RENAME TO' => [static fn (): EnumType => EnumType::alter('t')->renameTo('u'), 'ALTER TYPE "u" RENAME TO "t"'],
            'RENAME TO, in a schema, with dots in the names' => [static fn (): EnumType => EnumType::alter('app.a\.b')->renameTo('c\.d'), 'ALTER TYPE "app"."c.d" RENAME TO "a.b"'],
        ];
    }

    /** @param Closure(): EnumType $type */
    #[DataProvider('irreversibleProvider')]
    public function testAStatementThatHoldsNoWayBackCannotBeReversed(Closure $type, string $message): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage($message);

        $type()->reverse();
    }

    /** @return array<string, array{Closure(): EnumType, string}> */
    public static function irreversibleProvider(): array
    {
        return [
            'a value added' => [static fn (): EnumType => EnumType::alter('t')->addValue('x'), 'No statement takes a value back from a type, so adding x to t cannot be reversed.'],
            'DROP TYPE' => [static fn (): EnumType => EnumType::drop('t'), 'DROP TYPE holds no values of t, so it cannot be reversed.'],
        ];
    }

    /** As a sequence with no option does: the reverse of nothing is nothing, which rendering refuses. */
    public function testAnAlterOfNothingReversesToOneOfNothing(): void
    {
        $reverse = EnumType::alter('t')->reverse();

        $this->assertSame([EnumType::MODE_ALTER, 't', null], [$reverse->mode, $reverse->name, $reverse->change]);
    }

    #[DataProvider('absentProvider')]
    public function testAnEngineWithoutTypesOfItsUsersNamesTheWayOut(Dialect $dialect, string $message): void
    {
        foreach ([EnumType::create('app.t')->values(['a']), EnumType::alter('app.t')->addValue('b'), EnumType::drop('app.t')] as $type) {
            try {
                $type->toSql($dialect);
                $this->fail('The type was rendered.');
            } catch (UnsupportedFeatureException $refusal) {
                $this->assertSame($message, $refusal->getMessage());
            }
        }
    }

    /** @return array<string, array{Dialect, string}> */
    public static function absentProvider(): array
    {
        return [
            'MariaDB' => [new MariaDbDialect(), 'MariaDB has no CREATE TYPE; an ENUM column holds its own values, from values(), and needs no app.t.'],
            'SQLite' => [new SqliteDialect(), 'SQLite has no CREATE TYPE; make each column of app.t a VARCHAR, and give its table a Check of the values.'],
        ];
    }

    /** A class of a consumer's own keeps itself through each way to start a statement, and through a reverse. */
    public function testASubclassStaysOne(): void
    {
        $class = new class('t') extends EnumType {};

        foreach ([$class::create('t')->values(['a']), $class::alter('t')->renameTo('u'), $class::drop('t'), $class::create('t')->reverse()] as $type) {
            $this->assertInstanceOf($class::class, $type);
        }
    }
}
