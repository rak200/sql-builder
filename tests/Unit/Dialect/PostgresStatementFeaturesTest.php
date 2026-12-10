<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * The statement clauses PostgreSQL has no form of, refused rather than rendered.
 *
 * Each refusal stands for a statement PostgreSQL 17 rejects, executed when the refusal was
 * written (#55, #58, #59).
 *
 * @internal
 */
#[CoversClass(InsertRenderer::class)]
#[CoversClass(UpdateRenderer::class)]
#[CoversClass(DeleteRenderer::class)]
#[CoversClass(ViewRenderer::class)]
#[CoversClass(PostgresDialect::class)]
final class PostgresStatementFeaturesTest extends TestCase
{
    private const string LIMITED_UPDATE = 'PostgreSQL does not support ORDER BY or LIMIT on UPDATE.';

    private const string LIMITED_DELETE = 'PostgreSQL does not support ORDER BY or LIMIT on DELETE.';

    /** @param Closure(): string $render */
    #[DataProvider('refusedProvider')]
    public function testAClausePostgresHasNoFormOfIsRefused(Closure $render, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $render();
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function refusedProvider(): array
    {
        $upsert = static fn (): Insert => Insert::create()->into('u')->columns('id', 'email')->values(1, 'b');
        $view = static fn (): View => View::create('v')->query(Select::create()->select('id')->from('t'));

        return [
            'DO UPDATE without a target' => [
                static fn (): string => $upsert()->onConflict([])->doUpdate(['email' => 'b'])->toSql(new PostgresDialect()),
                'PostgreSQL requires a conflict target for ON CONFLICT DO UPDATE; name the columns in onConflict().',
            ],
            'UPDATE with ORDER BY' => [
                static fn (): string => Update::create()->table('t')->set('a', 1)->orderBy('id', Direction::DESC)->toSql(new PostgresDialect()),
                self::LIMITED_UPDATE,
            ],
            'UPDATE with LIMIT' => [
                static fn (): string => Update::create()->table('t')->set('a', 1)->limit(1)->toSql(new PostgresDialect()),
                self::LIMITED_UPDATE,
            ],
            'UPDATE with LIMIT, on 15 and later' => [
                static fn (): string => Update::create()->table('t')->set('a', 1)->limit(1)->toSql(new Postgres15Dialect()),
                self::LIMITED_UPDATE,
            ],
            'DELETE with ORDER BY' => [
                static fn (): string => Delete::create()->from('t')->orderBy('id')->toSql(new PostgresDialect()),
                self::LIMITED_DELETE,
            ],
            'DELETE with LIMIT' => [
                static fn (): string => Delete::create()->from('t')->limit(1)->toSql(new PostgresDialect()),
                self::LIMITED_DELETE,
            ],
            'CREATE VIEW IF NOT EXISTS' => [
                static fn (): string => $view()->ifNotExists()->toSql(new PostgresDialect()),
                'PostgreSQL does not support CREATE VIEW IF NOT EXISTS; use orReplace().',
            ],
        ];
    }

    /** @param Closure(): string $render */
    #[DataProvider('renderedProvider')]
    public function testWhatPostgresAcceptsStillRenders(Closure $render, string $expected): void
    {
        $this->assertSame($expected, $render());
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function renderedProvider(): array
    {
        $upsert = static fn (): Insert => Insert::create()->into('u')->columns('id', 'email')->values(1, 'b');
        $view = static fn (): View => View::create('v')->query(Select::create()->select('id')->from('t'));

        return [
            'DO UPDATE with a target' => [
                static fn (): string => $upsert()->onConflict('id')->doUpdate(['email' => 'b'])->toSql(new PostgresDialect()),
                'INSERT INTO "u" ("id", "email") VALUES (1, \'b\') ON CONFLICT ("id") DO UPDATE SET "email" = \'b\'',
            ],
            'DO NOTHING without a target' => [
                static fn (): string => $upsert()->onConflict([])->doNothing()->toSql(new PostgresDialect()),
                'INSERT INTO "u" ("id", "email") VALUES (1, \'b\') ON CONFLICT DO NOTHING',
            ],
            'UPDATE narrowed by WHERE' => [
                static fn (): string => Update::create()->table('t')->set('a', 1)->where(Expression::eq('id', 1))->toSql(new PostgresDialect()),
                'UPDATE "t" SET "a" = 1 WHERE ("id" = 1)',
            ],
            'DELETE narrowed by WHERE' => [
                static fn (): string => Delete::create()->from('t')->where(Expression::eq('id', 1))->toSql(new PostgresDialect()),
                'DELETE FROM "t" WHERE ("id" = 1)',
            ],
            'CREATE OR REPLACE VIEW' => [
                static fn (): string => $view()->orReplace()->toSql(new PostgresDialect()),
                'CREATE OR REPLACE VIEW "v" AS SELECT "id" FROM "t"',
            ],
            'DROP VIEW IF EXISTS' => [
                static fn (): string => View::drop('v')->ifExists()->toSql(new PostgresDialect()),
                'DROP VIEW IF EXISTS "v"',
            ],
        ];
    }
}
