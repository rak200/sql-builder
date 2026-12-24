<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * Covers Schema DDL across dialects and the MariaDB schema-as-table-prefix
 * simulation. The default and Postgres dialects render schemas literally;
 * MariaDB refuses to emit any schema-level DDL and instead flattens
 * `schema.table` references to `schema_table` at quoting time, or, with
 * `SchemaNames::Database`, writes them as tables of another database.
 *
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(MariaDb105Dialect::class)]
#[CoversClass(SchemaRenderer::class)]
#[CoversClass(TableRenderer::class)]
final class SchemaDialectTest extends TestCase
{
    // -------------------------------------------------------------------
    // Default dialect (backticks)
    // -------------------------------------------------------------------

    public function testCreateSchemaUnderDefault(): void
    {
        $this->assertSame('CREATE SCHEMA `reporting`', (string) Schema::create('reporting'));
    }

    // -------------------------------------------------------------------
    // PostgreSQL: schemas are first-class; identifiers use double quotes
    // -------------------------------------------------------------------

    public function testPostgresRendersCreateSchema(): void
    {
        $sql = Schema::create('reporting')->ifNotExists()->authorization('analytics')->toSql(new PostgresDialect());
        $this->assertSame('CREATE SCHEMA IF NOT EXISTS "reporting" AUTHORIZATION "analytics"', $sql);
    }

    public function testPostgresRendersDropSchemaCascade(): void
    {
        $sql = Schema::drop('legacy')->ifExists()->cascade()->toSql(new PostgresDialect());
        $this->assertSame('DROP SCHEMA IF EXISTS "legacy" CASCADE', $sql);
    }

    public function testPostgresRendersAlterRename(): void
    {
        $sql = Schema::alter('old')->renameTo('new')->toSql(new PostgresDialect());
        $this->assertSame('ALTER SCHEMA "old" RENAME TO "new"', $sql);
    }

    public function testPostgresPreservesQualifiedTableReference(): void
    {
        $sql = Select::create()
            ->select('id')
            ->from('reporting.events')
            ->toSql(new PostgresDialect())
        ;
        $this->assertSame('SELECT "id" FROM "reporting"."events"', $sql);
    }

    public function testPostgresPreservesQualifiedColumnReference(): void
    {
        $sql = Select::create()
            ->select(Expression::ref('reporting.events.id'))
            ->from('reporting.events')
            ->toSql(new PostgresDialect())
        ;
        $this->assertSame(
            'SELECT "reporting"."events"."id" FROM "reporting"."events"',
            $sql
        );
    }

    // -------------------------------------------------------------------
    // MariaDB: schema-level DDL is refused
    // -------------------------------------------------------------------

    public function testMariaDbRejectsCreateSchema(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        Schema::create('reporting')->toSql(new MariaDbDialect());
    }

    public function testMariaDbRejectsDropSchema(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        Schema::drop('legacy')->toSql(new MariaDbDialect());
    }

    public function testMariaDbRejectsAlterSchema(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        Schema::alter('old')->renameTo('new')->toSql(new MariaDbDialect());
    }

    // -------------------------------------------------------------------
    // MariaDB: schema.table is flattened to schema_table everywhere
    // -------------------------------------------------------------------

    public function testMariaDbFlattensFromClause(): void
    {
        $sql = Select::create()
            ->select('id')
            ->from('reporting.events')
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('SELECT `id` FROM `reporting_events`', $sql);
    }

    public function testMariaDbFlattensFromClauseWithAlias(): void
    {
        $sql = Select::create()
            ->select('e.id')
            ->from('reporting.events', 'e')
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('SELECT `e`.`id` FROM `reporting_events` AS `e`', $sql);
    }

    public function testMariaDbFlattensJoinTarget(): void
    {
        $on = Expression::binary('e.user_id', BinaryOperator::Eq, Expression::ref('u.id'));
        $sql = Select::create()
            ->from('reporting.events', 'e')
            ->join('auth.users', 'u', $on)
            ->toSql(new MariaDbDialect())
        ;
        $this->assertStringContainsString('FROM `reporting_events` AS `e`', $sql);
        $this->assertStringContainsString('INNER JOIN `auth_users` AS `u`', $sql);
    }

    public function testMariaDbFlattensThreePartColumnReference(): void
    {
        $sql = Select::create()
            ->select(Expression::ref('reporting.events.id'))
            ->from('reporting.events')
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame(
            'SELECT `reporting_events`.`id` FROM `reporting_events`',
            $sql
        );
    }

