<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Operator;

/**
 * SQL prefix unary operators for use in query expressions.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Unary: string
{
    // --- Logical ---
    /** Logical negation: `NOT`. */
    case Not = 'NOT';

    /** True when the subquery returns a row: `EXISTS`. */
    case Exists = 'EXISTS';

    /** Compare against every row of a subquery: `ALL`. */
    case All = 'ALL';

    /** Compare against at least one row of a subquery: `ANY`. */
    case Any = 'ANY';

    /** The standard synonym of `ANY`: `SOME`. */
    case Some = 'SOME';

    // --- Arithmetic ---
    /** Arithmetic negation: `-`. */
    case Minus = '-';

    /** Unary plus: `+`. */
    case Plus = '+';

    // --- Bitwise ---
    /** Bitwise complement: `~`. */
    case BitwiseNot = '~';

    // --- Modifier ---
    /** Duplicate elimination inside an aggregate: `DISTINCT`. */
    case Distinct = 'DISTINCT';
}
