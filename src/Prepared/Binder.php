<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

/**
 * Parameter binder, the one every dialect here uses.
 *
 * Emits positional `?` placeholders without reuse — every occurrence is a
 * fresh `?` and a fresh entry in the values array, even when the caller
 * declares the same integer key twice.
 *
 * Named placeholders (`:name`) are reused: the binder caches the placeholder
 * per name and stores the value once. PDO binds a repeated name on
 * PostgreSQL and SQLite in either prepare mode, and on MariaDB only with
 * emulated prepares, which is `pdo_mysql`'s default.
 *
 * `?` and `:name` are the only shapes PDO binds, and it rewrites them into
 * each driver's own form — `$1`, `$2`, … on PostgreSQL. A placeholder
 * written in that form directly is passed through unbound, so a subclass
 * that changes the shape has to stay within these two.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Binder
{
    /** @var array<int|string, mixed> Bound values keyed by position (list) or name. */
    protected array $values = [];

    /** @var array<string, string> Cache of `name → ":name"` for reuse. */
    protected array $namedPlaceholders = [];

    /**
     * Bind a value with optional reuse key.
     *
     * - String key  → `:name`; reused across the SQL, single entry per name.
     * - Int key     → fresh `?` per occurrence, value appended at every call;
     *                 a positional placeholder is never reused.
     * - Null key    → anonymous (Bind Mode for `ValueExpression`); fresh
     *                 placeholder per occurrence.
     *
     * @param mixed           $value default value associated with the placeholder
     * @param null|int|string $key   reuse key; null = anonymous
     *
     * @return string placeholder to emit in the SQL
     */
    public function bind(mixed $value, int|string|null $key = null): string
    {
        if (is_string($key)) {
            if (!array_key_exists($key, $this->namedPlaceholders)) {
                $this->values[$key] = $value;
                $this->namedPlaceholders[$key] = ':' . $key;
            }

            return $this->namedPlaceholders[$key];
        }

        return $this->bindFresh($value);
    }

    /**
     * The accumulated parameter array, ready to hand to PDO.
     *
     * @return array<int|string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Append a fresh positional value and return its placeholder.
     *
     * @param mixed $value the value to append
     *
     * @return string the placeholder to emit
     */
    protected function bindFresh(mixed $value): string
    {
        $this->values[] = $value;

        return '?';
    }
}
