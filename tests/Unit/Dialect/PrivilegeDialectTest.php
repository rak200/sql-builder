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
use ReflectionClass;
use ReflectionMethod;

/**
 * GRANT and REVOKE on each dialect (#178), with the grant option and on sequences (#197). Each form was
 * run on MariaDB 10.4 to 13.1 and on PostgreSQL 14 to 19.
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

        yield 'a sequence' => [
            Grant::create(Privilege::Usage, Privilege::Select, Privilege::Update)->onSequence('app.s')->to('u'), $postgres, 'GRANT USAGE, SELECT, UPDATE ON SEQUENCE "app"."s" TO "u"',
        ];

        yield 'every privilege on a sequence' => [Revoke::create(Privilege::All)->onSequence('s')->from('u'), $postgres, 'REVOKE ALL PRIVILEGES ON SEQUENCE "s" FROM "u"'];

        yield 'every sequence of a schema' => [Grant::create(Privilege::Usage)->onAllSequences('app')->to('u'), $postgres, 'GRANT USAGE ON ALL SEQUENCES IN SCHEMA "app" TO "u"'];

        yield 'the sequences another user creates later' => [
            Grant::create(Privilege::Usage)->onFutureSequences('app', 'o.k')->to('u'), $postgres,
            'ALTER DEFAULT PRIVILEGES FOR ROLE "o.k" IN SCHEMA "app" GRANT USAGE ON SEQUENCES TO "u"',
        ];

        yield 'a sequence as a table, with the privileges its next value takes on MariaDB' => [
            Grant::create(Privilege::Select, Privilege::Insert)->on('app.s')->to('u'), $maria, 'GRANT SELECT, INSERT ON `app_s` TO `u`',
        ];

        foreach (['MariaDB' => [$maria, '`'], 'PostgreSQL' => [$postgres, '"']] as $engine => [$dialect, $q]) {
            yield "the grant option on {$engine}" => [
                $select()->on('t')->to('u')->to('v')->withGrantOption(), $dialect, "GRANT SELECT ON {$q}t{$q} TO {$q}u{$q}, {$q}v{$q} WITH GRANT OPTION",
            ];
        }

        yield 'the grant option on the tables created later' => [
            $select()->onFutureTables('app')->to('u')->withGrantOption(), $postgres, 'ALTER DEFAULT PRIVILEGES IN SCHEMA "app" GRANT SELECT ON TABLES TO "u" WITH GRANT OPTION',
        ];

        $revoke = static fn (Privilege ...$privileges): Revoke => Revoke::create(...$privileges)->on('t')->from('u');

        yield 'a privilege and its option, which goes with it' => [$revoke(Privilege::Select)->withGrantOption(), $postgres, 'REVOKE SELECT ON "t" FROM "u"'];

        yield 'a privilege and the option, which stays on MariaDB unless it is taken' => [$revoke(Privilege::Select)->withGrantOption(), $maria, 'REVOKE SELECT, GRANT OPTION ON `t` FROM `u`'];

        yield 'privileges on columns and the option on MariaDB' => [
            $revoke(Privilege::Select, Privilege::Update)->columns(['a', 'b'])->withGrantOption(), $maria, 'REVOKE SELECT (`a`, `b`), UPDATE (`a`, `b`), GRANT OPTION ON `t` FROM `u`',
        ];

        yield 'every privilege and the option' => [$revoke(Privilege::All)->withGrantOption(), $postgres, 'REVOKE ALL PRIVILEGES ON "t" FROM "u"'];

        yield 'the option of one privilege' => [$revoke(Privilege::Select)->columns(['a'])->grantOptionOnly(), $postgres, 'REVOKE GRANT OPTION FOR SELECT ("a") ON "t" FROM "u"'];

        yield 'the option of every privilege on PostgreSQL' => [$revoke(Privilege::All)->grantOptionOnly(), $postgres, 'REVOKE GRANT OPTION FOR ALL PRIVILEGES ON "t" FROM "u"'];

        yield 'the option of every privilege on MariaDB' => [$revoke(Privilege::All)->grantOptionOnly(), $maria, 'REVOKE GRANT OPTION ON `t` FROM `u`'];

        yield 'the option alone, where the privileges are named with it' => [$revoke(Privilege::All)->withGrantOption()->grantOptionOnly(), $maria, 'REVOKE GRANT OPTION ON `t` FROM `u`'];

        yield 'the option of every table of a database' => [
            Revoke::create(Privilege::All)->onAllTables('my_app')->from('u')->grantOptionOnly(), $database, 'REVOKE GRANT OPTION ON `my\_app`.* FROM `u`',
        ];

        yield 'a privilege and whoever it was passed on to' => [$revoke(Privilege::Select)->cascade(), $postgres, 'REVOKE SELECT ON "t" FROM "u" CASCADE'];

        yield 'the option on the tables created later, and whoever it was passed on to' => [
            Revoke::create(Privilege::Select)->onFutureTables('app')->from('u')->grantOptionOnly()->cascade(), $postgres,
            'ALTER DEFAULT PRIVILEGES IN SCHEMA "app" REVOKE GRANT OPTION FOR SELECT ON TABLES FROM "u" CASCADE',
        ];

        yield 'a schema, in no dialect in particular' => [Grant::create(Privilege::Usage)->onSchema('app')->to('u'), new DefaultDialect(), 'GRANT USAGE ON SCHEMA `app` TO `u`'];
    }

    /**
     * MariaDB takes every privilege and the option in a REVOKE each, the option first: it fails to find
     * one the user has not, once the privileges are gone. Every other REVOKE is one statement.
     */
    public function testMariaDbTakesEveryPrivilegeAndTheOptionInTwo(): void
    {
        $maria = new MariaDbDialect(schemas: SchemaNames::Database);
        $grant = Grant::create(Privilege::All)->onAllTables('app')->to('u', 'localhost')->withGrantOption();
        $reverse = $grant->reverse();

        $this->assertSame(['GRANT ALL PRIVILEGES ON `app`.* TO `u`@`localhost` WITH GRANT OPTION'], $grant->toStatements($maria));
        $this->assertSame(['REVOKE GRANT OPTION ON `app`.* FROM `u`@`localhost`', 'REVOKE ALL PRIVILEGES ON `app`.* FROM `u`@`localhost`'], $reverse->toStatements($maria));
        $this->assertSame([true, false], [$reverse->grantOption, $reverse->grantOptionOnly]);

        $revoke = static fn (Privilege $privilege): Revoke => Revoke::create($privilege)->on('t')->from('u');
        $this->assertSame(['REVOKE ALL PRIVILEGES ON `t` FROM `u`'], $revoke(Privilege::All)->toStatements($maria));
        $this->assertSame(['REVOKE SELECT, GRANT OPTION ON `t` FROM `u`'], $revoke(Privilege::Select)->withGrantOption()->toStatements($maria));
        $this->assertSame(['REVOKE GRANT OPTION ON `t` FROM `u`'], $revoke(Privilege::All)->withGrantOption()->grantOptionOnly()->toStatements($maria));

        foreach ([new DefaultDialect(), new PostgresDialect()] as $dialect) {
            $this->assertSame([$revoke(Privilege::All)->toSql($dialect)], $revoke(Privilege::All)->withGrantOption()->toStatements($dialect));
        }
    }

    /** A dialect that extends none of this library's gives a REVOKE as the one statement it renders. */
    public function testADialectGivesARevokeAsOneStatementUnlessItSaysOtherwise(): void
    {
        $abstract = array_filter(new ReflectionClass(Dialect::class)->getMethods(), static fn (ReflectionMethod $method): bool => $method->isAbstract());
        $dialect = self::getStubBuilder(Dialect::class)
            ->onlyMethods(array_values(array_map(static fn (ReflectionMethod $method): string => $method->name, $abstract)))
            ->getStub()
        ;
        $dialect->method('renderRevoke')->willReturn('REVOKE x');

        $this->assertSame(['REVOKE x'], Revoke::create(Privilege::Select)->on('t')->from('u')->toStatements($dialect));
    }

    /** What MariaDB takes only as two statements is refused as one, and what it has no form of, as either. */
    public function testWhatMariaDbHasNoFormOfIsRefusedInItsStatementsToo(): void
    {
        $refused = static function (Closure $render): string {
            try {
                $render();
            } catch (UnsupportedFeatureException $refusal) {
                return $refusal->getMessage();
            }

            return 'rendered';
        };
        $maria = new MariaDbDialect();
        $revoke = Revoke::create(Privilege::All)->on('t')->from('u')->withGrantOption();
        $cascade = 'MariaDB has no CASCADE on REVOKE, and whoever was passed a privilege keeps it; revoke it from each of them.';

        $this->assertSame('MariaDB takes ALL PRIVILEGES and the grant option in a REVOKE each; toStatements() gives the two.', $refused(static fn (): string => $revoke->toSql($maria)));
        $this->assertSame('rendered', $refused(static fn (): array => $revoke->toStatements($maria)));

        $revoke->cascade();
        $this->assertSame([$cascade, $cascade], [$refused(static fn (): string => $revoke->toSql($maria)), $refused(static fn (): array => $revoke->toStatements($maria))]);

        $columns = Revoke::create(Privilege::All)->on('t')->columns(['a'])->from('u')->withGrantOption();
        $this->assertSame('MariaDB takes no ALL PRIVILEGES on columns; name each privilege.', $refused(static fn (): array => $columns->toStatements($maria)));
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

        foreach ([Privilege::Usage, Privilege::Insert] as $privilege) {
            yield "{$privilege->value} on a sequence on MariaDB" => [
                Grant::create($privilege)->onSequence('s')->to('u'), $maria,
                'MariaDB grants on a sequence as on a table; name it with on(), where Privilege::Select and Privilege::Insert let a user take its next value.',
            ];
        }

        $sequences = "MariaDB has no privileges on a schema's sequences alone; those on every table of a database, from onAllTables(), cover its sequences too.";

        yield 'every sequence on MariaDB' => [Grant::create(Privilege::Usage)->onAllSequences('app')->to('u'), $maria, $sequences];

        yield 'future sequences on MariaDB' => [Grant::create(Privilege::Usage)->onFutureSequences('app')->to('u'), $maria, $sequences];

        $one = 'MariaDB has one grant option for all that a user holds on a table; grantOptionOnly() takes it with Privilege::All, and no columns().';

        yield 'the option of one privilege on MariaDB' => [Revoke::create(Privilege::Select)->on('t')->from('u')->grantOptionOnly(), $maria, $one];

        yield 'the option on columns on MariaDB' => [Revoke::create(Privilege::All)->on('t')->columns(['a'])->from('u')->grantOptionOnly(), $maria, $one];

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
            static fn (): Grant => $select()->to('u'), 'Privileges are on something; name it with on(), onAllTables(), onFutureTables(), onSequence(), onAllSequences(), onFutureSequences() or onSchema().',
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

    /** @param Closure(): Grant $build */
    #[DataProvider('invalidOnSequences')]
    public function testWhatNoSequenceHasIsRefused(Closure $build, string $message): void
    {
        foreach ([new DefaultDialect(), new PostgresDialect()] as $dialect) {
            try {
                $build()->toSql($dialect);
                $this->fail($dialect::class);
            } catch (InvalidArgumentException $refusal) {
                $this->assertSame($message, $refusal->getMessage(), $dialect::class);
            }
        }
    }

    /** @return iterable<string, array{Closure(): Grant, string}> */
    public static function invalidOnSequences(): iterable
    {
        $targets = [
            'one' => static fn (Grant $grant): Grant => $grant->onSequence('s'),
            'every one' => static fn (Grant $grant): Grant => $grant->onAllSequences('app'),
            'future ones' => static fn (Grant $grant): Grant => $grant->onFutureSequences('app'),
        ];

        foreach ($targets as $name => $on) {
            foreach ([Privilege::Insert, Privilege::Delete, Privilege::References, Privilege::Create, Privilege::Alter] as $privilege) {
                yield "{$privilege->value} on {$name}" => [static fn (): Grant => $on(Grant::create(Privilege::Select, $privilege))->to('u'), "{$privilege->value} is not a privilege on a sequence."];
            }

            yield "columns of {$name}" => [
                static fn (): Grant => $on(Grant::create(Privilege::Select))->columns(['a'])->to('u'), 'Privileges on columns are on those of one table; name it with on().',
            ];
        }
    }

    /** Whether MariaDB renders a grant on every table is for the dialect to say, by what a schema is to it. */
    public function testMariaDbGrantsOnEveryTableWhereASchemaIsADatabase(): void
    {
        $this->assertTrue(new MariaDbDialect(schemas: SchemaNames::Database)->supports(Feature::AllTablesPrivileges));
        $this->assertFalse(new MariaDbDialect()->supports(Feature::AllTablesPrivileges));
    }
}
