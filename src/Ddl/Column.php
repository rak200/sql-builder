<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Column builder.
 *
 * Builds SQL column definitions with support for types, lengths, constraints,
 * and default values. Used in CREATE TABLE statements with a fluent interface.
 *
 * A column is written by the statements that insert and update its rows, or generated: it holds an
 * expression of the other columns of its row, which {@see generatedAs()} sets.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Column implements ExpressionInterface
{
    /**
     * Define a column with every attribute at once; {@see create()} is the fluent way in.
     *
     * @param string                   $name                     column name
     * @param DataType                 $type                     column data type
     * @param null|int                 $length                   length of the column, or its precision (if applicable)
     * @param bool                     $nullable                 whether the column allows NULL values
     * @param null|ExpressionInterface $default                  default value expression
     * @param bool                     $autoIncrement            whether the database generates the value
     * @param bool                     $primaryKey               whether the column is a primary key
     * @param null|int                 $scale                    digits after the decimal point, of a `Decimal` with a precision
     * @param null|ExpressionInterface $generatedAs              the expression a generated column holds, or null for a written column
     * @param bool                     $stored                   whether a generated column keeps its value rather than computing it when read
     * @param null|string              $comment                  the column's comment, or null for none
     * @param bool                     $unsigned                 whether a number takes no negative value
     * @param null|string              $charset                  the character set of a text, or null for the table's
     * @param null|string              $collation                the collation of a text, or null for the default
     * @param bool                     $onUpdateCurrentTimestamp whether an UPDATE that changes the row sets the column to the time it runs
     * @param list<string>             $values                   the values an `Enum` or a `Set` takes, in their order
     * @param null|string              $enumType                 the enumerated type an `Enum` is of, by its name, or null for none
     */
    public function __construct(
        /** The column name. */
        public private(set) string $name,
        /** The data type. */
        public private(set) DataType $type,
        /**
         * The length of a variable-width type, as in `VARCHAR(255)`, or the precision of a `Decimal` or
         * a time type, as in `DECIMAL(15,2)` and `TIMESTAMP(3)`; null for none.
         */
        public private(set) ?int $length = null,
        /** Whether the column accepts NULL; false renders `NOT NULL`, as a primary key does either way. */
        public private(set) bool $nullable = true,
        /** The default value, or null for none. */
        public private(set) ?ExpressionInterface $default = null,
        /**
         * Whether the database generates the value: `AUTO_INCREMENT`, an identity column on PostgreSQL,
         * and `AUTOINCREMENT` on SQLite.
         */
        public private(set) bool $autoIncrement = false,
        /** Whether the column is the inline `PRIMARY KEY`. */
        public private(set) bool $primaryKey = false,
        /** The digits a `Decimal` keeps after the decimal point, as the 2 of `DECIMAL(15,2)`, or null for none. */
        public private(set) ?int $scale = null,
        /** The expression a generated column holds, of the other columns of its row, or null for a column that is written. */
        public private(set) ?ExpressionInterface $generatedAs = null,
        /** Whether a generated column keeps its value, `STORED`, rather than computing it when read, `VIRTUAL`. */
        public private(set) bool $stored = false,
        /** The column's comment, or null for none. */
        public private(set) ?string $comment = null,
        /** Whether the column is `UNSIGNED`, a number that takes no negative value. */
        public private(set) bool $unsigned = false,
        /** The character set of a text column, or null for its table's. */
        public private(set) ?string $charset = null,
        /** The collation of a text column, or null for the one it has by default. */
        public private(set) ?string $collation = null,
        /** Whether an UPDATE that changes the row sets the column to the time it runs, `ON UPDATE CURRENT_TIMESTAMP`. */
        public private(set) bool $onUpdateCurrentTimestamp = false,
        /**
         * The values an `Enum` or a `Set` takes, in their order, or none for any other type.
         *
         * @var list<string>
         */
        public private(set) array $values = [],
        /** The enumerated type an `Enum` is of where the engine keeps one apart, by its name, or null for none. */
        public private(set) ?string $enumType = null
    ) {}

    /** Create a column definition with the given name and data type. */
    public static function create(string $name, DataType $type): static
    {
        return new static($name, $type);
    }

    /** Rename the column. */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** Change the column data type. */
    public function type(DataType $type): static
    {
        $this->type = $type;

        return $this;
    }

    /** Set the explicit length for variable-width types (e.g. `VARCHAR(255)`); the scale, if any, stays. */
    public function length(?int $length): static
    {
        $this->length = $length;

        return $this;
    }

    /**
     * Set the precision, and the scale of a `Decimal`: `precision(15, 2)` renders `DECIMAL(15,2)`, 15
     * digits with 2 after the point, and `precision(3)` on a `Timestamp` keeps milliseconds.
     *
     * The precision is the column's {@see $length}, the number a type takes first. A scale goes on a
     * `Decimal` alone, and null leaves none; what renders a column refuses one on another type.
     * MariaDB and PostgreSQL round a value to the scale, half away from zero, and reject one too large
     * for the precision, where SQLite stores what it is given.
     */
    public function precision(int $precision, ?int $scale = null): static
    {
        $this->length = $precision;
        $this->scale = $scale;

        return $this;
    }

    /**
     * Make a number `UNSIGNED`, which takes no negative value and, for an integer, one twice as large.
     *
     * MariaDB alone has it, on the integers, `Decimal`, `Float` and `Double`; what renders a column
     * refuses it on another type. PostgreSQL and SQLite have no unsigned number, and their dialects
     * refuse one.
     */
    public function unsigned(bool $unsigned = true): static
    {
        $this->unsigned = $unsigned;

        return $this;
    }

    /**
     * Set the character set a text column is kept in, such as `utf8mb4` or `ascii`. Null leaves it to
     * the collation, where the column names one, and to the table.
     *
     * MariaDB alone has one per column. PostgreSQL and SQLite have one for the whole database, and their
     * dialects refuse one here.
     */
    public function charset(?string $charset): static
    {
        $this->charset = $charset;

        return $this;
    }

    /**
     * Set the collation a text column compares and sorts by, or null for the one it has by default.
     *
     * Every engine has one per column, and each has names of its own: `ascii_bin` on MariaDB, `C` or
     * `en-x-icu` on PostgreSQL, and `NOCASE` on SQLite. The name is read as a table's is, a dot between
     * a schema and a name, as PostgreSQL keeps a collation in a schema: {@see Name::escape()} writes one
     * that holds a dot, such as `en_US.utf8`.
     */
    public function collation(?string $collation): static
    {
        $this->collation = $collation;

        return $this;
    }

    /**
     * Have an UPDATE that changes the row, and gives the column no value, set it to the time it runs:
     * `ON UPDATE CURRENT_TIMESTAMP`, with the column's precision.
     *
     * MariaDB alone has it, on a `DateTime`, a `Timestamp` and a `TimestampTz`; what renders a column
     * refuses it on another type and on a generated column. PostgreSQL and SQLite do this with a
     * trigger, and their dialects refuse it.
     */
    public function onUpdateCurrentTimestamp(bool $onUpdateCurrentTimestamp = true): static
    {
        $this->onUpdateCurrentTimestamp = $onUpdateCurrentTimestamp;

        return $this;
    }

    /**
     * Set the values an `Enum` or a `Set` takes, in the order the column sorts them by.
     *
     * Each of the two needs at least one, and none twice; what renders a column refuses values on
     * another type. A value of a `Set` holds no comma, which parts one from the next in what the column
     * holds. MariaDB drops the spaces a value ends with, so its dialect refuses such a value.
     *
     * @param list<string> $values
     */
    public function values(array $values): static
    {
        $this->values = $values;

        return $this;
    }

    /**
     * Name the enumerated type an `Enum` is of, which {@see EnumType} creates, or null for none.
     *
     * PostgreSQL keeps the values in the type, and its dialect writes the column by the type's name alone.
     * MariaDB keeps them in the column, and its dialect writes {@see values()} and leaves the name out. So
     * a column given both is one definition for the two. The name is read as a table's is, a dot between a
     * schema and a name.
     */
    public function enumType(?string $enumType): static
    {
        $this->enumType = $enumType;

        return $this;
    }

    /** Mark the column nullable (default true). Pass false to emit `NOT NULL`, which a primary key is either way. */
    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * Set the column DEFAULT value.
     *
     * Scalars are wrapped in {@see Expression::val()}; expressions (e.g.
     * `Expr::raw('NOW()')`, sequence references) pass through verbatim.
     */
    public function default(mixed $default): static
    {
        $this->default = $default instanceof ExpressionInterface
            ? $default
            : Expression::val($default);

        return $this;
    }

    /** Have the database generate the value: `AUTO_INCREMENT`, an identity column on PostgreSQL, `AUTOINCREMENT` on SQLite. */
    public function autoIncrement(bool $autoIncrement = true): static
    {
        $this->autoIncrement = $autoIncrement;

        return $this;
    }

    /**
     * Set a sequence as the value source for this column's DEFAULT.
     */
    public function sequence(Sequence $sequence): static
    {
        $this->default = $sequence->nextVal();

        return $this;
    }

    /** Mark the column as the inline `PRIMARY KEY`, which renders `NOT NULL` whatever the column declares. */
    public function primaryKey(bool $primaryKey = true): static
    {
        $this->primaryKey = $primaryKey;

        return $this;
    }

    /**
     * Generate the column from an expression of the other columns of its row, which the engine computes
     * and no statement writes: `GENERATED ALWAYS AS (expression) VIRTUAL`, or `STORED` with `stored:
     * true`. Null makes the column written again.
     *
     * A virtual column is computed when it is read, and a stored one when its row is written, and kept.
     * PostgreSQL indexes only a stored one; MariaDB and SQLite index both. The expression renders with
     * its values inline, as the rest of the definition does.
     *
     * A generated column takes no default and no auto-increment on any engine, and rendering it refuses
     * either. MariaDB takes no NOT NULL on one; neither MariaDB nor SQLite makes one a primary key, and
     * PostgreSQL makes a stored one alone a primary key.
     */
    public function generatedAs(?ExpressionInterface $expression, bool $stored = false): static
    {
        $this->generatedAs = $expression;
        $this->stored = $stored;

        return $this;
    }

    /**
     * Describe the column with a comment, which the engine keeps with its definition. Null gives it
     * none, and an empty comment, `''`, removes the one the column has when `Table::modifyColumn()`
     * redefines it.
     *
     * MariaDB takes it inside the definition, `COMMENT 'text'`, up to 1024 characters and none beyond
     * U+FFFF. PostgreSQL takes it in a `COMMENT ON COLUMN` of its own, which {@see Table::toStatements()}
     * gives it after the statement that defines the column. SQLite keeps no comment.
     */
    public function comment(?string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Render this column with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderColumn($this);
    }

    /** Render this column definition in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderColumn($this);
    }
}
