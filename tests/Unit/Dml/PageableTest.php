<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Pageable;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * A page of a statement's rows, its count and its existence test, from one definition (#71).
 *
 * @internal
 */
#[CoversTrait(Pageable::class)]
#[CoversClass(Select::class)]
#[CoversClass(Set::class)]
final class PageableTest extends TestCase
{
    public function testAPageSetsTheLimitAndTheOffset(): void
    {
        $query = Select::create()->select('id')->from('posts')->orderBy('id');

        $this->assertSame($query, $query->page(3, 20));
        $this->assertSame('SELECT `id` FROM `posts` ORDER BY `id` ASC LIMIT 20 OFFSET 40', (string) $query);
        $this->assertSame('SELECT `id` FROM `posts` ORDER BY `id` ASC LIMIT 20 OFFSET 0', (string) $query->page(1, 20));
        $this->assertSame('SELECT `id` FROM `posts` ORDER BY `id` ASC LIMIT 1 OFFSET 4', (string) $query->page(5, 1));
    }

    public function testASetTakesAPageOfItsResult(): void
    {
        $set = self::set();

        $this->assertSame($set, $set->page(2, 10));
        $this->assertSame('(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) ORDER BY `id` ASC LIMIT 10 OFFSET 10', (string) $set);
    }

    /** The last page an integer offset reaches is taken, and the one after it refused. */
    public function testThePageStopsAtTheLargestOffset(): void
    {
        $this->assertSame(PHP_INT_MAX - 1, Select::create()->page(intdiv(PHP_INT_MAX, 2) + 1, 2)->offset);
        $this->assertSame(PHP_INT_MAX - 1, Select::create()->page(PHP_INT_MAX, 1)->offset);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page would start past the largest offset an integer holds.');

        Select::create()->page(intdiv(PHP_INT_MAX, 2) + 2, 2);
    }

    #[DataProvider('invalidPages')]
    public function testAPageOrPageSizeBelowOneIsRefused(int $page, int $perPage, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Select::create()->page($page, $perPage);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function invalidPages(): iterable
    {
        yield 'page 0' => [0, 20, 'The page must be 1 or greater.'];

        yield 'a negative page' => [-1, 20, 'The page must be 1 or greater.'];

        yield 'no row on a page' => [1, 0, 'The page size must be 1 or greater.'];

        yield 'a negative page size' => [1, -5, 'The page size must be 1 or greater.'];
    }

    public function testTheCountReadsTheQueryWithoutItsPaging(): void
    {
        $query = Select::create()->select('id', 'title')->from('posts')->where(Expression::eq('published', true))
            ->orderBy('created_at')->page(3, 20)
        ;

        $count = $query->toCount();

        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT `id`, `title` FROM `posts` WHERE (`published` = TRUE)) AS `counted`',
            (string) $count
        );
        $this->assertSame(
            'SELECT `id`, `title` FROM `posts` WHERE (`published` = TRUE) ORDER BY `created_at` ASC LIMIT 20 OFFSET 40',
            (string) $query,
            'the query keeps its paging'
        );

