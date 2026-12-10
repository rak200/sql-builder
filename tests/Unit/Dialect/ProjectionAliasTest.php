<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\BinaryExpressionRenderer as MariaDbBinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer as MariaDbUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer as MariaDbUuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\UuidInputExpressionRenderer as PostgresUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CaseExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ColumnExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExistsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ParameterExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RawExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SubqueryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UnaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\WindowExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * An alias renders where it is SQL, and nowhere else.
 *
 * It renders on an item of a select list or of a RETURNING list, and on an expression rendered on
 * its own. Under `OVER`, in a comparison, as a function's argument, in GROUP BY or ORDER BY, `AS`
 * is a syntax error, and an aggregate carries a default alias wherever it goes (#37).
 *
 * @internal
 */
#[CoversClass(Dialect::class)]
#[CoversClass(Expression::class)]
#[CoversClass(SelectRenderer::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(UpdateRenderer::class)]
#[CoversClass(DeleteRenderer::class)]
#[CoversClass(MergeRenderer::class)]
#[CoversClass(InsertRenderer105::class)]
#[CoversClass(DeleteRenderer105::class)]
#[CoversClass(ColumnExpressionRenderer::class)]
#[CoversClass(FunctionExpressionRenderer::class)]
#[CoversClass(WindowExpressionRenderer::class)]
#[CoversClass(BinaryExpressionRenderer::class)]
#[CoversClass(MariaDbBinaryExpressionRenderer::class)]
#[CoversClass(UnaryExpressionRenderer::class)]
#[CoversClass(CaseExpressionRenderer::class)]
#[CoversClass(RawExpressionRenderer::class)]
#[CoversClass(ValueExpressionRenderer::class)]
#[CoversClass(ParameterExpressionRenderer::class)]
#[CoversClass(ExistsExpressionRenderer::class)]
#[CoversClass(SubqueryExpressionRenderer::class)]
#[CoversClass(UuidInputExpressionRenderer::class)]
#[CoversClass(PostgresUuidInputExpressionRenderer::class)]
#[CoversClass(MariaDbUuidInputExpressionRenderer::class)]
#[CoversClass(UuidOutputExpressionRenderer::class)]
#[CoversClass(MariaDbUuidOutputExpressionRenderer::class)]
final class ProjectionAliasTest extends TestCase
{
    /**
     * @param Closure(): Dialect             $dialect
     * @param Closure(): ExpressionInterface $expression
     */
    #[DataProvider('aliasedProvider')]
    public function testAProjectedExpressionKeepsItsAlias(Closure $dialect, Closure $expression, string $projected, string $nested): void
    {
        $sql = Select::create()->select($expression())->toSql($dialect());

        $this->assertSame('SELECT ' . $projected, $sql);
    }

    /**
     * @param Closure(): Dialect             $dialect
     * @param Closure(): ExpressionInterface $expression
     */
    #[DataProvider('aliasedProvider')]
    public function testANestedExpressionLosesItsAlias(Closure $dialect, Closure $expression, string $projected, string $nested): void
    {
        $sql = Select::create()->select(Expression::func('F', $expression()))->toSql($dialect());

        $this->assertSame('SELECT F(' . $nested . ')', $sql);
    }

    /**
     * Every expression that can carry an alias, on each dialect whose renderer for it is its own.
     *
     * @return array<string, array{Closure(): Dialect, Closure(): ExpressionInterface, string, string}>
     */
    public static function aliasedProvider(): array
    {
        $default = static fn (): Dialect => new DefaultDialect();
        $postgres = static fn (): Dialect => new PostgresDialect();
        $mariaDb = static fn (): Dialect => new MariaDbDialect();
        $select = static fn (): Select => Select::create()->select('id')->from('t');

        return [
            'column' => [$default, static fn () => Expression::col('id', 'user_id'), '`id` AS `user_id`', '`id`'],
            'aggregate' => [$default, static fn () => Expression::sum('amount'), 'SUM(`amount`) AS `SUM`', 'SUM(`amount`)'],
            'window' => [
                $default,
                static fn () => Expression::over(Expression::func('ROW_NUMBER'), Window::create())->as('rn'),
                'ROW_NUMBER() OVER () AS `rn`',
                'ROW_NUMBER() OVER ()',
            ],
            'binary' => [$default, static fn () => Expression::binary('a', BinaryOperator::Eq, 1)->as('one'), '(`a` = 1) AS `one`', '(`a` = 1)'],
            'unary' => [$default, static fn () => Expression::not('active')->as('inactive'), 'NOT (`active`) AS `inactive`', 'NOT (`active`)'],
            'case' => [
                $default,
                static fn () => Expression::case()->when(Expression::binary('a', BinaryOperator::Gt, 1), Expression::val('big'))->as('size'),
                "CASE WHEN (`a` > 1) THEN 'big' END AS `size`",
                "CASE WHEN (`a` > 1) THEN 'big' END",
            ],
            'raw' => [$default, static fn () => Expression::raw('1')->as('one'), '1 AS `one`', '1'],
            'value' => [$default, static fn () => Expression::val(1)->as('one'), '1 AS `one`', '1'],
            'exists' => [
                $default,
                static fn () => Expression::exists($select())->as('found'),
                'EXISTS ((SELECT `id` FROM `t`)) AS `found`',
                'EXISTS ((SELECT `id` FROM `t`))',
            ],
            'subquery' => [$default, static fn () => Expression::subquery($select(), 'sq'), '(SELECT `id` FROM `t`) AS `sq`', '(SELECT `id` FROM `t`)'],
            'uuid input' => [$default, static fn () => Expression::uuid(Expression::val('u-1'))->as('u'), "'u-1' AS `u`", "'u-1'"],
            'uuid input, PostgreSQL' => [$postgres, static fn () => Expression::uuid(Expression::val('u-1'))->as('u'), "'u-1'::uuid AS \"u\"", "'u-1'::uuid"],
            'uuid input, MariaDB' => [$mariaDb, static fn () => Expression::uuid(Expression::val('u-1'))->as('u'), "UNHEX(REPLACE('u-1', '-', '')) AS `u`", "UNHEX(REPLACE('u-1', '-', ''))"],
            'uuid column' => [$default, static fn () => Expression::uuidColumn('id', 'user_id'), '`id` AS `user_id`', '`id`'],
            'uuid column, MariaDB' => [$mariaDb, static fn () => Expression::uuidColumn('id', 'user_id'), self::decoded('`id`') . ' AS `user_id`', self::decoded('`id`')],
            'aliased uuid column' => [$default, static fn () => Expression::uuidColumn('id')->as('uid'), '`id` AS `uid`', '`id`'],
            'aliased uuid column, MariaDB' => [$mariaDb, static fn () => Expression::uuidColumn('id')->as('uid'), self::decoded('`id`') . ' AS `uid`', self::decoded('`id`')],
            'doubly aliased uuid column' => [$default, static fn () => Expression::uuidColumn('id', 'user_id')->as('uid'), '`id` AS `uid`', '`id`'],
            'doubly aliased uuid column, MariaDB' => [$mariaDb, static fn () => Expression::uuidColumn('id', 'user_id')->as('uid'), self::decoded('`id`') . ' AS `uid`', self::decoded('`id`')],
            'uuid output over an aggregate' => [$default, static fn () => new UuidOutput(Expression::sum('a')), 'SUM(`a`)', 'SUM(`a`)'],
            'uuid output over an aggregate, MariaDB' => [$mariaDb, static fn () => new UuidOutput(Expression::sum('a')), self::decoded('SUM(`a`)'), self::decoded('SUM(`a`)')],
            'null-safe comparison, MariaDB' => [
                $mariaDb,
                static fn () => Expression::binary('a', BinaryOperator::NullSafeEq, 'b')->as('same'),
                '(`a` <=> `b`) AS `same`',
                '(`a` <=> `b`)',
            ],
        ];
    }

    /**
     * An expression without an alias renders none where it is projected.
     *
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('unaliasedProvider')]
    public function testAnUnaliasedProjectionRendersNoAlias(Closure $dialect, string $expected): void
    {
        $this->assertSame($expected, Select::create()->select(Expression::uuid(Expression::val('u-1')))->toSql($dialect()));
    }

    /** @return array<string, array{Closure(): Dialect, string}> */
    public static function unaliasedProvider(): array
    {
        return [
            'uuid input, PostgreSQL' => [static fn (): Dialect => new PostgresDialect(), "SELECT 'u-1'::uuid"],
            'uuid input, MariaDB' => [static fn (): Dialect => new MariaDbDialect(), "SELECT UNHEX(REPLACE('u-1', '-', ''))"],
        ];
    }

    public function testAnUnaliasedParameterRendersNoAlias(): void
    {
        $this->assertSame('SELECT ?', Select::create()->select(Expression::param('p', 1))->prepare(new DefaultDialect())->sql);
    }

    public function testAParameterKeepsItsAliasOnlyWhereProjected(): void
    {
        $projected = Select::create()->select(Expression::param('p', 1)->as('x'))->prepare(new DefaultDialect());
        $nested = Select::create()->select(Expression::func('F', Expression::param('p', 1)->as('x')))->prepare(new DefaultDialect());

        $this->assertSame('SELECT ? AS `x`', $projected->sql);
        $this->assertSame('SELECT F(?)', $nested->sql);
    }

    public function testAnAggregateUnderOverLosesItsAlias(): void
    {
        $sql = Select::create()
            ->select('user_id', Expression::over(Expression::sum('amount'), Window::create()->partitionBy('user_id'))->as('running'))
            ->from('payments')
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT "user_id", SUM("amount") OVER (PARTITION BY "user_id") AS "running" FROM "payments"',
            $sql
        );
    }

    public function testTheSameExpressionIsAliasedInTheSelectListAndNotInHaving(): void
    {
        $count = Expression::count('*');
        $sql = Select::create()->select('country', $count)->from('users')
            ->groupBy('country')
            ->having(Expression::binary($count, BinaryOperator::Gt, 10))
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT `country`, COUNT(*) AS `COUNT` FROM `users` GROUP BY `country` HAVING (COUNT(*) > 10)',
            $sql
        );
    }

    public function testAnAliasedExpressionInAClauseLosesItsAlias(): void
    {
        $sql = Select::create()->select('region')->from('sales')
            ->where(Expression::binary('a', BinaryOperator::Eq, 1)->as('one'))
            ->groupBy(Expression::col('region', 'r'))
            ->orderBy(Expression::col('region', 'r'))
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame('SELECT `region` FROM `sales` WHERE (`a` = 1) GROUP BY `region` ORDER BY `region` ASC', $sql);
    }

    public function testAScalarSubqueryKeepsBothItsOwnAliasesAndTheOuterOne(): void
    {
        $total = Select::create()->select(Expression::sum('amount'))->from('payments');
        $sql = Select::create()->select(Expression::subquery($total, 'total'))->from('users')->toSql(new DefaultDialect());

        $this->assertSame('SELECT (SELECT SUM(`amount`) AS `SUM` FROM `payments`) AS `total` FROM `users`', $sql);
    }

    /**
     * @param Closure(): string $statement
     * @param non-empty-string  $expected
     */
    #[DataProvider('returningProvider')]
    public function testAReturningListKeepsItsAliases(Closure $statement, string $expected): void
    {
        $this->assertStringEndsWith($expected, $statement());
    }

    /** @return array<string, array{Closure(): string, non-empty-string}> */
    public static function returningProvider(): array
    {
        $alias = static fn () => Expression::col('id', 'new_id');

        return [
            'INSERT' => [static fn () => Insert::create()->into('t')->columns('a')->values(1)->returning($alias())->toSql(new DefaultDialect()), ' RETURNING `id` AS `new_id`'],
            'UPDATE' => [static fn () => Update::create()->table('t')->set('a', 1)->returning($alias())->toSql(new DefaultDialect()), ' RETURNING `id` AS `new_id`'],
            'DELETE' => [static fn () => Delete::create()->from('t')->returning($alias())->toSql(new DefaultDialect()), ' RETURNING `id` AS `new_id`'],
            'MERGE' => [
                static fn () => Merge::create()->into('t', 'x')->using('s', 'y')
                    ->on(Expression::binary('x.id', BinaryOperator::Eq, Expression::ref('y.id')))
                    ->whenMatchedUpdate(['a' => Expression::ref('y.a')])
                    ->returning($alias())
                    ->toSql(new DefaultDialect()),
                ' RETURNING `id` AS `new_id`',
            ],
            'INSERT, MariaDB 10.5' => [static fn () => Insert::create()->into('t')->columns('a')->values(1)->returning($alias())->toSql(new MariaDb105Dialect()), ' RETURNING `id` AS `new_id`'],
            'DELETE, MariaDB 10.5' => [static fn () => Delete::create()->from('t')->returning($alias())->toSql(new MariaDb105Dialect()), ' RETURNING `id` AS `new_id`'],
        ];
    }

    public function testAnExpressionRenderedOnItsOwnKeepsItsAlias(): void
    {
        $this->assertSame('SUM(`amount`) AS `SUM`', (string) Expression::sum('amount'));
        $this->assertSame('`id` AS `user_id`', Expression::col('id', 'user_id')->prepare(new DefaultDialect())->sql);
    }

    public function testRenderExpressionLeavesTheAliasOut(): void
    {
        $this->assertSame('SUM(`amount`)', new DefaultDialect()->renderExpression(Expression::sum('amount')));
    }

    /** The MariaDB decoding of a UUID, around the SQL that reads it. */
    private static function decoded(string $sql): string
    {
        return "LOWER(INSERT(INSERT(INSERT(INSERT(HEX({$sql}), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-'))";
    }
}
