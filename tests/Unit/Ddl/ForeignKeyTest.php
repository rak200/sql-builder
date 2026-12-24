<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Ddl\Constraint;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ForeignKeyRenderer;

/**
 * @internal
 */
#[CoversClass(ForeignKey::class)]
#[CoversClass(Constraint::class)]
#[CoversClass(ForeignKeyRenderer::class)]
final class ForeignKeyTest extends TestCase
{
    public function testBasicForeignKey(): void
    {
        $sql = (string) ForeignKey::create('fk_users_role')
            ->columns(['role_id'])
            ->references('roles', ['id'])
        ;

        $this->assertSame(
            'CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)',
            $sql
        );
    }

    public function testOnDelete(): void
    {
        $sql = (string) ForeignKey::create('fk_x')
            ->columns(['parent_id'])
            ->references('parents', ['id'])
            ->onDelete(ForeignKeyAction::CASCADE)
        ;

        $this->assertStringEndsWith('ON DELETE CASCADE', $sql);
    }

    public function testOnUpdate(): void
    {
        $sql = (string) ForeignKey::create('fk_x')
            ->columns(['parent_id'])
            ->references('parents', ['id'])
            ->onUpdate(ForeignKeyAction::SET_NULL)
        ;

        $this->assertStringEndsWith('ON UPDATE SET NULL', $sql);
    }

    public function testOnDeleteAndOnUpdate(): void
    {
        $sql = (string) ForeignKey::create('fk_x')
            ->columns(['parent_id'])
            ->references('parents', ['id'])
            ->onDelete(ForeignKeyAction::RESTRICT)
            ->onUpdate(ForeignKeyAction::NO_ACTION)
        ;

        $this->assertStringContainsString('ON DELETE RESTRICT', $sql);
        $this->assertStringContainsString('ON UPDATE NO ACTION', $sql);
    }

    public function testCompositeForeignKey(): void
    {
        $sql = (string) ForeignKey::create('fk_x')
            ->columns(['a_id', 'b_id'])
            ->references('parents', ['a', 'b'])
        ;

        $this->assertStringContainsString('(`a_id`, `b_id`)', $sql);
        $this->assertStringContainsString('REFERENCES `parents` (`a`, `b`)', $sql);
    }

    public function testOnDeleteFollowsTheReference(): void
    {
        $this->assertSame('CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`) ON DELETE CASCADE', (string) ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->onDelete(ForeignKeyAction::CASCADE));
    }

    /** `NOT VALID` is how an ALTER TABLE adds the key, which writes it, so the key by itself renders the same. */
    public function testNotValidLeavesTheKeysOwnSqlAsItIs(): void
    {
        $key = static fn (): ForeignKey => ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->onDelete(ForeignKeyAction::CASCADE);

        $this->assertSame([false, true, false], [$key()->notValid, $key()->notValid()->notValid, $key()->notValid()->notValid(false)->notValid]);
        $this->assertSame((string) $key(), (string) $key()->notValid());
    }
}
