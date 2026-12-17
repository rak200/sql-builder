<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Excluded;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ExcludedExpressionRenderer as MariaDbExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer105;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Insert::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer::class)]
#[CoversClass(InsertRenderer105::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Postgres\Renderer\InsertRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Sqlite\Renderer\InsertRenderer::class)]
#[CoversClass(Expr::class)]
#[CoversClass(Excluded::class)]
#[CoversClass(ExcludedExpressionRenderer::class)]
#[CoversClass(MariaDbExcludedExpressionRenderer::class)]
final class OnConflictTest extends TestCase
{
    public function testDoUpdateOnDefaultDialect(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@example.com')
            ->onConflict('id')
            ->doUpdate(['email' => Expr::raw('EXCLUDED.email')])
        ;

        $this->assertSame(
            'INSERT INTO `users` (`id`, `email`) VALUES (1, \'a@example.com\') '
            . 'ON CONFLICT (`id`) DO UPDATE SET `email` = EXCLUDED.email',
            $sql
        );
    }

    public function testDoUpdateMultiColumnTarget(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('a', 'b')
            ->values(1, 2)
            ->onConflict(['a', 'b'])
            ->doUpdate(['b' => 3])
        ;

        $this->assertStringContainsString('ON CONFLICT (`a`, `b`) DO UPDATE SET `b` = 3', $sql);
    }

    public function testDoNothing(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->onConflict('id')
            ->doNothing()
        ;

        $this->assertStringContainsString('ON CONFLICT (`id`) DO NOTHING', $sql);
    }

    public function testEmptyConflictTargetOmitsParens(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->onConflict()
            ->doNothing()
        ;

        $this->assertStringContainsString('ON CONFLICT DO NOTHING', $sql);
        $this->assertStringNotContainsString('ON CONFLICT (', $sql);
    }

    public function testOnConflictWhereOnUpdate(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'count')
            ->values(1, 1)
            ->onConflict('id')
            ->doUpdate(['count' => Expr::raw('users.count + 1')])
            ->onConflictWhere(Expr::binary('users.locked', Binary::Eq, false))
        ;

