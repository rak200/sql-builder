# Roadmap

Pending work, ordered. Released history lives in [CHANGELOG.md](CHANGELOG.md); a delivered entry
is **removed** by the pull request that delivers it, not annotated as done.

## Planned

Two stages, delivered top to bottom. Where an entry waits on another, it names the other's issue.
The pull request that delivers that issue removes the mention too, because the pruning check fails
on the number wherever it appears in this file, not only in the entry it delivers.

Every example in `README.md` and `docs/` runs in CI, so an entry ships its examples checked. One
that changes what the [PDO cookbook](docs/pdo-cookbook.md) or the [security page](docs/security.md)
describes updates them in the same pull request. One that a dialect refuses, or that a version of
an engine brings, adds its `Feature` and its row in the
[feature table](docs/dialects.md#vendor-specific-feature-gates), which the suite holds to the
dialects' answers.

### Engine coverage

1. **EXCEPT ALL and INTERSECT ALL** (#88). MariaDB 10.5 runs both, so no version gate is needed;
   SQLite rejects both, and its dialect refuses them.
2. **DISTINCT ON** (#89). The first row per group on PostgreSQL; the other dialects refuse it.
   PostgreSQL rejects a lock beside it, as beside DISTINCT, so its dialect refuses the pair too.
3. **Portable functions** (#79). Each of them needs a per-engine `Expr::raw()` today.
4. **Multi-table UPDATE and DELETE on MariaDB** (#80). The MariaDB dialects refuse `from()` and
   `using()`, and point at a JOIN form that no builder can express.
5. **JSON access** (#81). Last of the stage, as its largest.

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
