<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration;

use Closure;
use PDO;
use Pdo\Sqlite;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Operator\Math;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;

/**
 * PDO smoke tests against in-memory SQLite, rendered with the dialect `Dialect::fromDsn()` returns
 * for the same DSN.
 *
 * Goal: catch three classes of bug that the unit suite (string-only
 * assertions) cannot see:
 *
 * - **Class-not-found at render time** (e.g. the 0.10.0 → 0.10.1
 *   `Rak200\SqlBuilder\Utils\Str` regression would have surfaced here).
 * - **Invalid SQL that happens to assemble correctly as a string** —
 *   PDO::prepare() and ::exec() require the database to actually parse
 *   the SQL.
 * - **Behavioural divergence** — generated SQL produces the expected
 *   rows once executed. This is where SQLite's own forms are proven: bare
 *   set operands, `IS`, AUTOINCREMENT, a primary key that refuses NULL,
 *   TRUNCATE as a DELETE, and an attached database as a schema.
 *
 * What the dialect refuses (MERGE, LATERAL, GROUPING SETS, ON DUPLICATE
 * KEY UPDATE, most of ALTER TABLE) is not exercised here: the dialect unit
 * tests assert the refusal.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @internal
 */
#[CoversNothing]
final class PdoSmokeTest extends TestCase
{
    private PDO $pdo;