    public function testMariaDbLeavesPlainTableColumnRefAlone(): void
    {
        $sql = Select::create()
            ->select(Expression::ref('events.id'))
            ->from('events')
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('SELECT `events`.`id` FROM `events`', $sql);
    }

    public function testMariaDbFlattensCreateTableName(): void
    {
        $sql = Table::create('reporting.events')
            ->column(Column::create('id', DataType::Int)->nullable(false))
            ->toSql(new MariaDbDialect())
        ;
        $this->assertStringContainsString('CREATE TABLE `reporting_events`', $sql);
    }

    public function testMariaDbFlattensAlterTableAndRename(): void
    {
        $sql = Table::alter('reporting.events')->renameTo('reporting.activities')->toSql(new MariaDbDialect());
        $this->assertSame(
            'ALTER TABLE `reporting_events` RENAME TO `reporting_activities`',
            $sql
        );
    }

    /**
     * A new name without a schema keeps the table under the prefix of its own, as PostgreSQL keeps it
     * in its schema (#162), and the reverse finds it there. One with a schema flattens to that schema's
     * prefix. A table named by its flattened name is in no schema, so its new name is all it gets.
     *
     * @param array{string, string} $sql the rename, and its reverse
     */
    #[DataProvider('renameProvider')]
    public function testMariaDbKeepsARenamedTableInItsSchema(string $table, string $new, array $sql): void
    {
        $rename = Table::alter($table)->renameTo($new);

        $this->assertSame($sql, [$rename->toSql(new MariaDbDialect()), $rename->reverse()->toSql(new MariaDbDialect())]);
    }

    /** @return array<string, array{string, string, array{string, string}}> */
    public static function renameProvider(): array
    {
        return [
            'a new name without a schema' => ['rep.t', 'u', ['ALTER TABLE `rep_t` RENAME TO `rep_u`', 'ALTER TABLE `rep_u` RENAME TO `rep_t`']],
            'a new name in the same schema' => ['rep.t', 'rep.u', ['ALTER TABLE `rep_t` RENAME TO `rep_u`', 'ALTER TABLE `rep_u` RENAME TO `rep_t`']],
            'a new name in another schema' => ['rep.t', 'arch.u', ['ALTER TABLE `rep_t` RENAME TO `arch_u`', 'ALTER TABLE `arch_u` RENAME TO `rep_t`']],
            'a table in no schema' => ['t', 'u', ['ALTER TABLE `t` RENAME TO `u`', 'ALTER TABLE `u` RENAME TO `t`']],
            'a table by its flattened name' => ['rep_t', 'u', ['ALTER TABLE `rep_t` RENAME TO `u`', 'ALTER TABLE `u` RENAME TO `rep_t`']],
        ];
    }

    public function testMariaDbFlattensInsertTarget(): void
    {
        $sql = Insert::create()
            ->into('reporting.events')
            ->columns('id')
            ->values(1)
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('INSERT INTO `reporting_events` (`id`) VALUES (1)', $sql);
    }

    public function testMariaDbFlattensUpdateTarget(): void
    {
        $sql = Update::create()
            ->table('reporting.events')
            ->set('processed', true)
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('UPDATE `reporting_events` SET `processed` = TRUE', $sql);
    }

    public function testMariaDbFlattensDeleteTarget(): void
    {
        $sql = Delete::create()
            ->from('reporting.events')
            ->where(Expression::binary('id', BinaryOperator::Eq, 1))
            ->toSql(new MariaDbDialect())
        ;
        $this->assertSame('DELETE FROM `reporting_events` WHERE (`id` = 1)', $sql);
    }

    public function testMariaDbFlattensIndexTarget(): void
    {
        $sql = Index::create('idx_user')->table('auth.users')->columns(['user_id'])->toSql(new MariaDbDialect());
        $this->assertStringContainsString('ON `auth_users`', $sql);
    }

    public function testMariaDbFlattensForeignKeyReference(): void
    {
        $fk = ForeignKey::create('fk_user')
            ->columns(['user_id'])
            ->references('auth.users', ['id'])
            ->onDelete(ForeignKeyAction::CASCADE)
        ;
        $this->assertStringContainsString('REFERENCES `auth_users`', $fk->toSql(new MariaDbDialect()));
    }

