<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\NextValue;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Sequence builder.
 *
 * Builds `CREATE SEQUENCE`, `ALTER SEQUENCE` and `DROP SEQUENCE` statements.
 * Use {@see nextVal()} to obtain the sequence's next value, suitable as a
 * column DEFAULT or in any expression, rendered by each dialect its own way.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Sequence implements Reversible
{
    use SingleStatement;

    /** Builds `CREATE SEQUENCE`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `ALTER SEQUENCE`. */
    public const string MODE_ALTER = 'ALTER';

    /** Builds `DROP SEQUENCE`. */
    public const string MODE_DROP = 'DROP';

    /** Which statement this builds: one of the `MODE_*` constants. */
    public private(set) string $mode = self::MODE_CREATE;

    /** Whether `CREATE SEQUENCE` carries `IF NOT EXISTS`. */
    public private(set) bool $ifNotExists = false;

    /** The first value, `START WITH`, or null to leave it to the database. */
    public private(set) ?int $start = null;

    /** The step, `INCREMENT BY`, or null to leave it to the database. */
    public private(set) ?int $increment = null;

    /** The lower bound, `MINVALUE`, or null for none. */
    public private(set) ?int $minValue = null;

    /** Whether to emit `NO MINVALUE`. */
    public private(set) bool $noMinValue = false;

    /** The upper bound, `MAXVALUE`, or null for none. */
    public private(set) ?int $maxValue = null;

    /** Whether to emit `NO MAXVALUE`. */
    public private(set) bool $noMaxValue = false;

    /** How many values to preallocate, `CACHE`, or null for none. */
    public private(set) ?int $cache = null;

    /** Whether to emit `NO CACHE`. */
    public private(set) bool $noCache = false;

    /** `CYCLE` when true, `NO CYCLE` when false, and neither when null. */
    public private(set) ?bool $cycle = null;

    /** The value an `ALTER SEQUENCE` restarts at, `RESTART WITH`, or null. */
    public private(set) ?int $restart = null;

    /** Whether an `ALTER SEQUENCE` restarts at its start value, a bare `RESTART`. */
    public private(set) bool $restartDefault = false;

    /** Whether `DROP SEQUENCE` carries `IF EXISTS`. */
    public private(set) bool $ifExists = false;

    /** Whether `DROP SEQUENCE` carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /** Whether `DROP SEQUENCE` carries `RESTRICT`. */
    public private(set) bool $restrict = false;

    /**
     * Name the sequence a statement acts on.
     *
     * @param string $name sequence name
     */
    public function __construct(
        /** The sequence name. */
        public private(set) string $name
    ) {}

    /** Start a `CREATE SEQUENCE` statement. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /** Start an `ALTER SEQUENCE` statement (enables {@see restart()}). */
    public static function alter(string $name): static
    {
        $sequence = new static($name);
        $sequence->mode = self::MODE_ALTER;

        return $sequence;
    }

    /** Start a `DROP SEQUENCE` statement. */
    public static function drop(string $name): static
    {
        $sequence = new static($name);
        $sequence->mode = self::MODE_DROP;

        return $sequence;
    }

    /** Rename the sequence. */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** Emit `CREATE SEQUENCE IF NOT EXISTS`. */
    public function ifNotExists(bool $ifNotExists = true): static
    {
        $this->ifNotExists = $ifNotExists;

        return $this;
    }

    /** Set the initial value (`START WITH n`). */
    public function startWith(int $start): static
    {
        $this->start = $start;

        return $this;
    }

    /**
     * Set the increment between successive values (`INCREMENT BY n`).
     *
     * @throws InvalidArgumentException when `$increment` is zero
     */
    public function incrementBy(int $increment): static
    {
        if ($increment === 0) {
            throw new InvalidArgumentException('Sequence increment cannot be zero.');
        }
        $this->increment = $increment;

        return $this;
    }

    /** Set `MINVALUE n`; clears any prior `NO MINVALUE`. */
    public function minValue(int $minValue): static
    {
        $this->minValue = $minValue;
        $this->noMinValue = false;

        return $this;
    }

    /** Emit `NO MINVALUE`; clears any prior `MINVALUE`. */
    public function noMinValue(): static
    {
        $this->noMinValue = true;
        $this->minValue = null;

        return $this;
    }

    /** Set `MAXVALUE n`; clears any prior `NO MAXVALUE`. */
    public function maxValue(int $maxValue): static
    {
        $this->maxValue = $maxValue;
        $this->noMaxValue = false;

        return $this;
    }

    /** Emit `NO MAXVALUE`; clears any prior `MAXVALUE`. */
    public function noMaxValue(): static
    {
        $this->noMaxValue = true;
        $this->maxValue = null;

        return $this;
    }

    /**
     * Set the cache size (`CACHE n`).
     *
     * @throws InvalidArgumentException when `$cache` is less than 1
     */
    public function cache(int $cache): static
    {
        if ($cache < 1) {
            throw new InvalidArgumentException('Sequence cache must be at least 1.');
        }
        $this->cache = $cache;
        $this->noCache = false;

        return $this;
    }

    /** Emit `NO CACHE`, as the dialect spells it; clears any prior `CACHE`. */
    public function noCache(): static
    {
        $this->noCache = true;
        $this->cache = null;

        return $this;
    }

    /** Emit `CYCLE` — wrap around to `MINVALUE` after reaching `MAXVALUE`. */
    public function cycle(): static
    {
        $this->cycle = true;

        return $this;
    }

    /** Emit `NO CYCLE`, as the dialect spells it — stop generating values after reaching `MAXVALUE`. */
    public function noCycle(): static
    {
        $this->cycle = false;

        return $this;
    }

    /**
     * Queue a `RESTART [WITH n]` clause (ALTER mode only).
     *
     * Pass `null` to restart with the original `START WITH`.
     *
     * @throws InvalidArgumentException when called outside ALTER mode
     */
    public function restart(?int $value = null): static
    {
        if ($this->mode !== self::MODE_ALTER) {
            throw new InvalidArgumentException('restart() is only available in ALTER mode. Use Sequence::alter().');
        }

        if ($value === null) {
            $this->restartDefault = true;
            $this->restart = null;
        } else {
            $this->restart = $value;
            $this->restartDefault = false;
        }

        return $this;
    }

    /** `IF EXISTS` guard for `DROP SEQUENCE`. */
    public function ifExists(bool $ifExists = true): static
    {
        $this->ifExists = $ifExists;

        return $this;
    }

    /** `CASCADE` modifier (DROP). Clears any prior `RESTRICT`. */
    public function cascade(): static
    {
        $this->cascade = true;
        $this->restrict = false;

        return $this;
    }

    /** `RESTRICT` modifier (DROP). Clears any prior `CASCADE`. */
    public function restrict(): static
    {
        $this->restrict = true;
        $this->cascade = false;

        return $this;
    }

    /**
     * The next value of this sequence, which each dialect renders its own way.
     *
     * The default dialect and MariaDB write `NEXT VALUE FOR name`, PostgreSQL `nextval('name')`.
     * The name is quoted when the expression renders, not when it is built.
     */
    public function nextVal(): NextValue
    {
        return new NextValue($this->name);
    }

    /** Render this sequence with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderSequence($this);
    }

    /**
     * The statement that undoes this one, as a new sequence; this one is left as it was.
     *
     * CREATE SEQUENCE reverses to DROP SEQUENCE, with `IF EXISTS` where it had `IF NOT EXISTS`.
     *
     * @throws IrreversibleException for ALTER SEQUENCE, which holds the sequence only as it will be,
     *                               and for DROP SEQUENCE, which holds no definition of it
     */
    public function reverse(): static
    {
        return match ($this->mode) {
            self::MODE_CREATE => static::drop($this->name)->ifExists($this->ifNotExists),
            self::MODE_ALTER => throw new IrreversibleException("ALTER SEQUENCE holds {$this->name} as it will be, not as it was, so it cannot be reversed."),
            default => throw new IrreversibleException("DROP SEQUENCE holds no definition of {$this->name}, so it cannot be reversed."),
        };
    }

    /** Render this sequence statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSequence($this);
    }
}
