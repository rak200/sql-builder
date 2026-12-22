<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Subquery;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SubqueryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\TableReferenceRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\InsertRenderer as SqliteInsertRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SetRenderer as SqliteSetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * A set operation taken wherever a SELECT is: as a table, a subquery, the rows of an INSERT, the
 * body of a view, and an operand of another set operation (#87).
 *
 * @internal
 */
#[CoversClass(Set::class)]
#[CoversClass(Select::class)]
#[CoversClass(Insert::class)]
#[CoversClass(Merge::class)]
#[CoversClass(View::class)]
#[CoversClass(Join::class)]
#[CoversClass(TableReference::class)]
#[CoversClass(Subquery::class)]
#[CoversClass(Expr::class)]
#[CoversClass(SetRenderer::class)]
#[CoversClass(SqliteSetRenderer::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(SqliteInsertRenderer::class)]
#[CoversClass(ViewRenderer::class)]
#[CoversClass(TableReferenceRenderer::class)]
#[CoversClass(SubqueryExpressionRenderer::class)]
final class SetAsRelationTest extends TestCase
{
    /**
     * Each place a set operation goes renders it on every dialect: in parentheses, which keep it
     * one relation, and bare on SQLite, which rejects a parenthesized operand.
     *
     * @param callable(Set): (Insert|Select|Set|View)                                   $build
     * @param array{default: string, mariadb: string, postgres: string, sqlite: string} $sql
     */
    #[DataProvider('places')]
    public function testASetOperationGoesWhereverASelectDoes(callable $build, array $sql): void
    {
        $dialects = ['default' => new DefaultDialect(), 'mariadb' => new MariaDbDialect(), 'postgres' => new PostgresDialect(), 'sqlite' => new SqliteDialect()];

        foreach ($dialects as $name => $dialect) {
            $this->assertSame($sql[$name], $build(self::ab())->toSql($dialect), $name);
        }
    }

    /**
     * Each place, given `a UNION b`, and what each dialect renders.
     *
     * @return iterable<string, array{callable(Set): (Insert|Select|Set|View), array{default: string, mariadb: string, postgres: string, sqlite: string}}>
     */
    public static function places(): iterable
    {
        yield 'from()' => [
            static fn (Set $ab): Select => Select::create()->select('id')->from($ab, 'u'),
            self::quoted('SELECT `id` FROM ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) AS `u`', 'SELECT `id` FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`) AS `u`'),
        ];

        yield 'a join' => [
            static fn (Set $ab): Select => Select::create()->select('c.id')->from('c')->join($ab, 'u', Expr::eq('u.id', Expr::ref('c.id'))),
            self::quoted('SELECT `c`.`id` FROM `c` INNER JOIN ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) AS `u` ON (`u`.`id` = `c`.`id`)', 'SELECT `c`.`id` FROM `c` INNER JOIN (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`) AS `u` ON (`u`.`id` = `c`.`id`)'),
        ];

        yield 'the value side of in()' => [
            static fn (Set $ab): Select => Select::create()->select('id')->from('c')->where(Expr::in('id', $ab)),
            self::quoted('SELECT `id` FROM `c` WHERE (`id` IN ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)))', 'SELECT `id` FROM `c` WHERE (`id` IN (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`))'),
        ];

        yield 'exists()' => [
            static fn (Set $ab): Select => Select::create()->select('id')->from('c')->where(Expr::exists($ab)),
            self::quoted('SELECT `id` FROM `c` WHERE EXISTS ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`))', 'SELECT `id` FROM `c` WHERE EXISTS (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`)'),
        ];

        yield 'subquery(), projected' => [
            static fn (Set $ab): Select => Select::create()->select(Expr::subquery($ab->limit(1), 'first')),
            self::quoted('SELECT ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) LIMIT 1) AS `first`', 'SELECT (SELECT `id` FROM `a` UNION SELECT `id` FROM `b` LIMIT 1) AS `first`'),
        ];

        yield 'the rows of an INSERT' => [
            static fn (Set $ab): Insert => Insert::create()->into('t')->columns('id')->select($ab),
            self::quoted('INSERT INTO `t` (`id`) (SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)', 'INSERT INTO `t` (`id`) SELECT `id` FROM `a` UNION SELECT `id` FROM `b`'),
        ];

        yield 'the body of a view' => [
            static fn (Set $ab): View => View::create('v')->query($ab),
            self::quoted('CREATE VIEW `v` AS (SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)', 'CREATE VIEW `v` AS SELECT `id` FROM `a` UNION SELECT `id` FROM `b`'),
        ];

        yield 'an operand after the first' => [
            static fn (Set $ab): Set => Set::create(Select::create()->select('id')->from('c'))->except($ab),
            self::quoted('(SELECT `id` FROM `c`) EXCEPT ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`))', 'SELECT `id` FROM `c` EXCEPT SELECT * FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`)'),
        ];

        yield 'the first operand' => [
            static fn (Set $ab): Set => Set::create($ab)->intersect(Select::create()->select('id')->from('c')),
            self::quoted('((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`)', 'SELECT * FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`) INTERSECT SELECT `id` FROM `c`'),
        ];

        yield 'an operand of union()' => [
            static fn (Set $ab): Set => Set::create(Select::create()->select('id')->from('c'))->union($ab, all: true),
            self::quoted('(SELECT `id` FROM `c`) UNION ALL ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`))', 'SELECT `id` FROM `c` UNION ALL SELECT * FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`)'),
        ];
    }

    /**
     * An INSERT whose rows come from a set operation keeps its upsert: SQLite reads the set from a
     * derived table, whose `WHERE TRUE` keeps its ON CONFLICT from being read as a join condition.
     */
    public function testAnUpsertFromASetOperationRendersOnEveryDialect(): void
    {
        $insert = Insert::create()->into('t')->columns('id')->select(self::ab())->onConflict('id')->doNothing();

        $this->assertSame('INSERT INTO "t" ("id") (SELECT "id" FROM "a") UNION (SELECT "id" FROM "b") ON CONFLICT ("id") DO NOTHING', $insert->toSql(new PostgresDialect()));
        $this->assertSame('INSERT INTO `t` (`id`) SELECT * FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`) WHERE TRUE ON CONFLICT (`id`) DO NOTHING', $insert->toSql(new SqliteDialect()));
    }

    /** A SELECT with a WHERE of its own needs none from SQLite, and gets none. */
    public function testASelectWithAWhereOfItsOwnKeepsIt(): void
    {
        $insert = Insert::create()->into('t')->columns('id')->select(Select::create()->select('id')->from('a')->where(Expr::gt('id', 1)))->onConflict('id')->doNothing();

        $this->assertSame('INSERT INTO `t` (`id`) SELECT `id` FROM `a` WHERE (`id` > 1) ON CONFLICT (`id`) DO NOTHING', $insert->toSql(new SqliteDialect()));
    }

    /** MERGE reads its source from a set operation as from any subquery. */
    public function testAMergeReadsItsSourceFromASetOperation(): void
    {
        $merge = Merge::create()->into('t')->using(self::ab(), 's')->on(Expr::eq('t.id', Expr::ref('s.id')))->whenMatchedDelete();

        $this->assertSame('MERGE INTO "t" USING ((SELECT "id" FROM "a") UNION (SELECT "id" FROM "b")) AS "s" ON ("t"."id" = "s"."id") WHEN MATCHED THEN DELETE', $merge->toSql(new Postgres15Dialect()));
    }

    /** A set operation read as a table needs an alias, as a SELECT does. */
    public function testASetOperationReadAsATableNeedsAnAlias(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Subqueries in FROM must have an alias.');

        Select::create()->from(self::ab());
    }

    /** `a UNION b`, each selecting `id`. */
    private static function ab(): Set
    {
        return Set::create(Select::create()->select('id')->from('a'))->union(Select::create()->select('id')->from('b'));
    }

    /**
     * What each dialect renders, from one form in backticks for the parenthesizing dialects and one
     * for SQLite: MariaDB keeps the backticks, PostgreSQL writes double quotes.
     *
     * @return array{default: string, mariadb: string, postgres: string, sqlite: string}
     */
    private static function quoted(string $parenthesized, string $sqlite): array
    {
        return ['default' => $parenthesized, 'mariadb' => $parenthesized, 'postgres' => str_replace('`', '"', $parenthesized), 'sqlite' => $sqlite];
    }
}