    public function testMariaDbFlattensViewName(): void
    {
        $sql = View::create('reporting.active_users')
            ->query(Select::create()->select('id')->from('users'))
            ->toSql(new MariaDbDialect())
        ;
        $this->assertStringContainsString('VIEW `reporting_active_users`', $sql);
    }

    public function testMariaDbFlattensSequenceName(): void
    {
        $sql = Sequence::create('reporting.id_seq')->toSql(new MariaDbDialect());
        $this->assertSame('CREATE SEQUENCE `reporting_id_seq`', $sql);
    }

    // -------------------------------------------------------------------
    // MariaDB: with SchemaNames::Database, the schema is a database
    // -------------------------------------------------------------------

    public function testMariaDbTakesWhatASchemaIsBesideItsVersion(): void
    {
        $this->assertSame(SchemaNames::Prefix, new MariaDbDialect('11.8')->schemas);
        $this->assertSame(SchemaNames::Prefix, new MariaDb105Dialect('11.8')->schemas);

        foreach ([MariaDbDialect::class, MariaDb105Dialect::class] as $class) {
            $dialect = new $class('11.8', SchemaNames::Database);

            $this->assertSame([SchemaNames::Database, '11.8'], [$dialect->schemas, $dialect->version]);
        }
    }

    /**
     * The name is written as it is given, in every statement that names a table and in a column's
     * reference of three parts (#176). A table's new name without a schema gets that of the table, as
     * MariaDB would move it to the current database.
     *
     * @param Closure(Dialect): string $render
     */
    #[DataProvider('databaseProvider')]
    public function testMariaDbWritesASchemaAsADatabase(string $sql, Closure $render): void
    {
        $this->assertSame($sql, $render(new MariaDbDialect('11.8', SchemaNames::Database)));
    }

