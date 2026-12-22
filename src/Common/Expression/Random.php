<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * A random floating-point number from 0, inclusive, to 1, exclusive, a new one for each row.
 *
 * The default dialect and PostgreSQL write `RANDOM()`, and MariaDB `RAND()`. SQLite's `RANDOM()`
 * gives a 64-bit integer, which its dialect scales into the same range.
 *
 * Use {@see Expr::random()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Random extends Expr {}
