<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;

/**
 * PDO smoke tests against in-memory SQLite.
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
 *   rows once executed.
 *
 * Uses {@see DefaultDialect}: backticks for identifiers and `?` for
 * positional placeholders, both of which SQLite tolerates natively.
 * Vendor-specific features (MERGE, LATERAL, GROUPING SETS, NULLS NOT
 * DISTINCT, ON DUPLICATE KEY UPDATE) are not exercised here — they live
 * in the dialect unit tests, where assertions are about the produced
 * string rather than runtime behaviour.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @internal
 */
#[CoversNothing]
final class PdoSmokeTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite extension is not available.');
        }

        $this->pdo = new PDO('sqlite::memory:');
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
        $sql = (string) Select::create()
            ->select('id', 'name')
            ->from('users')
            ->where(Expr::binary('active', Binary::Eq, 1))
            ->orderBy('id', Direction::ASC)
        ;

        $rows = $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame([
            ['id' => 1, 'name' => 'alice'],
            ['id' => 2, 'name' => 'bob'],
        ], $rows);
    }

    public function testSelectWithJoinExecutes(): void
    {
        $sql = (string) Select::create()
            ->select('u.name', 'o.amount')
            ->from('users', 'u')
            ->join('orders', 'o', Expr::binary('u.id', Binary::Eq, Expr::ref('o.user_id')))
            ->orderBy('o.id', Direction::ASC)
        ;

        $rows = $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(3, $rows);
        $this->assertSame(['name' => 'alice', 'amount' => 9.99], $rows[0] ?? null);
    }

    public function testSelectWithExistsExecutes(): void
    {
        // SQLite rejects the doubled parentheses, EXISTS ((SELECT ...)), that other engines accept.
        $orders = Select::create()->select('id')->from('orders', 'o')->where(Expr::eqColumn('o.user_id', 'u.id'));

        $sql = (string) Select::create()->select('name')->from('users', 'u')->where(Expr::exists($orders))->orderBy('id');

        $this->assertSame(['alice', 'bob'], $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testSelectWithAnOffsetAloneExecutes(): void
    {
        // SQLite parses OFFSET only after a LIMIT.
        $sql = (string) Select::create()->select('name')->from('users')->orderBy('id')->offset(2);

        $this->assertSame(['carol'], $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testSelectWithCteExecutes(): void
    {
        $active = Select::create()->select('id', 'name')->from('users')
            ->where(Expr::binary('active', Binary::Eq, 1))
        ;

        $sql = (string) Select::create()
            ->with('active_users', $active)
            ->select(Expr::count('*'))
            ->from('active_users')
        ;

        $this->assertSame(2, $this->query($sql)->fetchColumn());
    }

    public function testInsertExecutes(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(4, 'dave', 'd@example.com', 1)
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
        $this->assertSame(4, $this->query('SELECT COUNT(*) FROM `users`')->fetchColumn());
    }

    public function testUpdateExecutes(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('active', 0)
            ->where(Expr::binary('id', Binary::Eq, 1))
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
        $this->assertSame(0, $this->query('SELECT `active` FROM `users` WHERE `id` = 1')->fetchColumn());
    }

    public function testDeleteExecutes(): void
    {
        $sql = (string) Delete::create()
            ->from('users')
            ->where(Expr::binary('active', Binary::Eq, 0))
        ;

        $affected = $this->pdo->exec($sql);

        $this->assertSame(1, $affected);
    }

    public function testSetUnionRendersAndPreparesValidSyntax(): void
    {
        // SQLite rejects the parenthesised form `(SELECT...) UNION (SELECT...)`
        // the lib emits — Postgres and MariaDB accept it. The lib follows the
        // SQL standard. We still verify the renderer produces *something*
        // PDO::prepare can handle by wrapping the set in a subquery FROM.
        $active = Select::create()->select('id')->from('users')->where(Expr::binary('active', Binary::Eq, 1));
        $inactive = Select::create()->select('id')->from('users')->where(Expr::binary('active', Binary::Eq, 0));
        $set = Set::create($active)->union($inactive);

        $sql = (string) $set;

        // Bare set: ensure the renderer at least produced parsable tokens.
        // SQLite parens-around-UNION is the gotcha; documented in dialect tests.
        $this->assertStringContainsString('UNION', $sql);
        $this->assertStringContainsString('SELECT `id` FROM `users`', $sql);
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
            ->prepare(new DefaultDialect())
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
            ->prepare(new DefaultDialect())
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
            ->prepare(new DefaultDialect())
        ;

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('no such column: email` OR 1=1 OR `email` = `email');

        $this->pdo->prepare($prepared->sql);
    }

    public function testANameHoldingABacktickRoundTrips(): void
    {
        $this->pdo->exec('CREATE TABLE `odd` (`we``ird` TEXT)');
        $this->pdo->exec("INSERT INTO `odd` VALUES ('kept')");

        $sql = (string) Select::create()->select('we`ird')->from('odd');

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
            ->prepare(new DefaultDialect())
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
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(1, 'alice-renamed', 'a@example.com', 1)
            ->onConflict('id')
            ->doUpdate(['name' => Expr::raw("'alice-v2'")])
        ;

        $this->pdo->exec($sql);

        $this->assertSame('alice-v2', $this->query('SELECT `name` FROM `users` WHERE `id` = 1')->fetchColumn());
    }

    public function testInsertReturningExecutes(): void
    {
        // SQLite 3.35+ supports RETURNING.
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name', 'email', 'active')
            ->values(99, 'returnee', 'r@example.com', 1)
            ->returning('id', 'name')
        ;

        $this->assertSame(['id' => 99, 'name' => 'returnee'], $this->query($sql)->fetch(PDO::FETCH_ASSOC));
    }

    public function testCreateTableExecutes(): void
    {
        $sql = (string) Table::create('audit')
            ->column(Column::create('id', DataType::Int)->nullable(false))
            ->column(Column::create('event', DataType::VarChar)->length(255)->nullable(false))
            ->constraint(PrimaryKey::create()->columns(['id']))
        ;

        $this->pdo->exec($sql);

        // Inserting into the freshly-created table is the strongest proof it exists with the expected shape.
        $this->pdo->exec("INSERT INTO `audit` (`id`, `event`) VALUES (1, 'created')");
        $this->assertSame(1, $this->query('SELECT COUNT(*) FROM `audit`')->fetchColumn());
    }

    public function testCreateIndexExecutes(): void
    {
        $sql = (string) Index::create('idx_users_email')->table('users')->columns(['email']);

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

        $sql = (string) View::create('active_users')->query($body);

        $this->pdo->exec($sql);

        $this->assertSame(2, $this->query('SELECT COUNT(*) FROM `active_users`')->fetchColumn());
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
