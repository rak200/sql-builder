<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\Enum\CheckOption;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * DDL View builder.
 *
 * Builds `CREATE VIEW` and `DROP VIEW` statements. CREATE supports
 * `OR REPLACE`, `TEMPORARY`, `IF NOT EXISTS`, explicit column lists and
 * `WITH [CASCADED|LOCAL] CHECK OPTION`. DROP supports `IF EXISTS` and
 * `CASCADE`/`RESTRICT`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class View implements Reversible
{
    use SingleStatement;

    /** Builds `CREATE VIEW`. */
    public const string MODE_CREATE = 'CREATE';

    /** Builds `DROP VIEW`. */
    public const string MODE_DROP = 'DROP';

    /** Which statement this builds: one of the `MODE_*` constants. */
    public private(set) string $mode = self::MODE_CREATE;

    /** Whether `CREATE VIEW` carries `OR REPLACE`. */
    public private(set) bool $orReplace = false;

    /** Whether the view is `TEMPORARY`. */
    public private(set) bool $temporary = false;

    /** Whether `CREATE VIEW` carries `IF NOT EXISTS`. */
    public private(set) bool $ifNotExists = false;

    /**
     * Optional explicit column name list.
     *
     * @var string[]
     */
    public private(set) array $columns = [];

    /**
     * The SELECT statement, or the set operation, that defines the view.
     */
    public private(set) Select|Set|null $query = null;

    /** Whether the view carries `WITH CHECK OPTION`. */
    public private(set) bool $withCheckOption = false;

    /** `CASCADED` or `LOCAL` for the check option, or null for neither. */
    public private(set) ?CheckOption $checkOption = null;

    /** Whether `DROP VIEW` carries `IF EXISTS`. */
    public private(set) bool $ifExists = false;

    /** Whether `DROP VIEW` carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /** Whether `DROP VIEW` carries `RESTRICT`. */
    public private(set) bool $restrict = false;

    /**
     * Name the view a statement acts on.
     *
     * @param string $name view name
     */
    public function __construct(
        /** The view name. */
        public private(set) string $name
    ) {}

    /** Start a `CREATE VIEW` statement. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /** Start a `DROP VIEW` statement. */
    public static function drop(string $name): static
    {
        $view = new static($name);
        $view->mode = self::MODE_DROP;

        return $view;
    }

    /** Rename the view. */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** Emit `CREATE OR REPLACE VIEW`. Mutually exclusive with `IF NOT EXISTS`. */
    public function orReplace(bool $orReplace = true): static
    {
        $this->orReplace = $orReplace;

        return $this;
    }

    /** Emit `CREATE TEMPORARY VIEW`, which the MariaDB dialects refuse. */
    public function temporary(): static
    {
        $this->temporary = true;

        return $this;
    }

    /** Emit `CREATE VIEW IF NOT EXISTS`. Mutually exclusive with `OR REPLACE`. */
    public function ifNotExists(): static
    {
        $this->ifNotExists = true;

        return $this;
    }

    /** Declare an explicit column-name list for the view. */
    public function columns(string ...$columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /** Set the SELECT statement, or the set operation, that defines the view body. */
    public function query(Select|Set $query): static
    {
        $this->query = $query;

        return $this;
    }

    /**
     * Emit `WITH [CASCADED|LOCAL] CHECK OPTION`.
     *
     * Pass an explicit `CheckOption` to specialise; omit for the engine default.
     */
    public function withCheckOption(?CheckOption $option = null): static
    {
        $this->withCheckOption = true;
        $this->checkOption = $option;

        return $this;
    }

    /**
     * `IF EXISTS` guard for `DROP VIEW`.
     */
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

    /** Render this view with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderView($this);
    }

    /**
     * The statement that undoes this one, as a new view; this one is left as it was.
     *
     * CREATE VIEW reverses to DROP VIEW, with `IF EXISTS` where it had `IF NOT EXISTS`.
     *
     * @throws IrreversibleException for DROP VIEW, which holds no definition of the view, and for
     *                               `CREATE OR REPLACE VIEW`, which may replace a view it holds no
     *                               definition of
     */
    public function reverse(): static
    {
        return match (true) {
            $this->mode === self::MODE_DROP => throw new IrreversibleException("DROP VIEW holds no definition of {$this->name}, so it cannot be reversed."),
            $this->orReplace => throw new IrreversibleException("CREATE OR REPLACE VIEW may replace a view {$this->name} it holds no definition of, so it cannot be reversed."),
            default => static::drop($this->name)->ifExists($this->ifNotExists),
        };
    }

    /** Render this view statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderView($this);
    }
}
