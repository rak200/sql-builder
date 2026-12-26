<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Operator\Math;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\SqlBuilder\Tests\Fixtures\Status;
use UnexpectedValueException;

/**
 * Statements executed on MariaDB and PostgreSQL, with PDO preparing on the server and emulating it.
 *
 * #22 and #29 found defects that showed only when a statement ran: a placeholder PostgreSQL received
 * without its value, a key reused under MariaDB's native prepares, a named and a positional
 * placeholder in one statement, a request string that closed its identifier. SQLite, the one engine
 * {@see PdoSmokeTest} runs against, shows none of them, and the unit suite compares strings.
 *
 * Each case renders with the dialect {@see Dialect::fromPdo()} gives for the server it runs on, at
 * the server's version, so that what a version of an engine runs is decided where it runs (#73).
 *
 * An engine's DSN is read from `TEST_MARIADB_DSN` or `TEST_POSTGRES_DSN`, and its account from
 * `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD`. A case skips without its DSN, which is right on
 * a machine with no engines; the pipeline's database job exports all four, runs this group alone,
 * and fails on a skip. Every table a case writes is temporary, so a run leaves nothing behind in the
 * database it is pointed at.
 *
 * @internal
 */
#[CoversNothing] // what the cases render is the unit suite's to cover; these prove that it executes
#[Group('database')]
final class EngineTest extends TestCase
{
    private PDO $pdo;

    private Dialect $dialect;

    /** The character that quotes an identifier on the engine the case runs on. */
    private string $quote;

