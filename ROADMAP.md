# Roadmap

Pending work, ordered. Released history lives in [CHANGELOG.md](CHANGELOG.md); a delivered entry
is **removed** by the pull request that delivers it, not annotated as done.

## Planned

One stage remains, delivered top to bottom. Where an entry waits on another, it names the other's
issue. The pull request that delivers that issue removes the mention too, because the pruning check
fails on the number wherever it appears in this file, not only in the entry it delivers.

Every example in `README.md` and `docs/` runs in CI, so an entry ships its examples checked. One
that changes what the [PDO cookbook](docs/pdo-cookbook.md) or the [security page](docs/security.md)
describes updates them in the same pull request. One that a dialect refuses, or that a version of
an engine brings, adds its `Feature` and its row in the
[feature table](docs/dialects.md#vendor-specific-feature-gates), which the suite holds to the
dialects' answers.

### DDL

1. **Generated columns** (#90). MariaDB rejects an index on an expression, from 10.4 to 13.1, so
   its dialect refuses one, and an index on a generated column is how it gets one.
2. **Comments on tables and columns** (#91). PostgreSQL takes a comment as a statement of its own,
   which `Table::toStatements()` can emit.
3. **Reversible DDL** (#93). A migration written once, with its `down()` derived.
4. **Schema diff** (#94). Last, as the largest entry.
