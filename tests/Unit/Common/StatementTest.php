<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use Closure;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The types of a whole statement (#155): {@see Statement}, which renders for the dialect it is given,
 * and {@see PreparableStatement}, which prepares for it too.
 *
 * @internal
 */
#[CoversTrait(SingleStatement::class)]
final class StatementTest extends TestCase
{
    /**
     * Among everything a dialect renders, each type is on its builders and on nothing else: a
     * fragment, such as a column definition or an expression, has none of them.
     *
     * @param class-string       $type
     * @param list<class-string> $builders
     */
    #[DataProvider('types')]
    public function testATypeIsOnItsBuildersAndOnNoFragment(string $type, array $builders): void
    {
        $components = [];
        foreach (new ReflectionClass(Dialect::class)->getMethods() as $method) {
            $component = str_starts_with($method->name, 'render') ? $method->getParameters()[0]->getType() : null;
            if ($component instanceof ReflectionNamedType) {
                $components[$component->getName()] = is_a($component->getName(), $type, true);
            }
        }

        $this->assertArrayHasKey(Column::class, $components);
        $this->assertEqualsCanonicalizing($builders, array_keys($components, true, true));
    }

    /** @return iterable<string, array{class-string, list<class-string>}> */
    public static function types(): iterable
    {
        $dml = [Select::class, Set::class, Insert::class, Update::class, Delete::class, Merge::class];
        $ddl = [Table::class, Index::class, View::class, Sequence::class, EnumType::class, Schema::class, Grant::class, Revoke::class];

        yield 'a statement' => [Statement::class, [...$dml, ...$ddl]];

        yield 'one that prepares' => [PreparableStatement::class, $dml];

        yield 'one that reverses' => [Reversible::class, $ddl];
    }

    /**
     * A builder that is one statement on every dialect gives a list of it, and refuses in
     * `toStatements()` what it refuses in `toSql()`.
     */
    #[DataProvider('singles')]
    public function testABuilderOfOneStatementGivesAListOfIt(Statement $statement, string $postgres): void
    {
        $this->assertSame([$postgres], $statement->toStatements(new PostgresDialect('18')));

        foreach ([new DefaultDialect(), new MariaDbDialect('13.1'), new SqliteDialect()] as $dialect) {
            $this->assertSame(
                self::told(static fn (): array => [$statement->toSql($dialect)]),
                self::told(static fn (): array => $statement->toStatements($dialect)),
                $dialect::class
            );
        }
    }

    /**
     * Each builder but the one that splits, and its statement on PostgreSQL.
     *
     * @return iterable<string, array{Statement, string}>
     */
    public static function singles(): iterable
    {
        $select = Select::create()->select('id')->from('users');

        yield 'Select' => [$select, 'SELECT "id" FROM "users"'];

        yield 'Set' => [Set::create($select)->union($select), '(SELECT "id" FROM "users") UNION (SELECT "id" FROM "users")'];

        yield 'Insert' => [Insert::create()->into('users')->columns('id')->values(1), 'INSERT INTO "users" ("id") VALUES (1)'];

        yield 'Update' => [Update::create()->table('users')->set('id', 1), 'UPDATE "users" SET "id" = 1'];

        yield 'Delete' => [Delete::create()->from('users'), 'DELETE FROM "users"'];

        yield 'Merge' => [
            Merge::create()->into('users', 'u')->using('news', 'n')->on(Expression::eqColumn('u.id', 'n.id'))->whenMatchedDelete(),
            'MERGE INTO "users" AS "u" USING "news" AS "n" ON ("u"."id" = "n"."id") WHEN MATCHED THEN DELETE',
        ];

        yield 'Index' => [Index::create('ix')->table('users')->columns(['id']), 'CREATE INDEX "ix" ON "users" ("id")'];

        yield 'View' => [View::create('v')->query($select), 'CREATE VIEW "v" AS SELECT "id" FROM "users"'];

        yield 'Sequence' => [Sequence::create('s'), 'CREATE SEQUENCE "s"'];

        yield 'EnumType' => [EnumType::create('e')->values(['a']), 'CREATE TYPE "e" AS ENUM (\'a\')'];

        yield 'Schema' => [Schema::create('rep'), 'CREATE SCHEMA "rep"'];

        yield 'Grant' => [Grant::create(Privilege::Select)->on('t')->to('u'), 'GRANT SELECT ON "t" TO "u"'];

        yield 'Revoke' => [Revoke::create(Privilege::Select)->on('t')->from('u'), 'REVOKE SELECT ON "t" FROM "u"'];
    }

    /**
     * The issue's case: code that holds statements it did not build renders each for the dialect it is
     * given, a table an engine takes in several among them, and the reverse of each as well.
     */
    public function testCodeThatReceivesStatementsRendersThemForAnyDialect(): void
    {
        $render = static fn (Dialect $dialect, Statement ...$statements): array => array_merge(...array_map(
            static fn (Statement $statement): array => $statement->toStatements($dialect),
            array_values($statements)
        ));
        $table = Table::create('users')->column(Column::create('id', DataType::Int)->comment('Key'))->index(Index::create('ix')->columns(['id']));
        $view = View::create('v')->query(Select::create()->from('users'));
        $insert = Insert::create()->into('users')->columns('id')->values(1);

        $this->assertSame([
            'CREATE TABLE "users" ("id" INT NULL)',
            'COMMENT ON COLUMN "users"."id" IS \'Key\'',
            'CREATE INDEX "ix" ON "users" ("id")',
            'INSERT INTO "users" ("id") VALUES (1)',
            'CREATE VIEW "v" AS SELECT * FROM "users"',
        ], $render(new PostgresDialect(), $table, $insert, $view));
        $this->assertSame([
            'CREATE TABLE `users` (`id` INT NULL COMMENT \'Key\', INDEX `ix` (`id`))',
            'INSERT INTO `users` (`id`) VALUES (1)',
            'CREATE VIEW `v` AS SELECT * FROM `users`',
        ], $render(new MariaDbDialect(), $table, $insert, $view));
        $this->assertSame(['DROP VIEW "v"', 'DROP TABLE "users"'], $render(new PostgresDialect(), $view->reverse(), $table->reverse()));
    }

    /** A builder of a consumer's own, or one of this library's it extends, takes the list from the trait. */
    public function testTheTraitGivesWhatToSqlDoes(): void
    {
        $raw = new class implements Statement {
            use SingleStatement;

            public function toSql(Dialect $dialect): string
            {
                return "ANALYZE {$dialect->quoteIdentifier('users')}";
            }

            public function __toString(): string
            {
                return $this->toSql(Dialect::default());
            }
        };
        $index = new class('ix') extends Index {
            public function toSql(Dialect $dialect): string
            {
                return parent::toSql($dialect) . ' TABLESPACE "fast"';
            }
        };

        $this->assertSame(['ANALYZE "users"'], $raw->toStatements(new PostgresDialect()));
        $this->assertSame(['CREATE INDEX "ix" ON "users" ("id") TABLESPACE "fast"'], $index->table('users')->columns(['id'])->toStatements(new PostgresDialect()));
    }

    /**
     * What a rendering gives, or what refuses it.
     *
     * @param Closure(): list<string> $render
     *
     * @return list<string>|string
     */
    private static function told(Closure $render): array|string
    {
        try {
            return $render();
        } catch (UnsupportedFeatureException $refused) {
            return $refused->getMessage();
        }
    }
}