    /**
     * Positional values, the ones #22 found PostgreSQL receiving as NULL, written and read back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testValuesBindInAnInsertAnUpdateAndASelect(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(1, $this->change(
            Insert::create()->into('users')->columns('id', 'email')->values(4, 'dan@example.test')
                ->prepare($this->dialect)
        ));
        $this->assertSame(1, $this->change(
            Update::create()->table('users')->set('email', 'eve@example.test')->where(Expr::eq('id', 4))
                ->prepare($this->dialect)
        ));

        $this->assertSame(['eve@example.test'], $this->emails(Expr::eq('id', 4)));
    }

    /** @param 'mariadb'|'postgres' $engine */
    #[DataProvider('engines')]
    public function testAKeyBindsAndRebindsOnTheSameStatement(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $prepared = Select::create()->select('email')->from('users')
            ->where(Expr::eq('id', Expr::param('id', 1)))
            ->prepare($this->dialect)
        ;
        $statement = $this->prepare($prepared);

        $statement->execute($prepared->parameters);
        $this->assertSame(['ana@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));

        $statement->execute($prepared->bind('id', 2)->parameters);
        $this->assertSame(['bia@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A named key used twice, which failed on MariaDB under native prepares while it rendered `:name`.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAKeyUsedTwiceBindsBothPlaceholders(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $prepared = Select::create()->select('email')->from('users')
            ->where(Expr::eq('email', Expr::param('email', 'ana@example.test')))
            ->orWhere(Expr::eq('backup', Expr::param('email')))
            ->orderBy('id')
            ->prepare($this->dialect)
        ;
        $statement = $this->prepare($prepared);

        $statement->execute($prepared->parameters);
        $this->assertSame(['ana@example.test', 'bia@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));

        $statement->execute($prepared->bind('email', 'bia@example.test')->parameters);
        $this->assertSame(['bia@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * An integer key used twice, whose second placeholder #29 found binding NULL.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testARepeatedIntegerKeyCarriesItsFirstValue(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $prepared = Select::create()->select('email')->from('users')
            ->where(Expr::binary('id', Binary::Ge, Expr::param(0, 2)))
            ->andWhere(Expr::binary('id', Binary::Le, Expr::param(0)))
            ->prepare($this->dialect)
        ;
        $statement = $this->prepare($prepared);

        $statement->execute($prepared->parameters);
        $this->assertSame(['bia@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));

        $statement->execute($prepared->bind(0, 3)->parameters);
        $this->assertSame(['cris@example.test'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A key beside an anonymous value, which rendered a named and a positional placeholder that
     * MariaDB and PostgreSQL refused together.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAKeyAndAnInlineValueShareAStatement(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(['bia@example.test'], $this->emails(Expr::and(
            Expr::eq('id', Expr::param('id', 2)),
            Expr::eq('email', 'bia@example.test'),
        )));
    }

    /** @param 'mariadb'|'postgres' $engine */
    #[DataProvider('engines')]
    public function testANameHoldingTheQuoteCharacterRoundTrips(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $quote = $this->quote;
        // Written by hand, the quote character doubled, so the library's quoting is not its own oracle.
        $this->pdo->exec("CREATE TEMPORARY TABLE odd ({$quote}we{$quote}{$quote}ird{$quote} VARCHAR(8))");
        $this->pdo->exec("INSERT INTO odd VALUES ('kept')");

        $this->assertSame(['kept'], $this->rows(
            Select::create()->select("we{$quote}ird")->from('odd')->prepare($this->dialect)
        ));
    }

    /**
     * A sequence's next value, in a query and as a column's DEFAULT. Each engine spells the call its
     * own way, and neither resolved the name in backticks inside a string that rendered before (#51).
     *
     * The table is created and never written. Its sequence is temporary, as the tables are, and an
     * INSERT on MariaDB does not find a temporary sequence named by a DEFAULT.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testASequenceGivesItsNextValue(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY SEQUENCE tickets');
        $sequence = Sequence::create('tickets');
        $next = Select::create()->select($sequence->nextVal())->prepare($this->dialect);

        $this->assertSame([1], $this->rows($next));
        $this->assertSame([2], $this->rows($next));

        $column = Column::create('id', DataType::Int)->sequence($sequence)->toSql($this->dialect);
        $this->pdo->exec("CREATE TEMPORARY TABLE queue ({$column})");
    }

    /**
     * A sequence that preallocates nothing and stops at its bound. MariaDB writes both in one word,
     * and PostgreSQL has no word for the first (#112, #113). The builder renders no temporary
     * sequence, so the case makes it one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testASequenceTakesNoCacheAndNoCycle(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $sequence = Sequence::create('tickets')->noCache()->noCycle();
        $this->pdo->exec(str_replace('CREATE ', 'CREATE TEMPORARY ', $sequence->toSql($this->dialect)));

        $this->assertSame([1], $this->rows(Select::create()->select($sequence->nextVal())->prepare($this->dialect)));
    }

    /**
     * The `UNION` payload #22 reported, which read another table through `prepare()` while the quoting
     * collapsed a doubled quote character. Escaped, it is one identifier, and no column has its name.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAStringCannotCloseItsIdentifier(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $quote = $this->quote;
        $this->pdo->exec('CREATE TEMPORARY TABLE secrets (id INT, secret VARCHAR(8))');
        $this->pdo->exec("INSERT INTO secrets VALUES (1, 'hunter2')");
        $input = "email{$quote} AND 1=0) UNION SELECT id, secret FROM secrets WHERE ({$quote}secret{$quote} = {$quote}secret";

        $prepared = Select::create()->select('id', 'email')->from('users')
            ->where(Expr::binary('email', Binary::Eq, $input))
            ->prepare($this->dialect)
        ;

        $this->expectException(PDOException::class);
        $this->expectExceptionCode($engine === 'mariadb' ? '42S22' : '42703');

        $this->rows($prepared);
    }

    /**
     * The renderings shaped for these two engines: `IS NULL` as a keyword, which they require where
     * SQLite accepts `IS ?`, a list bound item by item, an empty list as a constant condition, since
     * neither parses `IN ()`, and `BETWEEN` without parentheses around its bounds.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testValuePredicatesExecute(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(['ana@example.test', 'cris@example.test'], $this->emails(Expr::isNull('backup')));
        $this->assertSame(['bia@example.test', 'cris@example.test'], $this->emails(Expr::in('id', [2, 3])));
        $this->assertSame([], $this->emails(Expr::in('id', [])));
        $this->assertSame(
            ['ana@example.test', 'bia@example.test', 'cris@example.test'],
            $this->emails(Expr::notIn('id', []))
        );
        $this->assertSame(['ana@example.test', 'bia@example.test'], $this->emails(Expr::between('id', 1, 2)));
    }

    /**
     * An OFFSET without a LIMIT, in a query and on a combined result. MariaDB parses it only after a
     * LIMIT, and PostgreSQL rejects the one MariaDB takes (#54).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAnOffsetAloneSkipsItsRows(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $first = Select::create()->select('email')->from('users')->where(Expr::eq('id', 1));
        $others = Select::create()->select('email')->from('users')->where(Expr::ne('id', 1));

        $this->assertSame(['cris@example.test'], $this->rows(
            Select::create()->select('email')->from('users')->orderBy('id')->offset(2)->prepare($this->dialect)
        ));
        $this->assertSame(['bia@example.test', 'cris@example.test'], $this->rows(
            Set::create($first)->union($others)->orderBy('email')->offset(1)->prepare($this->dialect)
        ));
    }

    /**
     * A regular expression, spelled `~` on PostgreSQL, which has no `REGEXP` (#57).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testARegularExpressionMatches(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(
            ['ana@example.test', 'cris@example.test'],
            $this->emails(Expr::binary('email', Binary::Regexp, Expr::val('^(ana|cris)@')))
        );
    }

    /**
     * Text matches as it was typed, its `%`, `_` and `!` included, and regardless of case where it is
     * asked to, through `ILIKE` on PostgreSQL and `LOWER()` on MariaDB (#78).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testASearchMatchesTheTextAsItWasTyped(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(['50% off'], $this->terms(Expr::contains('term', '50%')));
        $this->assertSame(['a_b'], $this->terms(Expr::contains('term', '_')));
        $this->assertSame(['a_b'], $this->terms(Expr::startsWith('term', 'a_')));
        $this->assertSame(['a!b'], $this->terms(Expr::endsWith('term', '!b')));
        $this->assertSame(['ABC', 'abc'], $this->terms(Expr::contains('term', 'bC', caseInsensitive: true)));
        $this->assertSame(['ABC', 'abc'], $this->terms(Expr::ilike('term', 'A_C')));
    }

    /**
     * A regular expression keeps case on both engines, whatever MariaDB's collation, which ignores
     * case by default, and ignores case where it is asked to (#78).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testARegularExpressionKeepsCaseUnlessAskedNotTo(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $this->assertSame(['abc'], $this->terms(Expr::regexp('term', '^a.c$')));
        $this->assertSame(['ABC', 'abc'], $this->terms(Expr::regexp('term', '^a.c$', caseInsensitive: true)));
    }

    /**
     * An inlined float keeps its fraction, so PostgreSQL divides by it as a decimal, and every digit, so
     * it reads back as the float that wrote it (#121). Nothing binds, so the prepare mode makes no
     * difference here.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAnInlinedFloatKeepsItsFractionAndItsDigits(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $value = function (ExpressionInterface $expression): float {
            $statement = $this->pdo->query(Select::create()->select($expression)->toSql($this->dialect));
            $this->assertInstanceOf(PDOStatement::class, $statement);
            $value = $statement->fetchColumn();
            $this->assertIsNumeric($value);

            return (float) $value;
        };

        $this->assertSame(3.5, $value(Expr::binary(Expr::val(7), Math::Div, 2.0)));
        $this->assertSame(0.1 + 0.2, $value(Expr::val(0.1 + 0.2)));
    }

    /**
     * A chain evaluated left to right, as documented. PostgreSQL and MariaDB give INTERSECT precedence
     * over UNION and EXCEPT, and rendered without the running result in parentheses, each of these
     * chains returned rows it should not (#120).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAChainOfSetOperationsRunsLeftToRight(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $user = static fn (int $id): Select => Select::create()->select('email')->from('users')->where(Expr::eq('id', $id));

        $this->assertSame(['bia@example.test'], $this->rows(Set::create($user(1))->union($user(2))->intersect($user(2))->prepare($this->dialect)));
        $this->assertSame([], $this->rows(Set::create($user(1))->except($user(1))->intersect($user(2))->prepare($this->dialect)));
        $this->assertSame(['cris@example.test'], $this->rows(
            Set::create($user(1))->union($user(2))->intersect($user(2))->union($user(3))->intersect($user(3))->prepare($this->dialect)
        ));
    }

    /**
     * A set operand with a WITH of its own, first and then last. MariaDB parses no WITH inside a
     * parenthesized operand, so its dialects read one from a derived table (#127).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testASetOperandWithAWithOfItsOwnRuns(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $user = static fn (int $id): Select => Select::create()->select('email')->from('users')->where(Expr::eq('id', $id));
        $kept = Select::create()->with('kept', $user(1))->select('email')->from('kept');

        $this->assertSame(['ana@example.test', 'bia@example.test'], $this->rows(Set::create($kept)->union($user(2))->orderBy('email')->prepare($this->dialect)));
        $this->assertSame(['ana@example.test', 'bia@example.test'], $this->rows(Set::create($user(2))->union($kept)->orderBy('email')->prepare($this->dialect)));
    }

    /**
     * Values a string does not carry, each bound with its type by `bindTo()` (#75), written and
     * found again by an equality on each: `false`, which `execute($parameters)` sends as `''`, and
     * which PostgreSQL refuses for a `BOOLEAN` and MariaDB for an integer column; a backed enum; and
     * a date and time, which PostgreSQL receives with its offset.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testEveryValueBindsWithItsType(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE events (id INT PRIMARY KEY, active BOOLEAN NOT NULL, kind VARCHAR(16) NOT NULL, at TIMESTAMP NULL)');
        $at = new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

        $insert = Insert::create()->into('events')->columns('id', 'active', 'kind', 'at')->values(1, false, Status::Active, $at)->prepare($this->dialect);
        $written = $insert->bindTo($this->prepare($insert));
        $written->execute();
        $this->assertSame(1, $written->rowCount());

        $found = Select::create()->select('kind')->from('events')
            ->where(Expr::and(Expr::eq('active', false), Expr::eq('kind', Status::Active), Expr::eq('at', $at)))
            ->prepare($this->dialect)
        ;
        $statement = $found->bindTo($this->prepare($found));
        $statement->execute();

        $this->assertSame(['active'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A float that `bindTo()` binds is stored whole, as one written inline is, and found again by an
     * equality (#211). `execute($parameters)` leaves it to PDO, which writes 14 digits, so it looks for
     * another value and finds nothing. A whole float goes in an integer column, past those digits too.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testABoundFloatKeepsItsDigits(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE readings (amount DECIMAL(16, 2), reading DOUBLE PRECISION, total BIGINT)');
        $insert = Insert::create()->into('readings')->columns('amount', 'reading', 'total')->values(12345678901234.56, 0.1 + 0.2, 2.0 ** 53)->prepare($this->dialect);
        $insert->bindTo($this->prepare($insert))->execute();
        $this->execute($insert->toDebugSql());

        foreach (['amount' => 12345678901234.56, 'reading' => 0.1 + 0.2, 'total' => 2.0 ** 53] as $column => $value) {
            $stored = $this->rows(Select::create()->select($column)->from('readings')->prepare($this->dialect));
            $this->assertSame([$value, $value], array_map(static fn (mixed $one): ?float => is_numeric($one) ? (float) $one : null, $stored));

            $find = Select::create()->select(Expr::count())->from('readings')->where(Expr::eq($column, $value))->prepare($this->dialect);
            $found = $find->bindTo($this->prepare($find));
            $found->execute();
            $this->assertSame(2, $found->fetchColumn());
        }

        $this->assertSame([0], $this->rows(Select::create()->select(Expr::count())->from('readings')->where(Expr::eq('reading', 0.1 + 0.2))->prepare($this->dialect)));
    }

    /**
     * A text in `Expr::uuid()` is stored as the UUID it is and found again by it, or it is refused
     * (#216): by PostgreSQL itself, and by the dialect on MariaDB, whose server stores NULL or another
     * UUID for each of those texts in a `BINARY(16)` and raises no error. In a `UUID` (#215) it stores none
     * of them.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('uuidColumns')]
    public function testATextIsStoredAsTheUuidItIsOrRefused(string $engine, bool $emulate, ?UuidStorage $storage): void
    {
        $this->openIds($engine, $emulate, $storage);
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $digits = str_replace('-', '', $uuid);
        $insert = static fn (string $text): Insert => Insert::create()->into('ids')->columns('id')->values(Expr::uuid($text));
        $read = Select::create()->select(Expr::uuidColumn('id'))->from('ids')->prepare($this->dialect);

        foreach ([$uuid, strtoupper($uuid), $digits, implode('-', str_split($digits, 4))] as $text) {
            $this->assertSame(1, $this->change($insert($text)->prepare($this->dialect)), $text);
            $this->assertSame([$uuid], $this->rows($read), $text);
            $this->assertSame(1, $this->change(Delete::create()->from('ids')->where(Expr::eq('id', Expr::uuid($text)))->prepare($this->dialect)), $text);
        }

        $keyed = Insert::create()->into('ids')->columns('id')->values(Expr::uuid(Expr::param('id')))->prepare($this->dialect);
        $this->assertSame(1, $this->change($keyed));
        $this->assertSame([null], $this->rows($read), 'a key with no value yet is NULL');
        $this->pdo->exec('DELETE FROM ids');

        $stored = [
            'not-a-uuid' => null,
            "{$uuid}\n" => null,
            '550e8400-e29b-41d4' => '550e8400-e29b-41d4-0000-000000000000',
            substr($uuid, 0, -1) => '0550e840-0e29-b41d-4a71-644665544000',
            '' => '00000000-0000-0000-0000-000000000000',
        ];

        foreach ($stored as $text => $instead) {
            try {
                $this->change($insert($text)->prepare($this->dialect));
                $this->fail(var_export($text, true) . ' was stored.');
            } catch (PDOException $refusal) {
                $this->assertSame(['postgres', '22P02'], [$engine, $refusal->getCode()]);
            } catch (InvalidArgumentException) {
                $this->assertSame('mariadb', $engine);

                if ($storage === UuidStorage::Native) {
                    $this->assertFalse($this->writes("INSERT INTO ids VALUES (CAST('{$text}' AS UUID))"), 'what the server refuses: ' . var_export($text, true));

                    continue;
                }
                $this->pdo->exec("INSERT INTO ids VALUES (UNHEX(REPLACE('{$text}', '-', '')))");
                $this->assertSame([$instead], $this->rows($read), 'what the server stores for ' . var_export($text, true));
                $this->pdo->exec('DELETE FROM ids');
            }
        }
    }

    /**
     * A UUID column as each dialect makes it, in both prepare modes: a `BINARY(16)` or a `UUID` on
     * MariaDB, by the storage its dialect is given, and a `UUID` on PostgreSQL.
     *
     * @return iterable<string, array{'mariadb'|'postgres', bool, ?UuidStorage}>
     */
    public static function uuidColumns(): iterable
    {
        foreach (self::engines() as $name => [$engine, $emulate]) {
            foreach ($engine === 'mariadb' ? UuidStorage::cases() : [null] as $storage) {
                yield $storage === null ? $name : "{$name}, {$storage->name}" => [$engine, $emulate, $storage];
            }
        }
    }

    /**
     * A column of an engine's own type takes the text of a UUID, is found by it and gives it back in a
     * statement without `Expr::uuid()` and `Expr::uuidColumn()`: on PostgreSQL, and on MariaDB where its
     * dialect is told to use the type (#215). Neither stores any other text. In a search PostgreSQL
     * refuses one too, and MariaDB reads it as NULL without an error, so that not even `<>` finds a row.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAUuidOfTheEnginesOwnTypeNeedsNoConverter(string $engine, bool $emulate): void
    {
        $this->openIds($engine, $emulate, UuidStorage::Native);
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $insert = fn (string $text): int => $this->change(Insert::create()->into('ids')->columns('id')->values($text)->prepare($this->dialect));
        $search = fn (Binary $operator, string $text): array => $this->rows(Select::create()->select('id')->from('ids')->where(Expr::binary('id', $operator, Expr::val($text)))->prepare($this->dialect));

        $this->assertSame(1, $insert(strtoupper($uuid)));
        $this->assertSame([$uuid], $search(Binary::Eq, $uuid));

        foreach (['not-a-uuid', '550e8400-e29b-41d4', "-{$uuid}", "{$uuid}-", ''] as $text) {
            foreach (['write' => static fn (): int => $insert($text), 'search' => static fn (): array => $search(Binary::Ne, $text)] as $what => $run) {
                try {
                    $this->assertSame(['mariadb', 'search', []], [$engine, $what, $run()], $text);
                } catch (PDOException $refusal) {
                    $this->assertSame($engine === 'mariadb' ? ['22007', 'write'] : ['22P02', $what], [$refusal->getCode(), $what], $text);
                }
            }
        }
    }

    /**
     * The order of a UUID column (#215): the one of the text on PostgreSQL and in a `BINARY(16)`, and in
     * MariaDB's `UUID` only from version 6 on, as versions 1 to 5 go there from the last group to the
     * first. `Expr::uuid()` compares by the order of the column: a page read after the last id of the one
     * before it leaves no row out, and a range agrees with an equality beside it, which it does not on
     * MariaDB between texts alone (MDEV-42872).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('uuidColumns')]
    public function testUuidsAreComparedByTheOrderOfTheirColumn(string $engine, bool $emulate, ?UuidStorage $storage): void
    {
        $this->openIds($engine, $emulate, $storage);
        $insert = Insert::create()->into('ids')->columns('id');
        $ordered = [];

        foreach (range(1, 8) as $version) {
            [$first, $second, $third] = array_map(static fn (string $id): string => sprintf($id, $version), [
                '00000001-0000-%d000-8100-000000000003',
                '00000002-0000-%d000-8100-000000000001',
                '00000003-0000-%d000-8100-000000000002',
            ]);
            $insert->values(Expr::uuid($third))->values(Expr::uuid($first))->values(Expr::uuid($second));
            $ordered[$version] = $storage === UuidStorage::Native && $version < 6 ? [$second, $third, $first] : [$first, $second, $third];
        }
        $this->change($insert->prepare($this->dialect));

        $page = Select::create()->select(Expr::uuidColumn('id'))->from('ids')->orderBy('ids.id')->limit(5);
        $rows = $this->rows($page->prepare($this->dialect));
        $read = [];

        while ($rows !== []) {
            $read = [...$read, ...array_map(self::text(...), $rows)];
            $last = (string) $read[count($read) - 1];
            $rows = $this->rows((clone $page)->seekAfter(['ids.id' => Expr::uuid($last)])->prepare($this->dialect));
        }
        $this->assertCount(24, $read);

        $upTo = fn (string $id, string $last): array => $this->rows(
            Select::create()->select(Expr::uuidColumn('id'))->from('ids')
                ->where(Expr::and(Expr::binary('id', Binary::NullSafeEq, Expr::uuid($id)), Expr::binary('id', Binary::Le, Expr::uuid($last))))
                ->prepare($this->dialect)
        );

        foreach ($ordered as $version => $ids) {
            $this->assertSame($ids, array_values(array_intersect($read, $ids)), "version {$version}");
            $this->assertSame([[$ids[0]], []], [$upTo($ids[0], $ids[2]), $upTo($ids[2], $ids[0])], "version {$version}");
        }
    }

    /**
     * The query in `docs/dialects.md` finds, before a `BINARY(16)` column becomes a `UUID`, each id that
     * MariaDB changes in it without an error (MDEV-42346), among every version and variant (#215).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testTheIdsMariaDbsOwnUuidWouldChangeAreFoundBefore(string $engine, bool $emulate): void
    {
        $this->openIds($engine, $emulate, UuidStorage::Binary);
        $insert = Insert::create()->into('ids')->columns('id');
        $all = Select::create()->select(Expr::uuidColumn('id'))->from('ids');
        $ids = fn (Select $query, Dialect $dialect): array => array_map(self::text(...), $this->rows($query->prepare($dialect)));

        foreach (range(0, 15) as $version) {
            foreach (['00', '01', '7f', '80', '81', 'bf', 'c0', 'ff'] as $ninth) {
                $insert->values(Expr::uuid(sprintf('550e8400-e29b-%x1d4-%s16-446655440000', $version, $ninth)));
            }
        }
        $this->change($insert->prepare($this->dialect));
        $written = $ids($all, $this->dialect);
        $found = $ids((clone $all)->where(Expr::raw('ORD(SUBSTR(id, 7, 1)) >= 128 AND ORD(SUBSTR(id, 9, 1)) BETWEEN 1 AND 128')), $this->dialect);
        $this->assertSame([128, 24], [count($written), count($found)]);

        $native = new MariaDbDialect($this->dialect->version, uuids: UuidStorage::Native);
        $this->execute(Table::alter('ids')->modifyColumn(Column::create('id', DataType::Uuid))->toSql($native));
        $this->assertSame([], array_values(array_diff($written, $ids($all, $native), $found)));
    }

    /**
     * Two `BINARY(16)` columns with a foreign key between them become MariaDB's own `UUID`, and go back,
     * by the statements in `docs/dialects.md` (#215). The SQL of the default storage writes, finds and
     * reads the new type too, so a program changes its dialect after the columns.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testColumnsOfAForeignKeyBecomeMariaDbsOwnUuidAndGoBack(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        [$binary, $native] = [$this->dialect, new MariaDbDialect($this->dialect->version, uuids: UuidStorage::Native)];
        $key = ForeignKey::create('sqlb_uuid_fk')->columns(['parent_id'])->references('sqlb_uuid_p', ['id']);
        $column = static fn (string $name): Column => Column::create($name, DataType::Uuid)->nullable(false);
        $drop = fn () => $this->apply(Table::drop('sqlb_uuid_c')->ifExists(), Table::drop('sqlb_uuid_p')->ifExists());
        $become = function (Dialect $dialect) use ($key, $column): void {
            $this->execute(Table::alter('sqlb_uuid_c')->dropConstraint($key)->toSql($dialect));
            $this->execute(Table::alter('sqlb_uuid_p')->modifyColumn($column('id'))->toSql($dialect));
            $this->execute(Table::alter('sqlb_uuid_c')->modifyColumn($column('parent_id'))->constraint($key)->toSql($dialect));
        };
        $written = [];
        $use = function (Dialect $dialect) use (&$written): void {
            $write = static fn (string $table, string $column, string $uuid): Insert => Insert::create()->into($table)->columns($column)->values(Expr::uuid($uuid));

            foreach ([1, 4, 7, 8] as $version) {
                $written[] = $uuid = sprintf('550e8400-e29b-%d1d4-a716-%012d', $version, count($written));
                $this->change($write('sqlb_uuid_p', 'id', $uuid)->prepare($dialect));
                $this->change($write('sqlb_uuid_c', 'parent_id', $uuid)->prepare($dialect));
            }
            $this->assertFalse($this->writes($write('sqlb_uuid_c', 'parent_id', '550e8400-e29b-41d4-a716-446655440000')->toSql($dialect)), 'a child without its parent');

            foreach ($written as $uuid) {
                $this->assertSame([$uuid], $this->rows(
                    Select::create()->select(Expr::uuidColumn('p.id'))->from('sqlb_uuid_p', 'p')->join('sqlb_uuid_c', 'c', Expr::eqColumn('c.parent_id', 'p.id'))
                        ->where(Expr::eq('c.parent_id', Expr::uuid($uuid)))
                        ->prepare($dialect)
                ));
            }
        };
        $drop();

        try {
            $this->apply(
                Table::create('sqlb_uuid_p')->column($column('id')->primaryKey()),
                Table::create('sqlb_uuid_c')->column($column('parent_id'))->constraint($key),
            );
            $use($binary);
            $become($native);
            $use($binary);
            $use($native);
            $become($binary);
            $use($binary);
        } finally {
            $drop();
        }
    }

    /**
     * One upsert, written once, run twice: the first run inserts the row, the second meets its key
     * and updates it from the row it tried to insert, `EXCLUDED` on PostgreSQL and `VALUES()` on
     * MariaDB (#70).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testOneUpsertInsertsThenUpdates(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $upsert = fn (string $email): PreparedStatement => Insert::create()->into('users')->columns('id', 'email')->values(4, $email)
            ->onConflict('id')->doUpdate(['email' => Expr::excluded('email')])
            ->prepare($this->dialect)
        ;

        $this->change($upsert('dani@example.test'));
        $this->change($upsert('duda@example.test'));

        $this->assertSame(['duda@example.test'], $this->rows(Select::create()->select('email')->from('users')->where(Expr::eq('id', 4))->prepare($this->dialect)));
    }

    /**
     * DO NOTHING leaves the existing row as it was and counts no row for it, from VALUES and from
     * a SELECT whose source has columns of the same names, which MariaDB reads as ambiguous unless
     * the column it sets to itself is qualified with the table (#70).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testDoNothingKeepsTheExistingRow(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE staging (id INT, email VARCHAR(32))');
        $this->pdo->exec("INSERT INTO staging (id, email) VALUES (1, 'zed@example.test'), (5, 'eva@example.test')");

        $values = Insert::create()->into('users')->columns('id', 'email')->values(1, 'zed@example.test')->onConflict('id')->doNothing();
        $select = Insert::create()->into('users')->columns('id', 'email')
            ->select(Select::create()->select('id', 'email')->from('staging'))
            ->onConflict('id')->doNothing()
        ;

        $this->assertSame(0, $this->change($values->prepare($this->dialect)));
        $this->assertSame(1, $this->change($select->prepare($this->dialect)));
        $this->assertSame(
            ['ana@example.test', 'eva@example.test'],
            $this->rows(Select::create()->select('email')->from('users')->where(Expr::in('id', [1, 5]))->orderBy('id')->prepare($this->dialect))
        );
    }

    /**
     * RETURNING after DO NOTHING, which the engines answer differently, as the docs say: PostgreSQL
     * returns no row for the conflict, and MariaDB returns the existing row (#70).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testDoNothingReturnsWhatEachEngineReturns(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        $insert = Insert::create()->into('users')->columns('id', 'email')->values(1, 'zed@example.test')
            ->onConflict('id')->doNothing()->returning('email')
            ->prepare($this->dialect)
        ;

        $this->assertSame($engine === 'mariadb' ? ['ana@example.test'] : [], $this->rows($insert));
    }

    /**
     * A row of every column's default, returned: `DEFAULT VALUES` on PostgreSQL, and `() VALUES ()`
     * on MariaDB, which has no `DEFAULT VALUES` (#70).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testARowOfDefaultsIsInserted(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $key = $engine === 'mariadb' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY';
        $this->pdo->exec("CREATE TEMPORARY TABLE tickets (id {$key}, state VARCHAR(8) NOT NULL DEFAULT 'open')");

        $this->assertSame(['open'], $this->rows(Insert::create()->into('tickets')->defaultValues()->returning('state')->prepare($this->dialect)));
    }

    /**
     * A fragment's values bind where its placeholders stand, and the `?` in its quoted text and its
     * comments stays text, as PDO reads both on each engine and in both modes; inline, the same
     * fragment runs to the same row (#76).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAFragmentBindsWherePdoReadsItsPlaceholders(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        // REPLACE() types its arguments as text on both engines, where PostgreSQL cannot type CONCAT()'s.
        $query = Select::create()->select(Expr::sql("REPLACE(REPLACE(?, '?', {b}), '!', {b}) /* ? */ -- {b}?", 'a?b!', b: 'y'));

        $this->assertSame(['ayby'], $this->rows($query->prepare($this->dialect)));
        $this->assertSame(['ayby'], $this->rows(new PreparedStatement($query->toSql($this->dialect), [])));
    }

    /**
     * The debug rendering runs as the prepared statement does: the row it inserts is the row the
     * bound values find, a backslash, a quote and a question mark in a string included (#84).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testTheDebugRenderingRunsAsThePreparedStatementDoes(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE notes (id INT PRIMARY KEY, body VARCHAR(40) NOT NULL, done BOOLEAN NOT NULL, score DOUBLE PRECISION NOT NULL, tag VARCHAR(10))');
        $body = "a\\b 'c' ?";

        $insert = Insert::create()->into('notes')->rows([['id' => 1, 'body' => $body, 'done' => true, 'score' => 1.5, 'tag' => null]])->prepare($this->dialect);
        $this->pdo->exec($insert->toDebugSql());

        $select = Select::create()->select('id')->from('notes')
            ->where(Expr::eq('body', $body))
            ->andWhere(Expr::eq('done', true))
            ->andWhere(Expr::eq('score', 1.5))
            ->andWhere(Expr::isNull('tag'))
            ->andWhere(Expr::eq('id', Expr::param('id', 1)))
            ->prepare($this->dialect)
        ;
        $inline = function (string $sql): array {
            $statement = $this->pdo->query($sql);
            $this->assertInstanceOf(PDOStatement::class, $statement);

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };

        $this->assertSame([1], $this->rows($select));
        $this->assertSame([1], $inline($select->toDebugSql()));

        $select->bind('id', 2);

        $this->assertSame([], $this->rows($select));
        $this->assertSame([], $inline($select->toDebugSql()));
    }

    /**
     * Records keyed by column insert in the list's order, a map updates, and chunks run an insert
     * past the 65,535 placeholders that a statement prepared on the server takes (#82).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testKeyedRowsAndChunksRun(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE people (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL, email VARCHAR(40) NOT NULL)');
        $this->pdo->exec('CREATE TEMPORARY TABLE numbers (n INT PRIMARY KEY, m INT NOT NULL)');
        $run = function (Insert|Update $statement): void {
            $prepared = $statement->prepare($this->dialect);
            $this->prepare($prepared)->execute($prepared->parameters);
        };
        $column = fn (string $name, string $table, string $order): array => $this->rows(Select::create()->select($name)->from($table)->orderBy($order)->prepare($this->dialect));

        $run(Insert::create()->into('people')->rows([['id' => 1, 'name' => 'a', 'email' => 'a@x'], ['email' => 'b@x', 'id' => 2, 'name' => 'b']]));
        $run(Update::create()->table('people')->setAll(['email' => 'z@x', 'name' => 'z'])->where(Expr::eq('id', 2)));

        $this->assertSame(['a', 'z'], $column('name', 'people', 'id'));
        $this->assertSame(['a@x', 'z@x'], $column('email', 'people', 'id'));

        $insert = Insert::create()->into('numbers')->rows((static function (): iterable {
            for ($n = 1; $n <= 32768; ++$n) {
                yield ['m' => -$n, 'n' => $n];
            }
        })());

        if (!$emulate) {
            try {
                $run($insert);
                $this->fail('One statement prepared on the server bound 65,536 values.');
            } catch (PDOException $exception) {
                $this->assertStringContainsString($engine === 'mariadb' ? 'too many placeholders' : 'between 0 and 65535', $exception->getMessage());
            }
        }

        foreach ($insert->chunk(16384) as $chunk) {
            $run($chunk);
        }

        $this->assertSame([32768], $this->rows(Select::create()->select(Expr::count())->from('numbers')->prepare($this->dialect)));
        $this->assertSame([-1], $this->rows(Select::create()->select('m')->from('numbers')->where(Expr::eq('n', 1))->prepare($this->dialect)));
    }

    /**
     * A page, the count and the existence test come from one definition, and keyset pages walk the
     * rows in their order, whichever way the columns sort (#71).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testPagesCountsAndSeeksRun(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE posts (id INT PRIMARY KEY, author INT NOT NULL, created INT NOT NULL)');
        $this->pdo->exec('INSERT INTO posts VALUES (1, 1, 10), (2, 1, 20), (3, 2, 20), (4, 2, 30), (5, 3, 30), (6, 3, 30), (7, 1, 40)');
        $this->pdo->exec('CREATE TEMPORARY TABLE authors (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL)');
        $this->pdo->exec("INSERT INTO authors VALUES (1, 'a'), (2, 'b'), (3, 'c')");
        $created = [1 => 10, 2 => 20, 3 => 20, 4 => 30, 5 => 30, 6 => 30, 7 => 40];
        $rows = fn (Select $query): array => $this->rows($query->prepare($this->dialect));
        $newest = static fn (): Select => Select::create()->select('id')->from('posts')->orderBy('created', Direction::DESC)->orderBy('id', Direction::DESC);

        $this->assertSame([4, 3, 2], $rows($newest()->page(2, 3)));
        $this->assertSame([6], $rows($newest()->where(Expr::gt('created', 15))->page(2, 3)->toCount()));
        $this->assertSame([3], $rows(Select::create()->select('author')->from('posts')->groupBy('author')->toCount()));
        $this->assertSame([4], $rows(Select::create()->distinct()->select('created')->from('posts')->toCount()));
        $this->assertSame([7], $rows(Select::create()->from('posts')->join('authors', null, Expr::eqColumn('authors.id', 'posts.author'))->toCount()));
        $this->assertSame([3], $rows(Set::create(Select::create()->select('author')->from('posts')->where(Expr::eq('created', 30)))
            ->union(Select::create()->select('id')->from('authors')->where(Expr::eq('name', 'a')))->orderBy('author')->limit(1)->toCount()));
        $this->assertTrue((bool) $rows($newest()->where(Expr::gt('created', 35))->limit(0)->toExists())[0]);
        $this->assertFalse((bool) $rows($newest()->where(Expr::gt('created', 40))->toExists())[0]);

        $walk = function (Select $ordered) use ($created, $rows): array {
            $seen = [];
            $page = (clone $ordered)->limit(2);
            while (($ids = $rows($page)) !== []) {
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
     * A set operation runs wherever a SELECT does: read as a table, inside `IN` and `EXISTS`, as an
     * operand of another set operation, before and after it, and as the rows of an upsert (#87).
     *
     * Each statement reads a table once, as MariaDB cannot open a temporary table twice in one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testASetOperationRunsWhereverASelectDoes(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        foreach (['a' => '1), (2), (3', 'b' => '3), (4', 'c' => '1), (4', 't' => '1'] as $table => $rows) {
            $this->pdo->exec("CREATE TEMPORARY TABLE {$table} (id INT PRIMARY KEY)");
            $this->pdo->exec("INSERT INTO {$table} VALUES ({$rows})");
        }
        $ids = static fn (string $table, ?ExpressionInterface $where = null): Select => Select::create()->select('id')->from($table)->when($where !== null, static fn (Select $q): Select => $q->where($where ?? Expr::and()));
        $ab = static fn (): Set => Set::create($ids('a'))->union($ids('b'));
        $rows = fn (Insert|Select|Set $query): array => $this->rows($query->prepare($this->dialect));

        $this->assertSame([1, 2, 3, 4], $rows(Select::create()->select('id')->from($ab(), 'u')->orderBy('id')));
        $this->assertSame([1, 4], $rows($ids('c')->where(Expr::in('id', $ab()))->orderBy('id')));
        $this->assertSame([1, 4], $rows($ids('c', Expr::exists(Set::create($ids('a', Expr::eq('id', 9)))->union($ids('b', Expr::eq('id', 4)))))->orderBy('id')));
        $this->assertSame([1, 4], $rows(Set::create($ab())->intersect($ids('c'))->orderBy('id')));
        $this->assertSame([2], $rows(Set::create($ids('a'))->except(Set::create($ids('b'))->union($ids('c')))));

        $this->prepare(Insert::create()->into('t')->columns('id')->select($ab())->onConflict('id')->doNothing()->prepare($this->dialect))->execute();
        $this->assertSame([1, 2, 3, 4], $rows(Select::create()->select('id')->from('t')->orderBy('id')));
    }

    /**
     * A literal question mark reaches PostgreSQL as its jsonb operator, written `??` for PDO, which
     * would read a lone one as a placeholder, and a dollar quote keeps its `?` as text (#76).
     *
     * @param 'postgres' $engine
     */
    #[DataProvider('postgresModes')]
    public function testALiteralQuestionMarkReachesPostgresAsItsOperator(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $fragment = Expr::sql('{doc}::jsonb ?? {key} AND $$a?$$ = ?', 'a?', doc: '{"a": 1}', key: 'a');

        $this->assertSame([true], $this->rows(Select::create()->select($fragment)->prepare($this->dialect)));
        $this->assertSame([false], $this->rows(Select::create()->select(Expr::sql('{doc}::jsonb ?? ?', 'b', doc: '{"a": 1}'))->prepare($this->dialect)));
    }

    /**
     * PostgreSQL alone, with PDO preparing on the server, then emulating the prepare.
     *
     * @return iterable<string, array{'postgres', bool}>
     */
    public static function postgresModes(): iterable
    {
        yield 'PostgreSQL, native prepares' => ['postgres', false];

        yield 'PostgreSQL, emulated prepares' => ['postgres', true];
    }

    /**
     * The portable functions give one answer on MariaDB and PostgreSQL (#79), and each server rejects
     * the form its dialect writes around: MariaDB reads `||` as OR and takes no `BIGINT` cast, no
     * bound separator and no FILTER, and PostgreSQL takes no `1 || 2` and no integer in
     * `STRING_AGG()`.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testThePortableFunctionsGiveOneAnswerOnEveryEngine(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        [$at, $at0] = $engine === 'mariadb' ? ['DATETIME(3)', 'DATETIME'] : ['TIMESTAMP(3)', 'TIMESTAMP(0)'];
        $this->pdo->exec("CREATE TEMPORARY TABLE sqlb_fn (id INT PRIMARY KEY, grp INT NOT NULL, first_name VARCHAR(20) NOT NULL, last_name VARCHAR(20), code VARCHAR(10) NOT NULL, total INT NOT NULL, status VARCHAR(10) NOT NULL, at {$at} NOT NULL, at0 {$at0} NOT NULL, d DATE NOT NULL)");
        $this->pdo->exec("INSERT INTO sqlb_fn VALUES (1, 1, 'Ann', 'Lee', '12', 5, 'paid', '2024-01-31 10:30:45.678', '2024-01-31 10:30:45', '2024-01-31'), (2, 1, 'Bob', NULL, '7', 7, 'open', '2024-02-29 23:59:59.999', '2024-02-29 23:59:59', '2024-02-29'), (3, 1, 'Al', 'Kim', '30', 9, 'paid', '2024-03-31 00:00:00', '2024-03-31 00:00:00', '2024-03-31'), (4, 2, 'Cy', 'Ng', '4', 1, 'open', '2023-12-31 12:00:00', '2023-12-31 12:00:00', '2023-12-31')");
        $each = fn (ExpressionInterface $value): array => $this->rows(Select::create()->select($value)->from('sqlb_fn')->orderBy('id')->prepare($this->dialect));
        $row = function (ExpressionInterface ...$values): array {
            $prepared = Select::create()->select(...$values)->from('sqlb_fn')->prepare($this->dialect);
            $statement = $this->prepare($prepared);
            $statement->execute($prepared->parameters);

            return (array) $statement->fetch(PDO::FETCH_NUM);
        };
        $paid = Expr::eq('status', 'paid');

        $names = $each(Expr::concat('first_name', Expr::val(' '), 'last_name'));
        $this->assertEquals(['Ann Lee', null, 'Al Kim', 'Cy Ng'], $names);
        $this->assertNull($names[1]);
        $this->assertEquals(['15', '27', '39', '41'], $each(Expr::concat('id', 'total')));

        $this->assertEquals([4, 2, 1, 3], $this->rows(Select::create()->select('id')->from('sqlb_fn')->orderBy(Expr::cast('code', CastType::Integer))->prepare($this->dialect)));
        $this->assertEquals(['5', '7', '9', '1'], $each(Expr::cast('total', CastType::Text)));
        $this->assertEquals(['2024-01-31', '2024-02-29', '2024-03-31', '2023-12-31'], $each(Expr::cast('at', CastType::Date)));
        $this->assertEquals(['2024-01-31 10:30:45', '2024-02-29 23:59:59', '2024-03-31 00:00:00', '2023-12-31 12:00:00'], $each(Expr::cast('at0', CastType::DateTime)));
        $this->assertEquals(['10:30:45', '23:59:59', '00:00:00', '12:00:00'], $each(Expr::cast('at0', CastType::Time)));
        $this->assertEquals([1.5, 1.5, 1.5, 1.5], $each(Expr::cast(Expr::val('1.5'), CastType::Double)));

        foreach ($each(Expr::random()) as $random) {
            $this->assertGreaterThanOrEqual(0, $random);
            $this->assertLessThan(1, $random);
        }

        $this->assertEquals([2024, 1, 31, 10, 30, 45], array_map(static fn (DatePart $part): mixed => $each(Expr::extract($part, 'at'))[0], DatePart::cases()));

        $day = static fn (ExpressionInterface $moved): ExpressionInterface => Expr::cast($moved, CastType::Date);
        $this->assertEquals(['2024-02-29', '2024-03-29', '2024-04-30', '2024-01-31'], $each($day(Expr::dateAdd('d', 1, DatePart::Month))));
        $this->assertEquals(['2023-12-31', '2024-01-29', '2024-02-29', '2023-11-30'], $each($day(Expr::dateAdd('d', Expr::param('n', -1), DatePart::Month))));
        $this->assertEquals(['2025-01-31', '2025-02-28', '2025-03-31', '2024-12-31'], $each($day(Expr::dateAdd('d', 1, DatePart::Year))));
        $this->assertEquals(['2024-02-07', '2024-03-07', '2024-04-07', '2024-01-07'], $each($day(Expr::dateAdd('d', 7, DatePart::Day))));
        $this->assertEquals(['2024-01-31 10:32:15', '2024-03-01 00:01:29', '2024-03-31 00:01:30', '2023-12-31 12:01:30'], $each(Expr::cast(Expr::dateAdd('at0', 90, DatePart::Second), CastType::DateTime)));
        $this->assertEquals(['2024-01-31 12:30:45', '2024-03-01 01:59:59', '2024-03-31 02:00:00', '2023-12-31 14:00:00'], $each(Expr::cast(Expr::dateAdd('at0', 2, DatePart::Hour), CastType::DateTime)));

        $groups = static fn (ExpressionInterface $value): Select => Select::create()->select($value)->from('sqlb_fn')->groupBy('grp')->orderBy('grp');
        $this->assertEquals(['Al, Ann, Bob', 'Cy'], $this->rows($groups(Expr::stringAgg('first_name', ', ')->orderBy('first_name'))->prepare($this->dialect)));
        $filtered = $this->rows($groups(Expr::stringAgg('first_name', ', ')->orderBy('first_name')->filter($paid))->prepare($this->dialect));
        $this->assertEquals(['Al, Ann', null], $filtered);
        $this->assertNull($filtered[1]);
        $this->assertEquals(['4,3,2,1'], $row(Expr::stringAgg('id', ',')->orderBy('id', Direction::DESC)));

        $none = Expr::eq('status', 'none');
        $counted = $row(Expr::count()->filter($paid), Expr::sum('total')->filter($paid), Expr::max('total')->filter($none), Expr::count('id')->filter($none), Expr::avg('total')->filter($paid), Expr::min('total')->filter($paid));
        $this->assertEquals([2, 14, null, 0, 7, 5], $counted);
        $this->assertNull($counted[2]);
        $this->assertEquals([1, 1, 2, 2], $each(Expr::over(Expr::count()->filter($paid), Window::create()->orderBy('id'))));

        if ($engine === 'mariadb') {
            $this->assertEquals([0], $this->rows(new PreparedStatement("SELECT 'a' || 'b'")));
            $rejected = ['SELECT CAST(1 AS BIGINT)', "SELECT COUNT(*) FILTER (WHERE status = 'paid') FROM sqlb_fn"];

            if (!$emulate) {
                $rejected[] = ['SELECT GROUP_CONCAT(first_name SEPARATOR ?) FROM sqlb_fn', [', ']];
            }
        } else {
            $rejected = ['SELECT 1 || 2', "SELECT STRING_AGG(id, ',') FROM sqlb_fn"];
        }

        foreach ($rejected as $sql) {
            [$sql, $values] = is_array($sql) ? $sql : [$sql, []];

            try {
                $this->rows(new PreparedStatement($sql, $values));
                $this->fail("The server ran {$sql}.");
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A JSON document reads alike on MariaDB and PostgreSQL (#81), a `json` column reaching
     * PostgreSQL's operators through the cast to `jsonb`: each value as text, the string `"null"` as
     * itself and a JSON `null` as NULL, a key whose value is a JSON `null` and one that is not there,
     * an index that is and one that is not, the length of an array and of nothing else, and a scalar
     * searched for with its type. Only
     * MariaDB finds a scalar in an array inside the array. A document bound as a value runs where a
     * dialect writes it more than once. Every key is ASCII, as the connection need not be UTF-8.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAJsonDocumentReadsAlikeOnEveryEngine(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_json (id INT PRIMARY KEY, doc JSON)');
        $insert = $this->pdo->prepare('INSERT INTO sqlb_json (id, doc) VALUES (?, ?)');
        foreach ([
            1 => '{"name": "Ann", "address": {"city": "Lisbon", "zip": null}, "tags": ["php", "sql"], "score": 1.50, "active": true}',
            2 => '{"name": "null", "address": {"city": "Porto"}, "tags": [], "score": 2, "it\'s": "q", "a\\\b": "bs", "say \"hi\"": "hi", "a/b": "s"}',
            3 => '{"name": null, "tags": "php", "active": false}',
            4 => '{"tags": [["php"]], "ids": [1, 2.5, "3"]}',
            5 => null,
        ] as $id => $document) {
            $insert->execute([$id, $document]);
        }
        $doc = Expr::json('doc');
        $each = fn (ExpressionInterface $value): array => array_map(self::text(...), $this->rows(Select::create()->select($value)->from('sqlb_json')->orderBy('id')->prepare($this->dialect)));

        $this->assertSame(['Ann', 'null', null, null, null], $each($doc->path('name')->text()));
        $this->assertSame(['Lisbon', 'Porto', null, null, null], $each($doc->path('address', 'city')->text()));
        $this->assertSame([null, null, null, '2.5', null], $each($doc->path('ids', 1)->text()));
        $this->assertSame(['1.50', '2', null, null, null], $each($doc->path('score')->text()));
        $this->assertSame(['true', null, 'false', null, null], $each($doc->path('active')->text()));
        $this->assertSame([null, 'q', null, null, null], $each($doc->path("it's")->text()));
        $this->assertSame([null, 'bs', null, null, null], $each($doc->path('a\b')->text()));
        $this->assertSame([null, 'hi', null, null, null], $each($doc->path('say "hi"')->text()));
        $this->assertSame([null, 's', null, null, null], $each($doc->path('a/b')->text()));
        $addresses = array_map(static function (?string $json): mixed {
            $address = json_decode((string) $json, true);
            is_array($address) && ksort($address);

            return $address;
        }, $each($doc->path('address')->text()));
        $this->assertSame([['city' => 'Lisbon', 'zip' => null], ['city' => 'Porto'], null, null, null], $addresses);

        $this->assertSame(['1', '0', '0', '0', '0'], $each($doc->path('address')->hasKey('zip')));
        $this->assertSame(['1', '1', '1', '0', '0'], $each($doc->hasKey('name')));
        $this->assertSame(['1', '0', '0', '0', '0'], $each($doc->path('tags')->hasKey(1)));
        $this->assertSame(['2', '0', null, '1', null], $each(Expr::jsonLength($doc->path('tags'))));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonLength($doc->path('tags', 0))));
        $this->assertSame([null, null, null, null, null], $each(Expr::jsonLength($doc)));

        $nested = $engine === 'mariadb' ? '1' : '0';
        $this->assertSame(['1', '0', '1', $nested, null], $each(Expr::jsonContains($doc->path('tags'), 'php')));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 1)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 1.0)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), 2.5)));
        $this->assertSame([null, null, null, '0', null], $each(Expr::jsonContains($doc->path('ids'), 3)));
        $this->assertSame([null, null, null, '1', null], $each(Expr::jsonContains($doc->path('ids'), '3')));
        $this->assertSame(['1', null, '0', null, null], $each(Expr::jsonContains($doc->path('active'), true)));
        $this->assertSame(['1', null, null, null, null], $each(Expr::jsonContains($doc->path('address', 'zip'), null)));
        $this->assertSame(['0', '0', '0', '0', null], $each(Expr::jsonContains($doc, 'php')));

        $this->assertEquals(
            $engine === 'mariadb' ? [1, 3, 4] : [1, 3],
            $this->rows(Select::create()->select('id')->from('sqlb_json')->where(Expr::jsonContains($doc->path('tags'), 'php'))->orderBy('id')->prepare($this->dialect))
        );
        $this->assertEquals([2], $this->rows(Select::create()->select('id')->from('sqlb_json')->where(Expr::eq($doc->path('address', 'city')->text(), 'Porto'))->prepare($this->dialect)));

        $bound = Select::create()->select(
            Expr::jsonLength(Expr::val('[1, 2, 3]')),
            Expr::json(Expr::val('{"a": "b"}'))->path('a')->text(),
            Expr::jsonContains(Expr::val('[1, 2]'), 2),
            Expr::jsonContains(Expr::val('["2"]'), 2),
            Expr::jsonContains(Expr::val('[{"a":1}]'), '{"a":1}'),
        )->prepare($this->dialect);
        $statement = $this->prepare($bound);
        $statement->execute($bound->parameters);
        $this->assertSame(['3', 'b', '1', '0', '0'], array_map(self::text(...), (array) $statement->fetch(PDO::FETCH_NUM)));
    }

    /**
     * DISTINCT ON keeps the first row of each group on PostgreSQL, and the `ROW_NUMBER()` form its
     * refusal names keeps the same rows on MariaDB (#89). On PostgreSQL, the forms the docs give in
     * place of what is refused run: a page sought in an outer query, and a lock on the rows a
     * DISTINCT ON subquery keeps. What PostgreSQL rejects itself, an ORDER BY that does not start with
     * the DISTINCT ON expressions, and what the dialects refuse, the server rejects.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testDistinctOnKeepsTheFirstRowOfEachGroup(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_orders (id INT PRIMARY KEY, customer_id INT NOT NULL, created_at INT NOT NULL)');
        $this->pdo->exec('INSERT INTO sqlb_orders (id, customer_id, created_at) VALUES (1, 10, 100), (2, 10, 300), (3, 10, 200), (4, 20, 150), (5, 20, 150), (6, 30, 50)');

        $newest = static fn (string ...$columns): Select => Select::create()
            ->distinctOn('customer_id')
            ->select(...$columns)
            ->from('sqlb_orders')
            ->orderBy('customer_id')
            ->orderBy('created_at', Direction::DESC)
            ->orderBy('id')
        ;
        $numbered = Select::create()
            ->select('customer_id', 'id', Expr::over(Expr::func('ROW_NUMBER'), Window::create()->partitionBy('customer_id')->orderBy('created_at', Direction::DESC)->orderBy('id'))->as('n'))
            ->from('sqlb_orders')
        ;
        $this->assertSame([2, 4, 6], $this->rows(Select::create()->select('id')->from($numbered, 'o')->where(Expr::eq('n', 1))->orderBy('customer_id')->prepare($this->dialect)));

        $rejected = ['SELECT DISTINCT ON (customer_id) id FROM sqlb_orders ORDER BY customer_id, id'];

        if ($engine === 'mariadb') {
            try {
                $newest('id')->toSql($this->dialect);
                $this->fail('The MariaDB dialect rendered DISTINCT ON.');
            } catch (UnsupportedFeatureException) {
                $this->addToAssertionCount(1);
            }
        } else {
            $this->assertSame([2, 4, 6], $this->rows($newest('id')->prepare($this->dialect)));

            $page = static fn (): Select => Select::create()->select('id')->from($newest('customer_id', 'id'), 'f')->orderBy('customer_id')->limit(2);
            $this->assertSame([2, 4], $this->rows($page()->prepare($this->dialect)));
            $this->assertSame([6], $this->rows($page()->seekAfter(['customer_id' => 20])->prepare($this->dialect)));

            $this->pdo->beginTransaction();
            $this->assertSame([2, 4, 6], $this->rows(Select::create()->select('id')->from('sqlb_orders')->where(Expr::in('id', $newest('id')))->orderBy('id')->forUpdate()->prepare($this->dialect)));
            $this->pdo->rollBack();

            $rejected = [
                'SELECT DISTINCT ON (customer_id) id FROM sqlb_orders ORDER BY customer_id, id FOR UPDATE',
                'SELECT DISTINCT ON (customer_id) id FROM sqlb_orders ORDER BY created_at, id',
                'SELECT DISTINCT DISTINCT ON (customer_id) id FROM sqlb_orders ORDER BY customer_id, id',
            ];
        }

        foreach ($rejected as $sql) {
            try {
                $this->execute($sql);
                $this->fail("The server ran {$sql}.");
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A GROUPS frame counts in groups of rows that sort alike, on PostgreSQL. MariaDB has none: its dialect
     * refuses it, the server rejects the same frame given whole, and the form the refusal names, `range()`
     * over the number `DENSE_RANK()` gives each group, sums the same rows on both (#204). A frame over the
     * values would not, as 9 is not next to 5.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAGroupsFrameHasTheSameRowsAsARangeOverItsGroupsNumbered(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_t (kind INT NOT NULL, n INT NOT NULL)');
        $this->pdo->exec('INSERT INTO sqlb_t (kind, n) VALUES (1, 5), (1, 5), (1, 9), (1, 10), (2, 1), (2, 3)');

        $extent = 'BETWEEN 1 PRECEDING AND CURRENT ROW';
        $window = static fn (): Window => Window::create()->partitionBy('kind')->orderBy('n');
        $sums = static fn (Window $over): Select => Select::create()->select(Expr::over(Expr::sum('n'), $over)->as('s'))->orderBy('kind')->orderBy('n');
        $numbered = Select::create()->select('kind', 'n', Expr::over(Expr::func('DENSE_RANK'), $window())->as('place'))->from('sqlb_t');

        $ranged = $sums(Window::create()->partitionBy('kind')->orderBy('place')->range($extent))->from($numbered, 'g');
        $this->assertEquals([10, 10, 19, 19, 1, 4], $this->rows($ranged->prepare($this->dialect)));
        $this->assertEquals([10, 10, 9, 19, 1, 3], $this->rows($sums($window()->range($extent))->from('sqlb_t')->prepare($this->dialect)));

        $grouped = $sums($window()->groups($extent))->from('sqlb_t');
        if ($engine === 'postgres') {
            $this->assertEquals([10, 10, 19, 19, 1, 4], $this->rows($grouped->prepare($this->dialect)));

            return;
        }

        try {
            $grouped->toSql($this->dialect);
            $this->fail('The MariaDB dialect rendered a GROUPS frame.');
        } catch (UnsupportedFeatureException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('1064');
        $this->execute($sums($window()->frame("GROUPS {$extent}"))->from('sqlb_t')->toSql($this->dialect));
    }

    /**
     * `EXCEPT ALL` removes one copy of a row for each copy in the operand, and `INTERSECT ALL` keeps as
     * many as the side with fewer holds (#88). A chain still runs left to right: the engines give an
     * `INTERSECT ALL` precedence, as an `INTERSECT`, so it applies to the whole running result only
     * because the running result is in parentheses.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testExceptAllAndIntersectAllKeepTheCopiesOfARow(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);

        foreach (['sqlb_x' => '1), (1), (1), (2), (3', 'sqlb_y' => '1), (2), (2', 'sqlb_z' => '1), (1), (2'] as $table => $values) {
            $this->pdo->exec("CREATE TEMPORARY TABLE {$table} (v INT)");
            $this->pdo->exec("INSERT INTO {$table} (v) VALUES ({$values})");
        }

        $from = static fn (string $table): Select => Select::create()->select('v')->from("sqlb_{$table}");
        $values = fn (Set $set): array => $this->rows($set->orderBy('v')->prepare($this->dialect));

        $this->assertSame([1, 1, 3], $values(Set::create($from('x'))->except($from('y'), all: true)));
        $this->assertSame([1, 1, 2], $values(Set::create($from('x'))->intersect($from('z'), all: true)));
        $this->assertSame([3], $values(Set::create($from('x'))->except($from('y'))));
        $this->assertSame([3], $values(Set::create($from('x'))->except(Set::create($from('y'))->union($from('z'), all: true), all: true)));
        // Left to right; with the INTERSECT ALL first, the engines return [1, 1, 1, 2, 2, 2] and [1, 1, 3].
        $this->assertSame([1, 1, 2], $values(Set::create($from('y'))->union($from('x'), all: true)->intersect($from('z'), all: true)));
        $this->assertSame([1, 1], $values(Set::create($from('x'))->except($from('y'), all: true)->intersect($from('z'), all: true)));
    }

    /**
     * A lock holds the rows it reads against another session until the transaction ends (#69):
     * `SKIP LOCKED` leaves them out, `NOWAIT` fails before the lock timeout rather than at it, and a
     * share lock lets another share lock in and keeps an update lock out.
     *
     * The rows are in a table of their own, which both sessions see, as a temporary table is one
     * session's. The other session waits ten seconds for a lock, so a `NOWAIT` that went missing
     * would fail at the timeout, well after the five seconds the case allows it.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testALockHoldsRowsAgainstAnotherSession(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $other = new PDO((string) self::environment($engine === 'mariadb' ? 'TEST_MARIADB_DSN' : 'TEST_POSTGRES_DSN'), self::environment('TEST_DATABASE_USER'), self::environment('TEST_DATABASE_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => $emulate,
        ]);
        $other->exec($engine === 'mariadb' ? 'SET SESSION innodb_lock_wait_timeout = 10' : "SET lock_timeout = '10s'");
        $otherDialect = Dialect::fromPdo($other);
        $jobs = static fn (): Select => Select::create()->select('id')->from('sqlb_jobs')->orderBy('id');
        $read = static function (PDO $pdo, PreparedStatement $prepared): array {
            $statement = $pdo->prepare($prepared->sql);
            $prepared->bindTo($statement)->execute();

            return $statement->fetchAll(PDO::FETCH_COLUMN);
        };
        $refusedAtOnce = function (Select $query) use ($other, $otherDialect, $read): void {
            $start = hrtime(true);

            try {
                $read($other, $query->prepare($otherDialect));
                $this->fail('The other session took a row this one holds.');
            } catch (PDOException) {
                $this->assertLessThan(5.0, (hrtime(true) - $start) / 1e9, 'NOWAIT failed at the lock timeout, not at once.');
            }
        };

        $this->pdo->exec('DROP TABLE IF EXISTS sqlb_jobs');
        $this->pdo->exec('CREATE TABLE sqlb_jobs (id INT PRIMARY KEY)');

        try {
            $this->pdo->exec('INSERT INTO sqlb_jobs (id) VALUES (1), (2), (3)');

            $this->pdo->beginTransaction();
            $this->assertSame([1], $read($this->pdo, $jobs()->where(Expr::eq('id', 1))->forUpdate()->prepare($this->dialect)));
            $other->beginTransaction();

            $this->assertSame([2, 3], $read($other, $jobs()->limit(10)->forUpdate()->skipLocked()->prepare($otherDialect)));
            $this->assertSame([2, 3], $read($other, $jobs()->limit(10)->forShare()->skipLocked()->prepare($otherDialect)));

            $refusedAtOnce($jobs()->where(Expr::eq('id', 1))->forShare()->noWait());
            $other->rollBack();
            $this->pdo->rollBack();

            $this->pdo->beginTransaction();
            $this->assertSame([1], $read($this->pdo, $jobs()->where(Expr::eq('id', 1))->forShare()->prepare($this->dialect)));
            $other->beginTransaction();
            $this->assertSame([1], $read($other, $jobs()->where(Expr::eq('id', 1))->forShare()->noWait()->prepare($otherDialect)));
            $refusedAtOnce($jobs()->where(Expr::eq('id', 1))->forUpdate()->noWait());
            $other->rollBack();
            $this->pdo->rollBack();
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $this->pdo->exec('DROP TABLE IF EXISTS sqlb_jobs');
        }
    }

    /**
     * What each dialect refuses about a lock, its server rejects, and what each writes in its place,
     * its server runs (#69).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testALockRunsAsTheDialectWritesIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $users = static fn (): Select => Select::create()->select('id')->from('users')->orderBy('id');

        if ($engine === 'mariadb') {
            $rejected = ['SELECT id FROM users FOR SHARE', 'SELECT id FROM users FOR UPDATE OF users', 'SELECT id FROM users FOR UPDATE LIMIT 1'];
            $run = [
                $users()->limit(3)->offset(0)->forShare()->noWait(),
                Select::create()->select('email')->from('users')->groupBy('email')->having(Expr::gt(Expr::count(), 0))->forUpdate(),
                Set::create($users()->forUpdate())->union(Select::create()->select('id')->from('users')),
            ];
        } else {
            $rejected = [
                'SELECT email FROM users GROUP BY email FOR UPDATE',
                'SELECT email FROM users GROUP BY email HAVING COUNT(*) > 0 FOR UPDATE',
                'SELECT DISTINCT email FROM users FOR SHARE',
                '(SELECT id FROM users FOR UPDATE) UNION (SELECT id FROM users)',
            ];
            $run = [
                Select::create()->select('u.id')->from('users', 'u')->limit(3)->forShare('u')->noWait(),
                Select::create()->select('d.email', Expr::count())->from(Select::create()->select('email')->from('users')->forUpdate(), 'd')->groupBy('d.email'),
                Set::create(Select::create()->select('d.id')->from($users()->forUpdate(), 'd'))->union(Select::create()->select('id')->from('users')),
            ];
        }

        foreach ($run as $query) {
            $this->assertCount(3, $this->rows($query->prepare($this->dialect)), $query->toSql($this->dialect));
        }

        foreach ($rejected as $sql) {
            try {
                $this->execute($sql);
                $this->fail("The server ran {$sql}.");
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Each feature a version of its engine brought, on the server the case runs on: the dialect at the
     * server's version renders it exactly where the server runs it (#73). On the oldest server a dialect
     * takes, that is what lets it render every feature but those it still has a version for.
     *
     * Where the dialect supports the feature, the statement runs. Where it does not, the dialect
     * refuses it, and the statement a dialect of that engine renders with no version gate in its way is
     * one the server rejects, so that the refusal is never of something the server runs. One server
     * proves both sides of each gate for its own version; the pipeline's two prove those two.
     *
     * A feature that a server can take and build otherwise carries a check of what it built (#86).
     *
     * A statement that needs more than the fixture carries what to run first (#90), and what to run
     * after, whether the case passes or fails, which drops the tables it made (#94).
     *
     * @param 'mariadb'|'postgres'     $engine
     * @param Closure(Dialect): string $statement
     * @param null|Closure(PDO): bool  $built
     * @param list<string>             $setup
     * @param list<string>             $teardown
     */
    #[DataProvider('versionGates')]
    public function testAFeatureFromAVersionRunsExactlyWhereTheDialectSupportsIt(
        string $engine,
        bool $emulate,
        Feature $feature,
        Closure $statement,
        ?Closure $built,
        array $setup,
        array $teardown,
    ): void {
        $this->open($engine, $emulate);

        try {
            foreach ($setup as $sql) {
                $this->pdo->exec($sql);
            }

            if ($this->dialect->supports($feature)) {
                $this->execute($statement($this->dialect));

                if ($built !== null) {
                    $this->assertTrue($built($this->pdo), "The server took {$feature->name} and built something else.");
                }

                return;
            }

            $refused = false;

            try {
                $statement($this->dialect);
            } catch (UnsupportedFeatureException) {
                $refused = true;
            }

            $this->assertTrue($refused, "{$feature->name} rendered on a dialect that does not support it.");
            $ungated = $statement($engine === 'mariadb' ? new MariaDbDialect('999') : new PostgresDialect('999'));

            $this->expectException(PDOException::class);
            $this->execute($ungated);
        } finally {
            foreach ($teardown as $sql) {
                $this->pdo->exec($sql);
            }
        }
    }

    /**
     * Each feature a version of its engine brought, with a statement that uses it on the seeded table,
     * and, where a server can take that statement and build something else, a check of what was built,
     * in both prepare modes. A statement that needs more than the seeded table carries what to run
     * first, and what to run after.
     *
     * @return iterable<string, array{'mariadb'|'postgres', bool, Feature, Closure(Dialect): string, null|Closure(PDO): bool, list<string>, list<string>}>
     */
    public static function versionGates(): iterable
    {
        $merge = static fn (): Merge => Merge::create()->into('users', 't')
            ->using(Select::create()->select('id')->from('users')->where(Expr::eq('id', 1)), 's')
            ->on(Expr::eq('t.id', Expr::ref('s.id')))
            ->whenMatchedUpdate(['backup' => 'merged'])
        ;
        $gates = [
            ['mariadb', Feature::InsertReturning, static fn (Dialect $d): string => Insert::create()->into('users')->columns('id', 'email')->values(4, 'dan@example.test')->returning('id')->toSql($d)],
            ['mariadb', Feature::UpdateReturning, static fn (Dialect $d): string => Update::create()->table('users')->set('email', 'eve@example.test')->where(Expr::eq('id', 1))->returning('id')->toSql($d)],
            ['mariadb', Feature::DeleteReturning, static fn (Dialect $d): string => Delete::create()->from('users')->where(Expr::eq('id', 3))->returning('id')->toSql($d)],
            ['mariadb', Feature::DeleteAlias, static fn (Dialect $d): string => Delete::create()->from('users', 'u')->where(Expr::eq('u.id', 3))->toSql($d)],
            [
                'mariadb',
                Feature::DeleteUsingOrderByLimit,
                static fn (Dialect $d): string => Delete::create()->from('users', 'u')->using('users', 'v')->where(Expr::eq('v.id', Expr::ref('u.id')))
                    ->orderBy('u.id', Direction::DESC)->limit(1)->toSql($d),
            ],
            ['mariadb', Feature::LockSkipLocked, static fn (Dialect $d): string => Select::create()->select('id')->from('users')->forUpdate()->skipLocked()->toSql($d)],
            ['mariadb', Feature::ExceptAll, static fn (Dialect $d): string => Set::create(Select::create()->select('id')->from('users'))->except(Select::create()->select('id')->from('users')->where(Expr::eq('id', 1)), all: true)->toSql($d)],
            ['mariadb', Feature::IntersectAll, static fn (Dialect $d): string => Set::create(Select::create()->select('id')->from('users'))->intersect(Select::create()->select('id')->from('users')->where(Expr::eq('id', 1)), all: true)->toSql($d)],
            ['mariadb', Feature::RenameColumn, static fn (Dialect $d): string => Table::alter('users')->renameColumn('email', 'mail')->toSql($d)],
            ['mariadb', Feature::RenameWithOtherChanges, static fn (Dialect $d): string => Table::alter('users')->renameColumn('email', 'mail')->addColumn(Column::create('n', DataType::Int))->toSql($d)],
            ['postgres', Feature::Merge, static fn (Dialect $d): string => $merge()->toSql($d)],
            ['postgres', Feature::MergeReturning, static fn (Dialect $d): string => $merge()->returning('t.id')->toSql($d)],
            ['postgres', Feature::NullsDistinct, static fn (Dialect $d): string => Table::alter('users')->constraint(UniqueKey::create('users_email_uq')->columns(['email'])->nullsNotDistinct())->toSql($d)],
            [
                'postgres',
                Feature::VirtualGeneratedColumn,
                static fn (Dialect $d): string => Table::alter('users')->addColumn(Column::create('email_key', DataType::VarChar)->length(32)->generatedAs(Expr::func('LOWER', 'email')))->toSql($d),
            ],
        ];
        $expression = [
            'postgres',
            Feature::ModifyGeneratedColumn,
            static fn (Dialect $d): string => Table::alter('users')
                ->modifyColumn(Column::create('email_key', DataType::VarChar)->length(40)->generatedAs(Expr::func('UPPER', 'email'), stored: true))
                ->toSql($d),
            null,
            ['ALTER TABLE users ADD COLUMN email_key VARCHAR(32) GENERATED ALWAYS AS (LOWER(email)) STORED'],
            [],
        ];
        // MariaDB has taken DESC on a key and built the key ascending, which SHOW INDEX reads as A and not as D.
        $descending = [
            'mariadb',
            Feature::DescendingIndex,
            static fn (Dialect $d): string => Index::create('users_email_desc')->table('users')->columns([new Order('email', Direction::DESC)])->toSql($d),
            static function (PDO $pdo): bool {
                $statement = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'users_email_desc'");

                return $statement instanceof PDOStatement && $statement->fetchColumn(5) === 'D';
            },
        ];

        // MariaDB takes no foreign key on a temporary table, so the case makes two tables and drops them.
        $tables = ['DROP TABLE IF EXISTS sqlb_g_kid', 'DROP TABLE IF EXISTS sqlb_g_parent'];
        $key = static fn (): ForeignKey => ForeignKey::create('sqlb_g_fk')->columns(['parent_id'])->references('sqlb_g_parent', ['id']);
        $redefined = [
            'mariadb',
            Feature::RedefineForeignKey,
            static fn (Dialect $d): string => Table::alter('sqlb_g_kid')->dropConstraint($key())->constraint($key()->onDelete(ForeignKeyAction::CASCADE))->toSql($d),
            null,
            [...$tables, 'CREATE TABLE sqlb_g_parent (id INT PRIMARY KEY)', 'CREATE TABLE sqlb_g_kid (parent_id INT, CONSTRAINT sqlb_g_fk FOREIGN KEY (parent_id) REFERENCES sqlb_g_parent (id))'],
            $tables,
        ];

        foreach ([...array_map(static fn (array $gate): array => [...$gate, null, [], []], $gates), [...$descending, [], []], $expression, $redefined] as [$engine, $feature, $statement, $built, $setup, $teardown]) {
            $name = $engine === 'mariadb' ? 'MariaDB' : 'PostgreSQL';

            yield "{$feature->name} on {$name}, native prepares" => [$engine, false, $feature, $statement, $built, $setup, $teardown];

            yield "{$feature->name} on {$name}, emulated prepares" => [$engine, true, $feature, $statement, $built, $setup, $teardown];
        }
    }

    /** Every feature a dialect gives a version for has a case above, so that no gate goes unrun. */
    public function testEveryFeatureFromAVersionHasAStatementOnItsEngine(): void
    {
        $gated = [];

        foreach (self::versionGates() as [$engine, , $feature]) {
            $gated[] = "{$engine} {$feature->name}";
        }

        foreach (['mariadb' => new MariaDbDialect(), 'postgres' => new PostgresDialect()] as $engine => $dialect) {
            foreach (Feature::cases() as $feature) {
                if (is_string($dialect->supportedSince($feature))) {
                    $this->assertContains("{$engine} {$feature->name}", $gated);
                }
            }
        }
    }

    /**
     * An UPDATE and a DELETE that read another table run on both engines, as each dialect writes
     * them: PostgreSQL's `FROM` and `USING`, and MariaDB's multi-table forms (#80). The column the
     * UPDATE sets is one both tables have, which MariaDB reads as ambiguous unless it is qualified.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAWriteThatReadsAnotherTableRunsOnBothEngines(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_audit (id INT PRIMARY KEY, user_id INT NOT NULL, backup VARCHAR(32) NOT NULL)');
        $this->pdo->exec("INSERT INTO sqlb_audit (id, user_id, backup) VALUES (10, 1, 'ana@new.test'), (11, 2, 'bia@new.test')");
        $joined = Expr::eq('a.user_id', Expr::ref('u.id'));

        $update = Update::create()->table('users', 'u')->set('backup', Expr::ref('a.backup'))->from('sqlb_audit', 'a')->where($joined);
        $this->assertSame(2, $this->change($update->prepare($this->dialect)));
        $this->assertSame(['ana@new.test', 'bia@new.test', null], $this->rows(Select::create()->select('backup')->from('users')->orderBy('id')->prepare($this->dialect)));

        $delete = Delete::create()->from('users', 'u')->using('sqlb_audit', 'a')->where($joined)->andWhere(Expr::gt('a.id', 10));
        $this->assertSame(1, $this->change($delete->prepare($this->dialect)));
        $this->assertSame([1, 3], $this->rows(Select::create()->select('id')->from('users')->orderBy('id')->prepare($this->dialect)));
    }

    /**
     * MariaDB's multi-table UPDATE takes a LIMIT, and the sorted one the dialect refuses is one it
     * gets wrong: sorted on the other table's column, it sets each row from the last row the join
     * read (MDEV-41585). Where the last assertion fails, MariaDB sets those rows right, and the
     * refusal of ORDER BY beside `from()` can become a version gate (#80).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testASortedMultiTableUpdateIsRefusedForTheRowsMariaDbWouldSet(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $backups = fn (): array => $this->rows(Select::create()->select('backup')->from('users')->orderBy('id')->prepare($this->dialect));
        $update = Update::create()->table('users', 'u')->set('backup', Expr::ref('v.email'))->from('users', 'v')
            ->where(Expr::eq('v.id', Expr::add(Expr::ref('u.id'), 1)))
        ;
        $right = ['bia@example.test', 'cris@example.test', null];

        $this->assertSame(1, $this->change((clone $update)->limit(1)->prepare($this->dialect)));
        $this->execute($update->toSql($this->dialect));
        $this->assertSame($right, $backups());

        $refused = false;

        try {
            (clone $update)->orderBy('v.id', Direction::DESC)->toSql($this->dialect);
        } catch (UnsupportedFeatureException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'ORDER BY rendered beside from() on MariaDB.');
        $this->pdo->exec('UPDATE users SET backup = NULL');
        // The statement the dialect writes without its ORDER BY, sorted by hand.
        $this->execute($update->toSql($this->dialect) . ' ORDER BY `v`.`id` DESC');
        $this->assertNotSame($right, $backups(), 'MariaDB now sets a sorted multi-table UPDATE from the rows it updates.');
    }

    /**
     * A named constraint as the conflict target, which only PostgreSQL takes (#70).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAConstraintIsTheConflictTarget(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('ALTER TABLE users ADD CONSTRAINT uq_users_email UNIQUE (email)');

        $upsert = Insert::create()->into('users')->columns('id', 'email', 'backup')->values(9, 'ana@example.test', 'from nine')
            ->onConflictConstraint('uq_users_email')->doUpdate(['backup' => Expr::excluded('backup')])
        ;

        $this->assertSame(1, $this->change($upsert->prepare($this->dialect)));
        $this->assertSame(['from nine'], $this->rows(Select::create()->select('backup')->from('users')->where(Expr::eq('id', 1))->prepare($this->dialect)));
    }

    /**
     * A date and time a `TIMESTAMPTZ` column receives with its offset, so that it stores the instant
     * the value names whatever the session's time zone (#75).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testATimestampWithTimeZoneStoresTheInstant(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec("SET TIME ZONE 'UTC'");
        $this->pdo->exec('CREATE TEMPORARY TABLE moments (at TIMESTAMPTZ NOT NULL)');

        $insert = Insert::create()->into('moments')->columns('at')->values(new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00')))->prepare($this->dialect);
        $insert->bindTo($this->prepare($insert))->execute();

        $stored = $this->pdo->query('SELECT at::text FROM moments');
        $this->assertInstanceOf(PDOStatement::class, $stored);

        $this->assertSame(['2026-12-16 13:00:00+00'], $stored->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * An index created and dropped in a schema off the search path, beside an index of the same name
     * on it, with the schema given on its table (#122). Rendered without it, the DROP removed the other
     * index and reported success. Then an index whose name holds that other schema and a dot, which
     * are part of its name (#128). PostgreSQL runs DDL inside a transaction, and the case rolls it
     * back, so the schemas leave nothing behind.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAnIndexIsCreatedAndDroppedInItsTablesSchema(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->beginTransaction();

        try {
            $this->pdo->exec('CREATE SCHEMA sqlb_kept');
            $this->pdo->exec('CREATE SCHEMA sqlb_path');
            $this->pdo->exec('SET LOCAL search_path = sqlb_path');
            $this->pdo->exec('CREATE TABLE sqlb_kept.t (a INT)');
            $this->pdo->exec('CREATE TABLE sqlb_path.t (a INT)');
            $this->pdo->exec('CREATE INDEX ix ON sqlb_path.t (a)');

            $this->pdo->exec(Index::create('ix')->table('sqlb_kept.t')->columns(['a'])->toSql($this->dialect));
            $this->assertSame(['sqlb_kept.ix', 'sqlb_path.ix'], $this->indexes());

            $this->pdo->exec(Index::drop('ix')->table('sqlb_kept.t')->toSql($this->dialect));
            $this->assertSame(['sqlb_path.ix'], $this->indexes());

            $this->pdo->exec(Index::create('sqlb_path.ix')->table('sqlb_kept.t')->columns(['a'])->toSql($this->dialect));
            $this->assertSame(['sqlb_kept."sqlb_path.ix"', 'sqlb_path.ix'], $this->indexes());

            $this->pdo->exec(Index::drop('sqlb_path.ix')->table('sqlb_kept.t')->toSql($this->dialect));
            $this->assertSame(['sqlb_path.ix'], $this->indexes());
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * A table renamed in a schema off the search path stays in it, so the statements after the rename
     * find it there. Named without the schema, they found no table. PostgreSQL runs DDL inside a
     * transaction, and the case rolls it back, so the schema leaves nothing behind.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testATableRenamedInItsSchemaStaysThere(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->beginTransaction();

        try {
            $this->pdo->exec('CREATE SCHEMA sqlb_kept');
            $this->pdo->exec('CREATE TABLE sqlb_kept.t (a INT)');

            $alter = Table::alter('sqlb_kept.t')
                ->renameTo('u')
                ->addColumn(Column::create('b', DataType::Int))
                ->index(Index::create('ix_b')->columns(['b']))
            ;

            foreach ($alter->toStatements($this->dialect) as $sql) {
                $this->pdo->exec($sql);
            }

            $columns = $this->pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'sqlb_kept' AND table_name = 'u' ORDER BY ordinal_position");
            $this->assertInstanceOf(PDOStatement::class, $columns);
            $this->assertSame(['a', 'b'], $columns->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame(['sqlb_kept.ix_b'], $this->indexes());
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * A dot escaped in the name of a table, a column, a key and an alias, which each engine keeps in the
     * name (#174). Split there, the name was another table's, or no name at all. The builder renders no
     * temporary table, so the case makes it one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testANameKeepsItsEscapedDot(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $create = Table::create('sqlb\.t')
            ->column(Column::create('id', DataType::Int)->primaryKey())
            ->column(Column::create('full\.name', DataType::VarChar)->length(32))
            ->constraint(UniqueKey::create('sqlb\.uq')->columns(['full\.name']))
        ;
        $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create->toSql($this->dialect)));

        $insert = Insert::create()->into('sqlb\.t')->columns('id', 'full\.name')->values(1, 'ana')->values(2, 'bia');
        $this->assertSame(2, $this->change($insert->prepare($this->dialect)));
        $upsert = Insert::create()->into('sqlb\.t')->columns('id', 'full\.name')->values(1, 'eva')->onConflict('id')->doUpdate(['full\.name' => Expr::excluded('full\.name')]);
        $this->change($upsert->prepare($this->dialect));
        $update = Update::create()->table('sqlb\.t')->set('full\.name', Expr::ref('users.email'))->from('users')->where(Expr::and(Expr::eq('sqlb\.t.id', 2), Expr::eq('users.id', 2)));
        $this->assertSame(1, $this->change($update->prepare($this->dialect)));

        $names = Select::create()->select(Expr::col('sqlb\.t.full\.name', 'the\.name'))->from('sqlb\.t')->orderBy('the\.name');
        $rows = $this->pdo->query($names->toSql($this->dialect));
        $this->assertInstanceOf(PDOStatement::class, $rows);
        $this->assertSame([['the.name' => 'bia@example.test'], ['the.name' => 'eva']], $rows->fetchAll(PDO::FETCH_ASSOC));

        $this->pdo->exec(Table::alter('sqlb\.t')->renameTo('sqlb\.u')->toSql($this->dialect));
        $this->assertSame(1, $this->change(Delete::create()->from('sqlb\.u')->where(Expr::eq('full\.name', 'eva'))->prepare($this->dialect)));
        $this->assertSame([['2']], $this->table("SELECT id FROM {$this->quote}sqlb.u{$this->quote}"));
    }

    /**
     * The same in a schema of PostgreSQL's (#174): the table is created there, renamed and renamed back
     * by the reverse, referenced by another, and its index dropped from the schema. A name taken from the
     * catalog and escaped is the table's again. PostgreSQL runs DDL inside a transaction, and the case
     * rolls it back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testATableNamedWithADotStaysInItsSchema(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->beginTransaction();

        try {
            $this->pdo->exec('CREATE SCHEMA sqlb_kept');
            $run = function (Statement $statement): void {
                foreach ($statement->toStatements($this->dialect) as $sql) {
                    $this->pdo->exec($sql);
                }
            };
            $tables = "SELECT tablename FROM pg_tables WHERE schemaname = 'sqlb_kept' ORDER BY 1";
            $run(Table::create('sqlb_kept.user\.rule')->column(Column::create('id', DataType::Int)->primaryKey())->index(Index::create('ix')->columns(['id'])));
            $run(Table::create('sqlb_kept.child')->column(Column::create('rule', DataType::Int))->constraint(ForeignKey::create('fk')->columns(['rule'])->references('sqlb_kept.user\.rule', ['id'])));
            $this->assertSame([['child'], ['user.rule']], $this->table($tables));

            $rename = Table::alter('sqlb_kept.user\.rule')->renameTo('user\.role')->addColumn(Column::create('b', DataType::Int));
            $run($rename);
            $this->assertSame([['child'], ['user.role']], $this->table($tables));
            $run($rename->reverse());
            $this->assertSame([['child'], ['user.rule']], $this->table($tables));

            $run(Index::drop('ix')->table('sqlb_kept.user\.rule'));
            $this->assertSame(['sqlb_kept."user.rule_pkey"'], $this->indexes());

            foreach ($this->table($tables) as [$name]) {
                $run(Table::drop('sqlb_kept.' . Name::escape((string) $name)));
            }
            $this->assertSame([], $this->table($tables));
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * A schema in a table's new name, which the dialect refuses and the server rejects as a syntax error:
     * the schema the table is in, as any other (#145). The same name without one renames the table.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testATablesNewNameTakesNoSchema(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_t (a INT)');

        foreach (['pg_temp.sqlb_u', 'public.sqlb_u'] as $name) {
            try {
                Table::alter('sqlb_t')->renameTo($name)->toSql($this->dialect);
                $this->fail("The dialect renames a table to {$name}.");
            } catch (UnsupportedFeatureException) {
            }

            try {
                $this->pdo->exec("ALTER TABLE sqlb_t RENAME TO {$name}");
                $this->fail("PostgreSQL renames a table to {$name}.");
            } catch (PDOException $rejection) {
                $this->assertSame('42601', $rejection->getCode());
            }
        }

        $this->pdo->exec(Table::alter('sqlb_t')->renameTo('sqlb_u')->toSql($this->dialect));
        $this->assertSame(['a integer'], $this->temporaryColumns($engine, 'sqlb_u'));
    }

    /**
     * A foreign key and a CHECK added `NOT VALID` over rows that break them (#171). Each binds every
     * row written from then on, and fails to validate until the rows it was added over are right.
     *
     * The validation takes a lock that no write waits for, and beside another operation of its ALTER
     * TABLE one that every write does, which is why toStatements() keeps it apart. The reverse then
     * validates again, which changes nothing, and drops both.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAConstraintAddedNotValidIsValidatedWhileTheTableTakesWrites(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_order (id INT PRIMARY KEY, user_id INT, amount INT, note INT)');
        $this->pdo->exec('INSERT INTO sqlb_order (id, user_id, amount) VALUES (1, 1, 10), (2, 9, -5)');
        $valid = fn (): array => $this->table("SELECT conname, convalidated FROM pg_constraint WHERE conrelid = 'sqlb_order'::regclass AND contype IN ('c', 'f') ORDER BY conname");
        // The locks a statement holds on the table, in a transaction of its own, which is undone.
        $locks = function (string $sql): array {
            $this->pdo->beginTransaction();

            try {
                $this->pdo->exec($sql);

                return $this->table("SELECT mode FROM pg_locks WHERE pid = pg_backend_pid() AND relation = 'sqlb_order'::regclass AND mode NOT IN ('AccessShareLock', 'RowShareLock') ORDER BY mode");
            } finally {
                $this->pdo->rollBack();
            }
        };

        $add = Table::alter('sqlb_order')
            ->constraint(ForeignKey::create('sqlb_order_fk')->columns(['user_id'])->references('users', ['id'])->onDelete(ForeignKeyAction::CASCADE)->notValid())
            ->constraint(Check::create('sqlb_order_ck')->condition(Expr::gt('amount', 0))->notValid())
        ;
        $validate = Table::alter('sqlb_order')->validateConstraint('sqlb_order_ck')->validateConstraint('sqlb_order_fk');

        $this->pdo->exec($add->toSql($this->dialect));
        $this->assertSame([['sqlb_order_ck', '0'], ['sqlb_order_fk', '0']], $valid());
        $this->assertFalse($this->writes('INSERT INTO sqlb_order (id, user_id, amount) VALUES (3, 9, 10)'), 'The foreign key takes a new row that breaks it.');
        $this->assertFalse($this->writes('INSERT INTO sqlb_order (id, user_id, amount) VALUES (3, 1, -5)'), 'The CHECK takes a new row that breaks it.');
        $this->assertTrue($this->writes('INSERT INTO sqlb_order (id, user_id, amount) VALUES (3, 2, 7)'));

        foreach (['sqlb_order_ck', 'sqlb_order_fk'] as $name) {
            $this->assertFalse($this->writes(Table::alter('sqlb_order')->validateConstraint($name)->toSql($this->dialect)), "{$name} validates over a row that breaks it.");
        }

        $this->pdo->exec('UPDATE sqlb_order SET amount = 5, user_id = 3 WHERE id = 2');
        $this->assertSame([['ShareUpdateExclusiveLock']], $locks($validate->toSql($this->dialect)));
        $this->assertContains(['AccessExclusiveLock'], $locks('ALTER TABLE sqlb_order VALIDATE CONSTRAINT sqlb_order_fk, DROP COLUMN note'));
        $this->assertSame([['sqlb_order_ck', '0'], ['sqlb_order_fk', '0']], $valid());

        $this->pdo->exec($validate->toSql($this->dialect));
        $this->assertSame([['sqlb_order_ck', '1'], ['sqlb_order_fk', '1']], $valid());

        foreach ([$validate->reverse(), $add->reverse()] as $undo) {
            $this->pdo->exec($undo->toSql($this->dialect));
        }

        $this->assertSame([], $valid());
    }

    /**
     * The same added and validated by one Table::alter(), and by its reverse undone, as the statements
     * the dialect splits it into. Validated and dropped in one ALTER TABLE, PostgreSQL finds no
     * constraint to validate, so the reverse runs only because it is split too.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAConstraintAddedAndValidatedTogetherIsUndoneByItsReverse(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->pdo->exec('CREATE TEMPORARY TABLE sqlb_order (id INT PRIMARY KEY, amount INT)');
        $check = Check::create('sqlb_order_ck')->condition(Expr::gt('amount', 0));
        $valid = fn (): array => $this->table("SELECT convalidated FROM pg_constraint WHERE conrelid = 'sqlb_order'::regclass AND contype = 'c'");
        $table = Table::alter('sqlb_order')->constraint($check->notValid())->validateConstraint('sqlb_order_ck');

        foreach ([[$table, [['1']]], [$table->reverse(), []]] as [$alter, $constraints]) {
            $statements = $alter->toStatements($this->dialect);
            $this->assertCount(2, $statements);

            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }

            $this->assertSame($constraints, $valid());
        }

        $this->pdo->exec(Table::alter('sqlb_order')->constraint($check)->toSql($this->dialect));
        $this->assertFalse($this->writes('ALTER TABLE sqlb_order VALIDATE CONSTRAINT sqlb_order_ck, DROP CONSTRAINT sqlb_order_ck'));
    }

    /**
     * PostgreSQL has neither clause, as its dialect says, and rejects both as syntax errors.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testPostgresHasNoClauseForALockOrAnAlgorithm(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $add = 'ALTER TABLE users ADD COLUMN added INT';

        foreach ([AlterLock::None, AlterAlgorithm::Instant] as $clause) {
            try {
                $this->pdo->exec($add . ($clause instanceof AlterLock ? ", LOCK={$clause->value}" : ", ALGORITHM={$clause->value}"));
                $this->fail('PostgreSQL takes the clause, so its dialect no longer has to refuse it.');
            } catch (PDOException $rejection) {
                $this->assertSame('42601', $rejection->errorInfo[0] ?? null);
            }
        }

        $this->execute($add);
    }

    /**
     * What uses a column keeps PostgreSQL from changing its type, even to the one it has: a view, a
     * generated column, a trigger that fires on the column or reads it in its WHEN, and a row security
     * policy (#182). A change given the definition the column had writes no type where it stays the same,
     * so the nullability and the default change under each, and change back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAColumnThatKeepsItsTypeChangesUnderWhatUsesIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $was = Column::create('email', DataType::VarChar)->length(20)->nullable(false);
        $is = Column::create('email', DataType::VarChar)->length(20)->default('none');
        $change = Table::alter('sqlb_t')->modifyColumn($is, from: $was);
        $definition = fn (): array => $this->table("SELECT attnotnull, pg_get_expr(adbin, adrelid) FROM pg_attribute LEFT JOIN pg_attrdef ON adrelid = attrelid AND adnum = attnum WHERE attrelid = 'sqlb_t'::regclass AND attname = 'email'");
        $uses = [
            'CREATE TEMPORARY VIEW sqlb_v AS SELECT email FROM sqlb_t',
            'ALTER TABLE sqlb_t ADD COLUMN lowered VARCHAR(20) GENERATED ALWAYS AS (LOWER(email)) STORED',
            'CREATE TRIGGER sqlb_g BEFORE UPDATE OF email ON sqlb_t FOR EACH ROW EXECUTE FUNCTION suppress_redundant_updates_trigger()',
            "CREATE TRIGGER sqlb_g BEFORE UPDATE ON sqlb_t FOR EACH ROW WHEN (OLD.email <> '') EXECUTE FUNCTION suppress_redundant_updates_trigger()",
            "CREATE POLICY sqlb_p ON sqlb_t USING (email <> '')",
        ];

        foreach ($uses as $use) {
            $this->execute('CREATE TEMPORARY TABLE sqlb_t (email VARCHAR(20) NOT NULL)');
            $this->execute($use);

            try {
                $this->execute(Table::alter('sqlb_t')->modifyColumn($is)->toSql($this->dialect));
                $this->fail("PostgreSQL changes the type of a column under {$use}.");
            } catch (PDOException $rejection) {
                $this->assertStringContainsString('cannot alter type of a column used', $rejection->getMessage(), $use);
            }

            $this->execute($change->toSql($this->dialect));
            $this->assertSame([['0', "'none'::character varying"]], $definition());
            $this->execute($change->reverse()->toSql($this->dialect));
            $this->assertSame([['1', null]], $definition());

            $this->execute('DROP TABLE sqlb_t CASCADE');
        }
    }

    /**
     * A column that keeps its type keeps what PostgreSQL takes from one whose type is written, the same
     * one or not (#182): its collation, which goes back to the type's own, its statistics, and the file
     * of an index over a part of the table, which is built again.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAColumnThatKeepsItsTypeKeepsWhatChangingItTakes(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $column = static fn (): Column => Column::create('email', DataType::VarChar)->length(20);
        $this->execute('CREATE TEMPORARY TABLE sqlb_t (email VARCHAR(20) COLLATE "C")');
        $this->execute("INSERT INTO sqlb_t VALUES ('a'), ('b')");
        $this->execute('CREATE INDEX sqlb_i ON sqlb_t (email) WHERE email IS NOT NULL');
        $this->execute('ANALYZE sqlb_t');
        $has = fn (): array => $this->table("SELECT attcollation::regcollation, pg_relation_filenode('sqlb_i'), "
            . "(SELECT count(*) FROM pg_stats WHERE schemaname = pg_my_temp_schema()::regnamespace::text AND tablename = 'sqlb_t') "
            . "FROM pg_attribute WHERE attrelid = 'sqlb_t'::regclass AND attname = 'email'")[0];
        $had = $has();
        $this->assertSame(['"C"', '1'], [$had[0], $had[2]]);

        $this->execute(Table::alter('sqlb_t')->modifyColumn($column()->nullable(false), from: $column())->toSql($this->dialect));
        $this->assertSame($had, $has());

        $this->execute(Table::alter('sqlb_t')->modifyColumn($column()->nullable(false))->toSql($this->dialect));
        [$collation, $file, $statistics] = $has();
        $this->assertSame(['"default"', '0'], [$collation, $statistics]);
        $this->assertNotSame($had[1], $file);
    }

    /**
     * A column made NOT NULL over a valid CHECK that says so has PostgreSQL read no row, given the
     * definition it had (#182). PostgreSQL reads them all where the type is written beside it, and where
     * the same ALTER TABLE drops the CHECK.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAColumnMadeNotNullOverAValidCheckHasNoRowRead(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $column = static fn (): Column => Column::create('email', DataType::VarChar)->length(20);
        $check = Check::create('sqlb_ck')->condition(Expr::isNotNull('email'))->notValid();
        $change = static fn (?Column $from): Table => Table::alter('sqlb_t')->modifyColumn($column()->nullable(false), $from);
        // How often an ALTER TABLE reads the table whole, in a transaction of its own, which is undone.
        $reads = function (Table $alter): int {
            $scans = fn (): int => (int) $this->table("SELECT pg_stat_get_xact_numscans('sqlb_t'::regclass)")[0][0];
            $this->pdo->beginTransaction();

            try {
                $before = $scans();
                $this->execute($alter->toSql($this->dialect));

                return $scans() - $before;
            } finally {
                $this->pdo->rollBack();
            }
        };
        $this->execute('CREATE TEMPORARY TABLE sqlb_t (email VARCHAR(20))');
        $this->execute("INSERT INTO sqlb_t VALUES ('a'), ('b')");
        $this->execute(Table::alter('sqlb_t')->constraint($check)->toSql($this->dialect));

        $this->assertSame(1, $reads($change($column())), 'The CHECK is not valid yet.');
        $this->execute(Table::alter('sqlb_t')->validateConstraint('sqlb_ck')->toSql($this->dialect));
        $this->assertSame(0, $reads($change($column())));
        $this->assertSame(1, $reads($change(null)));
        $this->assertSame(1, $reads($change($column())->dropConstraint($check)));
    }

    /**
     * A column that changes in its comment alone is changed under a lock that lets the table be read and
     * written, where its ALTER TABLE takes the one that lets nothing in (#182).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testACommentChangedAloneLeavesTheTableOpen(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $column = static fn (string $comment): Column => Column::create('email', DataType::VarChar)->length(20)->comment($comment);
        $alone = Table::alter('sqlb_t')->modifyColumn($column('new'), from: $column('old'));
        $run = function (Table $alter): void {
            foreach ($alter->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
        };
        // The locks an ALTER TABLE's statements hold on the table, in a transaction of its own, which is undone.
        $locks = function (Table $alter) use ($run): array {
            $this->pdo->beginTransaction();

            try {
                $run($alter);

                return array_column($this->table("SELECT mode FROM pg_locks WHERE pid = pg_backend_pid() AND relation = 'sqlb_t'::regclass"), 0);
            } finally {
                $this->pdo->rollBack();
            }
        };
        $this->execute('CREATE TEMPORARY TABLE sqlb_t (email VARCHAR(20))');

        $this->assertSame(['ShareUpdateExclusiveLock'], $locks($alone));
        $this->assertContains('AccessExclusiveLock', $locks(Table::alter('sqlb_t')->modifyColumn($column('new'))));

        foreach (['new' => $alone, 'old' => $alone->reverse()] as $comment => $alter) {
            $run($alter);
            $this->assertSame([[$comment]], $this->table("SELECT col_description('sqlb_t'::regclass, 1)"));
        }
    }

    /**
     * A stored generated column that keeps its expression is made NOT NULL without its table being
     * written again, as PostgreSQL writes it for the same expression, and changes its type with no
     * SET EXPRESSION either (#182).
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('postgres')]
    public function testAGeneratedColumnThatKeepsItsExpressionChangesWithoutIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $doubled = static fn (DataType $type, bool $nullable): Column => Column::create('b', $type)->nullable($nullable)->generatedAs(Expr::mul('a', 2), stored: true);
        $file = fn (): array => $this->table("SELECT pg_relation_filenode('sqlb_t')");
        $this->execute('CREATE TEMPORARY TABLE sqlb_t (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED)');
        $this->execute('INSERT INTO sqlb_t (a) VALUES (1), (2)');
        $written = $file();

        $this->execute(Table::alter('sqlb_t')->modifyColumn($doubled(DataType::Int, false), from: $doubled(DataType::Int, true))->toSql($this->dialect));
        $this->assertSame($written, $file());
        $this->assertFalse($this->writes('INSERT INTO sqlb_t (a) VALUES (NULL)'));

        $this->execute('ALTER TABLE sqlb_t ALTER COLUMN b SET EXPRESSION AS (a * 2)');
        $this->assertNotSame($written, $file());

        $this->execute(Table::alter('sqlb_t')->modifyColumn($doubled(DataType::BigInt, false), from: $doubled(DataType::Int, false))->toSql($this->dialect));
        $this->assertSame(['a integer', 'b bigint'], $this->temporaryColumns($engine, 'sqlb_t'));
        $this->execute('INSERT INTO sqlb_t (a) VALUES (3)');
        $this->assertSame([['1', '2'], ['2', '4'], ['3', '6']], $this->table('SELECT a, b FROM sqlb_t ORDER BY a'));
    }

    /**
     * What the MariaDB dialect refuses of the same (#171), MariaDB has no form of: both are syntax
     * errors, and a constraint is added only over rows that keep it.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testMariaDbAddsNoConstraintWithoutCheckingTheRows(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $check = Check::create('users_ck')->condition(Expr::gt('id', 1));

        foreach ([Table::alter('users')->constraint((clone $check)->notValid()), Table::alter('users')->validateConstraint('users_ck')] as $alter) {
            try {
                $alter->toSql($this->dialect);
                $this->fail('The dialect adds a constraint without checking the rows, or validates one.');
            } catch (UnsupportedFeatureException) {
            }

            try {
                $this->pdo->exec((string) $alter);
                $this->fail('MariaDB adds a constraint without checking the rows, or validates one.');
            } catch (PDOException $rejection) {
                $this->assertSame(1064, $rejection->errorInfo[1] ?? null);
            }
        }

        $add = Table::alter('users')->constraint($check)->toSql($this->dialect);
        $this->assertFalse($this->writes($add), 'MariaDB adds a CHECK over a row that breaks it.');
        $this->pdo->exec('DELETE FROM users WHERE id = 1');
        $this->assertTrue($this->writes($add));
    }

    /**
     * MariaDB refuses an ALTER TABLE that takes more work than its algorithm allows (#172), and makes
     * no change of it, the one it could make at once included. Each change here takes more than the one
     * before it. Each lock is taken where the change needs none, and a copy is made while the table is
     * written.
     *
     * MariaDB copies a temporary table for any change, so the case creates its table and drops it.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testMariaDbRefusesAChangePastWhatItsClausesAllow(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $algorithms = [AlterAlgorithm::Instant, AlterAlgorithm::NoCopy, AlterAlgorithm::Inplace, AlterAlgorithm::Copy];
        $changes = [
            'a column added' => static fn (Table $alter): Table => $alter->addColumn($int('added')),
            'an index added' => static fn (Table $alter): Table => $alter->index(Index::create('sqlb_l_ix')->columns(['n'])),
            'a column made NOT NULL' => static fn (Table $alter): Table => $alter->modifyColumn($int('n')->nullable(false)),
            'a column of another type' => static fn (Table $alter): Table => $alter->modifyColumn(Column::create('n', DataType::BigInt)),
        ];
        $fresh = function () use ($int): void {
            $this->execute('DROP TABLE IF EXISTS sqlb_l');
            $this->execute(Table::create('sqlb_l')->columns($int('id')->primaryKey(), $int('n'))->toSql($this->dialect));
            $this->execute('INSERT INTO sqlb_l (id, n) VALUES (1, 1)');
        };

        try {
            foreach (array_keys($changes) as $needs => $change) {
                foreach ($algorithms as $allows => $algorithm) {
                    $fresh();
                    $alter = $changes[$change](Table::alter('sqlb_l')->comment('changed'))->algorithm($algorithm)->toSql($this->dialect);

                    $this->assertSame($allows >= $needs, $this->writes($alter), "{$change} under {$algorithm->name}");
                    $this->assertSame($allows >= $needs ? ['' => 'changed'] : [], $this->comments($engine, 'sqlb_l'), "{$change} under {$algorithm->name}");
                }
            }

            foreach (AlterLock::cases() as $lock) {
                $fresh();
                $this->execute($changes['a column added'](Table::alter('sqlb_l'))->lock($lock)->algorithm(AlterAlgorithm::Default)->toSql($this->dialect));
            }

            $fresh();
            $copy = $changes['a column of another type'](Table::alter('sqlb_l'))->lock(AlterLock::None)->toSql($this->dialect);
            $this->assertTrue($this->writes($copy));
        } finally {
            $this->execute('DROP TABLE IF EXISTS sqlb_l');
        }
    }

    /**
     * MariaDB widens this column in place, and can undo it only by copying the table. The reverse keeps
     * the algorithm, so MariaDB refuses it rather than copy, until it is given another.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testAReverseIsRefusedWhereItTakesMoreThanItsChange(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $title = static fn (int $length): Column => Column::create('title', DataType::VarChar)->length($length);

        try {
            $this->execute('DROP TABLE IF EXISTS sqlb_l');
            $this->execute(Table::create('sqlb_l')->column($title(50))->toSql($this->dialect));
            $before = $this->definition($engine, 'sqlb_l');
            $widen = Table::alter('sqlb_l')->modifyColumn($title(60), from: $title(50))->algorithm(AlterAlgorithm::Inplace);
            $this->execute($widen->toSql($this->dialect));
            $after = $this->definition($engine, 'sqlb_l');

            $this->assertNotSame($before, $after);
            $this->assertFalse($this->writes($widen->reverse()->toSql($this->dialect)), 'MariaDB undoes in place what it takes a copy to undo.');
            $this->assertSame($after, $this->definition($engine, 'sqlb_l'));
            $this->execute($widen->reverse()->algorithm(AlterAlgorithm::Copy)->toSql($this->dialect));
            $this->assertSame($before, $this->definition($engine, 'sqlb_l'));
        } finally {
            $this->execute('DROP TABLE IF EXISTS sqlb_l');
        }
    }

    /**
     * A foreign key is dropped where the table is copied, and kept where it is renamed, under every
     * clause the dialect renders beside each. It refuses the rest: under `ALGORITHM=COPY`, MariaDB keeps
     * a foreign key that DROP CONSTRAINT names, as it does here, without a word (MDEV-28904), and loses
     * those of a table it renames (MDEV-25885), which it can leave behind in its dictionary, so no case
     * makes it.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testAForeignKeyIsDroppedByACopyAndKeptByARename(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $key = ForeignKey::create('sqlb_l_fk')->columns(['parent_id'])->references('sqlb_l_parent', ['id']);
        $orphan = fn (string $table): bool => $this->writes("INSERT INTO {$table} (id, parent_id) VALUES (9, 9)");
        $drop = function (): void {
            foreach (['sqlb_l', 'sqlb_l_renamed', 'sqlb_l_parent'] as $table) {
                $this->execute("DROP TABLE IF EXISTS {$table}");
            }
        };
        $drop();

        try {
            $this->execute(Table::create('sqlb_l_parent')->column($int('id')->primaryKey())->toSql($this->dialect));
            $this->execute(Table::create('sqlb_l')->columns($int('id')->primaryKey(), $int('parent_id'))->constraint($key)->toSql($this->dialect));

            foreach ([AlterAlgorithm::Default, AlterAlgorithm::Instant, AlterAlgorithm::NoCopy, AlterAlgorithm::Inplace] as $algorithm) {
                foreach ([AlterLock::Default, AlterLock::Exclusive] as $lock) {
                    $rename = Table::alter('sqlb_l')->renameTo('sqlb_l_renamed')->algorithm($algorithm)->lock($lock);
                    $this->execute($rename->toSql($this->dialect));
                    $this->assertFalse($orphan('sqlb_l_renamed'), "{$algorithm->name}, {$lock->name}");
                    $this->execute($rename->reverse()->toSql($this->dialect));
                    $this->assertFalse($orphan('sqlb_l'), "{$algorithm->name}, {$lock->name}");
                }
            }

            $named = Table::alter('sqlb_l')->dropConstraint('sqlb_l_fk')->algorithm(AlterAlgorithm::Copy);
            $this->execute((string) $named);
            $this->assertFalse($orphan('sqlb_l'), 'MariaDB drops the foreign key by its name, so the dialect no longer has to refuse it.');

            $this->execute(Table::alter('sqlb_l')->dropConstraint($key)->algorithm(AlterAlgorithm::Copy)->toSql($this->dialect));
            $this->assertTrue($orphan('sqlb_l'));

            $this->expectException(UnsupportedFeatureException::class);
            $named->toSql($this->dialect);
        } finally {
            $drop();
        }
    }

    /**
     * A constraint dropped by its name and added again by it. MariaDB takes no foreign key beside the DROP
     * CONSTRAINT of its name, so the dialect refuses the two in one ALTER TABLE and gives the second one
     * of its own; beside the DROP FOREIGN KEY that the key's definition renders it takes one, and it takes
     * a CHECK beside either.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testAConstraintDroppedByItsNameIsAddedAgainByIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $key = static fn (ForeignKeyAction $onDelete): ForeignKey => ForeignKey::create('sqlb_n_fk')->columns(['parent_id'])->references('sqlb_n_parent', ['id'])->onDelete($onDelete);
        $check = static fn (int $least): Check => Check::create('sqlb_n_ck')->condition(Expr::ge('n', $least));
        $alter = static fn (): Table => Table::alter('sqlb_n_kid');
        $held = fn (): array => array_values(array_filter($this->definition($engine, 'sqlb_n_kid'), static fn (string $line): bool => str_contains($line, 'CONSTRAINT')));
        $keeps = static fn (int $least, string $onDelete): array => ["CONSTRAINT `sqlb_n_ck` CHECK (`n` >= {$least})", 'CONSTRAINT `sqlb_n_fk` FOREIGN KEY (`parent_id`) REFERENCES `sqlb_n_parent` (`id`) ON DELETE ' . $onDelete];
        $drop = fn () => $this->execute('DROP TABLE IF EXISTS sqlb_n_kid, sqlb_n_parent');
        $drop();

        try {
            $this->execute(Table::create('sqlb_n_parent')->column(Column::create('id', DataType::Int)->primaryKey())->toSql($this->dialect));
            $this->execute(Table::create('sqlb_n_kid')->columns(Column::create('parent_id', DataType::Int), Column::create('n', DataType::Int))->constraint($key(ForeignKeyAction::CASCADE))->constraint($check(1))->toSql($this->dialect));
            $this->assertSame($keeps(1, 'CASCADE'), $held());

            $named = $alter()->dropConstraint('sqlb_n_fk')->constraint($key(ForeignKeyAction::SET_NULL));
            $this->assertFalse($this->writes((string) $named), 'MariaDB takes both in one ALTER TABLE, so the dialect no longer has to refuse it.');
            $this->assertSame($keeps(1, 'CASCADE'), $held());

            foreach ($named->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
            $this->assertSame($keeps(1, 'SET NULL'), $held());

            $this->execute($alter()->dropConstraint($key(ForeignKeyAction::SET_NULL))->constraint($key(ForeignKeyAction::CASCADE))->toSql($this->dialect));
            $this->assertSame($keeps(1, 'CASCADE'), $held());

            $this->execute($alter()->dropConstraint('sqlb_n_ck')->constraint($check(5))->toSql($this->dialect));
            $this->execute($alter()->dropConstraint($check(5))->constraint($check(7))->toSql($this->dialect));
            $this->assertSame($keeps(7, 'CASCADE'), $held());

            $this->expectException(UnsupportedFeatureException::class);
            $named->toSql($this->dialect);
        } finally {
            $drop();
        }
    }

    /**
     * A table run as its statements, then run again, which its guard makes create nothing. Its columns
     * take a precision and a scale, a JSON document stored parsed and a point in time, and it has two
     * indexes, which MariaDB takes inside the table and PostgreSQL after it. Then an ALTER TABLE, which
     * PostgreSQL splits at the index and at the table's rename. The builder renders no temporary table,
     * so the case makes the first statement create one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testATableRunsAsItsStatementsAndAgainAsNothing(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $table = Table::create('sqlb_t')
            ->column(Column::create('id', DataType::Int)->nullable(false))
            ->column(Column::create('price', DataType::Decimal)->precision(15, 2))
            ->column(Column::create('doc', DataType::Jsonb))
            ->column(Column::create('at', DataType::TimestampTz)->precision(3))
            ->index(Index::create('sqlb_t_price')->columns(['price']))
            ->index(Index::create('sqlb_t_id')->columns(['id'])->unique())
            ->ifNotExists()
        ;

        foreach ([1, 2] as $run) {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
            }
        }

        $this->assertSame(['sqlb_t_id', 'sqlb_t_price'], $this->temporaryIndexes($engine, 'sqlb_t'));
        $this->assertSame(match ($engine) {
            'mariadb' => ['id int(11)', 'price decimal(15,2)', 'doc longtext', 'at timestamp(3)'],
            'postgres' => ['id integer', 'price numeric(15,2)', 'doc jsonb', 'at timestamp(3) with time zone'],
        }, $this->temporaryColumns($engine, 'sqlb_t'));

        $this->pdo->exec($engine === 'mariadb' ? "SET time_zone = '+00:00'" : "SET TIME ZONE 'UTC'");
        $this->pdo->exec(Insert::create()->into('sqlb_t')->columns('id', 'price', 'doc', 'at')->values(1, '1.005', '{"a": [1, 2]}', '2024-01-01 10:00:00.1234')->toSql($this->dialect));
        $this->pdo->exec($engine === 'mariadb' ? "SET time_zone = '+09:00'" : "SET TIME ZONE 'Asia/Tokyo'");
        $row = $this->pdo->query(Select::create()->select('price', 'at')->select(Expr::json('doc')->path('a', 1)->text()->as('a1'))->from('sqlb_t')->toSql($this->dialect));
        $this->assertInstanceOf(PDOStatement::class, $row);
        $read = $row->fetch(PDO::FETCH_NUM);
        $this->assertIsArray($read);
        $this->assertSame(['1.01', '2024-01-01 19:00:00.123', '2'], [self::text($read[0]), substr((string) self::text($read[1]), 0, 23), self::text($read[2])]);

        try {
            $this->pdo->exec(Insert::create()->into('sqlb_t')->columns('id', 'doc')->values(2, '{bad')->toSql($this->dialect));
            $this->fail('A Jsonb column took text that is no JSON.');
        } catch (PDOException) {
        }

        $alter = Table::alter('sqlb_t')
            ->addColumn(Column::create('qty', DataType::Int))
            ->index(Index::create('sqlb_t_qty')->columns(['qty'])->ifNotExists())
            ->renameTo('sqlb_u')
            ->dropColumn('doc')
        ;
        $this->assertCount(['mariadb' => 2, 'postgres' => 4][$engine], $alter->toStatements($this->dialect));

        foreach ($alter->toStatements($this->dialect) as $sql) {
            $this->pdo->exec($sql);
        }

        $this->assertSame(['sqlb_t_id', 'sqlb_t_price', 'sqlb_t_qty'], $this->temporaryIndexes($engine, 'sqlb_u'));
        $this->assertSame(['id', 'price', 'at', 'qty'], array_map(static fn (string $column): string => explode(' ', $column)[0], $this->temporaryColumns($engine, 'sqlb_u')));
    }

    /**
     * Both engines, for a case that binds nothing, which one prepare mode is enough for.
     *
     * @return iterable<string, array{'mariadb'|'postgres', bool}>
     */
    public static function ddl(): iterable
    {
        yield 'MariaDB' => ['mariadb', false];

        yield 'PostgreSQL' => ['postgres', false];
    }

    /**
     * A column marked as the primary key and left nullable, in a table as it is created and added to one
     * that exists. PostgreSQL rejects one written `NULL PRIMARY KEY`, which MariaDB builds as NOT NULL
     * (#161). The builder renders no temporary table, so the case makes each table one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAPrimaryKeyLeftNullableTakesNoNull(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $key = Column::create('code', DataType::Char)->length(2)->primaryKey();
        $created = Table::create('sqlb_k')->column($key)->column(Column::create('n', DataType::Int));
        $altered = Table::create('sqlb_a')->column(Column::create('n', DataType::Int));

        foreach ([$created, $altered] as $table) {
            $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table->toSql($this->dialect)));
        }
        $this->execute(Table::alter('sqlb_a')->addColumn($key)->toSql($this->dialect));

        foreach (['sqlb_k', 'sqlb_a'] as $table) {
            $this->assertTrue($this->writes("INSERT INTO {$table} (code, n) VALUES ('br', 1)"));
            $this->assertFalse($this->writes("INSERT INTO {$table} (code, n) VALUES ('br', 2)"), "{$table} took the key twice.");
            $this->assertFalse($this->writes("INSERT INTO {$table} (code, n) VALUES (NULL, 3)"), "{$table} took a NULL key.");
        }
    }

    /**
     * An index named with a dot, created on its own, inside a table's definition and by ALTER TABLE,
     * then dropped on its own, by ALTER TABLE and by the reverse of the one that added it. MariaDB
     * keeps the dot in the name, where the name split at it was an error (#128, #173). The builder
     * renders no temporary table, so the case makes it one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testAnIndexNameKeepsItsDot(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $table = Table::create('sqlb_t')->column(Column::create('a', DataType::Int))->index(Index::create('sqlb.inline')->columns(['a']));
        $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table->toSql($this->dialect)));
        $added = Table::alter('sqlb_t')->index(Index::create('sqlb.altered')->columns(['a']));
        $this->pdo->exec($added->toSql($this->dialect));
        $this->pdo->exec(Index::create('sqlb.created')->table('sqlb_t')->columns(['a'])->toSql($this->dialect));
        $this->assertSame(['sqlb.altered', 'sqlb.created', 'sqlb.inline'], $this->keys());

        foreach ([$added->reverse(), Index::drop('sqlb.created')->table('sqlb_t'), Table::alter('sqlb_t')->dropIndex('sqlb.inline')] as $drop) {
            $this->pdo->exec($drop->toSql($this->dialect));
        }
        $this->assertSame([], $this->keys());
    }

    /**
     * Tables of a database other than the connection's, by the dialect that writes a schema as one
     * (#176): created with a foreign key between them, written, read and joined by their whole names,
     * renamed by a name without a database, which keeps the table in its own, with a foreign key added
     * to itself by that name, and back by the reverse. The connection leaves its database for
     * `information_schema`, where no user can create a table, so a name that lost its database fails,
     * and the account needs no right on another.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('mariadb')]
    public function testASchemaIsADatabaseWhereTheDialectSaysSo(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->dialect = new MariaDbDialect($this->dialect->version, SchemaNames::Database);
        $own = Name::escape((string) $this->table('SELECT DATABASE()')[0][0]);
        [$parent, $child, $renamed] = ["{$own}.sqlb_parent", "{$own}.sqlb_child", "{$own}.sqlb_renamed"];
        $run = function (Statement ...$statements): void {
            foreach ($statements as $statement) {
                foreach ($statement->toStatements($this->dialect) as $sql) {
                    $this->execute($sql);
                }
            }
        };
        $held = fn (string $table): array => $this->table(
            Select::create()->select("{$table}.id", "{$parent}.id")->from($table)->join($parent, null, Expr::eqColumn("{$table}.parent", "{$parent}.id"))->orderBy("{$table}.id")->toSql($this->dialect)
        );
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $drop = static fn () => $run(Table::drop($child)->ifExists(), Table::drop($renamed)->ifExists(), Table::drop($parent)->ifExists());
        $this->execute('USE information_schema');
        $drop();

        try {
            $run(
                Table::create($parent)->column($int('id')->primaryKey()),
                Table::create($child)->columns($int('id')->primaryKey(), $int('parent'), $int('twin'))
                    ->constraint(ForeignKey::create('sqlb_fk')->columns(['parent'])->references($parent, ['id'])),
                Index::create('sqlb_ix')->table($child)->columns(['id', 'parent']),
                Insert::create()->into($parent)->columns('id')->values(1)->values(2),
                Insert::create()->into($child)->columns('id', 'parent')->values(1, 1)->values(2, 1)->values(3, 2),
                Update::create()->table($child)->set('id', 30)->from($parent)->where(Expr::and(Expr::eqColumn("{$child}.parent", "{$parent}.id"), Expr::eq("{$parent}.id", 2))),
                Delete::create()->from($child)->using($parent)->where(Expr::and(Expr::eqColumn("{$child}.parent", "{$parent}.id"), Expr::eq("{$child}.id", 1))),
                Index::drop('sqlb_ix')->table($child),
            );
            $this->assertSame([['2', '1'], ['30', '2']], $held($child));

            $rename = Table::alter($child)->renameTo('sqlb_renamed')->constraint(ForeignKey::create('sqlb_self')->columns(['twin'])->references('sqlb_renamed', ['id']));
            $run($rename);
            $this->assertSame([['2', '1'], ['30', '2']], $held($renamed));
            $run($rename->reverse());
            $this->assertSame([['2', '1'], ['30', '2']], $held($child));
        } finally {
            $drop();
        }
    }

    /**
     * Each part of an index, on the engine its dialect renders for (#86). What the dialect writes, the
     * server builds as written: PostgreSQL's catalog gives the definition back, and a row that breaks
     * a unique key on an expression, or on the rows a condition selects, is rejected. What the dialect
     * refuses, the server rejects. The indexes go on the seeded temporary table, which takes
     * `CONCURRENTLY` on PostgreSQL and `LOCK=NONE` on MariaDB as a table of its own does.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAnIndexIsBuiltAsItsDialectWritesIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $index = static fn (string $name): Index => Index::create($name)->table('users');
        $table = Table::create('sqlb_t')->column(Column::create('a', DataType::Int))->index(Index::create('sqlb_t_a')->columns(['a'])->concurrently());

        if ($engine === 'postgres') {
            $this->execute($index('users_email_lower')->columns([Expr::func('LOWER', 'email')])->unique()->concurrently()->toSql($this->dialect));
            $this->assertSame('CREATE UNIQUE INDEX users_email_lower ON users USING btree (lower((email)::text))', $this->indexDefinition('users_email_lower'));
            $this->assertFalse($this->inserts(4, 'ANA@example.test'));
            $this->execute(Index::drop('users_email_lower')->table('users')->concurrently()->toSql($this->dialect));

            $this->execute($index('users_email_live')->columns(['email'])->unique()->where(Expr::isNull('backup'))->toSql($this->dialect));
            $this->assertSame('CREATE UNIQUE INDEX users_email_live ON users USING btree (email) WHERE (backup IS NULL)', $this->indexDefinition('users_email_live'));
            $this->assertTrue($this->inserts(4, 'bia@example.test'));
            $this->assertFalse($this->inserts(5, 'ana@example.test'));

            $built = [
                'CREATE INDEX users_id_desc ON users USING btree (id DESC NULLS LAST) INCLUDE (email)' => $index('users_id_desc')
                    ->columns([new Order('id', Direction::DESC)->nullsLast()])->using(IndexMethod::BTree)->include(['email']),
                'CREATE INDEX users_email_hash ON users USING hash (email)' => $index('users_email_hash')->columns(['email'])->using(IndexMethod::Hash),
                'CREATE INDEX users_id_brin ON users USING brin (id)' => $index('users_id_brin')->columns(['id'])->using(IndexMethod::Brin),
                'CREATE INDEX users_email_spgist ON users USING spgist (email)' => $index('users_email_spgist')->columns(['email'])->using(IndexMethod::SpGist),
                'CREATE INDEX users_sum ON users USING btree (((id + 1)))' => $index('users_sum')->columns([Expr::add(Expr::ref('id'), 1)]),
            ];

            foreach ($built as $definition => $created) {
                $this->execute($created->toSql($this->dialect));
                $this->assertSame($definition, $this->indexDefinition($created->name));
            }

            // An index split from a new table drops CONCURRENTLY, which PostgreSQL rejects in a transaction.
            $this->pdo->beginTransaction();

            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
            }
            $this->pdo->commit();
            $this->assertSame(['sqlb_t_a'], $this->temporaryIndexes($engine, 'sqlb_t'));

            $this->pdo->beginTransaction();

            try {
                $this->pdo->exec('CREATE INDEX CONCURRENTLY sqlb_t_b ON sqlb_t (a)');
                $this->fail('The server ran CREATE INDEX CONCURRENTLY in a transaction.');
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            } finally {
                $this->pdo->rollBack();
            }

            $rejected = ['DROP INDEX CONCURRENTLY users_id_desc CASCADE', 'CREATE TEMPORARY TABLE sqlb_v (a INT, INDEX sqlb_v_a (a))'];
        } else {
            $this->execute($index('users_email_btree')->columns(['email'])->unique()->using(IndexMethod::BTree)->concurrently()->toSql($this->dialect));
            $this->execute(Table::alter('users')->index(Index::create('users_backup')->columns(['backup'])->concurrently())->toSql($this->dialect));
            $this->assertSame(['PRIMARY', 'users_backup', 'users_email_btree'], $this->temporaryIndexes($engine, 'users'));
            $this->assertFalse($this->inserts(4, 'ana@example.test'));
            $this->execute(Index::drop('users_email_btree')->table('users')->ifExists()->concurrently()->toSql($this->dialect));
            $this->assertSame(['PRIMARY', 'users_backup'], $this->temporaryIndexes($engine, 'users'));

            $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table->toSql($this->dialect)));
            $this->assertSame(['sqlb_t_a'], $this->temporaryIndexes($engine, 'sqlb_t'));

            $rejected = [
                'CREATE INDEX users_lower ON users ((LOWER(email)))',
                'CREATE INDEX users_nulls ON users (email NULLS LAST)',
                'CREATE INDEX users_live ON users (email) WHERE backup IS NULL',
                'CREATE INDEX users_cover ON users (email) INCLUDE (backup)',
                'CREATE INDEX users_gin ON users (email) USING GIN',
                'DROP INDEX users_backup ON users LOCK=NONE',
            ];
        }

        foreach ($rejected as $sql) {
            try {
                $this->execute($sql);
                $this->fail("The server ran {$sql}.");
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A generated column, on the engine its dialect renders for (#90). The server builds each kind as
     * the dialect writes it and computes it from its row, and a change of its expression recomputes it
     * and keeps its kind. MariaDB keeps a unique index on a virtual column, which is how it indexes an
     * expression, and PostgreSQL a primary key on a stored one. PostgreSQL rejects a value written to
     * a generated column, and MariaDB ignores one on a temporary table, which is what the case makes,
     * as the builder renders none. What the dialect refuses, the server rejects.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAGeneratedColumnIsComputedAsItsDialectWritesIt(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $label = static fn (string $separator, bool $stored): Column => Column::create('label', DataType::VarChar)->length(21)
            ->generatedAs(Expr::concat('b', Expr::val($separator), 'b'), stored: $stored)
        ;
        $table = Table::create('sqlb_g')
            ->column(Column::create('a', DataType::Int)->nullable(false))
            ->column(Column::create('b', DataType::VarChar)->length(10))
            ->column(Column::create('doubled', DataType::Int)->generatedAs(Expr::mul('a', 2), stored: true))
            ->column($label('-', false))
        ;
        $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table->toSql($this->dialect)));
        $this->assertSame(['doubled' => 'stored', 'label' => 'virtual'], $this->generatedColumns($engine, 'sqlb_g'));

        $this->execute(Insert::create()->into('sqlb_g')->columns('a', 'b')->values(1, 'x')->toSql($this->dialect));
        $this->execute(Insert::create()->into('sqlb_g')->columns('a', 'b')->values(2, 'y')->toSql($this->dialect));
        $written = [
            Insert::create()->into('sqlb_g')->columns('a', 'b', 'doubled')->values(3, 'z', 5)->toSql($this->dialect),
            Update::create()->table('sqlb_g')->set('doubled', 9)->where(Expr::eq('a', 1))->toSql($this->dialect),
        ];

        foreach ($written as $sql) {
            try {
                $this->execute($sql);
                $this->assertSame('mariadb', $engine, "The server ran {$sql}.");
            } catch (PDOException) {
                $this->assertSame('postgres', $engine);
            }
        }
        $computed = [['1', '2', 'x-x'], ['2', '4', 'y-y'], ['3', '6', 'z-z']];
        $this->assertSame(array_slice($computed, 0, $engine === 'mariadb' ? 3 : 2), $this->table('SELECT a, doubled, label FROM sqlb_g ORDER BY a'));

        $lower = Table::alter('sqlb_g')
            ->addColumn(Column::create('b_lower', DataType::VarChar)->length(10)->generatedAs(Expr::func('LOWER', 'b'), stored: $engine === 'postgres'))
            ->index(Index::create('sqlb_g_b_lower')->columns(['b_lower'])->unique())
        ;

        foreach ($lower->toStatements($this->dialect) as $sql) {
            $this->execute($sql);
        }
        $this->assertContains('sqlb_g_b_lower', $this->temporaryIndexes($engine, 'sqlb_g'));
        $this->assertFalse($this->writes(Insert::create()->into('sqlb_g')->columns('a', 'b')->values(7, 'X')->toSql($this->dialect)));

        $this->execute(Table::alter('sqlb_g')->modifyColumn(Column::create('doubled', DataType::Int)->generatedAs(Expr::mul('a', 3), stored: true))->toSql($this->dialect));
        $this->assertSame(['3', '6'], array_slice(array_column($this->table('SELECT a, doubled FROM sqlb_g ORDER BY a'), 1), 0, 2));

        if ($engine === 'postgres') {
            // SET EXPRESSION keeps the column virtual, which the column changed says it is not.
            $this->execute(Table::alter('sqlb_g')->modifyColumn($label('+', true))->toSql($this->dialect));
            $this->assertSame(['x+x', 'y+y'], array_column($this->table('SELECT label FROM sqlb_g ORDER BY a'), 0));
            $this->assertSame('virtual', $this->generatedColumns($engine, 'sqlb_g')['label']);
        }

        if ($engine === 'postgres') {
            $key = Table::create('sqlb_k')
                ->column(Column::create('a', DataType::Int)->nullable(false))
                ->column(Column::create('k', DataType::Int)->nullable(false)->primaryKey()->generatedAs(Expr::add('a', 1), stored: true))
            ;
            $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $key->toSql($this->dialect)));
            $this->assertTrue($this->writes('INSERT INTO sqlb_k (a) VALUES (1)'));
            $this->assertFalse($this->writes('INSERT INTO sqlb_k (a) VALUES (1)'));

            $rejected = [
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT NULL GENERATED ALWAYS AS (a) STORED DEFAULT 0)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT NOT NULL GENERATED ALWAYS AS (a) STORED GENERATED BY DEFAULT AS IDENTITY)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT NOT NULL GENERATED ALWAYS AS (a) VIRTUAL PRIMARY KEY)',
                'ALTER TABLE sqlb_g ALTER COLUMN doubled TYPE INT, ALTER COLUMN doubled DROP NOT NULL, ALTER COLUMN doubled DROP DEFAULT',
                'ALTER TABLE sqlb_g ALTER COLUMN b SET EXPRESSION AS (LOWER(b))',
            ];
        } else {
            $rejected = [
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT NULL GENERATED ALWAYS AS (a) VIRTUAL)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT NOT NULL GENERATED ALWAYS AS (a) VIRTUAL)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT GENERATED ALWAYS AS (a) STORED PRIMARY KEY)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT GENERATED ALWAYS AS (a) VIRTUAL DEFAULT 0)',
                'CREATE TEMPORARY TABLE sqlb_r (a INT, b INT GENERATED ALWAYS AS (a) VIRTUAL AUTO_INCREMENT)',
                "ALTER TABLE sqlb_g MODIFY COLUMN label VARCHAR(21) GENERATED ALWAYS AS (CONCAT(b, '+', b)) STORED",
            ];
        }

        foreach ($rejected as $sql) {
            $this->assertFalse($this->writes($sql), "The server ran {$sql}.");
        }
    }

    /**
     * A column changes between written, stored and virtual by being dropped and added again in one ALTER
     * TABLE, on either engine, and a generated one is computed again (#185). In place, MariaDB makes a
     * written column stored and a stored one written, and rejects the rest. PostgreSQL rejects an
     * expression set on a written column and a default on a generated one, and runs `SET EXPRESSION` on
     * a virtual column, or a stored one, whichever its definition says, and leaves it what it was. So
     * its dialect refuses every change of the three, given what the column was.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAColumnChangesHowItGetsItsValueByBeingAddedAgain(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $kinds = [
            'written' => Column::create('b', DataType::Int),
            'stored' => Column::create('b', DataType::Int)->generatedAs(Expr::mul('a', 2), stored: true),
            'virtual' => Column::create('b', DataType::Int)->generatedAs(Expr::mul('a', 2)),
        ];
        $kind = fn (): string => $this->generatedColumns($engine, 'sqlb_t')['b'] ?? 'written';

        foreach ($kinds as $was => $from) {
            foreach (array_diff_key($kinds, [$was => null]) as $is => $to) {
                $create = Table::create('sqlb_t')->columns(Column::create('a', DataType::Int), $from)->toSql($this->dialect);
                $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create));
                $this->execute('INSERT INTO sqlb_t (a) VALUES (1)');
                $change = Table::alter('sqlb_t')->modifyColumn($to, from: $from);

                if ($engine === 'mariadb') {
                    $changes = $was !== 'virtual' && $is !== 'virtual';
                    $this->assertSame($changes, $this->writes($change->toSql($this->dialect)), "{$was} to {$is}");
                    $this->assertSame($changes ? $is : $was, $kind());
                } else {
                    try {
                        $change->toSql($this->dialect);
                        $this->fail("The dialect makes a {$was} column {$is}.");
                    } catch (UnsupportedFeatureException) {
                    }
                    $alter = 'ALTER TABLE sqlb_t ALTER COLUMN b ' . ($is === 'written' ? 'DROP DEFAULT' : 'SET EXPRESSION AS (a * 2)');
                    $this->assertSame($was !== 'written' && $is !== 'written', $this->writes($alter), "{$was} to {$is}");
                    $this->assertSame($was, $kind());
                }

                $this->execute(Table::alter('sqlb_t')->dropColumn($from)->addColumn($to)->toSql($this->dialect));
                $this->assertSame($is, $kind());
                $this->assertSame([['1', $is === 'written' ? null : '2']], $this->table('SELECT a, b FROM sqlb_t'));
                $this->execute('DROP TABLE sqlb_t');
            }
        }
    }

    /**
     * A diff that changes a column's type and a generated column's expression runs both ways, whatever is
     * on the column of that type, on the engine its dialect renders for (#186). PostgreSQL fails to run it
     * as one ALTER TABLE where that column has an index or a constraint, so it is two there.
     * A constraint added beside the two holds the values of the new expression, which the old one's break.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testATypeAndAnExpressionChangeTogether(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $table = static fn (DataType $id, DataType $type, int $times): Table => Table::create('sqlb_t')->columns(
            Column::create('id', $id)->nullable(false),
            Column::create('a', DataType::Int),
            Column::create('b', $type)->generatedAs(Expr::mul('a', $times), stored: true)
        );
        $check = Check::create('sqlb_ck')->condition(Expr::ge('b', 3));
        $index = Index::create('sqlb_ix')->columns(['b']);
        $unique = UniqueKey::create('sqlb_uq')->columns(['b']);
        $key = PrimaryKey::create('sqlb_pk')->columns(['id']);
        $was = $table(DataType::Int, DataType::Int, 4);
        $is = $table(DataType::Int, DataType::BigInt, 3);
        $diffs = [
            'nothing on it' => [$was, $is],
            'an index on it' => [(clone $was)->index($index), (clone $is)->index($index)],
            'a unique key on it' => [(clone $was)->constraint($unique), (clone $is)->constraint($unique)],
            'a check on it' => [(clone $was)->constraint($check), (clone $is)->constraint($check)],
            'a check added that the old values break' => [$table(DataType::Int, DataType::Int, 2), (clone $is)->constraint($check)],
            'the type of the primary key' => [(clone $was)->constraint($key), $table(DataType::BigInt, DataType::Int, 3)->constraint($key)],
        ];
        // A table once created, filled and changed: its columns, indexes and rows, and whether it takes a value that the check does not.
        $left = function (Table $create, Table ...$changes) use ($engine): array {
            foreach ([$create, ...$changes] as $table) {
                foreach ($table->toStatements($this->dialect) as $sql) {
                    $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
                }

                if ($table === $create) {
                    $this->execute('INSERT INTO sqlb_t (id, a) VALUES (1, 1), (2, 2)');
                }
            }
            $state = [$this->temporaryColumns($engine, 'sqlb_t'), $this->temporaryIndexes($engine, 'sqlb_t'), $this->table('SELECT id, a, b FROM sqlb_t ORDER BY id'), $this->writes('INSERT INTO sqlb_t (id, a) VALUES (3, -1)')];
            $this->execute('DROP TABLE sqlb_t');

            return $state;
        };

        foreach ($diffs as $what => [$from, $to]) {
            $diff = Schema::diff($from, $to);
            $this->assertInstanceOf(Table::class, $diff);

            $this->assertSame($left($to), $left($from, $diff), "{$what}: not the table the diff leads to.");
            $this->assertSame($left($from), $left($from, $diff, $diff->reverse()), "{$what}: not the table the diff started from.");
        }
    }

    /**
     * Comments on a table and on its columns, on the engine its dialect renders for (#91), kept as they
     * were written, a quote, a backslash and letters beyond ASCII among them. MariaDB takes them inside
     * the table and PostgreSQL in a `COMMENT ON` of its own after it, before its index. An ALTER TABLE
     * then adds a column with its comment, removes another's with an empty one, renames the table and
     * changes its comment, which PostgreSQL gives the table by its new name. A column redefined without
     * a comment keeps its own on PostgreSQL and loses it on MariaDB, whose MODIFY COLUMN redefines the
     * column whole. What the MariaDB dialect refuses, the server would not keep as written: over a
     * utf8mb4 connection it writes `?` for a character beyond U+FFFF, and outside strict mode it cuts a
     * comment past its length short. The builder renders no temporary table, so the case makes it one.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testACommentIsKeptAsItWasWritten(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $comment = "People's \\ table, ünïcödé";
        $table = Table::create('sqlb_c')
            ->column(Column::create('id', DataType::Int)->nullable(false)->comment('The key'))
            ->column(Column::create('email', DataType::VarChar)->length(32)->comment("Where we write, 'quoted'"))
            ->column(Column::create('plain', DataType::Int))
            ->index(Index::create('sqlb_c_email')->columns(['email']))
            ->comment($comment)
        ;
        $statements = $table->toStatements($this->dialect);
        $this->assertCount(['mariadb' => 1, 'postgres' => 5][$engine], $statements);

        foreach ($statements as $sql) {
            $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
        }
        $this->assertSame(['' => $comment, 'id' => 'The key', 'email' => "Where we write, 'quoted'"], $this->comments($engine, 'sqlb_c'));

        $alter = Table::alter('sqlb_c')
            ->addColumn(Column::create('qty', DataType::Int)->comment('How many'))
            ->modifyColumn(Column::create('email', DataType::VarChar)->length(40)->comment(''))
            ->modifyColumn(Column::create('id', DataType::Int)->nullable(false))
            ->renameTo('sqlb_d')
            ->comment('Renamed')
        ;

        foreach ($alter->toStatements($this->dialect) as $sql) {
            $this->execute($sql);
        }
        $this->assertSame(
            ['' => 'Renamed', ...($engine === 'postgres' ? ['id' => 'The key'] : []), 'qty' => 'How many'],
            $this->comments($engine, 'sqlb_d')
        );

        if ($engine === 'mariadb') {
            $this->execute('SET NAMES utf8mb4');
            $this->execute("CREATE TEMPORARY TABLE sqlb_e (a INT COMMENT 'x 🙂 y') COMMENT '🙂'");
            $this->assertSame(['' => '?', 'a' => 'x ? y'], $this->comments($engine, 'sqlb_e'));
            $this->assertFalse($this->writes("CREATE TEMPORARY TABLE sqlb_l (a INT COMMENT '" . str_repeat('é', 1025) . "')"));
            $this->assertFalse($this->writes("CREATE TEMPORARY TABLE sqlb_l (a INT) COMMENT '" . str_repeat('é', 2049) . "'"));
            $this->execute("SET SESSION sql_mode = ''");
            $this->execute("CREATE TEMPORARY TABLE sqlb_l (a INT COMMENT '" . str_repeat('é', 1025) . "') COMMENT '" . str_repeat('é', 2049) . "'");
            $this->assertSame(['' => str_repeat('é', 2048), 'a' => str_repeat('é', 1024)], $this->comments($engine, 'sqlb_l'));
        }
    }

    /**
     * A column keeps what MariaDB has in its definition when a change restates it (#191): `UNSIGNED`, its
     * character set and collation, and `ON UPDATE CURRENT_TIMESTAMP`. Each column is made nullable and
     * nothing else, by a change that leaves one with a value no signed `INT` holds, one that still tells
     * `a` from `A`, and two that still set themselves. A change that restates none of them loses them, as
     * the last part shows, and so does a collation on a type that has none, which the builder refuses:
     * MariaDB drops it from an `INT`.
     */
    #[DataProvider('mariadb')]
    public function testAColumnKeepsTheAttributesAChangeRestates(string $engine, bool $emulate): void
    {
        $this->open('mariadb', $emulate);
        $columns = static fn (bool $nullable): array => [
            Column::create('n', DataType::Int)->unsigned()->nullable($nullable),
            Column::create('code', DataType::VarChar)->length(20)->charset('ascii')->collation('ascii_bin')->nullable($nullable),
            Column::create('at', DataType::DateTime)->nullable($nullable)->default('2001-01-01 00:00:00')->onUpdateCurrentTimestamp(),
            Column::create('ms', DataType::Timestamp)->precision(3)->nullable($nullable)->default('2001-01-01 00:00:00')->onUpdateCurrentTimestamp(),
        ];
        $create = Table::create('sqlb_a')->column(Column::create('id', DataType::Int))->columns(...$columns(false));
        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create->toSql($this->dialect)));
        $this->execute("INSERT INTO sqlb_a (id, n, code) VALUES (1, 4000000000, 'a'), (2, 1, 'A')");

        $alter = Table::alter('sqlb_a');
        foreach ($columns(true) as $column) {
            $alter->modifyColumn($column);
        }
        $this->execute($alter->toSql($this->dialect));

        $this->assertSame([['1', '4000000000']], $this->table("SELECT id, n FROM sqlb_a WHERE code = 'a'"));
        $this->assertFalse($this->writes('INSERT INTO sqlb_a (id, n) VALUES (3, -1)'));
        $this->assertSame([['1']], $this->table("SELECT COUNT(*) FROM sqlb_a WHERE id = 1 AND at < '2002-01-01' AND ms < '2002-01-01'"));
        $this->execute('UPDATE sqlb_a SET n = 5 WHERE id = 1');
        $this->assertSame([['1']], $this->table("SELECT COUNT(*) FROM sqlb_a WHERE id = 1 AND at > '2002-01-01' AND ms > '2002-01-01'"));
        $this->execute('INSERT INTO sqlb_a (id, n, code, at, ms) VALUES (4, NULL, NULL, NULL, NULL)');

        $this->execute(Table::alter('sqlb_a')->modifyColumn(Column::create('code', DataType::VarChar)->length(20)->charset('ascii'))->toSql($this->dialect));
        $this->assertSame([['2']], $this->table("SELECT COUNT(*) FROM sqlb_a WHERE code = 'a'"));

        $this->execute('CREATE TEMPORARY TABLE sqlb_i (n INT COLLATE ascii_bin)');
        $this->assertStringNotContainsString('ascii_bin', (string) $this->table('SHOW CREATE TABLE sqlb_i')[0][1]);
    }

    /**
     * A diff between two character sets of a table (#196) leaves the table its second definition creates,
     * and its reverse the one its first does, each with the text the rows hold. The columns that name no
     * character set follow the table's and keep their types, where `CONVERT TO CHARACTER SET` would make
     * a `TEXT` a `MEDIUMTEXT`; one with its own keeps it. A column renamed and changed takes more than one
     * ALTER TABLE, both ways, and the character set changes in the first.
     */
    #[DataProvider('mariadb')]
    public function testADiffChangesTheCharacterSetOfATableAndOfWhatTakesIt(string $engine, bool $emulate): void
    {
        $this->open('mariadb', $emulate);
        $table = static fn (string $name, int $length): Table => Table::create('sqlb_x')->columns(
            Column::create($name, DataType::VarChar)->length($length),
            Column::create('body', DataType::Text)->nullable(false),
            Column::create('kind', DataType::Enum)->values(['é', 'b']),
            Column::create('code', DataType::VarChar)->length(5)->charset('ascii')->collation('ascii_bin'),
        );
        $before = $table('name', 20)->charset('latin1', 'latin1_bin')->column(Column::create('legacy', DataType::VarChar)->length(5));
        $after = $table('title', 30)->charset('utf8mb4', 'utf8mb4_bin')->column(Column::create('added', DataType::VarChar)->length(5));
        $run = function (Table $table): void {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
            }
        };
        $this->execute('SET NAMES utf8mb4');
        $collation = fn (): string => (string) preg_replace('/^.* COLLATE=(\w+).*$/s', '$1', (string) $this->table('SHOW CREATE TABLE sqlb_x')[0][1]);
        $run($before);
        $was = $this->definition('mariadb', 'sqlb_x');
        $this->assertSame('latin1_bin', $collation());
        $this->execute('DROP TEMPORARY TABLE sqlb_x');
        $run($after);
        $will = $this->definition('mariadb', 'sqlb_x');
        $this->assertSame('utf8mb4_bin', $collation());
        $this->execute('DROP TEMPORARY TABLE sqlb_x');

        $run($before);
        $this->execute("INSERT INTO sqlb_x (name, body, kind, code) VALUES ('José', 'ação', 'é', 'a')");
        $diff = Schema::diff($before, $after, ['name' => 'title']);
        $this->assertCount(2, $diff->toStatements($this->dialect));
        $run($diff);
        $this->assertSame($will, $this->definition('mariadb', 'sqlb_x'));
        $this->assertSame([['José', 'ação', 'é', 'a']], $this->table('SELECT title, body, kind, code FROM sqlb_x'));

        $run($diff->reverse());
        $this->assertSame($was, $this->definition('mariadb', 'sqlb_x'));
        $this->assertSame([['José', 'ação', 'é', 'a']], $this->table('SELECT name, body, kind, code FROM sqlb_x'));
    }

    /**
     * An `ENUM` and a `SET` stay what they are through a change that restates their values (#193). Made
     * nullable and nothing else, each still refuses a value out of its list and sorts by the order of the
     * list; given the list in another order, the `ENUM` keeps its rows' values and sorts by the new one.
     * A value is kept as it is written, a quote and a backslash in it included, but for the spaces it
     * ends with, which the dialect refuses and MariaDB drops.
     */
    #[DataProvider('mariadb')]
    public function testAnEnumAndASetKeepTheirValuesThroughAChange(string $engine, bool $emulate): void
    {
        $this->open('mariadb', $emulate);
        $status = static fn (string ...$values): Column => Column::create('status', DataType::Enum)->values(array_values($values));
        $rights = static fn (): Column => Column::create('rights', DataType::Set)->values(['write', 'read', "it's \\ own"]);
        $create = Table::create('sqlb_n')->column($status('new', 'paid', 'void')->nullable(false))->column($rights()->nullable(false));
        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create->toSql($this->dialect)));
        $this->execute("INSERT INTO sqlb_n VALUES ('void', 'read,write'), ('new', 'read'), ('paid', 'write')");

        $this->execute(Table::alter('sqlb_n')->modifyColumn($status('new', 'paid', 'void'))->modifyColumn($rights())->toSql($this->dialect));
        $this->assertFalse($this->writes("INSERT INTO sqlb_n VALUES ('lost', 'read')"));
        $this->assertFalse($this->writes("INSERT INTO sqlb_n VALUES ('new', 'lost')"));
        $this->execute('INSERT INTO sqlb_n VALUES (NULL, ' . $this->dialect->quoteValue("it's \\ own") . ')');
        $this->assertSame([['write'], ['read'], ['write,read'], ["it's \\ own"]], $this->table('SELECT rights FROM sqlb_n ORDER BY rights'));

        $this->execute(Table::alter('sqlb_n')->modifyColumn($status('void', 'paid', 'new'))->toSql($this->dialect));
        $this->assertSame([[null, "it's \\ own"], ['void', 'write,read'], ['paid', 'write'], ['new', 'read']], $this->table('SELECT status, rights FROM sqlb_n ORDER BY status'));

        $this->execute("CREATE TEMPORARY TABLE sqlb_s (a ENUM('x '))");
        $this->assertStringContainsString("enum('x')", (string) $this->table('SHOW CREATE TABLE sqlb_s')[0][1]);
    }

    /**
     * MariaDB alone, for a case only its dialect renders. DDL binds nothing, so one prepare mode is
     * enough.
     *
     * @return iterable<string, array{'mariadb', bool}>
     */
    public static function mariadb(): iterable
    {
        yield 'MariaDB' => ['mariadb', false];
    }

    /**
     * One definition of an `Enum` gives one answer on both engines (#198): MariaDB keeps the values in
     * the column, and PostgreSQL in the type the column names, made first. Each takes a value that is
     * bound and the default, refuses one out of the list, sorts by the order of the list, and searches
     * the text of a value through a cast.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('engines')]
    public function testAnEnumIsOneDefinitionOnBothEngines(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $values = ['new', 'paid', 'cancelled'];
        $name = $engine === 'postgres' ? 'pg_temp.sqlb_status' : 'sqlb_status';
        $create = Table::create('sqlb_en')->column(Column::create('id', DataType::Int))->column(Column::create('status', DataType::Enum)->values($values)->enumType($name)->nullable(false)->default('new'));

        if ($this->dialect->supports(Feature::EnumTypes)) {
            $this->execute(EnumType::create($name)->values($values)->toSql($this->dialect));
        }

        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create->toSql($this->dialect)));
        $this->change(Insert::create()->into('sqlb_en')->columns('id', 'status')->values(1, 'cancelled')->values(2, 'paid')->prepare($this->dialect));
        $this->change(Insert::create()->into('sqlb_en')->columns('id')->values(3)->prepare($this->dialect));
        $this->assertFalse($this->writes("INSERT INTO sqlb_en VALUES (4, 'lost')"));

        $sorted = Select::create()->select('status')->from('sqlb_en')->orderBy('status');
        $this->assertSame($values, $this->rows($sorted->prepare($this->dialect)));
        $this->assertSame(['new', 'cancelled'], $this->rows((clone $sorted)->where(Expr::in('status', ['cancelled', 'new']))->prepare($this->dialect)));
        $this->assertSame(['paid'], $this->rows((clone $sorted)->where(Expr::startsWith(Expr::cast('status', CastType::Text), 'p'))->prepare($this->dialect)));
    }

    /**
     * Each engine with PDO preparing on the server, then emulating the prepare.
     *
     * @return iterable<string, array{'mariadb'|'postgres', bool}>
     */
    public static function engines(): iterable
    {
        foreach (['mariadb' => 'MariaDB', 'postgres' => 'PostgreSQL'] as $engine => $name) {
            yield "{$name}, native prepares" => [$engine, false];

            yield "{$name}, emulated prepares" => [$engine, true];
        }
    }

    /**
     * A `VARCHAR` with a `Check` of its values becomes a column of a type, and goes back (#198), with its
     * rows and its default, which PostgreSQL casts to no type by itself. What it sorts by changes: the
     * order of the list, not of the text. The type is made in the session's own schema, and goes with it.
     */
    #[DataProvider('postgres')]
    public function testATextBecomesOfAnEnumeratedTypeAndGoesBack(string $engine, bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $values = ['new', 'paid', 'cancelled'];
        $table = static fn (Column $status): Table => Table::create('sqlb_en')->column($status->nullable(false)->default('new'));
        $text = $table(Column::create('status', DataType::VarChar)->length(10))->constraint(Check::create('sqlb_en_ck')->condition(Expr::in('status', $values)));
        $enum = $table(Column::create('status', DataType::Enum)->values($values)->enumType('pg_temp.sqlb_status'));
        $create = EnumType::create('pg_temp.sqlb_status')->values($values);
        $diff = Schema::diff($text, $enum);

        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $text->toSql($this->dialect)));
        $this->execute("INSERT INTO sqlb_en VALUES ('paid'), ('cancelled'), (DEFAULT)");
        $sorted = fn (): array => array_column($this->table('SELECT status FROM sqlb_en ORDER BY status'), 0);
        $this->assertSame(['cancelled', 'new', 'paid'], $sorted());
        $this->assertSame(['character varying(10)', "'new'::character varying"], $this->typeAndDefault('sqlb_en', 'status'));

        $this->apply($create, $diff);
        $this->assertSame($values, $sorted());
        $this->assertSame(['sqlb_status', "'new'::sqlb_status"], $this->typeAndDefault('sqlb_en', 'status'));

        $this->apply($diff->reverse(), $create->reverse());
        $this->assertSame(['cancelled', 'new', 'paid'], $sorted());
        $this->assertSame(['character varying(10)', "'new'::character varying"], $this->typeAndDefault('sqlb_en', 'status'));
        $this->assertFalse($this->writes("INSERT INTO sqlb_en VALUES ('lost')"));
        $this->assertSame([], $this->table("SELECT typname FROM pg_type WHERE typname = 'sqlb_status'"));
    }

    /**
     * What each change of a type does to a column of it (#198). A value goes where it is put, and one
     * renamed is so in the rows. A type renamed is followed by the column. A change of the column that
     * says nothing of what it was, and one that keeps its type, write no row again. No statement takes a
     * value out, so a second type does it, and the column moves to that. A type in use is not dropped,
     * and `cascade()` takes the column with it.
     */
    #[DataProvider('postgres')]
    public function testAnEnumeratedTypeChangesUnderItsColumns(string $engine, bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $status = static fn (string $type, string ...$values): Column => Column::create('status', DataType::Enum)->values(array_values($values))->enumType("pg_temp.{$type}")->default('new');
        $table = static fn (string $type, string ...$values): Table => Table::create('sqlb_en')->column(Column::create('id', DataType::Int))->column($status($type, ...$values));
        $sorted = fn (): array => array_column($this->table('SELECT status FROM sqlb_en ORDER BY status'), 0);
        $file = fn (): ?string => $this->table("SELECT relfilenode FROM pg_class WHERE oid = 'sqlb_en'::regclass")[0][0];

        $this->apply(EnumType::create('pg_temp.sqlb_status')->values(['new', 'void']));
        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table('sqlb_status', 'new', 'void')->toSql($this->dialect)));
        $this->execute("INSERT INTO sqlb_en (id, status) VALUES (1, 'void'), (2, 'new')");

        $this->apply(
            EnumType::alter('pg_temp.sqlb_status')->addValue('paid', before: 'void'),
            EnumType::alter('pg_temp.sqlb_status')->addValue("can't", after: 'paid'),
            EnumType::alter('pg_temp.sqlb_status')->addValue('paid', ifNotExists: true),
            EnumType::alter('pg_temp.sqlb_status')->addValue('last'),
        );
        $this->execute("INSERT INTO sqlb_en (id, status) VALUES (3, 'last'), (4, 'can''t'), (5, 'paid')");
        $this->assertSame(['new', 'paid', "can't", 'void', 'last'], $sorted());

        $written = $file();
        $longer = Schema::diff($table('sqlb_status', 'new', 'void'), $table('sqlb_status', 'new', 'paid', "can't", 'void', 'last'));
        $this->apply($longer, Table::alter('sqlb_en')->modifyColumn($status('sqlb_status')->default('paid')));
        $this->assertSame($written, $file());
        $this->assertSame(['sqlb_status', "'paid'::sqlb_status"], $this->typeAndDefault('sqlb_en', 'status'));

        $renamed = EnumType::alter('pg_temp.sqlb_status')->renameValue('void', 'cancelled');
        $this->apply($renamed);
        $this->assertSame(['new', 'paid', "can't", 'cancelled', 'last'], $sorted());
        $this->apply($renamed->reverse(), EnumType::alter('pg_temp.sqlb_status')->renameTo('sqlb_old'));
        $this->assertSame(['sqlb_old', "'paid'::sqlb_old"], $this->typeAndDefault('sqlb_en', 'status'));

        $this->execute("DELETE FROM sqlb_en WHERE status IN ('last', 'can''t')");
        $this->apply(
            EnumType::create('pg_temp.sqlb_status')->values(['void', 'paid', 'new']),
            Table::alter('sqlb_en')->modifyColumn($status('sqlb_status'), from: $status('sqlb_old')),
            EnumType::drop('pg_temp.sqlb_old'),
        );
        $this->assertSame(['void', 'paid', 'new'], $sorted());
        $this->assertSame(['sqlb_status', "'new'::sqlb_status"], $this->typeAndDefault('sqlb_en', 'status'));

        $this->assertFalse($this->writes(EnumType::drop('pg_temp.sqlb_status')->restrict()->toSql($this->dialect)));
        $this->apply(EnumType::drop('pg_temp.sqlb_status')->cascade(), EnumType::drop('pg_temp.sqlb_status')->ifExists());
        $this->assertSame([['1'], ['2'], ['5']], $this->table('SELECT * FROM sqlb_en ORDER BY id'));
    }

    /**
     * A column's collation on PostgreSQL, which changes with its type, stays where neither changes, and
     * goes back to the type's own where the new definition names none. A name that holds a dot is found
     * by its escape, and one with its schema by both.
     */
    #[DataProvider('postgres')]
    public function testACollationChangesWithItsType(string $engine, bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $code = static fn (?string $collation): Column => Column::create('code', DataType::VarChar)->length(20)->collation($collation);
        $collation = fn (): ?string => $this->table("SELECT c.collname FROM pg_attribute a LEFT JOIN pg_collation c ON c.oid = a.attcollation WHERE a.attrelid = 'sqlb_k'::regclass AND a.attname = 'code'")[0][0];
        $this->execute(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', Table::create('sqlb_k')->column($code('C'))->toSql($this->dialect)));
        $this->assertSame('C', $collation());

        $this->execute(Table::alter('sqlb_k')->modifyColumn($code('C')->nullable(false), from: $code('C'))->toSql($this->dialect));
        $this->assertSame('C', $collation());
        $this->execute(Table::alter('sqlb_k')->modifyColumn($code('pg_catalog.POSIX'), from: $code('C'))->toSql($this->dialect));
        $this->assertSame('POSIX', $collation());

        $this->execute('DROP COLLATION IF EXISTS "sqlb.dot"');
        $this->execute('CREATE COLLATION "sqlb.dot" FROM "C"');

        try {
            $this->execute(Table::alter('sqlb_k')->modifyColumn($code(Name::escape('sqlb.dot')))->toSql($this->dialect));
            $this->assertSame('sqlb.dot', $collation());
            $this->execute(Table::alter('sqlb_k')->modifyColumn($code(null), from: $code(Name::escape('sqlb.dot')))->toSql($this->dialect));
            $this->assertSame('default', $collation());
        } finally {
            $this->execute('DROP COLLATION "sqlb.dot"');
        }
    }

    /**
     * PostgreSQL alone, for a case only its dialect renders. DDL binds nothing, so one prepare mode is
     * enough.
     *
     * @return iterable<string, array{'postgres', bool}>
     */
    public static function postgres(): iterable
    {
        yield 'PostgreSQL' => ['postgres', false];
    }

    /**
     * A list of statements run, and undone by each one's reverse, the last first, leaves the schema as
     * it was, but for what each engine does beside a reverse: the column added back goes last, and
     * MariaDB keeps the index it gave a foreign key that had none of its own. The first ALTER TABLE adds
     * an index named for its table and then renames the table, so the reverse drops the index from the
     * table as renamed. Each ALTER TABLE adds a foreign key beside a primary key, so each reverse drops
     * the foreign key in a statement that copies the table, where MariaDB's DROP CONSTRAINT keeps the
     * key. The case runs both ways twice, as only running the list again finds a key that is left in
     * MariaDB's dictionary, where no information_schema view shows it. MariaDB takes no foreign key
     * between temporary tables, so the case creates its tables and drops them; PostgreSQL runs DDL
     * inside a transaction, and the case rolls it back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testStatementsUndoneByTheirReversesLeaveTheSchemaAsItWas(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $drop = function (): void {
            foreach (['sqlb_m_kid', 'sqlb_m_child', 'sqlb_m_new', 'sqlb_m_other', 'sqlb_m_parent'] as $table) {
                $this->execute("DROP TABLE IF EXISTS {$table}");
            }
        };
        $engine === 'postgres' ? $this->pdo->beginTransaction() : $drop();

        try {
            $this->execute('CREATE TABLE sqlb_m_parent (id INT NOT NULL PRIMARY KEY)');
            $this->execute('CREATE TABLE sqlb_m_child (id INT NOT NULL, a INT, legacy INT, parent_id INT)');
            $this->execute('CREATE INDEX sqlb_m_legacy ON sqlb_m_child (legacy)');
            $this->execute('CREATE TABLE sqlb_m_other (id INT NOT NULL, parent_id INT)');
            $up = [
                Table::create('sqlb_m_new')
                    ->column(Column::create('id', DataType::Int)->nullable(false))
                    ->column(Column::create('parent_id', DataType::Int))
                    ->constraint(ForeignKey::create('sqlb_m_new_fk')->columns(['parent_id'])->references('sqlb_m_parent', ['id']))
                    ->comment('New'),
                Index::create('sqlb_m_new_id')->table('sqlb_m_new')->columns(['id'])->unique(),
                Table::alter('sqlb_m_child')
                    ->addColumn(Column::create('plan', DataType::VarChar)->length(10))
                    ->index(Index::create('sqlb_m_plan')->table('sqlb_m_child')->columns(['plan']))
                    ->dropIndex(Index::create('sqlb_m_legacy')->columns(['legacy']))
                    ->dropColumn(Column::create('legacy', DataType::Int))
                    ->constraint(PrimaryKey::create('sqlb_m_pk')->columns(['id']))
                    ->constraint(UniqueKey::create('sqlb_m_uq')->columns(['a']))
                    ->index(Index::create('sqlb_m_parent_ix')->columns(['parent_id']))
                    ->constraint(ForeignKey::create('sqlb_m_fk')->columns(['parent_id'])->references('sqlb_m_parent', ['id']))
                    ->renameTo('sqlb_m_kid'),
                Table::alter('sqlb_m_other')
                    ->constraint(PrimaryKey::create('sqlb_m_other_pk')->columns(['id']))
                    ->constraint(ForeignKey::create('sqlb_m_other_fk')->columns(['parent_id'])->references('sqlb_m_parent', ['id'])),
            ];
            $down = array_map(static fn (Reversible $statement): Reversible => $statement->reverse(), array_reverse($up));
            $run = function (Statement ...$statements): void {
                foreach ($statements as $statement) {
                    foreach ($statement->toStatements($this->dialect) as $sql) {
                        $this->execute($sql);
                    }
                }
            };
            [$int, $varchar, $primary] = ['mariadb' => ['int(11)', 'varchar(10)', 'PRIMARY'], 'postgres' => ['integer', 'character varying', 'sqlb_m_parent_pkey']][$engine];
            $parent = ["column id {$int} NO", "index {$primary} (id)", "key {$primary} PRIMARY KEY"];
            $other = ["column id {$int} NO", "column parent_id {$int} YES"];
            $this->assertSame([
                'sqlb_m_child' => ["column id {$int} NO", "column a {$int} YES", "column legacy {$int} YES", "column parent_id {$int} YES", 'index sqlb_m_legacy (legacy)'],
                'sqlb_m_other' => $other,
                'sqlb_m_parent' => $parent,
            ], $this->migrated($engine));

            foreach ([1, 2] as $time) {
                $run(...$up);
                $after = $this->migrated($engine);
                $this->assertSame(['sqlb_m_kid', 'sqlb_m_new', 'sqlb_m_other', 'sqlb_m_parent'], array_keys($after), "Run, time {$time}.");
                $this->assertSame([
                    "column id {$int} NO", "column a {$int} YES", "column parent_id {$int} YES", "column plan {$varchar} YES",
                    ...match ($engine) {
                        'mariadb' => [
                            'index PRIMARY (id)', 'index sqlb_m_parent_ix (parent_id)', 'index sqlb_m_plan (plan)', 'index sqlb_m_uq (a)',
                            'key PRIMARY PRIMARY KEY', 'key sqlb_m_fk FOREIGN KEY', 'key sqlb_m_uq UNIQUE',
                        ],
                        'postgres' => [
                            'index sqlb_m_parent_ix (parent_id)', 'index sqlb_m_pk (id)', 'index sqlb_m_plan (plan)', 'index sqlb_m_uq (a)',
                            'key sqlb_m_fk FOREIGN KEY', 'key sqlb_m_pk PRIMARY KEY', 'key sqlb_m_uq UNIQUE',
                        ],
                    },
                ], $after['sqlb_m_kid'], "Run, time {$time}.");
                $this->assertSame([
                    ...$other,
                    ...match ($engine) {
                        'mariadb' => ['index PRIMARY (id)', 'index sqlb_m_other_fk (parent_id)', 'key PRIMARY PRIMARY KEY', 'key sqlb_m_other_fk FOREIGN KEY'],
                        'postgres' => ['index sqlb_m_other_pk (id)', 'key sqlb_m_other_fk FOREIGN KEY', 'key sqlb_m_other_pk PRIMARY KEY'],
                    },
                ], $after['sqlb_m_other'], "Run, time {$time}.");

                $run(...$down);
                $this->assertSame([
                    'sqlb_m_child' => ["column id {$int} NO", "column a {$int} YES", "column parent_id {$int} YES", "column legacy {$int} YES", 'index sqlb_m_legacy (legacy)'],
                    'sqlb_m_other' => [...$other, ...($engine === 'mariadb' ? ['index sqlb_m_other_fk (parent_id)'] : [])],
                    'sqlb_m_parent' => $parent,
                ], $this->migrated($engine), "Undone, time {$time}.");
            }
        } finally {
            $engine === 'postgres' ? $this->pdo->rollBack() : $drop();
        }
    }

    /**
     * A list that holds a statement of every builder the engine takes, run by code that knows only their
     * types (#155): it renders them all before it runs the first, a {@see PreparableStatement} with its
     * values to bind and any other through `toStatements()`, and then undoes each {@see Reversible}.
     * MariaDB takes no view on a temporary table, so the case creates what it needs and drops it;
     * PostgreSQL runs DDL inside a transaction, and the case rolls it back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAListOfStatementsRunsByTheirTypes(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $run = function (Statement ...$statements): void {
            $rendered = [];
            foreach ($statements as $statement) {
                array_push($rendered, ...($statement instanceof PreparableStatement ? [$statement->prepare($this->dialect)] : $statement->toStatements($this->dialect)));
            }
            foreach ($rendered as $one) {
                $one instanceof PreparedStatement ? $this->assertTrue($one->bindTo($this->prepare($one))->execute()) : $this->execute($one);
            }
        };
        $merges = $this->dialect->supports(Feature::Merge);
        $names = Select::create()->select('name')->from('sqlb_s_users');
        $up = [
            ...($engine === 'postgres' ? [Schema::create('sqlb_s_rep')] : []),
            Table::create('sqlb_s_users')
                ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
                ->column(Column::create('name', DataType::VarChar)->length(20)->comment('As typed'))
                ->index(Index::create('sqlb_s_name')->columns(['name']))
                ->comment('Users'),
            Index::create('sqlb_s_both')->table('sqlb_s_users')->columns(['name', 'id']),
            View::create('sqlb_s_names')->query($names),
            Sequence::create('sqlb_s_seq'),
            Insert::create()->into('sqlb_s_users')->columns('id', 'name')->values(1, 'ana')->values(2, "b'ia")->values(3, 'caio'),
            Update::create()->table('sqlb_s_users')->set('name', 'dan')->where(Expr::eq('id', 1)),
            Delete::create()->from('sqlb_s_users')->where(Expr::eq('id', 3)),
            ...($merges ? [Merge::create()->into('sqlb_s_users', 'u')->using('sqlb_s_users', 's')->on(Expr::eqColumn('u.id', 's.id'))->whenMatchedUpdate(['name' => 'eva'], Expr::eq('u.id', 2))] : []),
            $names,
            Set::create($names)->union($names),
        ];
        $down = array_map(static fn (Reversible $statement): Reversible => $statement->reverse(), array_reverse(array_filter($up, static fn (Statement $statement): bool => $statement instanceof Reversible)));
        $drop = fn () => $run(View::drop('sqlb_s_names')->ifExists(), Sequence::drop('sqlb_s_seq')->ifExists(), Table::drop('sqlb_s_users')->ifExists());
        $engine === 'postgres' ? $this->pdo->beginTransaction() : $drop();

        try {
            $run(...$up);
            $this->assertSame($merges ? [['dan'], ['eva']] : [["b'ia"], ['dan']], $this->table('SELECT name FROM sqlb_s_names ORDER BY name'));
            $this->assertSame(['' => 'Users', 'name' => 'As typed'], $this->comments($engine, 'sqlb_s_users'));

            $run(...$down);
            $this->assertSame([], $this->table("SELECT table_name FROM information_schema.tables WHERE table_name IN ('sqlb_s_users', 'sqlb_s_names', 'sqlb_s_seq')"));
        } finally {
            $engine === 'postgres' ? $this->pdo->rollBack() : $drop();
        }
    }

    /**
     * A diff run on the table as it was leaves the table its second definition creates, and its
     * reverse the one its first creates, on both engines, and keeps the row it holds but for what it
     * drops: an identity widened, a column changed with its comment taken, a column renamed beside
     * an index that follows it, one renamed and changed, one added and one dropped with its index, an
     * index changed, a foreign key and a CHECK changed by their names, one foreign key that stays, and
     * the table renamed and its comment changed. A diff keeps no column's place, so the definitions
     * compare sorted. MariaDB takes no foreign key between temporary tables, so the case creates its
     * tables and drops them; PostgreSQL runs DDL inside a transaction, and the case rolls it back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testADiffLeavesTheTableItsSecondDefinitionCreatesAndItsReverseTheFirst(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $key = static fn (): ForeignKey => ForeignKey::create('sqlb_d_fk')->columns(['parent_id'])->references('sqlb_d_parent', ['id']);
        $kept = static fn (): ForeignKey => ForeignKey::create('sqlb_d_kept')->columns(['owner_id'])->references('sqlb_d_parent', ['id']);
        $before = Table::create('sqlb_d_t')
            ->columns(
                Column::create('id', DataType::Int)->nullable(false)->autoIncrement(),
                Column::create('parent_id', DataType::Int),
                Column::create('owner_id', DataType::Int),
                Column::create('amount', DataType::Int)->comment('Cents'),
                Column::create('name', DataType::VarChar)->length(20),
                Column::create('note', DataType::VarChar)->length(20),
                Column::create('legacy', DataType::Int),
            )
            ->constraint(PrimaryKey::create('sqlb_d_pk')->columns(['id']))
            ->constraint($key())
            ->constraint($kept())
            ->constraint(Check::create('sqlb_d_ck')->condition('amount >= 0'))
            ->index(Index::create('sqlb_d_name')->columns(['name']))
            ->index(Index::create('sqlb_d_amount')->columns(['amount']))
            ->index(Index::create('sqlb_d_legacy')->columns(['legacy']))
            ->comment('Before')
        ;
        $after = Table::create('sqlb_d_u')
            ->columns(
                Column::create('id', DataType::BigInt)->nullable(false)->autoIncrement(),
                Column::create('parent_id', DataType::Int),
                Column::create('owner_id', DataType::Int),
                Column::create('amount', DataType::BigInt)->nullable(false)->default(0),
                Column::create('title', DataType::VarChar)->length(20),
                Column::create('remark', DataType::VarChar)->length(50)->comment('Remark'),
                Column::create('status', DataType::VarChar)->length(10)->nullable(false)->default('new'),
            )
            ->constraint(PrimaryKey::create('sqlb_d_pk')->columns(['id']))
            ->constraint($key()->onDelete(ForeignKeyAction::CASCADE))
            ->constraint($kept())
            ->constraint(Check::create('sqlb_d_ck')->condition('amount >= 0 AND amount < 1000000'))
            ->index(Index::create('sqlb_d_name')->columns(['title']))
            ->index(Index::create('sqlb_d_amount')->columns(['amount', 'id']))
            ->index(Index::create('sqlb_d_status')->columns(['status']))
            ->comment('After')
        ;
        $diff = Schema::diff($before, $after, ['name' => 'title', 'note' => 'remark']);
        $run = function (Table $table): void {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
        };
        $drop = function (): void {
            foreach (['sqlb_d_t', 'sqlb_d_u', 'sqlb_d_parent'] as $table) {
                $this->execute("DROP TABLE IF EXISTS {$table}");
            }
        };
        $engine === 'postgres' ? $this->pdo->beginTransaction() : $drop();

        try {
            $this->execute('CREATE TABLE sqlb_d_parent (id INT NOT NULL PRIMARY KEY)');
            $run($before);
            $was = $this->definition($engine, 'sqlb_d_t');
            $this->execute('DROP TABLE sqlb_d_t');
            $run($after);
            $will = $this->definition($engine, 'sqlb_d_u');
            $this->execute('DROP TABLE sqlb_d_u');

            $run($before);
            $this->execute("INSERT INTO sqlb_d_t (amount, name, note, legacy) VALUES (5, 'ana', 'first', 7)");
            $run($diff);
            $this->assertSame($will, $this->definition($engine, 'sqlb_d_u'));
            $this->assertSame([['5', 'ana', 'first', 'new']], $this->table('SELECT amount, title, remark, status FROM sqlb_d_u'));

            $run($diff->reverse());
            $this->assertSame($was, $this->definition($engine, 'sqlb_d_t'));
            $this->assertSame([['5', 'ana', 'first', null]], $this->table('SELECT amount, name, note, legacy FROM sqlb_d_t'));
        } finally {
            $engine === 'postgres' ? $this->pdo->rollBack() : $drop();
        }
    }

    /**
     * A CHECK takes the name of a foreign key the table drops, and the key takes it back, by the statements
     * of a diff, and each leaves the table its own definition creates. MariaDB answers an ALTER TABLE that
     * drops the key and adds the CHECK with error 1826 (#205). A foreign key and a CHECK change after a
     * drop that gives the name alone too.
     *
     * MariaDB takes no foreign key between temporary tables, so the case creates its tables and drops
     * them; PostgreSQL runs DDL inside a transaction, and the case rolls it back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testAConstraintTakesTheNameOfAForeignKeyTheTableDrops(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $key = static fn (): ForeignKey => ForeignKey::create('sqlb_n_name')->columns(['parent_id'])->references('sqlb_n_parent', ['id']);
        $check = static fn (int $above): Check => Check::create('sqlb_n_name')->condition(Expr::gt('parent_id', $above));
        $cascade = $key()->onDelete(ForeignKeyAction::CASCADE);
        $with = static fn (ExpressionInterface $constraint): Table => Table::create('sqlb_n_t')
            ->column(Column::create('parent_id', DataType::Int))
            ->index(Index::create('sqlb_n_parent_id')->columns(['parent_id']))
            ->constraint($constraint)
        ;
        $named = static fn (ExpressionInterface $constraint): Table => Table::alter('sqlb_n_t')->dropConstraint('sqlb_n_name')->constraint($constraint);
        $run = function (Table $table): void {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
        };
        $drop = function (): void {
            foreach (['sqlb_n_t', 'sqlb_n_parent'] as $table) {
                $this->execute("DROP TABLE IF EXISTS {$table}");
            }
        };
        $engine === 'postgres' ? $this->pdo->beginTransaction() : $drop();

        try {
            $this->execute('CREATE TABLE sqlb_n_parent (id INT NOT NULL PRIMARY KEY)');
            foreach ([
                [$key(), $check(0), Schema::diff($with($key()), $with($check(0)))],
                [$check(0), $key(), Schema::diff($with($check(0)), $with($key()))],
                [$check(0), $check(1), $named($check(1))],
                [$key(), $cascade, $named($cascade)],
            ] as [$had, $takes, $change]) {
                $run($with($takes));
                $will = $this->definition($engine, 'sqlb_n_t');
                $this->execute('DROP TABLE sqlb_n_t');

                $run($with($had));
                $run($change);
                $this->assertSame($will, $this->definition($engine, 'sqlb_n_t'));
                $this->execute('DROP TABLE sqlb_n_t');
            }
        } finally {
            $engine === 'postgres' ? $this->pdo->rollBack() : $drop();
        }
    }

    /**
     * A CHECK changed by its name, where a row breaks the new condition, leaves the table the one it had,
     * as the dialects keep the drop and the add in one ALTER TABLE (#205). In two, MariaDB would run the
     * first and leave the table without a CHECK. PostgreSQL's table is a temporary one, as the refused
     * row would end a transaction.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testACheckChangedByItsNameStaysWhereARowBreaksTheNewOne(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $this->execute('CREATE TEMPORARY TABLE sqlb_t (a INT, CONSTRAINT sqlb_ck CHECK (a > 0))');
        $this->execute('INSERT INTO sqlb_t VALUES (1)');
        $was = $this->definition($engine, 'sqlb_t');
        $change = Table::alter('sqlb_t')->dropConstraint('sqlb_ck')->constraint(Check::create('sqlb_ck')->condition('a > 1'));

        try {
            foreach ($change->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
            $this->fail('The row breaks the new CHECK.');
        } catch (PDOException) {
            $this->assertSame($was, $this->definition($engine, 'sqlb_t'));
        }
    }

    /**
     * A table renamed beside other changes keeps the foreign keys they do not drop, and a table that
     * references it follows the rename: each key takes a row whose parent is there, and refuses one whose
     * parent is not. MariaDB loses them all where one ALTER TABLE both renames the table and copies it, as
     * either one here would (MDEV-25885). Each also replaces, around the rename, what MariaDB drops only
     * in the statement that replaces it: the index of a foreign key that stays, and the primary key of an
     * AUTO_INCREMENT column. The key the orders get references them by the name the rename gives them.
     *
     * MariaDB takes no foreign key between temporary tables, so there the case creates its tables and
     * drops them. PostgreSQL's are temporary, as a refused row would end a transaction. MariaDB can keep
     * a key it loses in its dictionary, so a server this case once failed on may refuse to create the
     * orders again, with errno 121.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testATableRenamedBesideOtherChangesKeepsItsForeignKeys(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $id = static fn (): Column => Column::create('id', DataType::Int)->nullable(false);
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $key = static fn (string $name, string $column, string $table): ForeignKey => ForeignKey::create($name)->columns([$column])->references($table, ['id']);
        $primary = static fn (string $name, string ...$columns): PrimaryKey => PrimaryKey::create($name)->columns(array_values($columns));
        $run = function (Table $table) use ($engine): void {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->execute($engine === 'postgres' ? str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql) : $sql);
            }
        };
        $drop = function (): void {
            foreach (['sqlb_r_line', 'sqlb_r_item', 'sqlb_r_order', 'sqlb_r_sale', 'sqlb_r_user'] as $table) {
                $this->execute("DROP TABLE IF EXISTS {$table}");
            }
        };
        $drop();

        try {
            $run(Table::create('sqlb_r_user')->column($id())->constraint($primary('sqlb_r_user_pk', 'id')));
            $run(Table::create('sqlb_r_order')
                ->columns($id(), $int('user_id'), $int('parent_id'), $int('total'))
                ->constraint($primary('sqlb_r_order_pk', 'id'))
                ->index(Index::create('sqlb_r_order_ix')->columns(['user_id']))
                ->constraint($key('sqlb_r_order_user', 'user_id', 'sqlb_r_user')));
            $run(Table::create('sqlb_r_line')
                ->columns($id()->autoIncrement(), $int('order_id')->nullable(false))
                ->constraint($primary('sqlb_r_line_pk', 'id'))
                ->constraint($key('sqlb_r_line_order', 'order_id', 'sqlb_r_order')));
            $this->execute('INSERT INTO sqlb_r_user (id) VALUES (1)');
            $this->execute('INSERT INTO sqlb_r_order (id, user_id) VALUES (1, 1)');

            $run(Table::alter('sqlb_r_order')
                ->dropIndex('sqlb_r_order_ix')
                ->renameTo('sqlb_r_sale')
                ->modifyColumn(Column::create('total', DataType::BigInt))
                ->constraint($key('sqlb_r_sale_parent', 'parent_id', 'sqlb_r_sale'))
                ->index(Index::create('sqlb_r_order_ix')->columns(['user_id', 'total'])));
            $this->assertSame(
                ['its user' => true, 'no user' => false, 'its parent' => true, 'no parent' => false, 'a line of it' => true, 'a line of none' => false],
                array_map($this->writes(...), [
                    'its user' => 'INSERT INTO sqlb_r_sale (id, user_id) VALUES (2, 1)',
                    'no user' => 'INSERT INTO sqlb_r_sale (id, user_id) VALUES (3, 9)',
                    'its parent' => 'INSERT INTO sqlb_r_sale (id, parent_id) VALUES (4, 1)',
                    'no parent' => 'INSERT INTO sqlb_r_sale (id, parent_id) VALUES (5, 9)',
                    'a line of it' => 'INSERT INTO sqlb_r_line (order_id) VALUES (1)',
                    'a line of none' => 'INSERT INTO sqlb_r_line (order_id) VALUES (9)',
                ])
            );

            $run(Table::alter('sqlb_r_line')
                ->dropConstraint($primary('sqlb_r_line_pk', 'id'))
                ->renameTo('sqlb_r_item')
                ->constraint($primary('sqlb_r_line_pk', 'id', 'order_id')));
            $this->assertSame(
                ['an item' => true, 'an item of none' => false],
                array_map($this->writes(...), [
                    'an item' => 'INSERT INTO sqlb_r_item (order_id) VALUES (1)',
                    'an item of none' => 'INSERT INTO sqlb_r_item (order_id) VALUES (9)',
                ])
            );
        } finally {
            $drop();
        }
    }

    /**
     * A table in a schema stays in it when renamed by a name without one, alone or by a diff that changes
     * it too, on both engines: a query finds it there by its new name, and the reverse gives it back
     * under the old one. MariaDB's dialect keeps the schema as a prefix of the table's name. PostgreSQL
     * runs the case inside a transaction, which it rolls back.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    #[DataProvider('ddl')]
    public function testATableInASchemaStaysInItWhenRenamed(string $engine, bool $emulate): void
    {
        $this->open($engine, $emulate);
        $before = Table::create('sqlb_s.sqlb_old')->column(Column::create('a', DataType::Int));
        $rename = Table::alter('sqlb_s.sqlb_old')->renameTo('sqlb_new');
        $diff = Schema::diff($before, Table::create('sqlb_s.sqlb_new')->column(Column::create('b', DataType::BigInt)), ['a' => 'b']);
        $run = function (Table $table): void {
            foreach ($table->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
        };
        $held = fn (string $column, string $table): array => $this->table(Select::create()->select($column)->from($table)->toSql($this->dialect));
        $drop = fn () => $this->execute('DROP TABLE IF EXISTS sqlb_s_sqlb_old, sqlb_s_sqlb_new, sqlb_new');
        $engine === 'postgres' ? $this->pdo->beginTransaction() : $drop();

        try {
            if ($engine === 'postgres') {
                $this->execute('CREATE SCHEMA sqlb_s');
            }
            $run($before);
            $this->execute(Insert::create()->into('sqlb_s.sqlb_old')->columns('a')->values(7)->toSql($this->dialect));

            $this->execute($rename->toSql($this->dialect));
            $this->assertSame([['7']], $held('a', 'sqlb_s.sqlb_new'));
            $this->execute($rename->reverse()->toSql($this->dialect));
            $this->assertSame([['7']], $held('a', 'sqlb_s.sqlb_old'));

            $run($diff);
            $this->assertSame([['7']], $held('b', 'sqlb_s.sqlb_new'));
            $run($diff->reverse());
            $this->assertSame([['7']], $held('a', 'sqlb_s.sqlb_old'));
        } finally {
            $engine === 'postgres' ? $this->pdo->rollBack() : $drop();
        }
    }

    /**
     * What a grant gives and its reverse takes, as PostgreSQL answers for the user (#178), with the grant
     * option and on sequences too (#197), in a transaction that takes the roles, the schema and what it
     * holds back with it.
     */
    #[DataProvider('modes')]
    public function testAGrantGivesAndItsReverseTakes(bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $this->pdo->beginTransaction();

        try {
            foreach ([
                'CREATE ROLE "sqlb.reader"', 'CREATE SCHEMA sqlb_app', 'CREATE TABLE sqlb_app.orders (id INT, total INT)',
                'CREATE VIEW sqlb_app.totals AS SELECT total FROM sqlb_app.orders', 'CREATE SEQUENCE sqlb_app.numbers',
            ] as $sql) {
                $this->execute($sql);
            }
            $grants = [
                [Grant::create(Privilege::Select, Privilege::Truncate)->on('sqlb_app.orders'), "has_table_privilege('sqlb.reader', 'sqlb_app.orders', 'TRUNCATE')"],
                [Grant::create(Privilege::Select)->on('sqlb_app.totals'), "has_table_privilege('sqlb.reader', 'sqlb_app.totals', 'SELECT')"],
                [Grant::create(Privilege::Select, Privilege::Update)->on('sqlb_app.orders')->columns(['id']), "has_column_privilege('sqlb.reader', 'sqlb_app.orders', 'id', 'UPDATE')"],
                [Grant::create(Privilege::All)->on('sqlb_app.orders')->columns(['id']), "has_column_privilege('sqlb.reader', 'sqlb_app.orders', 'id', 'INSERT')"],
                [Grant::create(Privilege::Delete)->onAllTables('sqlb_app'), "has_table_privilege('sqlb.reader', 'sqlb_app.orders', 'DELETE')"],
                [Grant::create(Privilege::Usage, Privilege::Create)->onSchema('sqlb_app'), "has_schema_privilege('sqlb.reader', 'sqlb_app', 'USAGE')"],
                [Grant::create(Privilege::Usage)->onSequence('sqlb_app.numbers'), "has_sequence_privilege('sqlb.reader', 'sqlb_app.numbers', 'USAGE')"],
                [Grant::create(Privilege::Select, Privilege::Update)->onAllSequences('sqlb_app'), "has_sequence_privilege('sqlb.reader', 'sqlb_app.numbers', 'UPDATE')"],
                [Grant::create(Privilege::All)->on('sqlb_app.orders')->withGrantOption(), "has_table_privilege('sqlb.reader', 'sqlb_app.orders', 'DELETE WITH GRANT OPTION')"],
                [Grant::create(Privilege::Usage)->onSchema('sqlb_app')->withGrantOption(), "has_schema_privilege('sqlb.reader', 'sqlb_app', 'USAGE WITH GRANT OPTION')"],
            ];

            foreach ($grants as [$grant, $held]) {
                $grant->to('sqlb.reader');
                $this->assertFalse($this->holds($held), $held);
                $this->execute($grant->toSql($this->dialect));
                $this->assertTrue($this->holds($held), $held);
                $this->execute($grant->reverse()->toSql($this->dialect));
                $this->assertFalse($this->holds($held), $held);
            }

            // Each table is created under what the default privileges are as it is.
            $future = Grant::create(Privilege::Select)->onFutureTables('sqlb_app')->to('sqlb.reader');
            $this->execute($future->toSql($this->dialect));
            $this->execute('CREATE TABLE sqlb_app.covered (id INT)');
            $this->execute($future->reverse()->toSql($this->dialect));
            $this->execute('CREATE TABLE sqlb_app.uncovered (id INT)');
            $this->assertTrue($this->holds("has_table_privilege('sqlb.reader', 'sqlb_app.covered', 'SELECT')"));
            $this->assertFalse($this->holds("has_table_privilege('sqlb.reader', 'sqlb_app.uncovered', 'SELECT')"));

            $future = Grant::create(Privilege::Usage)->onFutureSequences('sqlb_app')->to('sqlb.reader')->withGrantOption();
            $this->execute($future->toSql($this->dialect));
            $this->execute('CREATE SEQUENCE sqlb_app.covered_numbers');
            $this->execute($future->reverse()->toSql($this->dialect));
            $this->execute('CREATE SEQUENCE sqlb_app.uncovered_numbers');
            $this->assertTrue($this->holds("has_sequence_privilege('sqlb.reader', 'sqlb_app.covered_numbers', 'USAGE WITH GRANT OPTION')"));
            $this->assertFalse($this->holds("has_sequence_privilege('sqlb.reader', 'sqlb_app.uncovered_numbers', 'USAGE')"));
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * On PostgreSQL a user with the grant option passes a privilege on, and only a REVOKE that cascades
     * takes it back then (#197). The one of the option alone leaves the user the privilege, and one from
     * whoever was passed it takes nothing, as it is not the owner who gave it.
     */
    #[DataProvider('modes')]
    public function testWhatAUserPassedOnIsTakenByCascadeAlone(bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $this->pdo->beginTransaction();

        try {
            foreach (['CREATE ROLE "sqlb.lead"', 'CREATE ROLE "sqlb.reader"', 'CREATE SCHEMA sqlb_app', 'GRANT USAGE ON SCHEMA sqlb_app TO "sqlb.lead"', 'CREATE TABLE sqlb_app.orders (id INT)'] as $sql) {
                $this->execute($sql);
            }
            $lead = Grant::create(Privilege::Select)->on('sqlb_app.orders')->to('sqlb.lead')->withGrantOption();
            $reader = Grant::create(Privilege::Select)->on('sqlb_app.orders')->to('sqlb.reader');
            $pass = function () use ($lead, $reader): void {
                $this->execute($lead->toSql($this->dialect));
                $this->execute('SET ROLE "sqlb.lead"');
                $this->execute($reader->toSql($this->dialect));
                $this->execute('RESET ROLE');
            };
            $held = fn (): array => [
                $this->holds("has_table_privilege('sqlb.lead', 'sqlb_app.orders', 'SELECT')"),
                $this->holds("has_table_privilege('sqlb.lead', 'sqlb_app.orders', 'SELECT WITH GRANT OPTION')"),
                $this->holds("has_table_privilege('sqlb.reader', 'sqlb_app.orders', 'SELECT')"),
            ];

            $pass();
            $this->execute($reader->reverse()->toSql($this->dialect));
            $this->assertSame([true, true, true], $held());

            $this->execute('SAVEPOINT passed');

            try {
                $this->execute($lead->reverse()->toSql($this->dialect));
                $this->fail('PostgreSQL took a privilege that was passed on, without CASCADE.');
            } catch (PDOException $refusal) {
                $this->assertSame('2BP01', $refusal->getCode());
                $this->execute('ROLLBACK TO SAVEPOINT passed');
            }

            $this->execute(Revoke::create(Privilege::Select)->on('sqlb_app.orders')->from('sqlb.lead')->grantOptionOnly()->cascade()->toSql($this->dialect));
            $this->assertSame([true, false, false], $held());

            $pass();
            $this->assertSame([true, true, true], $held());
            $this->execute($lead->reverse()->cascade()->toSql($this->dialect));
            $this->assertSame([false, false, false], $held());
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * On PostgreSQL a user who inserts into a table that takes its key from a sequence needs a privilege
     * on it (#197), which `Privilege::Usage` is, and one who inserts where the key is an identity needs none.
     */
    #[DataProvider('modes')]
    public function testAKeyFromASequenceNeedsAPrivilegeOnIt(bool $emulate): void
    {
        $this->open('postgres', $emulate);
        $this->pdo->beginTransaction();

        try {
            $numbers = Sequence::create('sqlb_app.numbers');
            foreach ([
                Schema::create('sqlb_app'),
                $numbers,
                Table::create('sqlb_app.numbered')->columns(Column::create('id', DataType::Int)->sequence($numbers), Column::create('a', DataType::Int)),
                Table::create('sqlb_app.counted')->columns(Column::create('id', DataType::Int)->autoIncrement()->primaryKey(), Column::create('a', DataType::Int)),
            ] as $statement) {
                $this->execute($statement->toSql($this->dialect));
            }
            $this->execute('CREATE ROLE "sqlb.writer"');
            $this->execute(Grant::create(Privilege::Usage)->onSchema('sqlb_app')->to('sqlb.writer')->toSql($this->dialect));
            $this->execute(Grant::create(Privilege::Insert)->onAllTables('sqlb_app')->to('sqlb.writer')->toSql($this->dialect));
            $insert = fn (string $table) => $this->execute(Insert::create()->into("sqlb_app.{$table}")->columns('a')->values(1)->toSql($this->dialect));

            $this->execute('SET ROLE "sqlb.writer"');
            $insert('counted');
            $this->execute('SAVEPOINT refused');

            try {
                $insert('numbered');
                $this->fail('PostgreSQL gave the next value of a sequence without a privilege on it.');
            } catch (PDOException $refusal) {
                $this->assertSame('42501', $refusal->getCode());
                $this->execute('ROLLBACK TO SAVEPOINT refused');
            }

            $this->execute('RESET ROLE');
            $this->execute(Grant::create(Privilege::Usage)->onSequence('sqlb_app.numbers')->to('sqlb.writer')->toSql($this->dialect));
            $this->execute('SET ROLE "sqlb.writer"');
            $insert('numbered');
            $this->execute('RESET ROLE');
            $this->assertSame([['1', '1']], $this->table('SELECT id, a FROM sqlb_app.numbered'));
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * MariaDB reads each form the dialect writes (#178, #197). The suite's account may grant nothing, so the
     * server refuses it for that, with error 1044 or 1142, where it refuses a form it cannot read with 1064.
     */
    #[DataProvider('modes')]
    public function testMariaDbReadsEachGrant(bool $emulate): void
    {
        $this->open('mariadb', $emulate);
        $dialect = new MariaDbDialect($this->dialect->version, SchemaNames::Database);
        $grants = [
            Grant::create(Privilege::Select, Privilege::CreateView, Privilege::ShowView, Privilege::Index, Privilege::Create, Privilege::Alter, Privilege::Drop)->on('test.sqlb_orders'),
            Grant::create(Privilege::All)->on('test.sqlb_orders'),
            Grant::create(Privilege::Select, Privilege::Update, Privilege::References)->on('test.sqlb_orders')->columns(['id', 'total']),
            Grant::create(Privilege::Select, Privilege::Trigger)->onAllTables('sqlb_app'),
            Grant::create(Privilege::Select, Privilege::Insert)->on('test.sqlb_orders')->withGrantOption(),
            Grant::create(Privilege::Select, Privilege::Update)->on('test.sqlb_orders')->columns(['id', 'total'])->withGrantOption(),
            Grant::create(Privilege::All)->on('test.sqlb_orders')->withGrantOption(),
            Grant::create(Privilege::All)->onAllTables('sqlb_app')->withGrantOption(),
        ];

        foreach ($grants as $grant) {
            $grant->to('sqlb.reader')->to('sqlb', 'localhost');

            foreach ([...$grant->toStatements($dialect), ...$grant->reverse()->toStatements($dialect)] as $sql) {
                try {
                    $this->execute($sql);
                    $this->fail("The account may grant: {$sql}");
                } catch (PDOException $refusal) {
                    $this->assertContains($refusal->errorInfo[1] ?? null, [1044, 1142], "{$sql}: {$refusal->getMessage()}");
                }
            }
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function modes(): iterable
    {
        yield 'native prepares' => [false];

        yield 'emulated prepares' => [true];
    }

    /**
     * Connect to an engine in one prepare mode, or skip without its DSN, and seed the table the cases read.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    private function open(string $engine, bool $emulate): void
    {
        [$variable, $this->quote] = match ($engine) {
            'mariadb' => ['TEST_MARIADB_DSN', '`'],
            'postgres' => ['TEST_POSTGRES_DSN', '"'],
        };
        $dsn = self::environment($variable);

        if ($dsn === null || $dsn === '') {
            $this->markTestSkipped("{$variable} is not set, so there is no engine to run against.");
        }

        $this->pdo = new PDO($dsn, self::environment('TEST_DATABASE_USER'), self::environment('TEST_DATABASE_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => $emulate,
        ]);
        // A driver that ignored the attribute would run both data sets in one mode, under two names.
        $this->assertSame($emulate, $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        $this->dialect = Dialect::fromPdo($this->pdo);

        $this->pdo->exec('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, email VARCHAR(32) NOT NULL, backup VARCHAR(32))');
        $this->pdo->exec(
            'INSERT INTO users (id, email, backup) VALUES '
            . "(1, 'ana@example.test', NULL), (2, 'bia@example.test', 'ana@example.test'), (3, 'cris@example.test', NULL)"
        );
    }

    /**
     * Connect as {@see open()} does, with MariaDB's dialect told what it keeps a UUID in, and make `ids`,
     * a table of one UUID column with no row.
     *
     * @param 'mariadb'|'postgres' $engine
     */
    private function openIds(string $engine, bool $emulate, ?UuidStorage $storage): void
    {
        $this->open($engine, $emulate);

        if ($engine === 'mariadb' && $storage !== null) {
            $this->dialect = new MariaDbDialect($this->dialect->version, uuids: $storage);
        }
        $create = Table::create('ids')->column(Column::create('id', DataType::Uuid))->toSql($this->dialect);
        $this->pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create));
    }

    /**
     * The emails of the users a condition selects, in id order.
     *
     * @return array<mixed>
     */
    private function emails(ExpressionInterface $condition): array
    {
        return $this->rows(Select::create()->select('email')->from('users')->where($condition)->orderBy('id')->prepare($this->dialect));
    }

    /** A value as text, a boolean as `1` or `0`, so that one list compares strictly whatever the engine or the prepare mode returns. */
    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value), is_string($value) => (string) $value,
            default => throw new UnexpectedValueException('The engine returned ' . get_debug_type($value) . '.'),
        };
    }

    /**
     * Run a statement and return the first column of every row it selects.
     *
     * @return array<mixed>
     */
    private function rows(PreparedStatement $prepared): array
    {
        $statement = $this->prepare($prepared);
        $statement->execute($prepared->parameters);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * The indexes in the schemas a case created, as PostgreSQL writes them qualified, in order:
     * `schema.index`, with a name that needs quotes in them.
     *
     * @return array<mixed>
     */
    private function indexes(): array
    {
        $statement = $this->pdo->query("SELECT format('%I.%I', schemaname, indexname) FROM pg_indexes WHERE schemaname IN ('sqlb_kept', 'sqlb_path') ORDER BY 1");
        $this->assertInstanceOf(PDOStatement::class, $statement);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * The names of the indexes on MariaDB's `sqlb_t`, in order.
     *
     * @return array<mixed>
     */
    private function keys(): array
    {
        $statement = $this->pdo->query('SHOW INDEX FROM sqlb_t');
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $keys = $statement->fetchAll(PDO::FETCH_COLUMN, 2);
        sort($keys);

        return $keys;
    }

    /**
     * The definition PostgreSQL gives back for an index on a temporary table of this session, with
     * the table named as though in no schema.
     */
    private function indexDefinition(string $name): string
    {
        $statement = $this->pdo->query("SELECT indexdef FROM pg_indexes WHERE schemaname = (SELECT nspname FROM pg_namespace WHERE oid = pg_my_temp_schema()) AND indexname = '{$name}'");
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $definition = $statement->fetchColumn();
        $this->assertIsString($definition);

        return (string) preg_replace('/ ON pg_temp(_\d+)?\./', ' ON ', $definition);
    }

    /** Run every statement each one renders, in their order. */
    private function apply(Statement ...$statements): void
    {
        foreach ($statements as $statement) {
            foreach ($statement->toStatements($this->dialect) as $sql) {
                $this->execute($sql);
            }
        }
    }

    /**
     * The type of a column on PostgreSQL, as the server writes it, and its default.
     *
     * @return list<?string>
     */
    private function typeAndDefault(string $table, string $column): array
    {
        return $this->table("SELECT format_type(a.atttypid, a.atttypmod), pg_get_expr(d.adbin, d.adrelid) FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum WHERE a.attrelid = '{$table}'::regclass AND a.attname = '{$column}'")[0];
    }

    /** Whether the server runs a statement, rather than rejecting it. */
    private function writes(string $sql): bool
    {
        try {
            $this->execute($sql);

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Every row a statement selects, each value as text.
     *
     * @return list<list<null|string>>
     */
    private function table(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $rows = [];

        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $this->assertIsArray($row);
            $rows[] = array_values(array_map(self::text(...), $row));
        }

        return $rows;
    }

    /**
     * Each generated column of a temporary table of this session, by name: `stored` or `virtual`, as
     * the server built it.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return array<string, string>
     */
    private function generatedColumns(string $engine, string $table): array
    {
        $statement = $this->pdo->query(match ($engine) {
            'mariadb' => "SHOW COLUMNS FROM {$table} WHERE Extra LIKE '%GENERATED%'",
            'postgres' => "SELECT attname, attgenerated FROM pg_attribute WHERE attrelid = '{$table}'::regclass AND attgenerated <> '' ORDER BY attnum",
        });
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $kinds = [];

        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $this->assertIsArray($row);
            $kind = (string) self::text($row[$engine === 'mariadb' ? 5 : 1]);
            $kinds[(string) self::text($row[0])] = match ($kind) {
                'STORED GENERATED', 's' => 'stored',
                'VIRTUAL GENERATED', 'v' => 'virtual',
                default => throw new UnexpectedValueException("The server built a generated column as {$kind}."),
            };
        }

        return $kinds;
    }

    /**
     * The comments a temporary table of this session keeps, as the server gives them back: the table's
     * under an empty name, then each column's, in their order. A column with none, or with an empty
     * one, which both engines take as none, is left out.
     *
     * MariaDB lists no temporary table in `information_schema`, so the table's comment is read from
     * `SHOW CREATE TABLE`, which writes it as a string, with a quote doubled and a backslash escaped.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return array<string, string>
     */
    private function comments(string $engine, string $table): array
    {
        if ($engine === 'postgres') {
            $rows = $this->table(
                "SELECT name, comment FROM (SELECT 0 AS n, '' AS name, obj_description('{$table}'::regclass, 'pg_class') AS comment UNION ALL "
                . "SELECT attnum, attname::text, col_description(attrelid, attnum) FROM pg_attribute WHERE attrelid = '{$table}'::regclass AND attnum > 0 AND NOT attisdropped) c ORDER BY n"
            );
        } else {
            preg_match("/ COMMENT='((?:[^'\\\\]|''|\\\\.)*)'\$/su", (string) $this->table("SHOW CREATE TABLE {$table}")[0][1], $match);
            $rows = [['', stripcslashes(str_replace("''", "'", $match[1] ?? ''))]];

            foreach ($this->table("SHOW FULL COLUMNS FROM {$table}") as $column) {
                $rows[] = [$column[0], $column[8]];
            }
        }
        $comments = [];

        foreach ($rows as [$name, $comment]) {
            if ($comment !== null && $comment !== '') {
                $comments[(string) $name] = $comment;
            }
        }

        return $comments;
    }

    /** Whether the seeded table takes a user, rather than rejecting the row. */
    private function inserts(int $id, string $email): bool
    {
        try {
            $this->execute(Insert::create()->into('users')->columns('id', 'email')->values($id, $email)->toSql($this->dialect));

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * The names of the indexes on a temporary table of this session, in order.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return list<string>
     */
    private function temporaryIndexes(string $engine, string $table): array
    {
        $statement = $this->pdo->query(match ($engine) {
            'mariadb' => "SHOW INDEX FROM {$table}",
            'postgres' => "SELECT indexname FROM pg_indexes WHERE schemaname = (SELECT nspname FROM pg_namespace WHERE oid = pg_my_temp_schema()) AND tablename = '{$table}'",
        });
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN, $engine === 'mariadb' ? 2 : 0) as $name) {
            $this->assertIsString($name);
            $names[$name] = $name;
        }
        sort($names);

        return $names;
    }

    /**
     * Each column of a temporary table of this session, as `name type` in the engine's words, in order.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return list<string>
     */
    private function temporaryColumns(string $engine, string $table): array
    {
        $statement = $this->pdo->query(match ($engine) {
            'mariadb' => "SHOW COLUMNS FROM {$table}",
            'postgres' => "SELECT attname, format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = '{$table}'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum",
        });
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $columns = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $this->assertIsArray($row);
            $columns[] = self::text($row[0]) . ' ' . self::text($row[1]);
        }

        return $columns;
    }

    /**
     * The tables named `sqlb_m_*`, each with its columns as `column name type nullable`, in order,
     * then its indexes as `index name (keys)` and its keys as `key name type`, each by name.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return array<string, list<string>>
     */
    private function migrated(string $engine): array
    {
        $queries = match ($engine) {
            'mariadb' => [
                "SELECT table_name, CONCAT('column ', column_name, ' ', column_type, ' ', is_nullable) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name LIKE 'sqlb\\_m\\_%' ORDER BY table_name, ordinal_position",
                "SELECT table_name, CONCAT('index ', index_name, ' (', GROUP_CONCAT(column_name ORDER BY seq_in_index), ')') FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name LIKE 'sqlb\\_m\\_%' GROUP BY table_name, index_name ORDER BY table_name, index_name",
                "SELECT table_name, CONCAT('key ', constraint_name, ' ', constraint_type) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name LIKE 'sqlb\\_m\\_%' ORDER BY table_name, constraint_name",
            ],
            'postgres' => [
                "SELECT table_name, 'column ' || column_name || ' ' || data_type || ' ' || is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name LIKE 'sqlb\\_m\\_%' ORDER BY table_name, ordinal_position",
                "SELECT tablename, 'index ' || indexname || ' ' || regexp_replace(indexdef, '^.* USING btree ', '') FROM pg_indexes WHERE schemaname = current_schema() AND tablename LIKE 'sqlb\\_m\\_%' ORDER BY tablename, indexname",
                "SELECT table_name, 'key ' || constraint_name || ' ' || constraint_type FROM information_schema.table_constraints WHERE table_schema = current_schema() AND table_name LIKE 'sqlb\\_m\\_%' AND constraint_type IN ('PRIMARY KEY', 'UNIQUE', 'FOREIGN KEY') ORDER BY table_name, constraint_name",
            ],
        };
        $schema = [];
        foreach ($queries as $query) {
            $statement = $this->pdo->query($query);
            $this->assertInstanceOf(PDOStatement::class, $statement);
            foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
                $this->assertIsArray($row);
                $schema[(string) self::text($row[0])][] = (string) self::text($row[1]);
            }
        }
        ksort($schema);

        return $schema;
    }

    /**
     * A table's definition as its engine gives it back, a line each, sorted, so that two tables that
     * differ only in the order of their columns read alike: MariaDB's SHOW CREATE TABLE without the
     * table's name or its counter, and PostgreSQL's columns, comment, indexes on no table, and
     * constraints but NOT NULL, which PostgreSQL names after the table that made it.
     *
     * @param 'mariadb'|'postgres' $engine
     *
     * @return list<string>
     */
    private function definition(string $engine, string $table): array
    {
        if ($engine === 'mariadb') {
            $create = (string) $this->table("SHOW CREATE TABLE {$table}")[0][1];
            $lines = array_map(static fn (string $line): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', rtrim(trim($line), ',')), array_slice(explode("\n", $create), 1));
        } else {
            $lines = [];
            foreach ([
                "SELECT 'column ' || column_name || ' ' || data_type || coalesce('(' || character_maximum_length || ')', '') || ' ' || is_nullable || ' ' || coalesce(column_default, '-') || ' ' || is_identity || ' ' || coalesce(col_description('{$table}'::regclass, ordinal_position::int), '-') FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '{$table}'",
                "SELECT 'comment ' || coalesce(obj_description('{$table}'::regclass, 'pg_class'), '-')",
                "SELECT 'constraint ' || conname || ' ' || pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = '{$table}'::regclass AND contype <> 'n'",
                "SELECT 'index ' || indexname || ' ' || regexp_replace(indexdef, ' ON \\S+ ', ' ON ') FROM pg_indexes WHERE schemaname = current_schema() AND tablename = '{$table}'",
            ] as $query) {
                foreach ($this->table($query) as $row) {
                    $lines[] = (string) $row[0];
                }
            }
        }
        sort($lines);

        return $lines;
    }

    /** What PostgreSQL answers to a question on a user's privileges, `$question` being a call of one of its functions. */
    private function holds(string $question): bool
    {
        $answer = $this->pdo->query("SELECT {$question}");
        $this->assertInstanceOf(PDOStatement::class, $answer);

        return $answer->fetchColumn() === true;
    }

    /** Run a statement's SQL, which binds nothing, and let go of whatever rows it returns. */
    private function execute(string $sql): void
    {
        $statement = $this->pdo->prepare($sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $this->assertTrue($statement->execute());
        $statement->closeCursor();
    }

    /**
     * The search terms that match a condition, in the order they were written: `50% off`, `50x off`,
     * `a_b`, `axb`, `a!b`, `ABC` and `abc`.
     *
     * @return array<mixed>
     */
    private function terms(ExpressionInterface $condition): array
    {
        $this->pdo->exec('CREATE TEMPORARY TABLE IF NOT EXISTS terms (id INT PRIMARY KEY, term VARCHAR(16) NOT NULL)');
        $this->pdo->exec('DELETE FROM terms');
        $this->pdo->exec("INSERT INTO terms VALUES (1, '50% off'), (2, '50x off'), (3, 'a_b'), (4, 'axb'), (5, 'a!b'), (6, 'ABC'), (7, 'abc')");

        return $this->rows(Select::create()->select('term')->from('terms')->where($condition)->orderBy('id')->prepare($this->dialect));
    }

    /** Run a statement and return how many rows it wrote. */
    private function change(PreparedStatement $prepared): int
    {
        $statement = $this->prepare($prepared);
        $statement->execute($prepared->parameters);

        return $statement->rowCount();
    }

    /** Prepare a statement's SQL, failing the test rather than erroring when PDO hands back no statement. */
    private function prepare(PreparedStatement $prepared): PDOStatement
    {
        $statement = $this->pdo->prepare($prepared->sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);

        return $statement;
    }

    /** A variable from the environment, or null where it is not set. */
    private static function environment(string $name): ?string
    {
        $value = getenv($name);

        return $value === false ? null : $value;
    }
}