        $query->where(Expression::eq('id', 1))->page(4, 20);

        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT `id`, `title` FROM `posts` WHERE (`published` = TRUE)) AS `counted`',
            (string) $count,
            'a later change to the query leaves the count alone'
        );
    }

    /** A GROUP BY counts its groups, and a DISTINCT its distinct rows. */
    public function testTheCountKeepsWhatDecidesTheRows(): void
    {
        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT `author` FROM `posts` GROUP BY `author` HAVING (COUNT(*) > 1)) AS `counted`',
            (string) Select::create()->select('author')->from('posts')->groupBy('author')->having(Expression::gt(Expression::count(), 1))->toCount()
        );
        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT DISTINCT `author` FROM `posts`) AS `counted`',
            (string) Select::create()->distinct()->select('author')->from('posts')->toCount()
        );
    }

    /**
     * A query that selects `*` is counted over `SELECT 1`, which has its rows and no two columns of
     * one name, unless it is DISTINCT, whose rows the columns decide.
     */
    public function testAQueryThatSelectsEveryColumnIsCountedOverOne(): void
    {
        $joined = Select::create()->from('posts', 'p')->join('authors', 'a', Expression::eqColumn('a.id', 'p.author'));

        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT 1 FROM `posts` AS `p` INNER JOIN `authors` AS `a` ON (`a`.`id` = `p`.`author`)) AS `counted`',
            (string) $joined->toCount()
        );
        $this->assertSame('SELECT * FROM `posts` AS `p` INNER JOIN `authors` AS `a` ON (`a`.`id` = `p`.`author`)', (string) $joined);
        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT DISTINCT * FROM `posts`) AS `counted`',
            (string) Select::create()->distinct()->from('posts')->toCount()
        );
    }

    public function testTheCountOfASetReadsItsResultWithoutItsPaging(): void
    {
        $limited = Select::create()->select('id')->from('c')->orderBy('id')->limit(5);
        $set = self::set()->union($limited)->page(2, 10);

        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) UNION (SELECT `id` FROM `c` ORDER BY `id` ASC LIMIT 5)) AS `counted`',
            (string) $set->toCount(),
            'an operand keeps its own ORDER BY and LIMIT'
        );
        $this->assertSame(
            'SELECT COUNT(*) AS `COUNT` FROM (SELECT `id` FROM `a` UNION SELECT `id` FROM `b`) AS `counted`',
            self::set()->page(2, 10)->toCount()->toSql(new SqliteDialect())
        );
        $this->assertSame(
            '(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) UNION (SELECT `id` FROM `c` ORDER BY `id` ASC LIMIT 5) ORDER BY `id` ASC LIMIT 10 OFFSET 10',
            (string) $set,
            'the set keeps its paging'
        );
    }

    public function testTheExistenceTestReadsTheQueryWithoutItsPaging(): void
    {
        $query = Select::create()->select('id')->from('posts')->where(Expression::eq('published', true))->orderBy('id')->page(9, 10);

        $this->assertSame(
            'SELECT EXISTS (SELECT `id` FROM `posts` WHERE (`published` = TRUE)) AS `EXISTS`',
            (string) $query->toExists()
        );
        $this->assertSame('SELECT EXISTS (SELECT 1 FROM `posts`) AS `EXISTS`', (string) Select::create()->from('posts')->limit(1)->toExists());
        $this->assertSame(
            'SELECT EXISTS ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) AS `EXISTS`',
            (string) self::set()->page(3, 10)->toExists()
        );
        $this->assertSame('SELECT `id` FROM `posts` WHERE (`published` = TRUE) ORDER BY `id` ASC LIMIT 10 OFFSET 80', (string) $query);
    }

    /**
     * Counting and checking for rows read them without the lock, as without the order and the page:
     * neither result is a row to update (#69).
     */
    public function testCountingAndCheckingLeaveTheLockOut(): void
    {
        $query = Select::create()->from('jobs')->where(Expression::isNull('taken_at'))->forUpdate()->skipLocked();

        $this->assertSame('SELECT COUNT(*) AS `COUNT` FROM (SELECT 1 FROM `jobs` WHERE (`taken_at` IS NULL)) AS `counted`', (string) $query->toCount());
        $this->assertSame('SELECT EXISTS (SELECT 1 FROM `jobs` WHERE (`taken_at` IS NULL)) AS `EXISTS`', (string) $query->toExists());
        $this->assertSame('SELECT * FROM `jobs` WHERE (`taken_at` IS NULL) FOR UPDATE SKIP LOCKED', (string) $query);
    }

    /**
     * A count over DISTINCT ON counts its groups: the copy keeps the DISTINCT ON and drops the ORDER BY,
     * which only chooses the row a group keeps, and selects `1` in place of `*`, as one row of each
     * group is still kept (#89).
     */
    public function testCountingDistinctOnCountsItsGroups(): void
    {
        $query = Select::create()->distinctOn('customer_id')->from('orders')->orderBy('customer_id')->orderBy('id');

        $this->assertSame('SELECT COUNT(*) AS `COUNT` FROM (SELECT DISTINCT ON (`customer_id`) 1 FROM `orders`) AS `counted`', (string) $query->toCount());
    }

    /** Two queries combined, ordered by their one column. */
    private static function set(): Set
    {
        return Set::create(Select::create()->select('id')->from('a'))
            ->union(Select::create()->select('id')->from('b'))
            ->orderBy('id')
        ;
    }
}