    private Dialect $dialect;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite extension is not available.');
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->dialect = Dialect::fromDsn('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE `users` ('
            . '`id` INTEGER PRIMARY KEY, '
            . '`name` TEXT NOT NULL, '
            . '`email` TEXT UNIQUE, '
            . '`active` INTEGER NOT NULL DEFAULT 1'
            . ')'
        );
        $this->pdo->exec(
            'CREATE TABLE `orders` ('
            . '`id` INTEGER PRIMARY KEY, '
            . '`user_id` INTEGER NOT NULL, '
            . '`amount` REAL NOT NULL'
            . ')'
        );
        $this->pdo->exec(
            'INSERT INTO `users` (`id`, `name`, `email`, `active`) VALUES '
            . "(1, 'alice', 'a@example.com', 1), "
            . "(2, 'bob',   'b@example.com', 1), "
            . "(3, 'carol', 'c@example.com', 0)"
        );
        $this->pdo->exec(
            'INSERT INTO `orders` (`id`, `user_id`, `amount`) VALUES '
            . '(10, 1, 9.99), (11, 1, 25.00), (12, 2, 5.50)'
        );
    }

    public function testSelectExecutes(): void
    {
        $sql = Select::create()
            ->select('id', 'name')
            ->from('users')
            ->where(Expr::binary('active', Binary::Eq, 1))
            ->orderBy('id', Direction::ASC)->toSql($this->dialect)
        ;

        $rows = $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame([
            ['id' => 1, 'name' => 'alice'],
            ['id' => 2, 'name' => 'bob'],
        ], $rows);
    }

    public function testSelectWithJoinExecutes(): void
    {
        $sql = Select::create()
            ->select('u.name', 'o.amount')
            ->from('users', 'u')
            ->join('orders', 'o', Expr::binary('u.id', Binary::Eq, Expr::ref('o.user_id')))
            ->orderBy('o.id', Direction::ASC)->toSql($this->dialect)
        ;

        $rows = $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(3, $rows);
        $this->assertSame(['name' => 'alice', 'amount' => 9.99], $rows[0] ?? null);
    }

    public function testSelectWithExistsExecutes(): void
    {
        // SQLite rejects the doubled parentheses, EXISTS ((SELECT ...)), that other engines accept.
        $orders = Select::create()->select('id')->from('orders', 'o')->where(Expr::eqColumn('o.user_id', 'u.id'));

        $sql = Select::create()->select('name')->from('users', 'u')->where(Expr::exists($orders))->orderBy('id')->toSql($this->dialect);

        $this->assertSame(['alice', 'bob'], $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testSelectWithAnOffsetAloneExecutes(): void
    {
        // SQLite parses OFFSET only after a LIMIT.
        $sql = Select::create()->select('name')->from('users')->orderBy('id')->offset(2)->toSql($this->dialect);

        $this->assertSame(['carol'], $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testSelectWithCteExecutes(): void
    {
        $active = Select::create()->select('id', 'name')->from('users')
            ->where(Expr::binary('active', Binary::Eq, 1))
        ;

        $sql = Select::create()
            ->with('active_users', $active)
            ->select(Expr::count('*'))
            ->from('active_users')->toSql($this->dialect)
        ;

        $this->assertSame(2, $this->query($sql)->fetchColumn());
    }

    public function testInsertExecutes(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(4, 'dave', 'd@example.com', 1)->toSql($this->dialect)
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
        $this->assertSame(4, $this->query('SELECT COUNT(*) FROM `users`')->fetchColumn());
    }

    public function testUpdateExecutes(): void
    {
        $sql = Update::create()
            ->table('users')
            ->set('active', 0)
            ->where(Expr::binary('id', Binary::Eq, 1))->toSql($this->dialect)
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
        $this->assertSame(0, $this->query('SELECT `active` FROM `users` WHERE `id` = 1')->fetchColumn());
    }

    public function testDeleteExecutes(): void
    {
        $sql = Delete::create()
            ->from('users')
            ->where(Expr::binary('active', Binary::Eq, 0))->toSql($this->dialect)
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
    }

    /** An UPDATE that reads another table runs as SQLite's own UPDATE ... FROM (#80). */
    public function testAnUpdateThatReadsAnotherTableExecutes(): void
    {
        $update = Update::create()->table('users', 'u')->set('active', 0)->from('orders', 'o')
            ->where(Expr::and(Expr::eqColumn('o.user_id', 'u.id'), Expr::gt('o.amount', 20)))
        ;

        $this->assertSame(1, $this->pdo->exec($update->toSql($this->dialect)));
        $this->assertSame([0, 1, 0], $this->column(Select::create()->select('active')->from('users')->orderBy('id')));
    }

    /** A DELETE that reads another table runs as `WHERE EXISTS`, deleting a user with two orders once (#80). */
    public function testADeleteThatReadsAnotherTableExecutes(): void
    {
        $delete = Delete::create()->from('users', 'u')->using('orders', 'o')->where(Expr::eqColumn('o.user_id', 'u.id'));

        $this->assertSame(2, $this->pdo->exec($delete->toSql($this->dialect)));
        $this->assertSame([3], $this->column(Select::create()->select('id')->from('users')->orderBy('id')));
    }

    /** Its values bind inside the EXISTS, and RETURNING gives the rows it deleted (#80). */
    public function testAPreparedDeleteThatReadsAnotherTableReturnsItsRows(): void
    {
        $prepared = Delete::create()->from('users')->using('orders', 'o')
            ->where(Expr::and(Expr::eqColumn('o.user_id', 'users.id'), Expr::gt('o.amount', 20)))->returning('name')
            ->prepare($this->dialect)
        ;
        $statement = $this->pdo->prepare($prepared->sql);
        $statement->execute($prepared->parameters);

        $this->assertSame(['alice'], $statement->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([2, 3], $this->column(Select::create()->select('id')->from('users')->orderBy('id')));
    }

    public function testSetOperationsExecute(): void
    {
        // SQLite rejects the parenthesised operands other engines take, and its dialect renders none.
        $ids = static fn (int ...$ids): Select => Select::create()->select('id')->from('users')->where(Expr::in('id', $ids));

        $this->assertSame([1, 2, 3], $this->column(Set::create($ids(1, 2))->union($ids(2, 3))->orderBy('id')));
        $this->assertSame([1, 2, 2, 3], $this->column(Set::create($ids(1, 2))->union($ids(2, 3), all: true)->orderBy('id')));
        $this->assertSame([1], $this->column(Set::create($ids(1, 2))->except($ids(2, 3))));
        $this->assertSame([2], $this->column(Set::create($ids(1, 2))->intersect($ids(2, 3))));
        $this->assertSame([2, 3], $this->column(Set::create($ids(1, 2))->union($ids(3))->orderBy('id')->offset(1)));
    }

    public function testAChainOfSetOperationsRunsLeftToRight(): void
    {
        // #120: SQLite gives the three operators one precedence, so the bare chain agrees with the grouped one other engines run.
        $user = static fn (int $id): Select => Select::create()->select('name')->from('users')->where(Expr::eq('id', $id));

        $this->assertSame(['bob'], $this->column(Set::create($user(1))->union($user(2))->intersect($user(2))));
        $this->assertSame([], $this->column(Set::create($user(1))->except($user(1))->intersect($user(2))));
        $this->assertSame(['carol'], $this->column(Set::create($user(1))->union($user(2))->intersect($user(2))->union($user(3))->intersect($user(3))));
    }

    public function testASetOperandKeepsItsOwnClauses(): void
    {
        $newest = static fn (int $active): Select => Select::create()->select('id')->from('users')
            ->where(Expr::eq('active', $active))
            ->orderBy('id', Direction::DESC)
            ->limit(1)
        ;
        $first = Select::create()->with('listed', Select::create()->select('id')->from('users'))->select('id')->from('listed')
            ->where(Expr::eq('id', 1))
        ;

        $this->assertSame([2, 3], $this->column(Set::create($newest(1))->union($newest(0))->orderBy('id')));
        $this->assertSame([1, 3], $this->column(Set::create($newest(0))->union($first)->orderBy('id')));
    }

    public function testARecursiveCteExecutes(): void
    {
        $base = Select::create()->select(Expr::val(1)->as('n'));
        $step = Select::create()->select(Expr::raw('n + 1'))->from('numbers')->where(Expr::lt('n', 5));

        $query = Select::create()->withRecursive('numbers', Set::create($base)->union($step, all: true), ['n'])->select('n')->from('numbers');

        $this->assertSame([1, 2, 3, 4, 5], $this->column($query));
    }

    public function testAnInlinedBackslashIsStoredOnce(): void
    {
        // #60: escaped the way MariaDB reads it, the backslash was stored twice.
        $this->pdo->exec(Insert::create()->into('users')->columns('id', 'name')->values(4, 'C:\dir\file')->toSql($this->dialect));

        $this->assertSame(['C:\dir\file'], $this->column(Select::create()->select('name')->from('users')->where(Expr::eq('id', 4))));
        $this->assertSame([4], $this->column(Select::create()->select('id')->from('users')->where(Expr::eq('name', 'C:\dir\file'))));
    }

    public function testAnInlinedFloatKeepsItsFractionAndItsDigits(): void
    {
        // #121: PHP's string cast wrote 2.0 as 2, which made the quotient an integer, and 0.1 + 0.2 as 0.3.
        $this->assertSame([3.5], $this->column(Select::create()->select(Expr::binary(Expr::val(7), Math::Div, 2.0))));
        $this->assertSame([0.1 + 0.2], $this->column(Select::create()->select(Expr::val(0.1 + 0.2))));
    }

    /**
     * @param Closure(): Select $source
     * @param list<string>      $names
     */
    #[DataProvider('upsertSourceProvider')]
    public function testAnUpsertFromASelectExecutes(Closure $source, array $names): void
    {
        // SQLite reads an ON right after the SELECT's FROM as a join condition, so the dialect puts a WHERE between them.
        $sql = Insert::create()->into('users')->columns('id', 'name')
            ->select($source())
            ->onConflict('id')
            ->doUpdate(['name' => Expr::raw('EXCLUDED.name')])
            ->toSql($this->dialect)
        ;

        $this->pdo->exec($sql);

        $this->assertSame($names, $this->column(Select::create()->select('name')->from('users')->orderBy('id')));
    }

    /** @return array<string, array{Closure(): Select, list<string>}> */
    public static function upsertSourceProvider(): array
    {
        $upper = static fn (string $column): ExpressionInterface => Expr::func('upper', Expr::ref($column));

        return [
            'a table' => [static fn (): Select => Select::create()->select('id', $upper('name'))->from('users'), ['ALICE', 'BOB', 'CAROL']],
            'a join' => [
                static fn (): Select => Select::create()->distinct()->select('u.id', $upper('u.name'))->from('users', 'u')
                    ->join('orders', 'o', Expr::eqColumn('o.user_id', 'u.id')),
                ['ALICE', 'BOB', 'carol'],
            ],
            'a grouping' => [
                static fn (): Select => Select::create()->select('user_id', Expr::val('buyer'))->from('orders')->groupBy('user_id'),
                ['buyer', 'buyer', 'carol'],
            ],
            'no table' => [static fn (): Select => Select::create()->select(Expr::val(1), Expr::val('one')), ['one', 'bob', 'carol']],
            'a table, with a WHERE' => [
                static fn (): Select => Select::create()->select('id', $upper('name'))->from('users')->where(Expr::eq('active', 0)),
                ['alice', 'bob', 'CAROL'],
            ],
        ];
    }

    /**
     * Text matches as it was typed, and regardless of case where it is asked to, through `LOWER()`,
     * which changes ASCII letters only on SQLite (#78).
     */
    public function testASearchMatchesTheTextAsItWasTyped(): void
    {
        $this->pdo->exec('CREATE TABLE `terms` (`id` INTEGER PRIMARY KEY, `term` TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO `terms` VALUES (1, '50% off'), (2, '50x off'), (3, 'a_b'), (4, 'axb'), (5, 'a!b'), (6, 'ABC'), (7, 'abc'), (8, 'ÉTÉ'), (9, 'été')");
        $ids = function (ExpressionInterface $condition): array {
            $prepared = Select::create()->select('id')->from('terms')->where($condition)->orderBy('id')->prepare($this->dialect);
            $statement = $this->pdo->prepare($prepared->sql);
            $statement->execute($prepared->parameters);

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };

        $this->assertSame([1], $ids(Expr::contains('term', '50%')));
        $this->assertSame([3], $ids(Expr::startsWith('term', 'a_')));
        $this->assertSame([5], $ids(Expr::endsWith('term', '!b')));
        $this->assertSame([6, 7], $ids(Expr::contains('term', 'bC', caseInsensitive: true)));
        $this->assertSame([6, 7], $ids(Expr::ilike('term', 'A_C')));
        $this->assertSame([9], $ids(Expr::contains('term', 'été', caseInsensitive: true)));
    }

    /**
     * Every value of a filter map binds: a string that names a column is compared as text, where
     * `Expr::binary()` compares the column with itself, and a list and `null` match as `IN` and
     * `IS NULL` do (#83).
     */
    public function testAFilterMapBindsEveryValue(): void
    {
        $this->pdo->exec('CREATE TABLE `tickets` (`id` INTEGER PRIMARY KEY, `status` TEXT NOT NULL, `closed_at` TEXT)');
        $this->pdo->exec("INSERT INTO `tickets` VALUES (1, 'open', NULL), (2, 'status', NULL), (3, 'held', NULL), (4, 'open', '2026-12-01')");
        $ids = function (Select $query): array {
            $prepared = $query->select('id')->from('tickets')->orderBy('id')->prepare($this->dialect);
            $statement = $this->pdo->prepare($prepared->sql);
            $statement->execute($prepared->parameters);

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };

        $this->assertSame([2], $ids(Select::create()->whereEquals(['status' => 'status'])));
        $this->assertSame([1, 3], $ids(Select::create()->whereEquals(['status' => ['open', 'held'], 'closed_at' => null])));
        $this->assertSame([1, 2, 3, 4], $ids(Select::create()->where(Expr::binary('status', Binary::Eq, 'status'))));
    }

    /** A fragment's values bind where its placeholders stand, and the `?` in its quoted text and comments stays text (#76). */
    public function testAFragmentBindsWherePdoReadsItsPlaceholders(): void
    {
        $prepared = Select::create()->select(Expr::sql("? || '?' || {b} || {b} /* ? */ -- {b}?", 'x', b: 'y'))->prepare($this->dialect);
        $statement = $this->pdo->prepare($prepared->sql);
        $statement->execute($prepared->parameters);

        $this->assertSame(['x?yy'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * `REGEXP` calls the `regexp()` function the application registers, with the pattern first,
     * and SQLite implements nothing behind it (#57, #78).
     */
    public function testARegularExpressionRunsTheApplicationsFunction(): void
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->createFunction('regexp', static fn (string $pattern, string $value): int => preg_match('/' . str_replace('/', '\/', $pattern) . '/u', $value) === 1 ? 1 : 0, 2);
        $pdo->exec("CREATE TABLE `terms` (`id` INTEGER PRIMARY KEY, `term` TEXT NOT NULL); INSERT INTO `terms` VALUES (6, 'ABC'), (7, 'abc'), (8, 'abd')");
        $prepared = Select::create()->select('id')->from('terms')->where(Expr::regexp('term', '^a.c$'))->prepare($this->dialect);
        $statement = $pdo->prepare($prepared->sql);
        $statement->execute($prepared->parameters);

        $this->assertSame([7], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** A filter list that starts empty runs: an AND of no terms matches every row, an OR of none no row (#74). */
    public function testAFilterListThatStartsEmptyRuns(): void
    {
        $this->pdo->exec('CREATE TABLE `items` (`id` INTEGER PRIMARY KEY, `kind` TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO `items` VALUES (1, 'a'), (2, 'b'), (3, 'a')");
        $ids = fn (ExpressionInterface $where): array => $this->column(Select::create()->select('id')->from('items')->where($where)->orderBy('id'));

        $this->assertSame([1, 2, 3], $ids(Expr::and()));
        $this->assertSame([], $ids(Expr::or()));
        $this->assertSame([1, 3], $ids(Expr::and(Expr::and(), Expr::eq('kind', 'a'))));
        $this->assertSame([1, 2, 3], $ids(Expr::or(Expr::eq('kind', 'a'), Expr::and())));
    }

    /** A count and a page come from one definition, and each runs (#74). */
    public function testACountAndAPageComeFromOneDefinition(): void
    {
        $this->pdo->exec('CREATE TABLE `people` (`id` INTEGER PRIMARY KEY, `name` TEXT NOT NULL, `active` INTEGER NOT NULL)');
        $this->pdo->exec("INSERT INTO `people` VALUES (1, 'd', 1), (2, 'b', 1), (3, 'c', 0), (4, 'a', 1), (5, 'e', 1)");
        $base = Select::create()->select('id')->from('people')->where(Expr::eq('active', true))->orderBy('name')->limit(2)->offset(1);

        $count = (clone $base)->resetSelect()->select(Expr::count())->resetOrderBy()->resetLimit()->resetOffset();

        $this->assertSame([2, 1], $this->column($base));
        $this->assertSame([4], $this->column($count));
    }

    /** `orHaving()` OR-composes the groups it keeps (#74). */
    public function testOrHavingKeepsEitherGroup(): void
    {
        $this->pdo->exec('CREATE TABLE `sales` (`region` TEXT NOT NULL, `amount` INTEGER NOT NULL)');
        $this->pdo->exec("INSERT INTO `sales` VALUES ('n', 10), ('n', 20), ('s', 1), ('e', 500), ('w', 5), ('w', 5)");
        $query = Select::create()->select('region')->from('sales')->groupBy('region')
            ->having(Expr::gt(Expr::count(), 1))->having(Expr::gt(Expr::sum('amount'), 15))
            ->orHaving(Expr::gt(Expr::sum('amount'), 100))
            ->orderBy('region')
        ;

        $this->assertSame(['e', 'n'], $this->column($query));
    }

    /**
     * SQLite gives the portable functions the answers MariaDB and PostgreSQL give (#79): its cast
     * to a date goes through `DATE()`, as `CAST(… AS DATE)` reads a number, and a move by months
     * lands on the last day of a month, bound values included. It orders inside an aggregate from
     * 3.44, and rejects that as a syntax error before.
     */
    public function testSqliteGivesThePortableFunctionsTheOtherEnginesAnswers(): void
    {
        $this->pdo->exec('CREATE TABLE `sqlb_fn` (`id` INTEGER PRIMARY KEY, `grp` INTEGER NOT NULL, `first_name` TEXT NOT NULL, `last_name` TEXT, `code` TEXT NOT NULL, `total` INTEGER NOT NULL, `status` TEXT NOT NULL, `at` TEXT NOT NULL, `at0` TEXT NOT NULL, `d` TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO `sqlb_fn` VALUES (1, 1, 'Ann', 'Lee', '12', 5, 'paid', '2024-01-31 10:30:45.678', '2024-01-31 10:30:45', '2024-01-31'), (2, 1, 'Bob', NULL, '7', 7, 'open', '2024-02-29 23:59:59.999', '2024-02-29 23:59:59', '2024-02-29'), (3, 1, 'Al', 'Kim', '30', 9, 'paid', '2024-03-31 00:00:00', '2024-03-31 00:00:00', '2024-03-31'), (4, 2, 'Cy', 'Ng', '4', 1, 'open', '2023-12-31 12:00:00', '2023-12-31 12:00:00', '2023-12-31')");
        $each = fn (ExpressionInterface $value): array => $this->column(Select::create()->select($value)->from('sqlb_fn')->orderBy('id'));
        $bound = function (ExpressionInterface $value): array {
            $prepared = Select::create()->select($value)->from('sqlb_fn')->orderBy('id')->prepare($this->dialect);
            $statement = $this->pdo->prepare($prepared->sql);
            $prepared->bindTo($statement);
            $statement->execute();

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };
        $paid = Expr::eq('status', 'paid');

        $names = $each(Expr::concat('first_name', Expr::val(' '), 'last_name'));
        $this->assertSame(['Ann Lee', null, 'Al Kim', 'Cy Ng'], $names);
        $this->assertSame([4, 2, 1, 3], $this->column(Select::create()->select('id')->from('sqlb_fn')->orderBy(Expr::cast('code', CastType::Integer))));
        $this->assertSame(['2024-01-31', '2024-02-29', '2024-03-31', '2023-12-31'], $each(Expr::cast('at', CastType::Date)));
        $this->assertSame(['2024-01-31 10:30:45', '2024-02-29 23:59:59', '2024-03-31 00:00:00', '2023-12-31 12:00:00'], $each(Expr::cast('at', CastType::DateTime)));
        $this->assertSame(['10:30:45', '23:59:59', '00:00:00', '12:00:00'], $each(Expr::cast('at', CastType::Time)));
        $this->assertSame([1.5, 1.5, 1.5, 1.5], $each(Expr::cast(Expr::val('1.5'), CastType::Double)));
        $this->assertSame([2024], $this->column("SELECT CAST('2024-01-15' AS DATE)"));
        $integers = Select::create()->select(Expr::cast(Expr::val(3.7), CastType::Integer), Expr::cast(Expr::val(-3.5), CastType::Integer), Expr::cast(Expr::val('12abc'), CastType::Integer));
        $this->assertSame([3, -3, 12], $this->query($integers->toSql($this->dialect))->fetch(PDO::FETCH_NUM));

        foreach ($each(Expr::random()) as $random) {
            $this->assertIsFloat($random);
            $this->assertGreaterThanOrEqual(0, $random);
            $this->assertLessThan(1, $random);
        }

        $this->assertSame([2024, 1, 31, 10, 30, 45], array_map(static fn (DatePart $part): mixed => $each(Expr::extract($part, 'at'))[0], DatePart::cases()));

        $day = static fn (ExpressionInterface $moved): ExpressionInterface => Expr::cast($moved, CastType::Date);
        $this->assertSame(['2024-02-29', '2024-03-29', '2024-04-30', '2024-01-31'], $each($day(Expr::dateAdd('d', 1, DatePart::Month))));
        $this->assertSame(['2023-12-31', '2024-01-29', '2024-02-29', '2023-11-30'], $bound($day(Expr::dateAdd('d', Expr::param('n', -1), DatePart::Month))));
        $this->assertSame(['2025-01-31', '2025-02-28', '2025-03-31', '2024-12-31'], $bound($day(Expr::dateAdd(Expr::ref('d'), 1, DatePart::Year))));
        $this->assertSame(['2024-02-07', '2024-03-07', '2024-04-07', '2024-01-07'], $each($day(Expr::dateAdd('d', 7, DatePart::Day))));
        $this->assertSame(['2024-01-31 10:32:15', '2024-03-01 00:01:29', '2024-03-31 00:01:30', '2023-12-31 12:01:30'], $each(Expr::dateAdd('at0', 90, DatePart::Second)));
        $this->assertSame(['2024-01-31 12:30:45', '2024-03-01 01:59:59', '2024-03-31 02:00:00', '2023-12-31 14:00:00'], $each(Expr::dateAdd('at0', 2, DatePart::Hour)));

        $groups = static fn (ExpressionInterface $value): Select => Select::create()->select($value)->from('sqlb_fn')->groupBy('grp')->orderBy('grp');
        $this->assertSame(['Ann', null], $this->column($groups(Expr::stringAgg('first_name', ', ')->filter(Expr::eq('id', 1)))));
        $this->assertSame([2, 14, null, 0, 7.0, 5], $this->query(Select::create()->select(Expr::count()->filter($paid), Expr::sum('total')->filter($paid), Expr::max('total')->filter(Expr::eq('status', 'none')), Expr::count('id')->filter(Expr::eq('status', 'none')), Expr::avg('total')->filter($paid), Expr::min('total')->filter($paid))->from('sqlb_fn')->toSql($this->dialect))->fetch(PDO::FETCH_NUM));
        $this->assertSame([1, 1, 2, 2], $each(Expr::over(Expr::count()->filter($paid), Window::create()->orderBy('id'))));

        $ordered = $groups(Expr::stringAgg('first_name', ', ')->orderBy('first_name')->filter($paid));
        $version = $this->query('SELECT sqlite_version()')->fetchColumn();

        if (is_string($version) && version_compare($version, '3.44', '>=')) {
            $this->assertSame(['Al, Ann', null], $this->column($ordered));
        } else {
            $this->expectException(PDOException::class);
            $this->column($ordered);
        }
    }

    /**
     * SQLite has no DISTINCT ON, and rejects it as a syntax error; the `ROW_NUMBER()` form the
     * refusal names keeps the first row of each group (#89).
     */
    public function testSqliteKeepsTheFirstRowOfEachGroupByNumberingIt(): void
    {
        $this->pdo->exec('CREATE TABLE `sqlb_orders` (`id` INTEGER PRIMARY KEY, `customer_id` INTEGER NOT NULL, `created_at` INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO `sqlb_orders` VALUES (1, 10, 100), (2, 10, 300), (3, 10, 200), (4, 20, 150), (5, 20, 150), (6, 30, 50)');

        $numbered = Select::create()
            ->select('customer_id', 'id', Expr::over(Expr::func('ROW_NUMBER'), Window::create()->partitionBy('customer_id')->orderBy('created_at', Direction::DESC)->orderBy('id'))->as('n'))
            ->from('sqlb_orders')
        ;
        $kept = Select::create()->select('id')->from($numbered, 'o')->where(Expr::eq('n', 1))->orderBy('customer_id');
        $this->assertSame([2, 4, 6], $this->query($kept->toSql($this->dialect))->fetchAll(PDO::FETCH_COLUMN));

        try {
            Select::create()->distinctOn('customer_id')->select('id')->from('sqlb_orders')->toSql($this->dialect);
            $this->fail('The dialect rendered DISTINCT ON.');
        } catch (UnsupportedFeatureException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(PDOException::class);
        $this->query('SELECT DISTINCT ON (`customer_id`) `id` FROM `sqlb_orders`');
    }

    /** SQLite counts a GROUPS frame in groups of rows that sort alike, and a RANGE one in their values (#204). */
    public function testSqliteCountsAFrameInGroups(): void
    {
        $this->pdo->exec('CREATE TABLE `sqlb_t` (`n` INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO `sqlb_t` VALUES (5), (5), (9), (10)');
        $extent = 'BETWEEN 1 PRECEDING AND CURRENT ROW';
        $sums = fn (Window $window): array => $this->query(
            Select::create()->select(Expr::over(Expr::sum('n'), $window->orderBy('n')))->from('sqlb_t')->orderBy('n')->toSql($this->dialect)
        )->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame([10, 10, 19, 19], $sums(Window::create()->groups($extent)));
        $this->assertSame([10, 10, 9, 19], $sums(Window::create()->range($extent)));
    }

    /**
     * SQLite has no `EXCEPT ALL` or `INTERSECT ALL`, and rejects both as a syntax error (#88). Numbering
     * the copies of each row in both operands gives the plain operator their answers, as the refusal
     * says, NULL copies included.
     */
    public function testSqliteKeepsTheCopiesOfARowOnlyWhenTheyAreNumbered(): void
    {
        foreach (['x' => '1), (1), (1), (2), (3), (NULL), (NULL', 'y' => '1), (2), (2), (NULL', 'z' => '1), (1), (2), (NULL), (NULL'] as $table => $values) {
            $this->pdo->exec("CREATE TABLE `{$table}` (`v` INTEGER)");
            $this->pdo->exec("INSERT INTO `{$table}` (`v`) VALUES ({$values})");
        }

        $from = static fn (string $table): Select => Select::create()->select('v')->from($table);
        $numbered = static fn (string $table): Select => Select::create()
            ->select('v', Expr::over(Expr::func('ROW_NUMBER'), Window::create()->partitionBy('v'))->as('n'))
            ->from($table)
        ;
        $values = fn (Set $set): array => $this->query(Select::create()->select('v')->from($set, 'd')->orderBy('v')->toSql($this->dialect))->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame([null, 1, 1, 3], $values(Set::create($numbered('x'))->except($numbered('y'))));
        $this->assertSame([null, null, 1, 1, 2], $values(Set::create($numbered('x'))->intersect($numbered('z'))));

        foreach ([Set::create($from('x'))->except($from('y'), all: true), Set::create($from('x'))->intersect($from('z'), all: true)] as $set) {
            try {
                $set->toSql($this->dialect);
                $this->fail('The dialect rendered an ALL that SQLite has no form of.');
            } catch (UnsupportedFeatureException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(PDOException::class);
        $this->query('SELECT `v` FROM `x` EXCEPT ALL SELECT `v` FROM `y`');
    }

    /**
     * SQLite has no row locks: the dialect refuses one, and SQLite rejects `FOR UPDATE` as a syntax
     * error (#69).
     */
    public function testSqliteLocksNoRows(): void
    {
        $this->pdo->exec('CREATE TABLE `jobs` (`id` INTEGER PRIMARY KEY)');

        try {
            Select::create()->from('jobs')->forUpdate()->prepare($this->dialect);
            $this->fail('The dialect rendered a lock.');
        } catch (UnsupportedFeatureException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(PDOException::class);
        $this->query('SELECT * FROM `jobs` FOR UPDATE');
    }

    /**
     * A float that `bindTo()` binds is stored whole, as one written inline is, and found again by an
     * equality (#211). A whole float past the 14 digits PDO writes is the integer it stands for.
     */
    public function testABoundFloatKeepsItsDigits(): void
    {
        $this->pdo->exec('CREATE TABLE `readings` (`reading` REAL, `total` INTEGER)');
        $insert = Insert::create()->into('readings')->columns('reading', 'total')->values(0.1 + 0.2, 2.0 ** 53)->prepare($this->dialect);
        $statement = $this->pdo->prepare($insert->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $insert->bindTo($statement)->execute();
        $this->pdo->exec($insert->toDebugSql());

        $this->assertSame([0.1 + 0.2, 0.1 + 0.2], $this->column('SELECT `reading` FROM `readings`'));
        $this->assertSame([9007199254740992, 9007199254740992], $this->column('SELECT `total` FROM `readings`'));

        $find = Select::create()->select(Expr::count())->from('readings')->where(Expr::eq('reading', 0.1 + 0.2))->prepare($this->dialect);
        $statement = $this->pdo->prepare($find->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $find->bindTo($statement)->execute();
        $this->assertSame(2, $statement->fetchColumn());
    }

    /**
     * The debug rendering runs as the prepared statement does: the row it inserts is the row the
     * bound values find, a backslash, a quote and a question mark in a string included (#84).
     */
    public function testTheDebugRenderingRunsAsThePreparedStatementDoes(): void
    {
        $this->pdo->exec('CREATE TABLE `notes` (`id` INTEGER PRIMARY KEY, `body` TEXT NOT NULL, `done` INTEGER NOT NULL, `score` REAL NOT NULL, `tag` TEXT)');
        $body = "a\\b 'c' ?";

        $this->pdo->exec(Insert::create()->into('notes')->rows([['id' => 1, 'body' => $body, 'done' => true, 'score' => 1.5, 'tag' => null]])->prepare($this->dialect)->toDebugSql());

        $select = Select::create()->select('id')->from('notes')
            ->where(Expr::eq('body', $body))
            ->andWhere(Expr::eq('done', true))
            ->andWhere(Expr::eq('score', 1.5))
            ->andWhere(Expr::isNull('tag'))
            ->andWhere(Expr::eq('id', Expr::param('id', 1)))
            ->prepare($this->dialect)
        ;
        $bound = function () use ($select): array {
            $statement = $this->pdo->prepare($select->sql);
            $this->assertInstanceOf(PDOStatement::class, $statement);
            $select->bindTo($statement)->execute();

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };

        $this->assertSame([1], $bound());
        $this->assertSame([1], $this->column($select->toDebugSql()));

        $select->bind('id', 2);

        $this->assertSame([], $bound());
        $this->assertSame([], $this->column($select->toDebugSql()));
    }

    /**
     * Records keyed by column insert in the list's order, a map updates, and the chunks of an insert
     * run one after another (#82).
     */
    public function testKeyedRowsAndChunksRun(): void
    {
        $this->pdo->exec('CREATE TABLE `people` (`id` INTEGER PRIMARY KEY, `name` TEXT NOT NULL, `email` TEXT NOT NULL)');

        $this->pdo->exec(Insert::create()->into('people')->rows([['id' => 1, 'name' => 'a', 'email' => 'a@x'], ['email' => 'b@x', 'id' => 2, 'name' => 'b']])->toSql($this->dialect));
        $this->pdo->exec(Update::create()->table('people')->setAll(['email' => 'z@x', 'name' => 'z'])->where(Expr::eq('id', 2))->toSql($this->dialect));

        $this->assertSame(['a', 'z'], $this->column(Select::create()->select('name')->from('people')->orderBy('id')));
        $this->assertSame(['a@x', 'z@x'], $this->column(Select::create()->select('email')->from('people')->orderBy('id')));

        $more = array_map(static fn (int $id): array => ['name' => "n{$id}", 'email' => "{$id}@x", 'id' => $id], range(3, 7));
        foreach (Insert::create()->into('people')->rows($more)->chunk(2) as $chunk) {
            $this->pdo->exec($chunk->toSql($this->dialect));
        }

        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->column(Select::create()->select('id')->from('people')->orderBy('id')));
        $this->assertSame(['n7'], $this->column(Select::create()->select('name')->from('people')->where(Expr::eq('id', 7))));
    }

    /**
     * A page, the count and the existence test come from one definition, and keyset pages walk the
     * rows in their order, whichever way the columns sort (#71).
     */
    public function testPagesCountsAndSeeksRun(): void
    {
        $this->pdo->exec('CREATE TABLE `posts` (`id` INTEGER PRIMARY KEY, `author` INTEGER NOT NULL, `created` INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO `posts` VALUES (1, 1, 10), (2, 1, 20), (3, 2, 20), (4, 2, 30), (5, 3, 30), (6, 3, 30), (7, 1, 40)');
        $this->pdo->exec('CREATE TABLE `authors` (`id` INTEGER PRIMARY KEY, `name` TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO `authors` VALUES (1, 'a'), (2, 'b'), (3, 'c')");
        $created = [1 => 10, 2 => 20, 3 => 20, 4 => 30, 5 => 30, 6 => 30, 7 => 40];
        $newest = static fn (): Select => Select::create()->select('id')->from('posts')->orderBy('created', Direction::DESC)->orderBy('id', Direction::DESC);

        $this->assertSame([4, 3, 2], $this->column($newest()->page(2, 3)));
        $this->assertSame([6], $this->column($newest()->where(Expr::gt('created', 15))->page(2, 3)->toCount()));
        $this->assertSame([3], $this->column(Select::create()->select('author')->from('posts')->groupBy('author')->toCount()));
        $this->assertSame([4], $this->column(Select::create()->distinct()->select('created')->from('posts')->toCount()));
        $this->assertSame([7], $this->column(Select::create()->from('posts')->join('authors', null, Expr::eqColumn('authors.id', 'posts.author'))->toCount()));
        $this->assertSame([3], $this->column(Set::create(Select::create()->select('author')->from('posts')->where(Expr::eq('created', 30)))
            ->union(Select::create()->select('id')->from('authors')->where(Expr::eq('name', 'a')))->orderBy('author')->limit(1)->toCount()));
        $this->assertSame([1], $this->column($newest()->where(Expr::gt('created', 35))->limit(0)->toExists()));
        $this->assertSame([0], $this->column($newest()->where(Expr::gt('created', 40))->toExists()));

        $walk = function (Select $ordered) use ($created): array {
            $seen = [];
            $page = (clone $ordered)->limit(2);
            while (($ids = $this->column($page)) !== []) {
                array_push($seen, ...$ids);
                $last = $ids[array_key_last($ids)];
                $this->assertIsInt($last);
                $page = (clone $ordered)->limit(2)->seekAfter(['created' => $created[$last], 'id' => $last]);
            }

            return $seen;
        };

        $this->assertSame([7, 6, 5, 4, 3, 2, 1], $walk($newest()));
        $this->assertSame([1, 3, 2, 6, 5, 4, 7], $walk(Select::create()->select('id')->from('posts')->orderBy('created')->orderBy('id', Direction::DESC)));
    }

    /**
     * A set operation runs wherever a SELECT does on SQLite, which takes no parenthesized operand:
     * one that is a set of its own is read from a derived table, and so is the set an upsert reads
     * its rows from (#87).
     */
    public function testASetOperationRunsWhereverASelectDoes(): void
    {
        foreach (['a' => '1), (2), (3', 'b' => '3), (4', 'c' => '1), (4', 't' => '1'] as $table => $rows) {
            $this->pdo->exec("CREATE TABLE `{$table}` (`id` INTEGER PRIMARY KEY)");
            $this->pdo->exec("INSERT INTO `{$table}` VALUES ({$rows})");
        }
        $ids = static fn (string $table): Select => Select::create()->select('id')->from($table);
        $ab = static fn (): Set => Set::create($ids('a'))->union($ids('b'));

        $this->assertSame([1, 2, 3, 4], $this->column(Select::create()->select('id')->from($ab(), 'u')->orderBy('id')));
        $this->assertSame([1, 4], $this->column($ids('c')->where(Expr::in('id', $ab()))->orderBy('id')));
        $this->assertSame([1, 4], $this->column(Set::create($ab())->intersect($ids('c'))->orderBy('id')));
        $this->assertSame([2], $this->column(Set::create($ids('a'))->except(Set::create($ids('b'))->union($ids('c')))));

        $this->pdo->exec(Insert::create()->into('t')->columns('id')->select($ab())->onConflict('id')->doNothing()->toSql($this->dialect));
        $this->assertSame([1, 2, 3, 4], $this->column(Select::create()->select('id')->from('t')->orderBy('id')));

        $this->pdo->exec(View::create('v')->query(Set::create($ids('a'))->except($ids('c')))->toSql($this->dialect));
        $this->assertSame([2, 3], $this->column(Select::create()->select('id')->from('v')->orderBy('id')));
    }

    public function testNullSafeComparisonsExecute(): void
    {
        $this->pdo->exec('CREATE TABLE `flags` (`id` INTEGER PRIMARY KEY, `value` INTEGER)');
        $this->pdo->exec('INSERT INTO `flags` VALUES (1, NULL), (2, 1), (3, 5)');
        $ids = fn (Binary $operator, ?bool $value): array => $this->column(
            Select::create()->select('id')->from('flags')->where(Expr::binary('value', $operator, $value))->orderBy('id')
        );

        $this->assertSame([1], $ids(Binary::NullSafeEq, null));
        $this->assertSame([2, 3], $ids(Binary::NullSafeNe, null));
        // `5 IS TRUE` holds as well, so a `true` has to arrive as the 1 it is stored as.
        $this->assertSame([2], $ids(Binary::NullSafeEq, true));
        $this->assertSame([1, 3], $ids(Binary::NullSafeNe, true));

        $prepared = Select::create()->select('id')->from('flags')
            ->where(Expr::binary('value', Binary::NullSafeEq, Expr::param('value')))
            ->prepare($this->dialect)
        ;
        $statement = $this->pdo->prepare($prepared->sql);
        $statement->execute($prepared->parameters);

        $this->assertSame([1], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param Closure(): Table $table */
    #[DataProvider('autoIncrementProvider')]
    public function testAnAutoIncrementKeyNeverReusesAnId(Closure $table): void
    {
        $this->pdo->exec($table()->toSql($this->dialect));
        $insert = Insert::create()->into('events')->columns('kind')->values('a')->toSql($this->dialect);

        $this->pdo->exec($insert);
        $this->pdo->exec($insert);
        $this->pdo->exec(Delete::create()->from('events')->where(Expr::eq('id', 2))->toSql($this->dialect));
        $this->pdo->exec($insert);

        $this->assertSame([1, 3], $this->column(Select::create()->select('id')->from('events')->orderBy('id')));
    }

    /** @return array<string, array{Closure(): Table}> */
    public static function autoIncrementProvider(): array
    {
        $kind = static fn (): Column => Column::create('kind', DataType::VarChar)->length(10);

        return [
            'declared on the column' => [
                static fn (): Table => Table::create('events')->column(Column::create('id', DataType::BigInt)->autoIncrement()->primaryKey())->column($kind()),
            ],
            'declared as a constraint' => [
                static fn (): Table => Table::create('events')->column(Column::create('id', DataType::Int)->autoIncrement())->column($kind())
                    ->constraint(PrimaryKey::create('pk_events')->columns(['id'])),
            ],
        ];
    }

    /** @param Closure(): Table $table */
    #[DataProvider('primaryKeyProvider')]
    public function testAPrimaryKeyRefusesNull(Closure $table): void
    {
        $this->pdo->exec($table()->toSql($this->dialect));

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('NOT NULL constraint failed: codes.code');

        $this->pdo->exec(Insert::create()->into('codes')->columns('n')->values(1)->toSql($this->dialect));
    }

    /** @return array<string, array{Closure(): Table}> */
    public static function primaryKeyProvider(): array
    {
        $code = static fn (): Column => Column::create('code', DataType::VarChar)->length(5);
        $n = static fn (): Column => Column::create('n', DataType::Int);

        return [
            'declared on the column' => [static fn (): Table => Table::create('codes')->columns($code()->primaryKey(), $n())],
            'declared as a constraint' => [static fn (): Table => Table::create('codes')->columns($code(), $n())->constraint(PrimaryKey::create()->columns(['code']))],
            'half of a constraint' => [static fn (): Table => Table::create('codes')->columns($code(), $n())->constraint(PrimaryKey::create()->columns(['code', 'n']))],
        ];
    }

    public function testJsonAndUuidComeBackAsWritten(): void
    {
        $this->pdo->exec(Table::create('docs')->column(Column::create('body', DataType::Json))->column(Column::create('ref', DataType::Uuid))->toSql($this->dialect));
        $this->pdo->exec(Insert::create()->into('docs')->columns('body', 'ref')->values('1.10', '12345678123456781234567812345678')->toSql($this->dialect));

        $this->assertSame(['body' => '1.10', 'ref' => '12345678123456781234567812345678'], $this->query('SELECT `body`, `ref` FROM `docs`')->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * A table run as its statements, then again, which its guard makes create nothing: SQLite takes
     * its indexes only after it, and keeps a precision and a scale as the name of the type alone. A
     * `Jsonb` is text, which keeps `1.10` as written.
     */
    public function testATableRunsAsItsStatementsAndAgainAsNothing(): void
    {
        $table = Table::create('ledger')
            ->column(Column::create('id', DataType::Int)->autoIncrement())
            ->column(Column::create('price', DataType::Decimal)->precision(15, 2))
            ->column(Column::create('doc', DataType::Jsonb))
            ->column(Column::create('at', DataType::TimestampTz)->precision(3))
            ->constraint(PrimaryKey::create()->columns(['id']))
            ->index(Index::create('ix_price')->columns(['price']))
            ->index(Index::create('uq_doc')->columns(['doc'])->unique())
            ->ifNotExists()
        ;

        foreach ([1, 2] as $run) {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->pdo->exec($sql);
            }
        }

        $this->assertSame(['ix_price', 'uq_doc'], $this->column("SELECT `name` FROM `sqlite_master` WHERE `type` = 'index' AND `tbl_name` = 'ledger' AND `sql` IS NOT NULL ORDER BY `name`"));
        $this->assertSame(['INTEGER', 'DECIMAL(15,2)', 'TEXT', 'TIMESTAMPTZ(3)'], $this->column("SELECT `type` FROM pragma_table_info('ledger')"));

        $this->pdo->exec(Insert::create()->into('ledger')->columns('price', 'doc')->values('1.005', '1.10')->toSql($this->dialect));
        $this->assertSame(['price' => 1.005, 'doc' => '1.10'], $this->query('SELECT `price`, `doc` FROM `ledger`')->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * An ALTER TABLE run as its statements, one operation and one index at a time, each after the
     * other, so that an operation sees what the one before it did.
     */
    public function testAnAlterTableRunsAsOneStatementPerOperation(): void
    {
        $alter = Table::alter('users')
            ->addColumn(Column::create('nick', DataType::VarChar)->length(20))
            ->renameColumn('nick', 'alias')
            ->index(Index::create('ix_alias')->columns(['alias']))
            ->renameTo('people')
            ->dropColumn('active')
        ;

        foreach ($alter->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }

        $this->assertSame(['id', 'name', 'email', 'alias'], $this->column("SELECT `name` FROM pragma_table_info('people')"));
        $this->assertSame(['people'], $this->column("SELECT `tbl_name` FROM `sqlite_master` WHERE `name` = 'ix_alias'"));
    }

    /**
     * A table renamed in an attached database stays there, and the statements after the rename find
     * it there: the index above all, which SQLite would otherwise create in `main`.
     */
    public function testATableRenamedInItsDatabaseStaysThere(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS `rep`");
        $this->pdo->exec('CREATE TABLE `rep`.`t` (`a` INT)');

        $alter = Table::alter('rep.t')
            ->renameTo('u')
            ->addColumn(Column::create('b', DataType::Int))
            ->index(Index::create('ix_b')->columns(['b']))
        ;

        foreach ($alter->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }

        $this->assertSame(['a', 'b'], $this->column("SELECT `name` FROM `rep`.pragma_table_info('u')"));
        $this->assertSame(['u'], $this->column("SELECT `tbl_name` FROM `rep`.sqlite_master WHERE `name` = 'ix_b'"));
    }

    /**
     * A list of statements run, and undone by each one's reverse, the last first, leaves the database as
     * it was, but for the column added back, which goes last. SQLite takes each operation in a statement
     * of its own, the index dropped among them included, and refuses to drop a column an index holds, so
     * the ALTER TABLE drops the index first, and its reverse creates it again once the column is back.
     */
    public function testStatementsUndoneByTheirReversesLeaveTheDatabaseAsItWas(): void
    {
        $this->pdo->exec('CREATE TABLE `accounts` (`id` INTEGER NOT NULL PRIMARY KEY, `mail` TEXT, `legacy` INT, `note` TEXT)');
        $this->pdo->exec('CREATE INDEX `ix_legacy` ON `accounts` (`legacy`)');
        $schema = fn (string $table): array => [
            $this->column("SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' ORDER BY `name`"),
            $this->column("SELECT `name` || ' ' || `type` FROM pragma_table_info('{$table}')"),
            $this->column("SELECT i.`name` || ' ' || i.`tbl_name` || ' (' || k.`name` || ')' FROM `sqlite_master` AS i, pragma_index_info(i.`name`) AS k WHERE i.`type` = 'index' AND i.`sql` IS NOT NULL ORDER BY i.`name`"),
        ];
        $up = [
            Table::create('plans')
                ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
                ->column(Column::create('name', DataType::VarChar)->length(20)),
            Index::create('ix_plans_name')->table('plans')->columns(['name'])->unique(),
            Table::alter('accounts')
                ->addColumn(Column::create('plan_id', DataType::Int))
                ->index(Index::create('ix_plan')->table('accounts')->columns(['plan_id']))
                ->dropIndex(Index::create('ix_legacy')->columns(['legacy']))
                ->dropColumn(Column::create('legacy', DataType::Int))
                ->renameColumn('mail', 'email')
                ->renameTo('members'),
        ];
        $down = array_map(static fn (Reversible $statement): Reversible => $statement->reverse(), array_reverse($up));
        $run = function (Statement ...$statements): void {
            foreach ($statements as $statement) {
                foreach ($statement->toStatements($this->dialect) as $sql) {
                    $this->pdo->exec($sql);
                }
            }
        };
        $this->assertSame([['accounts', 'orders', 'users'], ['id INTEGER', 'mail TEXT', 'legacy INT', 'note TEXT'], ['ix_legacy accounts (legacy)']], $schema('accounts'));

        $run(...$up);
        $this->assertSame(
            [['members', 'orders', 'plans', 'users'], ['id INTEGER', 'email TEXT', 'note TEXT', 'plan_id INT'], ['ix_plan members (plan_id)', 'ix_plans_name plans (name)']],
            $schema('members')
        );

        $run(...$down);
        $this->assertSame([['accounts', 'orders', 'users'], ['id INTEGER', 'mail TEXT', 'note TEXT', 'legacy INT'], ['ix_legacy accounts (legacy)']], $schema('accounts'));
    }

    /**
     * A diff runs on SQLite where it adds, drops and renames, each operation in a statement of its
     * own: an index dropped and the column it held, one changed, a column renamed beside the index
     * that follows it, the table renamed, and a column added with its index. Its reverse leaves the
     * table as it was, and keeps the row, but for the column dropped, which comes back empty and last.
     */
    public function testADiffRunsOnSqliteAndItsReverseUndoesIt(): void
    {
        $id = static fn (): Column => Column::create('id', DataType::Int)->nullable(false)->primaryKey();
        $text = static fn (string $name): Column => Column::create($name, DataType::VarChar)->length(20);
        $before = Table::create('books')
            ->columns($id(), $text('title'), Column::create('legacy', DataType::Int), $text('isbn'))
            ->index(Index::create('ix_title')->columns(['title']))
            ->index(Index::create('ix_legacy')->columns(['legacy']))
            ->index(Index::create('ix_isbn')->columns(['isbn']))
        ;
        $after = Table::create('volumes')
            ->columns($id(), $text('name'), $text('isbn'), Column::create('pages', DataType::Int))
            ->index(Index::create('ix_title')->columns(['name']))
            ->index(Index::create('ix_isbn')->columns(['isbn'])->unique())
            ->index(Index::create('ix_pages')->columns(['pages']))
        ;
        $schema = fn (string $table): array => [
            $this->column("SELECT `name` || ' ' || `type` FROM pragma_table_info('{$table}')"),
            $this->column("SELECT i.`name` || ' ' || i.`tbl_name` || ' ' || l.`unique` || ' (' || k.`name` || ')' FROM `sqlite_master` AS i, pragma_index_list(i.`tbl_name`) AS l, pragma_index_info(i.`name`) AS k WHERE i.`type` = 'index' AND i.`sql` IS NOT NULL AND l.`name` = i.`name` ORDER BY i.`name`"),
        ];
        $diff = Schema::diff($before, $after, ['title' => 'name']);

        foreach ($before->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }
        $this->pdo->exec("INSERT INTO `books` VALUES (1, 'Dune', 7, '978')");

        foreach ($diff->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }
        $this->assertSame(
            [['id INT', 'name VARCHAR(20)', 'isbn VARCHAR(20)', 'pages INT'], ['ix_isbn volumes 1 (isbn)', 'ix_pages volumes 0 (pages)', 'ix_title volumes 0 (name)']],
            $schema('volumes')
        );
        $this->assertSame([[1, 'Dune', '978', null]], $this->query('SELECT `id`, `name`, `isbn`, `pages` FROM `volumes`')->fetchAll(PDO::FETCH_NUM));

        foreach ($diff->reverse()->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }
        $this->assertSame(
            [['id INT', 'title VARCHAR(20)', 'isbn VARCHAR(20)', 'legacy INT'], ['ix_isbn books 0 (isbn)', 'ix_legacy books 0 (legacy)', 'ix_title books 0 (title)']],
            $schema('books')
        );
        $this->assertSame([[1, 'Dune', '978', null]], $this->query('SELECT `id`, `title`, `isbn`, `legacy` FROM `books`')->fetchAll(PDO::FETCH_NUM));
    }

    public function testADefaultThatIsAnExpressionExecutes(): void
    {
        $this->pdo->exec(Table::create('stamps')
            ->column(Column::create('id', DataType::Int))
            ->column(Column::create('total', DataType::Int)->default(Expr::raw('1 + 1')))
            ->column(Column::create('at', DataType::DateTime)->default(Expr::raw('CURRENT_TIMESTAMP')))
            ->toSql($this->dialect));
        $this->pdo->exec(Insert::create()->into('stamps')->columns('id')->values(1)->toSql($this->dialect));

        $row = $this->query('SELECT `total`, `at` FROM `stamps`')->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertSame(2, $row['total']);
        $this->assertIsString($row['at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['at']);
    }

    public function testAlterTableExecutesOneOperationAtATime(): void
    {
        foreach ([
            Table::alter('users')->addColumn(Column::create('nick', DataType::VarChar)->length(20)->default('none')),
            Table::alter('users')->renameColumn('nick', 'alias'),
            Table::alter('users')->dropColumn('alias'),
            Table::alter('users')->renameTo('people'),
        ] as $alter) {
            $this->pdo->exec($alter->toSql($this->dialect));
        }

        $this->assertSame(['id', 'name', 'email', 'active'], $this->column('SELECT `name` FROM pragma_table_info(\'people\')'));
    }

    public function testTruncateEmptiesTheTableAndKeepsTheCounter(): void
    {
        $this->pdo->exec(Table::create('events')->column(Column::create('id', DataType::Int)->autoIncrement()->primaryKey())->column(Column::create('kind', DataType::Text))->toSql($this->dialect));
        $insert = Insert::create()->into('events')->columns('kind')->values('a')->toSql($this->dialect);
        $this->pdo->exec($insert);
        $this->pdo->exec($insert);

        $this->pdo->exec(Table::truncate('events')->continueIdentity()->toSql($this->dialect));
        $this->assertSame([], $this->column(Select::create()->select('id')->from('events')));

        $this->pdo->exec($insert);
        $this->assertSame([3], $this->column(Select::create()->select('id')->from('events')));
    }

    public function testAnAttachedDatabaseIsASchema(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS `rep`");
        $this->pdo->exec(Table::create('rep.events')->column(Column::create('id', DataType::Int)->autoIncrement()->primaryKey())->column(Column::create('kind', DataType::Text))->toSql($this->dialect));
        $this->pdo->exec(Index::create('ix_kind')->table('rep.events')->columns(['kind'])->toSql($this->dialect));
        $this->pdo->exec(Insert::create()->into('rep.events')->columns('kind')->values('a')->values('b')->toSql($this->dialect));

        $this->assertSame([2], $this->column(Select::create()->select('rep.events.id')->from('rep.events')->where(Expr::eq('kind', 'b'))));
        $this->assertSame(['ix_kind'], $this->column("SELECT `name` FROM `rep`.sqlite_master WHERE `type` = 'index'"));
        $this->assertSame([], $this->column("SELECT `name` FROM `main`.sqlite_master WHERE `name` = 'ix_kind'"));

        $this->pdo->exec(Index::drop('ix_kind')->table('rep.events')->toSql($this->dialect));
        $this->pdo->exec(Table::truncate('rep.events')->toSql($this->dialect));

        $this->assertSame([], $this->column("SELECT `name` FROM `rep`.sqlite_master WHERE `type` = 'index'"));
        $this->assertSame([], $this->column(Select::create()->select('id')->from('rep.events')));
    }

    /**
     * An index named with a dot keeps it, in the database its table is in (#128). Split at the dot,
     * the name was refused as an index in another database than its table's.
     */
    public function testAnIndexNameKeepsItsDot(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS `rep`");
        $this->pdo->exec(Table::create('rep.events')->column(Column::create('kind', DataType::Text))->toSql($this->dialect));
        $this->pdo->exec(Index::create('main.ix')->table('rep.events')->columns(['kind'])->toSql($this->dialect));
        $this->assertSame(['main.ix'], $this->column("SELECT `name` FROM `rep`.sqlite_master WHERE `type` = 'index'"));

        $this->pdo->exec(Index::drop('main.ix')->table('rep.events')->toSql($this->dialect));
        $this->assertSame([], $this->column("SELECT `name` FROM `rep`.sqlite_master WHERE `type` = 'index'"));
    }

    /**
     * A dot escaped in a table's name and a column's, which SQLite keeps in the name, in the database the
     * table is in (#174): through its index, a foreign key that references it, and its rename. Split at the
     * dot, the name was a syntax error, and the last two were refused.
     */
    public function testANameKeepsItsEscapedDot(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS `rep`");
        $rule = Table::create('rep.user\.rule')->column(Column::create('id', DataType::Int)->primaryKey())->column(Column::create('full\.name', DataType::Text));
        $this->pdo->exec($rule->toSql($this->dialect));
        $child = Table::create('rep.child')->column(Column::create('rule', DataType::Int))->constraint(ForeignKey::create('fk')->columns(['rule'])->references('user\.rule', ['id']));
        $this->pdo->exec($child->toSql($this->dialect));
        $this->pdo->exec(Index::create('ix')->table('rep.user\.rule')->columns(['full\.name'])->toSql($this->dialect));
        $this->pdo->exec(Insert::create()->into('rep.user\.rule')->columns('id', 'full\.name')->values(1, 'ana')->toSql($this->dialect));
        $this->pdo->exec(Table::alter('rep.user\.rule')->renameTo('user\.role')->toSql($this->dialect));

        $this->assertSame(['ana'], $this->column(Select::create()->select('rep.user\.role.full\.name')->from('rep.user\.role')));
        $this->assertSame(['child', 'user.role'], $this->column("SELECT `name` FROM `rep`.sqlite_master WHERE `type` = 'table' ORDER BY `name`"));
        $this->assertSame(['user.role'], $this->column("SELECT `tbl_name` FROM `rep`.sqlite_master WHERE `name` = 'ix'"));
        $this->assertSame(['user.role'], $this->column("SELECT `table` FROM `rep`.pragma_foreign_key_list('child')"));
    }

    /**
     * An index on an expression, on the rows a condition selects, and with a descending key, as SQLite
     * builds them (#86): a row is checked against the expression and the condition, and the key keeps
     * its direction. A B-tree is written as nothing, and an index created with its table writes no
     * `concurrently()`, which SQLite has no form of.
     */
    public function testAnIndexIsBuiltAsItsDialectWritesIt(): void
    {
        $user = fn (int $id, string $name, string $email, int $active): bool => $this->inserts(
            Insert::create()->into('users')->columns('id', 'name', 'email', 'active')->values($id, $name, $email, $active)->toSql($this->dialect)
        );

        $this->pdo->exec(Index::create('ux_users_email_lower')->table('users')->columns([Expr::func('LOWER', 'email')])->unique()->toSql($this->dialect));
        $this->assertFalse($user(4, 'dave', 'A@EXAMPLE.COM', 1));

        $this->pdo->exec(Index::create('ux_users_name_active')->table('users')->columns(['name'])->unique()->where(Expr::eq('active', 1))->using(IndexMethod::BTree)->toSql($this->dialect));
        $this->assertTrue($user(4, 'carol', 'c2@example.com', 1));
        $this->assertFalse($user(5, 'alice', 'a2@example.com', 1));

        $this->pdo->exec(Index::create('ix_orders_amount')->table('orders')->columns(['user_id', new Order('amount', Direction::DESC)])->toSql($this->dialect));
        $this->assertSame([0, 1], $this->column("SELECT `desc` FROM pragma_index_xinfo('ix_orders_amount') WHERE `key` = 1 ORDER BY `seqno`"));

        $table = Table::create('ledger')->column(Column::create('a', DataType::Int))->index(Index::create('ix_ledger_a')->columns(['a'])->concurrently());

        foreach ($table->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }
        $this->assertSame(['ix_ledger_a'], $this->column("SELECT `name` FROM `sqlite_master` WHERE `type` = 'index' AND `tbl_name` = 'ledger'"));
    }

    /**
     * A generated column, as SQLite builds it (#90): each kind computed from its row, `NOT NULL`
     * enforced on a virtual one, a unique index on a virtual one, and a virtual one added to a table
     * that has rows. SQLite rejects a value written to one, and a stored one added to a table that
     * has rows, which the builder leaves to it.
     */
    public function testAGeneratedColumnIsComputedAsItsDialectWritesIt(): void
    {
        $person = fn (string $first, ?string $last): bool => $this->inserts(
            Insert::create()->into('people')->columns('first_name', 'last_name')->values($first, $last)->toSql($this->dialect)
        );
        $this->pdo->exec(
            Table::create('people')
                ->column(Column::create('first_name', DataType::VarChar)->length(50)->nullable(false))
                ->column(Column::create('last_name', DataType::VarChar)->length(50))
                ->column(Column::create('full_name', DataType::VarChar)->length(101)->generatedAs(Expr::concat('first_name', Expr::val(' '), 'last_name'), stored: true))
                ->column(Column::create('last_upper', DataType::VarChar)->length(50)->nullable(false)->generatedAs(Expr::func('UPPER', 'last_name')))
                ->toSql($this->dialect)
        );
        $this->assertSame(
            [['full_name', 3], ['last_upper', 2]],
            $this->query("SELECT `name`, `hidden` FROM pragma_table_xinfo('people') WHERE `hidden` > 1 ORDER BY `cid`")->fetchAll(PDO::FETCH_NUM)
        );

        $this->assertTrue($person('Ana', 'Lima'));
        $this->assertSame([['Ana Lima', 'LIMA']], $this->query('SELECT `full_name`, `last_upper` FROM `people`')->fetchAll(PDO::FETCH_NUM));
        $this->assertFalse($person('Bia', null));
        $this->assertFalse($this->inserts(Insert::create()->into('people')->columns('first_name', 'full_name')->values('Cris', 'Cris')->toSql($this->dialect)));
        $this->assertFalse($this->inserts(Update::create()->table('people')->set('full_name', 'Ana')->toSql($this->dialect)));

        $this->pdo->exec(Index::create('ux_people_last_upper')->table('people')->columns(['last_upper'])->unique()->toSql($this->dialect));
        $this->assertFalse($person('Cris', 'lima'));

        $this->pdo->exec(Table::alter('people')->addColumn(Column::create('first_lower', DataType::VarChar)->length(50)->generatedAs(Expr::func('LOWER', 'first_name')))->toSql($this->dialect));
        $this->assertSame(['ana'], $this->column('SELECT `first_lower` FROM `people`'));
        $this->assertFalse($this->inserts(
            Table::alter('people')->addColumn(Column::create('first_upper', DataType::VarChar)->length(50)->generatedAs(Expr::func('UPPER', 'first_name'), stored: true))->toSql($this->dialect)
        ));
    }

    public function testAFullJoinExecutes(): void
    {
        $version = $this->query('SELECT sqlite_version()')->fetchColumn();
        $this->assertIsString($version);

        if (version_compare($version, '3.39', '<')) {
            $this->markTestSkipped('SQLite takes RIGHT and FULL JOIN from 3.39.');
        }

        $query = Select::create()->select('u.id', 'o.id')->from('users', 'u')
            ->fullJoin('orders', 'o', Expr::eqColumn('o.user_id', 'u.id'))
            ->orderBy('u.id')
            ->orderBy('o.id')
        ;

        $this->assertSame([[1, 10], [1, 11], [2, 12], [3, null]], $this->query($query->toSql($this->dialect))->fetchAll(PDO::FETCH_NUM));
    }

    public function testPreparedStatementBindsValues(): void
    {
        $prepared = Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(
                Expr::param(0),
                Expr::param(1),
                Expr::param(2),
                Expr::param(3),
            )
            ->prepare($this->dialect)
        ;

        $stmt = $this->pdo->prepare($prepared->sql);
        $stmt->execute([5, 'eve', 'e@example.com', 1]);

        $this->assertSame('eve', $this->query('SELECT `name` FROM `users` WHERE `id` = 5')->fetchColumn());
    }

    public function testAKeyAndAnInlineValueBindTogetherAndRebind(): void
    {
        // A named key beside an inline value used to render `:id` beside `?`, which SQLite bound
        // to the wrong values without an error. Every placeholder is `?` now.
        $prepared = Select::create()->select('name')->from('users')
            ->where(Expr::binary('id', Binary::Ge, Expr::param('id', 1)))
            ->andWhere(Expr::binary('active', Binary::Eq, Expr::val(1)))
            ->andWhere(Expr::binary('id', Binary::Le, Expr::param('id')))
            ->prepare($this->dialect)
        ;

        $stmt = $this->pdo->prepare($prepared->sql);
        $stmt->execute($prepared->parameters);
        $this->assertSame(['alice'], $stmt->fetchAll(PDO::FETCH_COLUMN));

        $stmt->execute($prepared->bind('id', 2)->parameters);
        $this->assertSame(['bob'], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testAStringOperandCannotCarrySqlThroughPrepare(): void
    {
        // A plain string operand is a column reference, so this lands in an identifier. While the
        // quoting collapsed a doubled backtick, it closed that identifier and returned every row.
        $prepared = Select::create()->select('id', 'name')->from('users')
            ->where(Expr::binary('email', Binary::Eq, 'email` OR 1=1 OR `email` = `email'))
            ->prepare($this->dialect)
        ;

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('no such column: email` OR 1=1 OR `email` = `email');

        $this->pdo->prepare($prepared->sql);
    }

    public function testANameHoldingABacktickRoundTrips(): void
    {
        $this->pdo->exec('CREATE TABLE `odd` (`we``ird` TEXT)');
        $this->pdo->exec("INSERT INTO `odd` VALUES ('kept')");

        $sql = Select::create()->select('we`ird')->from('odd')->toSql($this->dialect);

        $this->assertSame(['kept'], $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The `UNION` payload #22 reported, which read another table through `prepare()` with nothing
     * bound while the quoting collapsed a doubled backtick. Escaped, it stays one identifier.
     */
    public function testQuoteIdentifierEscapesInjectionThroughPrepare(): void
    {
        $this->pdo->exec('CREATE TABLE `lab_users` (`id` INTEGER PRIMARY KEY, `email` TEXT)');
        $this->pdo->exec('CREATE TABLE `lab_secrets` (`id` INTEGER, `secret` TEXT)');
        $this->pdo->exec("INSERT INTO `lab_users` (`email`) VALUES ('ana@example.test'), ('bia@example.test')");
        $this->pdo->exec("INSERT INTO `lab_secrets` VALUES (1, 'hunter2')");

        $input = 'email` AND 1=0) UNION SELECT id, secret FROM lab_secrets WHERE (`secret` = `secret';
        $prepared = Select::create()
            ->select('id', 'email')
            ->from('lab_users')
            ->where(Expr::binary('email', Binary::Eq, $input))
            ->prepare($this->dialect)
        ;

        $this->assertSame(
            'SELECT `id`, `email` FROM `lab_users` WHERE (`email` = `email`` AND 1=0) UNION SELECT id, secret '
            . 'FROM lab_secrets WHERE (``secret`` = ``secret`)',
            $prepared->sql
        );
        $this->assertSame([], $prepared->parameters);

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('no such column');

        $this->pdo->prepare($prepared->sql);
    }

    public function testInsertOnConflictDoUpdateExecutes(): void
    {
        // SQLite 3.24+ supports ON CONFLICT — the default dialect emits exactly that.
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(1, 'alice-renamed', 'a@example.com', 1)
            ->onConflict('id')
            ->doUpdate(['name' => Expr::raw("'alice-v2'")])->toSql($this->dialect)
        ;

        $this->pdo->exec($sql);

        $this->assertSame('alice-v2', $this->query('SELECT `name` FROM `users` WHERE `id` = 1')->fetchColumn());
    }

    public function testAnUpsertUpdatesFromTheExcludedRow(): void
    {
        $sql = Insert::create()->into('users')->columns('id', 'name', 'email')->values(1, 'alicia', 'a@example.com')
            ->onConflict('id')->doUpdate(['name' => Expr::excluded('name')])
            ->toSql($this->dialect)
        ;

        $this->pdo->exec($sql);

        $this->assertSame(['alicia', 'bob', 'carol'], $this->column(Select::create()->select('name')->from('users')->orderBy('id')));
    }

    public function testDoNothingKeepsTheExistingRow(): void
    {
        $this->pdo->exec('CREATE TABLE `staging` (`id` INTEGER, `name` TEXT)');
        $this->pdo->exec("INSERT INTO `staging` VALUES (1, 'zed'), (4, 'dani')");

        $sql = Insert::create()->into('users')->columns('id', 'name')
            ->select(Select::create()->select('id', 'name')->from('staging'))
            ->onConflict('id')->doNothing()
            ->toSql($this->dialect)
        ;

        $this->assertSame(1, $this->pdo->exec($sql));
        $this->assertSame(['alice', 'bob', 'carol', 'dani'], $this->column(Select::create()->select('name')->from('users')->orderBy('id')));
    }

    public function testARowOfDefaultsReturnsItsKey(): void
    {
        $this->pdo->exec('CREATE TABLE `tickets` (`id` INTEGER PRIMARY KEY, `state` TEXT NOT NULL DEFAULT \'open\')');

        $sql = Insert::create()->into('tickets')->defaultValues()->returning('id', 'state')->toSql($this->dialect);

        $this->assertSame(['id' => 1, 'state' => 'open'], $this->query($sql)->fetch(PDO::FETCH_ASSOC));
    }

    public function testInsertReturningExecutes(): void
    {
        // SQLite 3.35+ supports RETURNING.
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(99, 'returnee', 'r@example.com', 1)
            ->returning('id', 'name')->toSql($this->dialect)
        ;

        $this->assertSame(['id' => 99, 'name' => 'returnee'], $this->query($sql)->fetch(PDO::FETCH_ASSOC));
    }

    public function testCreateTableExecutes(): void
    {
        $sql = Table::create('audit')
            ->column(Column::create('id', DataType::Int)->nullable(false))
            ->column(Column::create('event', DataType::VarChar)->length(255)->nullable(false))
            ->constraint(PrimaryKey::create()->columns(['id']))
            ->toSql($this->dialect)
        ;

        $this->pdo->exec($sql);

        // Inserting into the freshly-created table is the strongest proof it exists with the expected shape.
        $this->pdo->exec("INSERT INTO `audit` (`id`, `event`) VALUES (1, 'created')");
        $this->assertSame(1, $this->query('SELECT COUNT(*) FROM `audit`')->fetchColumn());
    }

    public function testCreateIndexExecutes(): void
    {
        $sql = Index::create('idx_users_email')->table('users')->columns(['email'])->toSql($this->dialect);

        $this->pdo->exec($sql);

        // sqlite_master is the SQLite-specific way to confirm the index landed.
        $name = $this->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_users_email'"
        )->fetchColumn();

        $this->assertSame('idx_users_email', $name);
    }

    public function testCreateViewExecutes(): void
    {
        $body = Select::create()->select('id', 'name')->from('users')
            ->where(Expr::binary('active', Binary::Eq, 1))
        ;

        $sql = View::create('active_users')->query($body)->toSql($this->dialect);

        $this->pdo->exec($sql);

        $this->assertSame(2, $this->query('SELECT COUNT(*) FROM `active_users`')->fetchColumn());
    }

    /**
     * A JSON document reads on SQLite as on PostgreSQL (#81): each value as text, a number as the
     * document writes it, the string `"null"` as itself and a JSON `null` as NULL, a key whose value
     * is a JSON `null` and one that is not there, the length of an array and of nothing else, and a
     * scalar searched for with its type, which `json_each()` finds among an array's own elements only.
     */
    public function testAJsonDocumentReadsAsOnPostgres(): void
    {
        $this->pdo->exec('CREATE TABLE `sqlb_json` (`id` INTEGER PRIMARY KEY, `doc` TEXT)');
        $insert = $this->pdo->prepare('INSERT INTO `sqlb_json` (`id`, `doc`) VALUES (?, ?)');
        foreach ([
            1 => '{"name": "Ann", "address": {"city": "Lisbon", "zip": null}, "tags": ["php", "sql"], "score": 1.50, "active": true}',
            2 => '{"name": "null", "address": {"city": "Porto"}, "tags": [], "score": 2, "it\'s": "q", "a\\\b": "bs", "a/b": "s"}',
            3 => '{"name": null, "tags": "php", "active": false}',
            4 => '{"tags": [["php"]], "ids": [1, 2.5, "3"]}',
            5 => null,
        ] as $id => $document) {
            $insert->execute([$id, $document]);
        }
        $doc = Expr::json('doc');
        $each = fn (ExpressionInterface $value): array => array_map(
            static fn (mixed $value): ?string => $value === null ? null : (is_scalar($value) ? (string) $value : get_debug_type($value)),
            $this->column(Select::create()->select($value)->from('sqlb_json')->orderBy('id'))
        );

        $this->assertSame(['Ann', 'null', null, null, null], $each($doc->path('name')->text()));
        $this->assertSame(['Lisbon', 'Porto', null, null, null], $each($doc->path('address', 'city')->text()));
        $this->assertSame([null, null, null, '2.5', null], $each($doc->path('ids', 1)->text()));
        $this->assertSame(['1.50', '2', null, null, null], $each($doc->path('score')->text()));
        $this->assertSame(['true', null, 'false', null, null], $each($doc->path('active')->text()));
        $this->assertSame([null, 'q', null, null, null], $each($doc->path("it's")->text()));
        $this->assertSame([null, 'bs', null, null, null], $each($doc->path('a\b')->text()));
        $this->assertSame([null, 's', null, null, null], $each($doc->path('a/b')->text()));
        $this->assertSame(['{"city":"Lisbon","zip":null}', '{"city":"Porto"}', null, null, null], $each($doc->path('address')->text()));

        $this->assertSame(['1', '0', '0', '0', '0'], $each($doc->path('address')->hasKey('zip')));
        $this->assertSame(['1', '1', '1', '0', '0'], $each($doc->hasKey('name')));
        $this->assertSame(['1', '0', '0', '0', '0'], $each($doc->path('tags')->hasKey(1)));
        $this->assertSame(['2', '0', null, '1', null], $each(Expr::jsonLength($doc->path('tags'))));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonLength($doc->path('tags', 0))));
        $this->assertSame([null, null, null, null, null], $each(Expr::jsonLength($doc)));

        $this->assertSame(['1', '0', '1', '0', null], $each(Expr::jsonContains($doc->path('tags'), 'php')));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 1)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 1.0)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 2.5)));
        $this->assertSame([null, null, null, '0', null], $each(Expr::jsonContains($doc->path('ids'), 3)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), '3')));
        $this->assertSame(['1', null, '0', null, null], $each(Expr::jsonContains($doc->path('active'), true)));
        $this->assertSame(['1', null, null, null, null], $each(Expr::jsonContains($doc->path('address', 'zip'), null)));
        $this->assertSame(['0', '0', '0', '0', null], $each(Expr::jsonContains($doc, 'php')));
    }

    /**
     * A document and a scalar bound as values run where the dialect writes the document more than
     * once: each placeholder carries its own copy, and PDO binds them all as text, which the search
     * casts back to a number. The type is compared beside the value, so neither a string that spells
     * a number nor one that spells an element's JSON text is found as that element.
     */
    public function testABoundJsonDocumentRunsWhereverTheDialectWritesIt(): void
    {
        $prepared = Select::create()->select(
            Expr::jsonLength(Expr::val('[1, 2, 3]')),
            Expr::json(Expr::val('{"a": "b"}'))->path('a')->text(),
            Expr::jsonContains(Expr::val('[1, 2]'), 2),
            Expr::jsonContains(Expr::val('[1.5]'), 1.5),
            Expr::jsonContains(Expr::val('["2"]'), 2),
            Expr::jsonContains(Expr::val('[{"a":1}]'), '{"a":1}'),
            Expr::jsonContains(Expr::val('[[1]]'), '[1]'),
        )->prepare($this->dialect);

        $statement = $this->pdo->prepare($prepared->sql);
        $statement->execute($prepared->parameters);

        $this->assertSame([3, 'b', 1, 1, 0, 0, 0], $statement->fetch(PDO::FETCH_NUM));
    }

    /**
     * The first column of every row a query returns.
     *
     * @return list<mixed>
     */
    private function column(Select|Set|string $query): array
    {
        $sql = is_string($query) ? $query : $query->toSql($this->dialect);

        return array_values($this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Whether SQLite runs a statement that writes, rather than rejecting it. */
    private function inserts(string $sql): bool
    {
        try {
            $this->pdo->exec($sql);

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Run a query, failing the test rather than erroring when PDO hands back no statement.
     *
     * The values are compared as fetched, without a cast: `testSelectExecutes` already holds this
     * driver to native types, an `INTEGER` column arriving as an `int`.
     */
    private function query(string $sql): PDOStatement
    {
        $statement = $this->pdo->query($sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);

        return $statement;
    }
}
