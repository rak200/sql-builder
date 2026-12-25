<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\PrivilegeRenderer as MariaDbPrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\PrivilegeRenderer as PostgresPrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\PrivilegeRenderer as SqlitePrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * GRANT and REVOKE on each dialect (#178).
 *
 * @internal
 */
#[CoversClass(PrivilegeRenderer::class)]
#[CoversClass(MariaDbPrivilegeRenderer::class)]
#[CoversClass(PostgresPrivilegeRenderer::class)]
#[CoversClass(SqlitePrivilegeRenderer::class)]
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class PrivilegeDialectTest extends TestCase
{
    #[DataProvider('rendered')]
    public function testWhatAnEngineTakesRenders(PrivilegeStatement $statement, Dialect $dialect, string $sql): void
    {
        $this->assertSame($sql, $statement->toSql($dialect));
        $this->assertSame($sql, $dialect->renderExpression($statement));
    }

    /** @return iterable<string, array{PrivilegeStatement, Dialect, string}> */
    public static function rendered(): iterable
    {
        $maria = new MariaDbDialect();
        $database = new MariaDbDialect(schemas: SchemaNames::Database);
        $postgres = new PostgresDialect();
        $select = static fn (): Grant => Grant::create(Privilege::Select);

        yield 'a table under its schema as a prefix' => [$select()->on('app.t')->to('u'), $maria, 'GRANT SELECT ON `app_t` TO `u`'];

        yield 'a table of a database, whose name is no pattern' => [$select()->on('my_app.t')->to('u'), $database, 'GRANT SELECT ON `my_app`.`t` TO `u`'];

        yield 'a user whose name has a dot, and one with a host' => [
            $select()->on('t')->to('ana.silva')->to('u', '10.0.%'), $maria, 'GRANT SELECT ON `t` TO `ana.silva`, `u`@`10.0.%`',
        ];

        yield 'every table of a database' => [$select()->onAllTables('app')->to('u'), $database, 'GRANT SELECT ON `app`.* TO `u`'];

        yield 'every table of a database whose name reads as a pattern' => [
            Revoke::create(Privilege::Select)->onAllTables('my_a%p\p')->from('u'), $database, 'REVOKE SELECT ON `my\_a\%p\\\p`.* FROM `u`',
        ];

        yield 'every table of a database whose name has a dot' => [$select()->onAllTables('my\.app')->to('u'), $database, 'GRANT SELECT ON `my.app`.* TO `u`'];

        yield "MariaDB's own privileges" => [
            Grant::create(Privilege::Create, Privilege::Alter, Privilege::Drop, Privilege::Index, Privilege::CreateView, Privilege::ShowView)->on('t')->to('u'), $maria,
            'GRANT CREATE, ALTER, DROP, INDEX, CREATE VIEW, SHOW VIEW ON `t` TO `u`',
        ];

        yield 'privileges on columns' => [
            Grant::create(Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::References)->on('t')->columns(['a', 'b'])->to('u'), $maria,
            'GRANT SELECT (`a`, `b`), INSERT (`a`, `b`), UPDATE (`a`, `b`), REFERENCES (`a`, `b`) ON `t` TO `u`',
        ];

        yield 'every privilege on columns' => [Grant::create(Privilege::All)->on('t')->columns(['a'])->to('u'), $postgres, 'GRANT ALL PRIVILEGES ("a") ON "t" TO "u"'];

        yield 'every table of a schema' => [
            Grant::create(Privilege::Delete, Privilege::Trigger, Privilege::Truncate)->onAllTables('app')->to('ana.silva'), $postgres,
            'GRANT DELETE, TRIGGER, TRUNCATE ON ALL TABLES IN SCHEMA "app" TO "ana.silva"',
        ];

        yield 'the tables created later' => [
            $select()->onFutureTables('app')->to('u'), $postgres, 'ALTER DEFAULT PRIVILEGES IN SCHEMA "app" GRANT SELECT ON TABLES TO "u"',
        ];

        yield 'the tables another user creates later' => [
            $select()->onFutureTables('app', 'o.k')->to('u'), $postgres, 'ALTER DEFAULT PRIVILEGES FOR ROLE "o.k" IN SCHEMA "app" GRANT SELECT ON TABLES TO "u"',
        ];

        yield 'a schema' => [Grant::create(Privilege::Usage, Privilege::Create)->onSchema('app')->to('u'), $postgres, 'GRANT USAGE, CREATE ON SCHEMA "app" TO "u"'];

        yield 'every privilege on a schema' => [Grant::create(Privilege::All)->onSchema('app')->to('u'), $postgres, 'GRANT ALL PRIVILEGES ON SCHEMA "app" TO "u"'];

        yield 'a schema, in no dialect in particular' => [Grant::create(Privilege::Usage)->onSchema('app')->to('u'), new DefaultDialect(), 'GRANT USAGE ON SCHEMA `app` TO `u`'];
    }

    #[DataProvider('unsupported')]
    public function testWhatAnEngineHasNoFormOfIsRefused(PrivilegeStatement $statement, Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $statement->toSql($dialect);
    }

    /** @return iterable<string, array{PrivilegeStatement, Dialect, string}> */
    public static function unsupported(): iterable
    {
        $maria = new MariaDbDialect(schemas: SchemaNames::Database);
        $select = static fn (): Grant => Grant::create(Privilege::Select);

        yield 'every table of a schema that is a prefix' => [
            $select()->onAllTables('app')->to('u'), new MariaDbDialect(),
            "The schema app is a prefix of its tables' names here, and MariaDB takes no pattern for a table; name each table with on(), or make a schema a database with SchemaNames::Database.",
        ];

        yield 'future tables on MariaDB' => [
            $select()->onFutureTables('app')->to('u'), $maria,
            'MariaDB has no ALTER DEFAULT PRIVILEGES; privileges on every table of a database, from onAllTables(), cover the tables created in it later.',
        ];

        yield 'a schema on MariaDB' => [Grant::create(Privilege::Usage)->onSchema('app')->to('u'), $maria, 'MariaDB has no privileges on a schema itself; those on its tables need no other.'];

        yield 'TRUNCATE on MariaDB' => [
            Grant::create(Privilege::Select, Privilege::Truncate)->on('t')->to('u'), $maria,
            'MariaDB has no TRUNCATE privilege; Privilege::Drop lets a user empty a table, and drop it.',
        ];

        yield 'every privilege on columns on MariaDB' => [
            Grant::create(Privilege::All)->on('t')->columns(['a'])->to('u'), $maria, 'MariaDB takes no ALL PRIVILEGES on columns; name each privilege.',
        ];

        foreach ([Privilege::Create, Privilege::Alter, Privilege::Drop, Privilege::Index, Privilege::CreateView, Privilege::ShowView] as $privilege) {
            yield "{$privilege->value} on PostgreSQL" => [
                Grant::create(Privilege::Select, $privilege)->on('t')->to('u'), new PostgresDialect(),
                "PostgreSQL has no {$privilege->value} privilege on a table: only its owner changes its definition.",
            ];
        }

        yield 'a host on PostgreSQL' => [
            Revoke::create(Privilege::Select)->on('t')->from('a')->from('u', 'localhost'), new PostgresDialect(),
            "PostgreSQL has no host in a user's name; give u without one, and say in pg_hba.conf where it connects from.",
        ];

        yield 'SQLite' => [$select()->on('t')->to('u'), new SqliteDialect(), "SQLite has no users, so no privileges; its file's permissions say who opens a database."];
    }

    /** @param Closure(): PrivilegeStatement $build */
    #[DataProvider('invalid')]
    public function testWhatNoEngineTakesIsRefused(Closure $build, string $message): void
    {
        foreach ([new DefaultDialect(), new MariaDbDialect(), new PostgresDialect()] as $dialect) {
            try {
                $build()->toSql($dialect);
                $this->fail($dialect::class);
            } catch (InvalidArgumentException $refusal) {
                $this->assertSame($message, $refusal->getMessage(), $dialect::class);
            }
        }
    }

    /** @return iterable<string, array{Closure(): PrivilegeStatement, string}> */
    public static function invalid(): iterable
    {
        $select = static fn (): Grant => Grant::create(Privilege::Select);

        yield 'no users' => [static fn (): Grant => $select()->on('t'), 'A GRANT needs its users, from to(), and a REVOKE from from().'];

        yield 'nothing the privileges are on' => [
            static fn (): Grant => $select()->to('u'), 'Privileges are on something; name it with on(), onAllTables(), onFutureTables() or onSchema().',
        ];

        yield 'columns of every table' => [
            static fn (): Grant => $select()->onAllTables('app')->columns(['a'])->to('u'), 'Privileges on columns are on those of one table; name it with on().',
        ];

        foreach ([Privilege::Delete, Privilege::Trigger, Privilege::Truncate, Privilege::Create, Privilege::Drop] as $privilege) {
            yield "{$privilege->value} on columns" => [
                static fn (): Grant => Grant::create($privilege)->on('t')->columns(['a'])->to('u'), "{$privilege->value} is not a privilege on columns.",
            ];
        }

        foreach ([Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::References, Privilege::Delete] as $privilege) {
            yield "{$privilege->value} on a schema" => [
                static fn (): Grant => Grant::create($privilege)->onSchema('app')->to('u'), "{$privilege->value} is not a privilege on a schema.",
            ];
        }

        yield 'USAGE on a table' => [static fn (): Grant => Grant::create(Privilege::Usage)->on('t')->to('u'), 'USAGE is not a privilege on a table.'];
    }

    /** Whether MariaDB renders a grant on every table is for the dialect to say, by what a schema is to it. */
    public function testMariaDbGrantsOnEveryTableWhereASchemaIsADatabase(): void
    {
        $this->assertTrue(new MariaDbDialect(schemas: SchemaNames::Database)->supports(Feature::AllTablesPrivileges));
        $this->assertFalse(new MariaDbDialect()->supports(Feature::AllTablesPrivileges));
    }
}
