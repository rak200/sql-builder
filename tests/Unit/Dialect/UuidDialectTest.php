<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\UuidInput;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * @internal
 */
#[CoversClass(UuidInputExpressionRenderer::class)]
#[CoversClass(UuidOutputExpressionRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Postgres\Renderer\UuidInputExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
final class UuidDialectTest extends TestCase
{
    private const UUID = 'a1b2c3d4-e5f6-7788-99aa-bbccddeeff00';

    // --- INSERT VALUES ----------------------------------------------------

    public function testInsertValueWrappingDefault(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `name`) VALUES ('" . self::UUID . "', 'alice')",
            $sql
        );
    }

    public function testInsertValueWrappingPostgresCasts(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'INSERT INTO "users" ("id", "name") VALUES (\'' . self::UUID . '\'::uuid, \'alice\')',
            $sql
        );
    }

    public function testInsertValueOnMariaDbConvertsTheTextToBytes(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `name`) VALUES (UNHEX(REPLACE('" . self::UUID . "', '-', '')), 'alice')",
            $sql
        );
    }

    // --- UPDATE SET -------------------------------------------------------

    public function testUpdateSetUuidValueOnMariaDb(): void
    {
        $sql = Update::create()
            ->table('users')
            ->set('id', Expression::uuid(self::UUID))
            ->where(Expression::binary('legacy_id', BinaryOperator::Eq, 1))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "UPDATE `users` SET `id` = UNHEX(REPLACE('" . self::UUID . "', '-', '')) WHERE (`legacy_id` = 1)",
            $sql
        );
    }

    // --- WHERE comparison -------------------------------------------------

    public function testWhereComparisonOnPostgresCastsRightSide(): void
    {
        $sql = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::uuid(self::UUID)))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = \'' . self::UUID . '\'::uuid)',
            $sql
        );
    }

    public function testWhereComparisonOnMariaDbWrapsRightSide(): void
    {
        $sql = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::uuid(self::UUID)))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE('" . self::UUID . "', '-', '')))",
            $sql
        );
    }

    // --- JOIN ON between two UUID columns --------------------------------

    public function testJoinOnTwoUuidColumnsStaysBareEverywhere(): void
    {
        $join = Expression::binary('u.id', BinaryOperator::Eq, 'o.user_id');
        $builder = fn () => Select::create()
            ->from('users', 'u')
            ->join('orders', 'o', $join)
        ;

        $this->assertSame(
            'SELECT * FROM `users` AS `u` INNER JOIN `orders` AS `o` ON (`u`.`id` = `o`.`user_id`)',
            $builder()->toSql(new DefaultDialect())
        );
        $this->assertSame(
            'SELECT * FROM "users" AS "u" INNER JOIN "orders" AS "o" ON ("u"."id" = "o"."user_id")',
            $builder()->toSql(new PostgresDialect())
        );
        $this->assertSame(
            'SELECT * FROM `users` AS `u` INNER JOIN `orders` AS `o` ON (`u`.`id` = `o`.`user_id`)',
            $builder()->toSql(new MariaDbDialect())
        );
    }

    // --- SELECT projection -----------------------------------------------

    public function testSelectProjectionDefaultPassesThrough(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame('SELECT `id` AS `user_id` FROM `users`', $sql);
    }

    public function testSelectProjectionPostgresPassesThrough(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('SELECT "id" AS "user_id" FROM "users"', $sql);
    }

    public function testSelectProjectionMariaDbDecodesTheBytes(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`id`') . ' AS `user_id` FROM `users`', $sql);
    }

    public function testAnUnaliasedUuidColumnKeepsItsNameOnMariaDb(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id'))
            ->from('users')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`id`') . ' AS `id` FROM `users`', $sql);
    }

    public function testAQualifiedUuidColumnKeepsTheLastPartOfItsNameOnMariaDb(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('u.id'))
            ->from('users', 'u')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`u`.`id`') . ' AS `id` FROM `users` AS `u`', $sql);
        $this->assertSame(
            'SELECT ' . self::decoded('`u`.`old.id`') . ' AS `old.id` FROM `users` AS `u`',
            Select::create()->select(Expression::uuidColumn('u.old\.id'))->from('users', 'u')->toSql(new MariaDbDialect())
        );
    }

    public function testAColumnReferenceKeepsItsNameOnMariaDb(): void
    {
        $this->assertSame(
            self::decoded('`u`.`id`') . ' AS `id`',
            new UuidOutput(new ColumnReference('u.id'))->toSql(new MariaDbDialect())
        );
    }

    public function testAnUnaliasedUuidColumnTakesNoAliasWhereItIsNotDecoded(): void
    {
        $this->assertSame('SELECT `id` FROM `users`', Select::create()->select(Expression::uuidColumn('id'))->from('users')->toSql(new DefaultDialect()));
        $this->assertSame('SELECT "id" FROM "users"', Select::create()->select(Expression::uuidColumn('id'))->from('users')->toSql(new PostgresDialect()));
    }

    public function testADecodedUuidColumnTakesNoNameOutsideTheProjectionOnMariaDb(): void
    {
        $sql = Select::create()
            ->select('name')
            ->from('users')
            ->orderBy(Expression::uuidColumn('id'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `name` FROM `users` ORDER BY ' . self::decoded('`id`') . ' ASC', $sql);
    }

    public function testReturningADecodedUuidKeepsItsNameOnMariaDb105(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(Expression::uuid(self::UUID))
            ->returning(Expression::uuidColumn('id'))
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`) VALUES (UNHEX(REPLACE('" . self::UUID . "', '-', ''))) RETURNING " . self::decoded('`id`') . ' AS `id`',
            $sql
        );
    }

    // --- prepare() across dialects ---------------------------------------

    public function testPrepareDefaultEmitsBarePlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `users` WHERE (`id` = ?)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPreparePostgresCastsPlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = ?::uuid)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPrepareMariaDbWrapsPlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new MariaDbDialect())
        ;

        $this->assertSame(
            "SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE(?, '-', '')))",
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPreparePostgresPositionalKey(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param(1, self::UUID))
            ))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = ?::uuid)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    // --- Postgres no-cast for column-ref inner ---------------------------

    public function testPostgresDoesNotCastWhenInnerIsColumnReference(): void
    {
        $sql = Select::create()
            ->from('users', 'u')
            ->join('orders', 'o', Expression::binary(
                'u.id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::ref('o.user_id'))
            ))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" AS "u" INNER JOIN "orders" AS "o" ON ("u"."id" = "o"."user_id")',
            $sql
        );
    }

    public function testAnAliasFollowsTheMariaDbWrappers(): void
    {
        $this->assertSame("UNHEX(REPLACE('a', '-', '')) AS `u`", new UuidInput(new Value('a'))->as('u')->toSql(new MariaDbDialect()));
        $this->assertSame(self::decoded('`id`') . ' AS `u`', new UuidOutput(new ColumnReference('id'))->as('u')->toSql(new MariaDbDialect()));
    }

    public function testAnAliasFollowsThePostgresCast(): void
    {
        $this->assertSame("'a'::uuid AS \"u\"", new UuidInput(new Value('a'))->as('u')->toSql(new PostgresDialect()));
    }

    /** The MariaDB decoding of a UUID, around the SQL that reads it. */
    private static function decoded(string $sql): string
    {
        return "LOWER(INSERT(INSERT(INSERT(INSERT(HEX({$sql}), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-'))";
    }
}