        $this->assertStringContainsString('DO UPDATE SET `count` = users.count + 1 WHERE', $sql);
    }

    public function testPostgresEmitsOnConflict(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@example.com')
            ->onConflict('id')
            ->doUpdate(['email' => Expr::raw('EXCLUDED.email')])
            ->toSql(new PostgresDialect())
        ;

        $this->assertStringContainsString('ON CONFLICT ("id") DO UPDATE SET "email" = EXCLUDED.email', $sql);
    }

    public function testMariaDbTranslatesToOnDuplicateKeyUpdate(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@example.com')
            ->onConflict('id')
            ->doUpdate(['email' => Expr::raw('VALUES(email)')])
            ->toSql(new MariaDbDialect())
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE `email` = VALUES(email)', $sql);
        $this->assertStringNotContainsString('ON CONFLICT', $sql);
    }

    public function testMariaDb105AlsoTranslatesOnConflict(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@example.com')
            ->onConflict('id')
            ->doUpdate(['email' => Expr::raw('VALUES(email)')])
            ->returning('id')
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE `email` = VALUES(email)', $sql);
        $this->assertStringContainsString('RETURNING', $sql);
    }

    #[DataProvider('excludedProvider')]
    public function testOneUpsertRendersOnEveryDialect(Dialect $dialect, string $expected): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@example.com')
            ->onConflict('id')
            ->doUpdate(['email' => Expr::excluded('email')])
            ->toSql($dialect)
        ;

        $this->assertSame($expected, $sql);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function excludedProvider(): iterable
    {
        yield 'default' => [new DefaultDialect(), "INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@example.com') ON CONFLICT (`id`) DO UPDATE SET `email` = EXCLUDED.`email`"];

        yield 'PostgreSQL' => [new PostgresDialect(), 'INSERT INTO "users" ("id", "email") VALUES (1, \'a@example.com\') ON CONFLICT ("id") DO UPDATE SET "email" = EXCLUDED."email"'];

        yield 'SQLite' => [new SqliteDialect(), "INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@example.com') ON CONFLICT (`id`) DO UPDATE SET `email` = EXCLUDED.`email`"];

        yield 'MariaDB' => [new MariaDbDialect(), "INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@example.com') ON DUPLICATE KEY UPDATE `email` = VALUES(`email`)"];
    }

    public function testTheExcludedColumnIsQuotedAsOneName(): void
    {
        $this->assertSame('EXCLUDED.`a.b```', Expr::excluded('a.b`')->toSql(new DefaultDialect()));
        $this->assertSame('VALUES(`a.b```)', Expr::excluded('a.b`')->toSql(new MariaDbDialect()));
    }

    public function testTheExcludedRowReachesTheConflictWhere(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'seen')
            ->values(1, 5)
            ->onConflict('id')
            ->doUpdate(['seen' => Expr::excluded('seen')])
            ->onConflictWhere(Expr::lt('users.seen', Expr::excluded('seen')))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'INSERT INTO "users" ("id", "seen") VALUES (1, 5) ON CONFLICT ("id") DO UPDATE SET "seen" = EXCLUDED."seen" '
            . 'WHERE ("users"."seen" < EXCLUDED."seen")',
            $sql
        );
    }

    public function testTheExcludedRowReachesOnDuplicateKeyUpdate(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a')
            ->onDuplicateKeyUpdate('email', Expr::excluded('email'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame("INSERT INTO `users` (`id`, `email`) VALUES (1, 'a') ON DUPLICATE KEY UPDATE `email` = VALUES(`email`)", $sql);
    }

    /** @param Closure(): Insert $insert */
    #[DataProvider('mariaDbDoNothingProvider')]
    public function testMariaDbSetsAColumnToItselfForDoNothing(Closure $insert, string $expected): void
    {
        $this->assertSame($expected, $insert()->toSql(new MariaDbDialect()));
    }

    /** @return iterable<string, array{Closure(): Insert, string}> */
    public static function mariaDbDoNothingProvider(): iterable
    {
        yield 'the conflict column' => [
            static fn (): Insert => Insert::create()->into('users')->columns('email', 'id')->values('a', 1)->onConflict('id')->doNothing(),
            "INSERT INTO `users` (`email`, `id`) VALUES ('a', 1) ON DUPLICATE KEY UPDATE `users`.`id` = `users`.`id`",
        ];

        yield 'the first inserted column, with no target' => [
            static fn (): Insert => Insert::create()->into('users')->columns('email', 'id')->values('a', 1)->onConflict()->doNothing(),
            "INSERT INTO `users` (`email`, `id`) VALUES ('a', 1) ON DUPLICATE KEY UPDATE `users`.`email` = `users`.`email`",
        ];

        yield 'a table in a simulated schema' => [
            static fn (): Insert => Insert::create()->into('app.users')->columns('id')->values(1)->onConflict('id')->doNothing(),
            'INSERT INTO `app_users` (`id`) VALUES (1) ON DUPLICATE KEY UPDATE `app_users`.`id` = `app_users`.`id`',
        ];

        yield 'rows from a SELECT' => [
            static fn (): Insert => Insert::create()->into('users')->columns('id', 'email')->select(Select::create()->select('id', 'email')->from('staging'))->onConflict('id')->doNothing(),
            'INSERT INTO `users` (`id`, `email`) SELECT `id`, `email` FROM `staging` ON DUPLICATE KEY UPDATE `users`.`id` = `users`.`id`',
        ];
    }

    public function testMariaDbNeedsAColumnToSetToItself(): void
    {
        $insert = Insert::create()->into('users')->values(1, 'a')->onConflict()->doNothing();

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB / MySQL have no DO NOTHING, and set a column to itself instead; name the conflict columns in onConflict() or the inserted ones in columns().');

        $insert->toSql(new MariaDbDialect());
    }

    public function testMariaDb105ReturnsFromADoNothing(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->onConflict('id')
            ->doNothing()
            ->returning('id')
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertSame('INSERT INTO `users` (`id`) VALUES (1) ON DUPLICATE KEY UPDATE `users`.`id` = `users`.`id` RETURNING `id`', $sql);
    }

    public function testAConstraintIsTheTargetOnPostgres(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a')
            ->onConflictConstraint('uq_email')
            ->doUpdate(['email' => Expr::excluded('email')])
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('INSERT INTO "users" ("id", "email") VALUES (1, \'a\') ON CONFLICT ON CONSTRAINT "uq_email" DO UPDATE SET "email" = EXCLUDED."email"', $sql);
    }

    public function testTheConstraintIsQuotedAsOneName(): void
    {
        $sql = (string) Insert::create()->into('users')->columns('id')->values(1)->onConflictConstraint('uq.email')->doNothing();

        $this->assertSame('INSERT INTO `users` (`id`) VALUES (1) ON CONFLICT ON CONSTRAINT `uq.email` DO NOTHING', $sql);
    }

    public function testOnConflictReplacesAConstraintTarget(): void
    {
        $insert = Insert::create()->into('users')->columns('id')->values(1)->onConflictConstraint('uq_email')->onConflict('id')->doNothing();

        $this->assertNull($insert->conflictConstraint);
        $this->assertSame('INSERT INTO "users" ("id") VALUES (1) ON CONFLICT ("id") DO NOTHING', $insert->toSql(new PostgresDialect()));
    }

    #[DataProvider('constraintRefusedProvider')]
    public function testOnlyPostgresNamesAConstraint(Dialect $dialect, string $message): void
    {
        $insert = Insert::create()->into('users')->columns('id')->values(1)->onConflictConstraint('uq_email')->doNothing();

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $insert->toSql($dialect);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function constraintRefusedProvider(): iterable
    {
        yield 'MariaDB' => [new MariaDbDialect(), 'MariaDB / MySQL do not support a constraint as the conflict target; ON DUPLICATE KEY UPDATE covers every unique key, so use onConflict().'];

        yield 'SQLite' => [new SqliteDialect(), 'SQLite does not support ON CONFLICT ON CONSTRAINT; name the columns in onConflict().'];
    }

    public function testMariaDbRejectsConflictWhere(): void
    {
        $insert = Insert::create()
            ->into('users')->columns('id', 'c')->values(1, 1)
            ->onConflict('id')->doUpdate(['c' => 2])
            ->onConflictWhere(Expr::raw('1=1'))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $insert->toSql(new MariaDbDialect());
    }

    public function testDoUpdateBeforeOnConflictRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()->doUpdate(['a' => 1]);
    }

    public function testDoNothingBeforeOnConflictRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()->doNothing();
    }

    public function testOnConflictWhereOutsideDoUpdateRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()->onConflict('id')->doNothing()->onConflictWhere(Expr::raw('1=1'));
    }

    public function testMixingOnConflictAndOnDuplicateKeyUpdateRejected(): void
    {
        $insert = Insert::create()
            ->into('users')->columns('id')->values(1)
            ->onConflict('id')->doNothing()
            ->onDuplicateKeyUpdate('id', 1)
        ;

        $this->expectException(InvalidArgumentException::class);
        (string) $insert;
    }
}
