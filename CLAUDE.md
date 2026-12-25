# CLAUDE.md

Guidance for Claude Code when working in this repository.

@.rak200/CONVENTIONS.md
@vendor/rak200/coding-standard-php/CONVENTIONS.md

> If `.rak200/` is empty, the clone skipped its submodule:
> `git submodule update --init --recursive`. If the second import is missing, run
> `composer install` — PHP development needs it anyway.

## What this repository is

**rak200/sql-builder** is a PHP 8.4+ library that builds SQL strings through a fluent, typed API:
DML (SELECT, set operations, INSERT, UPDATE, DELETE, MERGE) and DDL (tables, views, sequences,
enumerated types, indexes, schemas, constraints). It produces SQL and executes nothing. A dialect
decides how each builder renders, so one builder targets MariaDB, PostgreSQL, SQLite or the permissive
default. Why it is shaped this way is [ARCHITECTURE.md](ARCHITECTURE.md); what each class does is
[docs/](docs/README.md).

## Architecture

```
src/
├── Common/            # Expr (the factory), ExpressionInterface, Statement, Join, Order, Window
│   ├── Expression/    # Binary, Unary, Column, Value, Raw, Func, CaseWhen, Exists, Subquery,
│   │                  # Param, UuidInput, UuidOutput, Window, Grouping
│   ├── Reference/     # Column, Table, Identifier
│   └── Enum/          # operators, sort, JoinType, ForeignKeyAction, CheckOption, GroupingMode
├── Dml/               # Select, Set, Insert, Update, Delete, Merge, MergeClause, Cte
├── Ddl/               # Table, Column, View, Sequence, EnumType, Index, Schema, and the constraints
├── Dialect/           # Dialect, DefaultDialect, the MariaDb, Postgres and Sqlite dialects, Dsn/
│   └── Renderer/      # one renderer per component: Common/, Dml/, Ddl/
└── Prepared/          # PreparedStatement, Binder
tests/
├── Unit/              # one class per unit, each naming what it covers
└── Integration/       # PdoSmokeTest on in-memory SQLite, EngineTest on MariaDB and PostgreSQL
docs/                  # one page per unit, indexed by docs/README.md
```

## Where the rules are

In the two imports above, and where each kind of decision is written: the library's design in
[ARCHITECTURE.md](ARCHITECTURE.md), a class's reasons in its docblock and beside the lines they
explain, a configured value's at the configuration, and what a consumer needs in `docs/`. This file
restates none of them.

The ones this repository is asked to break most often:

- **A builder writes no SQL**: its renderer, composed by the dialect, does —
  [ARCHITECTURE.md](ARCHITECTURE.md), *Builders hold state, dialects render*.
- **An engine's difference belongs to a dialect, never to a builder** —
  [ARCHITECTURE.md](ARCHITECTURE.md), *Three ways a dialect deviates*, and
  [docs/renderers.md](docs/renderers.md), *Writing a renderer*.
- **A renderer renders nested parts through `$this->dialect`** —
  [ARCHITECTURE.md](ARCHITECTURE.md), *One renderer per component, composed by the dialect*.
