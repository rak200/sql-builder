<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Operator;

/**
 * SQL binary operators used in query expressions.
 *
 * Comparison cases use the compact two-letter mnemonics (Eq/Ne/Gt/Lt/Ge/Le)
 * to keep call sites short. Null-safe comparisons (`NullSafeEq` /
 * `NullSafeNe`) default to the SQL standard `IS [NOT] DISTINCT FROM` form
 * (PostgreSQL); the MariaDB dialect rewrites them to `<=>` / `NOT (<=>)`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Binary: string
{
    // --- Comparison ---
    /** Equal: `=`. */
    case Eq = '=';

    /** Not equal: `<>`. */
    case Ne = '<>';

    /** Greater than: `>`. */
    case Gt = '>';

    /** Less than: `<`. */
    case Lt = '<';

    /** Greater than or equal: `>=`. */
    case Ge = '>=';

    /** Less than or equal: `<=`. */
    case Le = '<=';

    // --- Null-safe comparison ---
    /** Equal, with two NULLs comparing equal: `IS NOT DISTINCT FROM`. */
    case NullSafeEq = 'IS NOT DISTINCT FROM';

    /** Not equal, with two NULLs comparing equal: `IS DISTINCT FROM`. */
    case NullSafeNe = 'IS DISTINCT FROM';

    // --- Pattern matching ---
    /** Pattern match: `LIKE`. */
    case Like = 'LIKE';

    /** Negated pattern match: `NOT LIKE`. */
    case NotLike = 'NOT LIKE';

    /** Regular-expression match: `REGEXP`. */
    case Regexp = 'REGEXP';

    // --- Null checks ---
    /** Test against NULL, TRUE or FALSE: `IS`. */
    case Is = 'IS';

    /** Negated test against NULL, TRUE or FALSE: `IS NOT`. */
    case IsNot = 'IS NOT';

    // --- Membership ---
    /** Membership in a list or a subquery: `IN`. */
    case In = 'IN';

    /** Negated membership: `NOT IN`. */
    case NotIn = 'NOT IN';

    // --- Range ---
    /** Inclusive range: `BETWEEN`. */
    case Between = 'BETWEEN';

    /** Negated inclusive range: `NOT BETWEEN`. */
    case NotBetween = 'NOT BETWEEN';

    // --- Logical ---
    /** Logical conjunction: `AND`. */
    case And = 'AND';

    /** Logical disjunction: `OR`. */
    case Or = 'OR';
}
