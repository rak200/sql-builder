<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect;

/**
 * A capability that some dialect refuses to render, which {@see Dialect::supports()} answers for.
 *
 * Each case is a builder call that at least one dialect refuses, for every version of its engine or
 * until the version that brought it. What every dialect renders, as it is or translated, has no case.
 * A case that every dialect has come to render stays until a breaking release, deprecated, and
 * {@see Dialect::supports()} answers true for it everywhere, so that code which asks still runs.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Feature
{
    /** `ON DUPLICATE KEY UPDATE`, from `Insert::onDuplicateKeyUpdate()`. */
    case OnDuplicateKeyUpdate;

    /** A constraint as the conflict target, from `Insert::onConflictConstraint()`. */
    case OnConflictConstraint;

    /** A `WHERE` on the conflict target, from `Insert::onConflictWhere()`. */
    case OnConflictWhere;

    /** `DO UPDATE` after an `Insert::onConflict()` that names no column. */
    case OnConflictUpdateWithoutTarget;

    /**
     * `RETURNING` on an INSERT, from `Insert::returning()`.
     *
     * @deprecated every dialect renders it
     */
    case InsertReturning;

    /** `RETURNING` on an UPDATE, from `Update::returning()`. */
    case UpdateReturning;

    /**
     * `RETURNING` on a DELETE, from `Delete::returning()`.
     *
     * @deprecated every dialect renders it on a DELETE of one table; beside `using()`, a dialect
     *             refuses {@see self::DeleteUsingReturning}
     */
    case DeleteReturning;

    /**
     * An alias on the table a DELETE deletes from, the second argument of `Delete::from()`.
     *
     * @deprecated every dialect renders it
     */
    case DeleteAlias;

    /**
     * `UPDATE … FROM`, from `Update::from()`.
     *
     * @deprecated every dialect renders it, MariaDB's as a multi-table UPDATE; the clauses beside it
     *             that a dialect refuses are {@see self::UpdateFromOrderBy} and
     *             {@see self::UpdateFromReturning}
     */
    case UpdateFrom;

    /**
     * `DELETE … USING`, from `Delete::using()`.
     *
     * @deprecated every dialect renders it, MariaDB's as a multi-table DELETE and SQLite's as
     *             `WHERE EXISTS`; the clauses beside it that a dialect refuses are
     *             {@see self::DeleteUsingOrderByLimit} and {@see self::DeleteUsingReturning}
     */
    case DeleteUsing;

    /** `ORDER BY` and `LIMIT` on an UPDATE, from `Update::orderBy()` and `Update::limit()`. */
    case UpdateOrderByLimit;

    /** `ORDER BY` and `LIMIT` on a DELETE, from `Delete::orderBy()` and `Delete::limit()`. */
    case DeleteOrderByLimit;

    /** `ORDER BY` on an UPDATE that reads other tables, from `Update::orderBy()` beside `Update::from()`. */
    case UpdateFromOrderBy;

    /** `RETURNING` on an UPDATE that reads other tables, from `Update::returning()` beside `Update::from()`. */
    case UpdateFromReturning;

    /**
     * `ORDER BY` and `LIMIT` on a DELETE that reads other tables, from `Delete::orderBy()` and
     * `Delete::limit()` beside `Delete::using()`.
     */
    case DeleteUsingOrderByLimit;

    /** `RETURNING` on a DELETE that reads other tables, from `Delete::returning()` beside `Delete::using()`. */
    case DeleteUsingReturning;

    /** The `MERGE` statement, which `Merge` builds. */
    case Merge;

    /** `RETURNING` on a MERGE, from `Merge::returning()`. */
    case MergeReturning;

    /** A `LATERAL` join, from `Select::lateralJoin()` or `Join::lateral()`. */
    case LateralJoin;

    /** A `FULL` join, from `Select::fullJoin()`. */
    case FullJoin;

    /** `ROLLUP` in a GROUP BY, from `Expr::rollup()`. */
    case Rollup;

    /** `CUBE` in a GROUP BY, from `Expr::cube()`. */
    case Cube;

    /** `GROUPING SETS` in a GROUP BY, from `Expr::groupingSets()`. */
    case GroupingSets;

    /** A `GROUPS` frame in a window, from `Window::groups()`. */
    case GroupsFrame;

    /**
     * A lock on the rows a SELECT reads, from `Select::forUpdate()` or `Select::forShare()`, and
     * `NOWAIT` on it, which every engine with row locks has.
     */
    case RowLocking;

    /** `SKIP LOCKED` on a lock, from `Select::skipLocked()`. */
    case LockSkipLocked;

    /** A lock on the rows of the tables named, `OF`: `Select::forUpdate()` or `forShare()` given tables. */
    case LockOf;

    /** A lock on a SELECT with GROUP BY, HAVING or DISTINCT, whose rows are not rows of a table. */
    case LockWithGrouping;

    /** A locked SELECT as an operand of UNION, INTERSECT or EXCEPT. */
    case LockInSetOperation;

    /** `EXCEPT ALL`, from `Set::except()` with `$all`. */
    case ExceptAll;

    /** `INTERSECT ALL`, from `Set::intersect()` with `$all`. */
    case IntersectAll;

    /** `DISTINCT ON`, the first row of each group, from `Select::distinctOn()`. */
    case DistinctOn;

    /** A regular-expression match that ignores case, from `Expr::regexp()` with `caseInsensitive`. */
    case CaseInsensitiveRegexp;

    /** An index inside `CREATE TABLE` or `ALTER TABLE`, from `Table::index()`, or its drop inside `ALTER TABLE`, from `Table::dropIndex()`. */
    case IndexInTable;

    /** An expression as an index's key, from `Index::columns()`. */
    case IndexExpression;

    /**
     * A descending index key, an `Order` with `Direction::DESC` in `Index::columns()`.
     *
     * @deprecated every dialect renders it
     */
    case DescendingIndex;

    /** `NULLS FIRST` or `NULLS LAST` on an index key, an `Order` that places them in `Index::columns()`. */
    case IndexNullsPlacement;

    /** A partial index, which indexes the rows that match its `WHERE`, from `Index::where()`. */
    case PartialIndex;

    /** Columns an index stores beside its keys without sorting on them, `INCLUDE`, from `Index::include()`. */
    case IndexInclude;

    /** An index built as a structure other than a B-tree, from `Index::using()`. */
    case NonBTreeIndex;

    /** An index built or dropped while the table takes writes, from `Index::concurrently()`. */
    case ConcurrentIndex;

    /** A column's definition changed in place, from `Table::modifyColumn()`. */
    case ModifyColumn;

    /**
     * A generated column computed when it is read, from `Column::generatedAs()` without `stored`.
     *
     * @deprecated every dialect renders it
     */
    case VirtualGeneratedColumn;

    /** A generated column's expression changed in place, from `Table::modifyColumn()`. */
    case ModifyGeneratedColumn;

    /**
     * A column renamed, from `Table::renameColumn()`, or in a `Schema::diff()` given `$renamedColumns`.
     *
     * @deprecated every dialect renders it; beside another operation, a dialect refuses
     *             {@see self::RenameWithOtherChanges}
     */
    case RenameColumn;

    /** A rename beside another operation of the same `Table::alter()`. */
    case RenameWithOtherChanges;

    /** A foreign key given to `dropConstraint()` and added again by its name in the same `Table::alter()`, as `Schema::diff()` changes one. */
    case RedefineForeignKey;

    /**
     * A constraint added without checking the rows the table holds, from `ForeignKey::notValid()` or
     * `Check::notValid()`, and checked later, from `Table::validateConstraint()`.
     */
    case NotValidConstraint;

    /**
     * How much an `ALTER TABLE` may lock its table, and how the engine makes its changes, from
     * `Table::lock()` and `Table::algorithm()`.
     */
    case AlterLockAlgorithm;

    /** A column of the type `DataType::Enum` or `DataType::Set`, whose values `Column::values()` gives. */
    case EnumColumn;

    /** A number that takes no negative value, from `Column::unsigned()`. */
    case UnsignedColumn;

    /** A character set of a column's own, from `Column::charset()`. */
    case ColumnCharset;

    /** A character set and a collation that a table's columns take where they name none, from `Table::charset()`. */
    case TableCharset;

    /** `ON UPDATE CURRENT_TIMESTAMP` on a column, from `Column::onUpdateCurrentTimestamp()`. */
    case OnUpdateCurrentTimestamp;

    /** A comment on a table or a column, from `Table::comment()` or `Column::comment()`. */
    case Comments;

    /** A comment inside `CREATE TABLE`, `ALTER TABLE` or a column's definition, rather than a statement of its own. */
    case CommentInTable;

    /** `SET DEFAULT` as a foreign key's action, from `ForeignKey::onDelete()` or `onUpdate()`. */
    case ForeignKeySetDefault;

    /** `NULLS [NOT] DISTINCT` on a UNIQUE constraint, from `UniqueKey::nullsDistinct()` or `nullsNotDistinct()`. */
    case NullsDistinct;

    /** `CREATE VIEW IF NOT EXISTS`, from `View::ifNotExists()`. */
    case ViewIfNotExists;

    /** `CREATE TEMPORARY VIEW`, from `View::temporary()`. */
    case TemporaryView;

    /** `CREATE`, `ALTER` and `DROP SCHEMA`, which `Schema` builds. */
    case Schemas;

    /** Sequences, which `Sequence` builds and `Sequence::nextVal()` reads. */
    case Sequences;

    /** `CASCADE` or `RESTRICT` on `DROP SEQUENCE`, from `Sequence::cascade()` or `restrict()`. */
    case DropSequenceCascade;

    /** `CREATE`, `ALTER` and `DROP TYPE` of an enumerated type, which `EnumType` builds. */
    case EnumTypes;

    /** `GRANT` and `REVOKE`, which `Grant` and `Revoke` build. */
    case Privileges;

    /** Privileges on every table of a schema, from `onAllTables()` on a `Grant` or a `Revoke`. */
    case AllTablesPrivileges;

    /** Privileges on the tables a schema comes to have, from `onFutureTables()` on a `Grant` or a `Revoke`. */
    case FutureTablesPrivileges;

    /** Privileges on a schema itself, from `onSchema()` on a `Grant` or a `Revoke`. */
    case SchemaPrivileges;

    /** Privileges on sequences, from `onSequence()`, `onAllSequences()` and `onFutureSequences()` on a `Grant` or a `Revoke`. */
    case SequencePrivileges;

    /** The privilege to empty a table, `Privilege::Truncate`. */
    case TruncatePrivilege;

    /** The privileges to define a table, `Privilege::Create` on one, `Alter`, `Drop`, `Index`, `CreateView` and `ShowView`. */
    case DefinitionPrivileges;

    /** `Privilege::All` on some of a table's columns, from `columns()` on a `Grant` or a `Revoke`. */
    case AllPrivilegesOnColumns;

    /** The grant option of some privileges and not of the others, from `Revoke::grantOptionOnly()` on any but `Privilege::All`. */
    case GrantOptionPerPrivilege;

    /** Every privilege and the grant option taken back in one statement, from `Revoke::withGrantOption()` on `Privilege::All`. */
    case RevokeAllWithGrantOption;

    /** `CASCADE` on a REVOKE, from `Revoke::cascade()`. */
    case RevokeCascade;

    /** The host a user connects from, the second argument of `Grant::to()` and `Revoke::from()`. */
    case UserHost;
}