    /** @return iterable<string, array{string, Closure(Dialect): string}> */
    public static function databaseProvider(): iterable
    {
        $rename = static fn (string $new): Table => Table::alter('hist.t')->renameTo($new);
        $id = static fn (): Column => Column::create('id', DataType::Int);

        yield 'a query of two databases' => [
            'SELECT `hist`.`t`.`id`, `x`.`n` FROM `hist`.`t` INNER JOIN `app`.`p` AS `x` ON (`x`.`id` = `hist`.`t`.`p`)',
            static fn (Dialect $d): string => Select::create()->select('hist.t.id', 'x.n')->from('hist.t')->join('app.p', 'x', Expression::eqColumn('x.id', 'hist.t.p'))->toSql($d),
        ];

        yield 'a prepared query' => [
            'SELECT `hist`.`t`.`id` FROM `hist`.`t` WHERE (`hist`.`t`.`id` = ?)',
            static fn (Dialect $d): string => Select::create()->select(Expression::ref('hist.t.id'))->from('hist.t')->where(Expression::eq('hist.t.id', 1))->prepare($d)->sql,
        ];

        yield 'INSERT' => [
            'INSERT INTO `hist`.`t` (`id`) VALUES (1) ON DUPLICATE KEY UPDATE `hist`.`t`.`id` = `hist`.`t`.`id`',
            static fn (Dialect $d): string => Insert::create()->into('hist.t')->columns('id')->values(1)->onConflict('id')->doNothing()->toSql($d),
        ];

        yield 'UPDATE' => [
            'UPDATE `hist`.`t`, `app`.`p` SET `hist`.`t`.`n` = 1 WHERE (`hist`.`t`.`p` = `app`.`p`.`id`)',
            static fn (Dialect $d): string => Update::create()->table('hist.t')->set('n', 1)->from('app.p')->where(Expression::eqColumn('hist.t.p', 'app.p.id'))->toSql($d),
        ];

        yield 'DELETE' => [
            'DELETE `hist`.`t` FROM `hist`.`t`, `app`.`p` WHERE (`hist`.`t`.`p` = `app`.`p`.`id`)',
            static fn (Dialect $d): string => Delete::create()->from('hist.t')->using('app.p')->where(Expression::eqColumn('hist.t.p', 'app.p.id'))->toSql($d),
        ];

        yield 'CREATE TABLE' => [
            'CREATE TABLE `hist`.`t` (`id` INT NULL, CONSTRAINT `fk` FOREIGN KEY (`id`) REFERENCES `app`.`p` (`id`))',
            static fn (Dialect $d): string => Table::create('hist.t')->column($id())->constraint(ForeignKey::create('fk')->columns(['id'])->references('app.p', ['id']))->toSql($d),
        ];

        yield 'ALTER TABLE' => ['ALTER TABLE `hist`.`t` ADD COLUMN `id` INT NULL', static fn (Dialect $d): string => Table::alter('hist.t')->addColumn($id())->toSql($d)];

        yield 'a new name without a schema' => ['ALTER TABLE `hist`.`t` RENAME TO `hist`.`u`', static fn (Dialect $d): string => $rename('u')->toSql($d)];

        yield 'its reverse' => ['ALTER TABLE `hist`.`u` RENAME TO `hist`.`t`', static fn (Dialect $d): string => $rename('u')->reverse()->toSql($d)];

        yield 'a new name in another schema' => ['ALTER TABLE `hist`.`t` RENAME TO `arch`.`u`', static fn (Dialect $d): string => $rename('arch.u')->toSql($d)];

        yield 'the reverse of that' => ['ALTER TABLE `arch`.`u` RENAME TO `hist`.`t`', static fn (Dialect $d): string => $rename('arch.u')->reverse()->toSql($d)];

        yield 'TRUNCATE' => ['TRUNCATE TABLE `hist`.`t`', static fn (Dialect $d): string => Table::truncate('hist.t')->toSql($d)];

        yield 'DROP TABLE' => ['DROP TABLE `hist`.`t`', static fn (Dialect $d): string => Table::drop('hist.t')->toSql($d)];

        yield 'CREATE INDEX' => ['CREATE INDEX `ix` ON `hist`.`t` (`id`)', static fn (Dialect $d): string => Index::create('ix')->table('hist.t')->columns(['id'])->toSql($d)];

        yield 'DROP INDEX' => ['DROP INDEX `ix` ON `hist`.`t`', static fn (Dialect $d): string => Index::drop('ix')->table('hist.t')->toSql($d)];

        yield 'CREATE VIEW' => ['CREATE VIEW `hist`.`v` AS SELECT * FROM `hist`.`t`', static fn (Dialect $d): string => View::create('hist.v')->query(Select::create()->from('hist.t'))->toSql($d)];

        yield 'CREATE SEQUENCE' => ['CREATE SEQUENCE `hist`.`s`', static fn (Dialect $d): string => Sequence::create('hist.s')->toSql($d)];

        yield 'the next value of a sequence' => ['SELECT NEXT VALUE FOR `hist`.`s`', static fn (Dialect $d): string => Select::create()->select(Sequence::create('hist.s')->nextVal())->toSql($d)];

        yield 'names without a schema' => ['SELECT `t`.`id`, `n` FROM `t`', static fn (Dialect $d): string => Select::create()->select(Expression::ref('t.id'), 'n')->from('t')->toSql($d)];

        yield 'a dot in the name of each' => ['DROP TABLE `a.b`.`c.d`', static fn (Dialect $d): string => Table::drop('a\.b.c\.d')->toSql($d)];
    }

    // -------------------------------------------------------------------
    // MariaDB: schema-level DDL is refused whatever a schema is
    // -------------------------------------------------------------------

    #[DataProvider('schemaNamesProvider')]
    public function testMariaDbRefusesCreateSchemaAndSaysWhy(SchemaNames $schemas): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, and this dialect creates none. The schema in a table's name is a prefix of it, which takes no statement, or with SchemaNames::Database a database, which has to be there already.");

        Schema::create('app')->toSql(new MariaDbDialect(schemas: $schemas));
    }

    #[DataProvider('schemaNamesProvider')]
    public function testMariaDbRefusesDropSchemaAndSaysWhy(SchemaNames $schemas): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, which it drops with every table in it, and this dialect drops none. Drop the schema's tables instead.");

        Schema::drop('app')->toSql(new MariaDbDialect(schemas: $schemas));
    }

    #[DataProvider('schemaNamesProvider')]
    public function testMariaDbRefusesAlterSchemaAndSaysWhy(SchemaNames $schemas): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, and no statement renames one. Rename the schema's tables instead, each with a new name in the other schema.");

        Schema::alter('app')->renameTo('b')->toSql(new MariaDbDialect(schemas: $schemas));
    }

    /** @return iterable<string, array{SchemaNames}> */
    public static function schemaNamesProvider(): iterable
    {
        foreach (SchemaNames::cases() as $schemas) {
            yield $schemas->name => [$schemas];
        }
    }
}
