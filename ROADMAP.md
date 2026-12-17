# Roadmap

Pending work, ordered. Released history lives in [CHANGELOG.md](CHANGELOG.md); a delivered entry
is **removed** by the pull request that delivers it, not annotated as done.

## Planned

Five stages, delivered top to bottom. Where an entry waits on another, it names the other's issue.
The pull request that delivers that issue removes the mention too, because the pruning check fails
on the number wherever it appears in this file, not only in the entry it delivers.

### Checked examples, then what fails today

1. **Run the docs' examples in CI** (#92). First, because every entry below adds examples, and
   nothing runs the ones in `README.md` and `docs/` today: one review found six documentation bugs.
   The cookbook it adds describes the API as it stands; the entries that change that API update
   the cookbook with it.
2. **Typed binding** (#75). `execute($prepared->parameters)` sends `false` as `''`, which
   PostgreSQL 17 rejects for a `BOOLEAN`, and MariaDB 11.8 and 13.1 for an `INT` in their default
   strict mode, under emulated and native prepares alike.
3. **Portable upsert** (#70). `doNothing()` throws on MariaDB, and no expression names the
   incoming row on every dialect, so one upsert cannot be written for all three.
4. **Version-aware dialects and a feature-support API** (#73). `MariaDb105Dialect` renders a
   DELETE alias that MariaDB 10.5 rejects, `Postgres15Dialect` a `MERGE … RETURNING` that
   PostgreSQL 15 and 16 reject, and every MariaDB dialect refuses an `UPDATE … RETURNING` that
   13.1 runs. Ahead of the engine-specific entries, so that each declares what it supports as it
   lands instead of being swept into the table afterwards.

### Safe by default

1. **Safe LIKE search** (#78). A `%` or `_` in the input becomes a wildcard today, silently.
2. **`whereEquals()`** (#83). A criteria map from a request whose values always bind, where a
   plain string operand is a column reference.
3. **`Expr::sql()`** (#76). A raw fragment that takes values, so that a function the factories
   lack does not force interpolation.
4. **Static-analysis guard rails** (#85). After #76, so that its template is marked
   `literal-string` along with every other raw-SQL input.

### Composing queries

1. **Conditional building** (#74). `when()`, `unless()`, `reset*()`, `orHaving()`, and an empty
   `Expr::and()` that does not throw.
2. **A set operation wherever a SELECT is accepted** (#87). A `Set` passed to `from()` is a
   `TypeError` today.
3. **Pagination helpers** (#71). After #74, whose `reset*()` drops the ORDER BY and LIMIT that a
   count must not carry, and #87, so that a count can wrap a set operation.
4. **Rows from associative arrays** (#82). Columns taken from the keys, where positional
   `values()` depends on their order.
5. **Debug rendering for logs** (#84). After #75, so that it shows each value as it is bound. The
   binder records where each value sits in the parameter list but not where its placeholder sits in
   the SQL, which this needs.

### Engine coverage

1. **Row locking** (#69). After #73: `SKIP LOCKED` needs MariaDB 10.6, and 10.5 rejects it.
2. **EXCEPT ALL and INTERSECT ALL** (#88). MariaDB 10.5 runs both, so no version gate is needed;
   SQLite rejects both, and its dialect refuses them.
3. **DISTINCT ON** (#89). The first row per group on PostgreSQL; the other dialects refuse it.
4. **Portable functions** (#79). Each of them needs a per-engine `Expr::raw()` today.
5. **Multi-table UPDATE and DELETE on MariaDB** (#80). The MariaDB dialects refuse `from()` and
   `using()`, and point at a JOIN form that no builder can express.
6. **JSON access** (#81). Last of the stage, as its largest.

### DDL

1. **Portable DDL** (#77). First of the stage: it brings `ifNotExists()` to `Index` and
   `Table::toStatements()`, which the entries below build on.
2. **Index definitions** (#86). After #77, which already adds `ifNotExists()` to `Index`.
3. **Generated columns** (#90). MariaDB rejects an index on an expression, from 10.5 to 13.1, and
   an index on a generated column is how it gets one.
4. **Comments on tables and columns** (#91). After #77: PostgreSQL takes a comment as a statement
   of its own, which `toStatements()` emits.
5. **Reversible DDL** (#93). A migration written once, with its `down()` derived.
6. **Schema diff** (#94). Last, as the largest entry.
