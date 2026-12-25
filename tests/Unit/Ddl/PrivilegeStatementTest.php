<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

/**
 * @internal
 */
#[CoversClass(PrivilegeStatement::class)]
#[CoversClass(Grant::class)]
#[CoversClass(Revoke::class)]
final class PrivilegeStatementTest extends TestCase
{
    public function testAStatementRendersInTheDefaultDialect(): void
    {
        $this->assertSame('GRANT SELECT ON `app`.`orders` TO `reports`', (string) Grant::create(Privilege::Select)->on('app.orders')->to('reports'));
        $this->assertSame('REVOKE SELECT ON `app`.`orders` FROM `reports`', (string) Revoke::create(Privilege::Select)->on('app.orders')->from('reports'));
    }

    public function testAGrantHoldsWhatItIsGiven(): void
    {
        $grant = Grant::create(Privilege::Select, Privilege::Update)->on('orders')->columns(['x'])->columns(['id', 'total'])->to('a')->to('b', 'localhost');

        $this->assertSame([Privilege::Select, Privilege::Update], $grant->privileges);
        $this->assertSame(['id', 'total'], $grant->columns);
        $this->assertSame(PrivilegeTarget::Table, $grant->target);
        $this->assertSame('orders', $grant->name);
        $this->assertSame([['name' => 'a', 'host' => null], ['name' => 'b', 'host' => 'localhost']], $grant->users);
    }

    /** The privileges are a list, though PHP takes a named argument among them. */
    public function testThePrivilegesAreAList(): void
    {
        $this->assertSame([Privilege::Select, Privilege::Update], Grant::create(Privilege::Select, also: Privilege::Update)->privileges);
        $this->assertSame([Privilege::All], Grant::create(Privilege::All)->privileges);
    }

    /** What the privileges are on is one thing, the last one named, and the creator goes with it. */
    public function testTheLastTargetNamedIsTheOne(): void
    {
        $grant = Grant::create(Privilege::Select)->on('orders')->onFutureTables('app', 'owner');
        $this->assertSame([PrivilegeTarget::FutureTables, 'app', 'owner'], [$grant->target, $grant->name, $grant->createdBy]);

        $grant->onAllTables('rep');
        $this->assertSame([PrivilegeTarget::AllTables, 'rep', null], [$grant->target, $grant->name, $grant->createdBy]);

        $grant->onSchema('app');
        $this->assertSame([PrivilegeTarget::Schema, 'app'], [$grant->target, $grant->name]);
    }

    /** @param Closure(): Grant $grant */
    #[DataProvider('reverses')]
    public function testAGrantReversesToTheRevokeOfTheSame(Closure $grant, string $revoke): void
    {
        $original = $grant();
        $before = $original->toSql(new PostgresDialect());

        $this->assertSame($revoke, $original->reverse()->toSql(new PostgresDialect()));
        $this->assertSame($before, $original->toSql(new PostgresDialect()));
    }

    /** @return iterable<string, array{Closure(): Grant, string}> */
    public static function reverses(): iterable
    {
        yield 'columns of a table, for two users' => [
            static fn (): Grant => Grant::create(Privilege::Select, Privilege::Update)->on('app.t')->columns(['a', 'b'])->to('u')->to('v'),
            'REVOKE SELECT ("a", "b"), UPDATE ("a", "b") ON "app"."t" FROM "u", "v"',
        ];

        yield 'the tables another user creates' => [
            static fn (): Grant => Grant::create(Privilege::Select)->onFutureTables('app', 'owner')->to('u'),
            'ALTER DEFAULT PRIVILEGES FOR ROLE "owner" IN SCHEMA "app" REVOKE SELECT ON TABLES FROM "u"',
        ];
    }

    public function testARevokeIsNotReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('REVOKE does not hold which of its privileges the users had, so it cannot be reversed; give back what they should have with a Grant.');

        Revoke::create(Privilege::Select)->on('t')->from('u')->reverse();
    }

    /** @param Closure(): PrivilegeStatement $build */
    #[DataProvider('refused')]
    public function testWhatReachesFurtherThanItReadsIsRefused(Closure $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    /** @return iterable<string, array{Closure(): PrivilegeStatement, string}> */
    public static function refused(): iterable
    {
        $table = static fn (string $name): string => "on() takes one table, not '{$name}'; onAllTables() takes a schema, for every table in it.";

        foreach (['*', 'app.*', '*.*'] as $name) {
            yield $name => [static fn (): Grant => Grant::create(Privilege::Select)->on($name), $table($name)];
        }

        yield 'every privilege and another' => [
            static fn (): Revoke => Revoke::create(Privilege::Select, Privilege::All),
            'Privilege::All holds every other privilege; give it alone.',
        ];

        $schema = "A schema's name has one part, and 'a.b' has more; a dot that is part of it is written \\.";

        yield 'a qualified schema, for its tables' => [static fn (): Grant => Grant::create(Privilege::Select)->onAllTables('a.b'), $schema];

        yield 'a qualified schema, for its future tables' => [static fn (): Grant => Grant::create(Privilege::Select)->onFutureTables('a.b'), $schema];

        yield 'a qualified schema, for itself' => [static fn (): Grant => Grant::create(Privilege::Usage)->onSchema('a.b'), $schema];
    }
}
