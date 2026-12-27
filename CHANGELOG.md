# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.21.0](https://github.com/rak200/sql-builder/compare/0.20.0...0.21.0) (2026-12-26)


### ⚠ BREAKING CHANGES

* on MariaDB, `Expr::uuid()` throws for a value that is not a whole UUID, in a search too, where one by such an id found nothing; check an id that comes from a request first

### Features

* keep a MariaDB database's UUIDs in MariaDB's own UUID type with UuidStorage::Native ([#219](https://github.com/rak200/sql-builder/issues/219)) ([413c565](https://github.com/rak200/sql-builder/commit/413c5652fc002a2654c44d88e2570baf32bfeb55))


### Bug Fixes

* refuse a text that is not a UUID on MariaDB, which stored it as NULL or as another UUID ([#217](https://github.com/rak200/sql-builder/issues/217)) ([767df1a](https://github.com/rak200/sql-builder/commit/767df1a733f839f392f7af73ca23b73162906d27))

## [0.20.0](https://github.com/rak200/sql-builder/compare/0.19.1...0.20.0) (2026-12-26)


### ⚠ BREAKING CHANGES

* require MariaDB 12.3 and PostgreSQL 18 ([#202](https://github.com/rak200/sql-builder/issues/202))

### Features

* build PostgreSQL's enumerated types with EnumType, and name one in a column ([#214](https://github.com/rak200/sql-builder/issues/214)) ([4cb73a3](https://github.com/rak200/sql-builder/commit/4cb73a392c65ba279a7e06a4664e007f7a2a1d34))
* require MariaDB 12.3 and PostgreSQL 18 ([#202](https://github.com/rak200/sql-builder/issues/202)) ([d7d82ed](https://github.com/rak200/sql-builder/commit/d7d82edbd79b7615751a6a72ffd3320b820319b9))

## [0.19.1](https://github.com/rak200/sql-builder/compare/0.19.0...0.19.1) (2026-12-26)


### Features

* add ENUM and SET columns, with the values each takes ([#195](https://github.com/rak200/sql-builder/issues/195)) ([7bdc867](https://github.com/rak200/sql-builder/commit/7bdc867e93908dd4aeb556683f2169bfb0f6dca0))
* add the grant option and privileges on sequences to Grant and Revoke ([#200](https://github.com/rak200/sql-builder/issues/200)) ([a8d45a2](https://github.com/rak200/sql-builder/commit/a8d45a270ee303463d70c178467931bb22fe7e9a))
* give a table its character set and collation, with charset() ([#199](https://github.com/rak200/sql-builder/issues/199)) ([6fdeb27](https://github.com/rak200/sql-builder/commit/6fdeb27f5144a4c9758f7871d7f1682c540be944))
* state a column's UNSIGNED, character set, collation and ON UPDATE ([#192](https://github.com/rak200/sql-builder/issues/192)) ([73a2c56](https://github.com/rak200/sql-builder/commit/73a2c5692b4031a57301c6cf4e304a152b4a11e6))


### Bug Fixes

* add a CHECK by a dropped foreign key's name in an ALTER TABLE of its own ([#209](https://github.com/rak200/sql-builder/issues/209)) ([f4e6a5d](https://github.com/rak200/sql-builder/commit/f4e6a5d6b09444fae4d3b9ad03225c489cf45d6d))
* bind a float with every digit, as it is written inline ([#212](https://github.com/rak200/sql-builder/issues/212)) ([070b911](https://github.com/rak200/sql-builder/commit/070b911a7ef00da19c4bc51069ba4a5293a2e95d))
* count the numbers a version leaves out as zero, so 13 is 13.0 ([#208](https://github.com/rak200/sql-builder/issues/208)) ([4fce997](https://github.com/rak200/sql-builder/commit/4fce997df27448ecba97dce913d635b4c5db4cf7))
* refuse a GROUPS window frame on MariaDB, which has no such frame ([#210](https://github.com/rak200/sql-builder/issues/210)) ([88fa013](https://github.com/rak200/sql-builder/commit/88fa0137c90f105d5c8710a27b739f59e95f2c7b))

## [0.19.0](https://github.com/rak200/sql-builder/compare/0.18.0...0.19.0) (2026-12-25)


### ⚠ BREAKING CHANGES

* on MariaDB, `renameColumn()` needs a dialect with the version of the server, which `Dialect::fromPdo()` reads and `new MariaDbDialect()` takes
* a class of your own that implements `Ddl\Reversible` needs `toStatements()`, which `use SingleStatement;` gives it
* on MariaDB, keep a table renamed without a schema in its own, under its prefix ([#167](https://github.com/rak200/sql-builder/issues/167))
* remove Ddl\Migration, as what a migration is belongs to what runs it ([#168](https://github.com/rak200/sql-builder/issues/168))
* on MariaDB, rename a table last, in an ALTER TABLE of its own, so it keeps its foreign keys ([#165](https://github.com/rak200/sql-builder/issues/165))

### Features

* add a constraint without checking the rows a table holds, and validate it later ([#181](https://github.com/rak200/sql-builder/issues/181)) ([707668c](https://github.com/rak200/sql-builder/commit/707668cdbe58f65e07e59a08625cf7f154ff98c3))
* add Grant and Revoke, with the privileges on a schema and on the tables it comes to have ([#190](https://github.com/rak200/sql-builder/issues/190)) ([ed74b04](https://github.com/rak200/sql-builder/commit/ed74b04ce1cdd15681b4d4192c939accbba826ba))
* add Statement and PreparableStatement, the types of a builder of a whole statement ([#180](https://github.com/rak200/sql-builder/issues/180)) ([232a576](https://github.com/rak200/sql-builder/commit/232a576d64ca838928fe12150d4c59804164bcd5))
* name the lock and the algorithm of an ALTER TABLE, so MariaDB refuses one that blocks writes ([#183](https://github.com/rak200/sql-builder/issues/183)) ([655177b](https://github.com/rak200/sql-builder/commit/655177b3664b448b0b510f98386ffde66b690d6b))
* remove Ddl\Migration, as what a migration is belongs to what runs it ([#168](https://github.com/rak200/sql-builder/issues/168)) ([d67412f](https://github.com/rak200/sql-builder/commit/d67412f6d8fafdc77cd7d5ea64813ba1d32714a6))
* take an escaped dot as part of a name, and escape a name with Name::escape() ([#177](https://github.com/rak200/sql-builder/issues/177)) ([9169088](https://github.com/rak200/sql-builder/commit/9169088585a65b156a52c5791f0cdf6f20df2f34))
* write a schema as a database on MariaDB, with SchemaNames::Database ([#179](https://github.com/rak200/sql-builder/issues/179)) ([4f695af](https://github.com/rak200/sql-builder/commit/4f695af9d7db1a89c8a64ad42f38ce1f7d5d2766))


### Bug Fixes

* change types ahead of generated expressions on PostgreSQL, which can fail to do both at once ([#188](https://github.com/rak200/sql-builder/issues/188)) ([9fca68d](https://github.com/rak200/sql-builder/commit/9fca68d222f5bc1b299472feeecfede3604af47e))
* leave an unchanged type out of modifyColumn() on PostgreSQL, which refuses it under a view ([#184](https://github.com/rak200/sql-builder/issues/184)) ([82a60f4](https://github.com/rak200/sql-builder/commit/82a60f48fa6a820c5771dc4633037f0b34f23d81))
* on MariaDB, keep a table renamed without a schema in its own, under its prefix ([#167](https://github.com/rak200/sql-builder/issues/167)) ([c4b9464](https://github.com/rak200/sql-builder/commit/c4b94640d7e1f65fb56719d88516c4cc766ca8bb))
* on MariaDB, rename a table last, in an ALTER TABLE of its own, so it keeps its foreign keys ([#165](https://github.com/rak200/sql-builder/issues/165)) ([0ee4a67](https://github.com/rak200/sql-builder/commit/0ee4a67820a4d986c19aa513a836a4ce95578a78))
* quote an index's name whole in ALTER TABLE ... DROP INDEX, as one identifier ([#175](https://github.com/rak200/sql-builder/issues/175)) ([5d32ba3](https://github.com/rak200/sql-builder/commit/5d32ba3f3f287b59ef48cfa106036f27a89636e4))
* refuse a column changed between virtual and stored on PostgreSQL, which leaves it as it was ([#187](https://github.com/rak200/sql-builder/issues/187)) ([eec53cb](https://github.com/rak200/sql-builder/commit/eec53cb050450126731afe273b85fed1c125df79))
* refuse a schema in a table's new name on PostgreSQL, which renames a table inside its own ([#170](https://github.com/rak200/sql-builder/issues/170)) ([6cd4e0c](https://github.com/rak200/sql-builder/commit/6cd4e0cce874ae1bfa2874eaf820a00038ff3afe))
* refuse renameColumn() on MariaDB before 10.5, which has no RENAME COLUMN ([#189](https://github.com/rak200/sql-builder/issues/189)) ([8074da2](https://github.com/rak200/sql-builder/commit/8074da2b0c9c3ae22ee341f41303006bbde1622a))
* render a primary key as NOT NULL on every dialect, as PostgreSQL 18 requires ([#169](https://github.com/rak200/sql-builder/issues/169)) ([c5a8487](https://github.com/rak200/sql-builder/commit/c5a84875f82a853a9621b58b60f6ac0ebccfeb2f))

## [0.18.0](https://github.com/rak200/sql-builder/compare/0.17.0...0.18.0) (2026-12-23)


### ⚠ BREAKING CHANGES

* render each dialect for a version of its engine, read from the server by Dialect::fromPdo() ([#136](https://github.com/rak200/sql-builder/issues/136))
* an index name is one identifier, dots included, and its schema comes from its table ([#129](https://github.com/rak200/sql-builder/issues/129))

### Features

* accept a Set wherever a Select is accepted ([#142](https://github.com/rak200/sql-builder/issues/142)) ([a703e18](https://github.com/rak200/sql-builder/commit/a703e182d87e4833dbe2e1104763a46e50a8ff95))
* add EXCEPT ALL and INTERSECT ALL, as all: true on Set::except() and Set::intersect() ([#149](https://github.com/rak200/sql-builder/issues/149)) ([a262616](https://github.com/rak200/sql-builder/commit/a262616bb576b780c835f5befbf8eae93d215783))
* add Expr::concat(), cast(), random(), extract(), dateAdd(), stringAgg() and aggregate filter() ([#151](https://github.com/rak200/sql-builder/issues/151)) ([79952ec](https://github.com/rak200/sql-builder/commit/79952ec012c10194a10b77393e2ffcc74e91cb43))
* add Expr::sql(), raw SQL whose ? and {name} placeholders take values, read as PDO reads them ([#139](https://github.com/rak200/sql-builder/issues/139)) ([c367294](https://github.com/rak200/sql-builder/commit/c367294199f6c10633151d4a36631a9823ffe32f))
* add Insert::rows() from keyed records, Insert::chunk() and Update::setAll() ([#146](https://github.com/rak200/sql-builder/issues/146)) ([eb190a8](https://github.com/rak200/sql-builder/commit/eb190a888d0176e6b721eb163b94ced8d19e47e1))
* add page(), toCount(), toExists(), keyset seekAfter() and Expr::row() ([#143](https://github.com/rak200/sql-builder/issues/143)) ([bce6854](https://github.com/rak200/sql-builder/commit/bce6854c3cd7cc9059f579a415ca5ed48f7c2069))
* add PreparedStatement::toDebugSql() and a JSON form for logs ([#147](https://github.com/rak200/sql-builder/issues/147)) ([18cae25](https://github.com/rak200/sql-builder/commit/18cae259c3fc848179b1bd4efd8c4d421d64bea5))
* add row locks to Select: forUpdate(), forShare(), noWait() and skipLocked() ([#148](https://github.com/rak200/sql-builder/issues/148)) ([452d0cc](https://github.com/rak200/sql-builder/commit/452d0cc8adf1bd5880dec4e99775d7914b46d176))
* add Schema::diff(), the ALTER TABLE between two definitions of a table ([#160](https://github.com/rak200/sql-builder/issues/160)) ([06e51fc](https://github.com/rak200/sql-builder/commit/06e51fcd964d816e5a5d2ba17b88774aff587d05))
* add Select::distinctOn(), the first row of each group on PostgreSQL ([#150](https://github.com/rak200/sql-builder/issues/150)) ([8e9e5df](https://github.com/rak200/sql-builder/commit/8e9e5df1572b06fd8a0e0ccd2003daba44827972))
* bind each prepared value with its PDO type, and take backed enums and dates as values ([#134](https://github.com/rak200/sql-builder/issues/134)) ([670349e](https://github.com/rak200/sql-builder/commit/670349eb58e3df8ca122a4d0227d268795f49257))
* generated columns, stored or virtual, from Column::generatedAs() ([#157](https://github.com/rak200/sql-builder/issues/157)) ([625158c](https://github.com/rak200/sql-builder/commit/625158ce4df801aa670ac504c58902bc20088a66))
* make the upsert portable, with Expr::excluded(), DO NOTHING on MariaDB and defaultValues() ([#135](https://github.com/rak200/sql-builder/issues/135)) ([e2e0e9d](https://github.com/rak200/sql-builder/commit/e2e0e9d2fd0acb9251cb1ca1e3836f5613ad0053))
* match text as typed with contains(), startsWith() and endsWith(), plus ilike() and regexp() ([#137](https://github.com/rak200/sql-builder/issues/137)) ([746fdbf](https://github.com/rak200/sql-builder/commit/746fdbf3cae19e87a7c4cf11c15b5d36e09f6b10))
* portable DDL with precision(), ifNotExists(), Jsonb, TimestampTz and Table::toStatements() ([#154](https://github.com/rak200/sql-builder/issues/154)) ([171328f](https://github.com/rak200/sql-builder/commit/171328f2db04d9719115c27ffd74bdf6d7ed2826))
* read JSON documents with Expr::json(), Expr::jsonContains() and Expr::jsonLength() ([#153](https://github.com/rak200/sql-builder/issues/153)) ([782b02c](https://github.com/rak200/sql-builder/commit/782b02ced4b68fc1a2f590a19664d9a3ba923582))
* render each dialect for a version of its engine, read from the server by Dialect::fromPdo() ([#136](https://github.com/rak200/sql-builder/issues/136)) ([40c5254](https://github.com/rak200/sql-builder/commit/40c5254839349da0be01dea69e32dbf816aa1c72))
* render Update::from() and Delete::using() on MariaDB, and Delete::using() on SQLite ([#152](https://github.com/rak200/sql-builder/issues/152)) ([ba4584b](https://github.com/rak200/sql-builder/commit/ba4584bf8174ed907d01c20208cbb70a3658c4e5))
* reversible DDL, with reverse() on every builder and a Migration that derives down() ([#159](https://github.com/rak200/sql-builder/issues/159)) ([3a7c79e](https://github.com/rak200/sql-builder/commit/3a7c79e1068ec870896474762ee5b73708b05ded))
* type raw SQL inputs literal-string, report request data in Expr::binary(), add Expr::pick() ([#140](https://github.com/rak200/sql-builder/issues/140)) ([ab62e33](https://github.com/rak200/sql-builder/commit/ab62e330e87314bf807b33abbb71dd7236bbca74))


### Bug Fixes

* an index name is one identifier, dots included, and its schema comes from its table ([#129](https://github.com/rak200/sql-builder/issues/129)) ([05b9cd0](https://github.com/rak200/sql-builder/commit/05b9cd0628e6f5893c2f21a939ae4af788b7ce5d))
* on MariaDB, a set operand with a WITH of its own is read from a derived table ([#131](https://github.com/rak200/sql-builder/issues/131)) ([29b11ce](https://github.com/rak200/sql-builder/commit/29b11ceaae6b31b62bca6f36191fb6ff4aaaf1a6))

## [0.17.0](https://github.com/rak200/sql-builder/compare/0.16.1...0.17.0) (2026-12-16)


### ⚠ BREAKING CHANGES

* a SQLite dialect, which Dialect::fromDsn('sqlite:…') returns ([#119](https://github.com/rak200/sql-builder/issues/119))
* Sequence::nextVal() returns a NextValue each dialect spells, never NEXTVAL with backticks ([#105](https://github.com/rak200/sql-builder/issues/105))

### Features

* a SQLite dialect, which Dialect::fromDsn('sqlite:…') returns ([#119](https://github.com/rak200/sql-builder/issues/119)) ([e9d6bab](https://github.com/rak200/sql-builder/commit/e9d6babc1a41f60009ee55e8f3bbbc02d631cb00))
* value predicates that always take a value, and IS, IN and BETWEEN that work under prepare() ([#97](https://github.com/rak200/sql-builder/issues/97)) ([ecbcf7f](https://github.com/rak200/sql-builder/commit/ecbcf7fd970be11bdeb8cf25512aa6ee41339089))


### Bug Fixes

* a chain of set operations runs left to right on PostgreSQL and MariaDB ([#126](https://github.com/rak200/sql-builder/issues/126)) ([c7b6a44](https://github.com/rak200/sql-builder/commit/c7b6a44ca46ffa72f28a037374c02b38f6cb3d84))
* a cloned builder no longer shares its lists, and values() refuses named arguments ([#106](https://github.com/rak200/sql-builder/issues/106)) ([15e3759](https://github.com/rak200/sql-builder/commit/15e37591f804b40014536ddad3c98c4c8be40bc3))
* an index named with its table's schema keeps it on SQLite ([#123](https://github.com/rak200/sql-builder/issues/123)) ([4d65d81](https://github.com/rak200/sql-builder/commit/4d65d8187c2d4fb527a22c40099ba62bd5face02))
* an inlined float keeps its fraction and every digit it needs to read back as itself ([#124](https://github.com/rak200/sql-builder/issues/124)) ([349519b](https://github.com/rak200/sql-builder/commit/349519bcfb2b709589e2e926784becf9eb9b9470))
* an OFFSET alone, EXISTS and Binary::Regexp render what each engine accepts ([#104](https://github.com/rak200/sql-builder/issues/104)) ([2f14c5d](https://github.com/rak200/sql-builder/commit/2f14c5d1f41fd4e794a8e50823963e22cfe3b95a))
* on PostgreSQL, an index takes its table's schema on CREATE and on DROP ([#125](https://github.com/rak200/sql-builder/issues/125)) ([b61c875](https://github.com/rak200/sql-builder/commit/b61c875e585557f6ba4e3e6c8d3c8de356766cb0))
* Sequence::nextVal() returns a NextValue each dialect spells, never NEXTVAL with backticks ([#105](https://github.com/rak200/sql-builder/issues/105)) ([5201d28](https://github.com/rak200/sql-builder/commit/5201d28b90d7577c86d624fa7ba6fdd137836f42))
* the MariaDB and PostgreSQL dialects stop rendering DDL their engine rejects or rewrites ([#117](https://github.com/rak200/sql-builder/issues/117)) ([65437b9](https://github.com/rak200/sql-builder/commit/65437b90c1ef5a91b7949bf78245d7050169bff0))
* the MariaDB dialects refuse FULL joins, which MariaDB runs as inner joins ([#99](https://github.com/rak200/sql-builder/issues/99)) ([1c56804](https://github.com/rak200/sql-builder/commit/1c5680480f5826282f82a3744444fe0bcbdba1ee))
* the PostgreSQL dialects refuse what PostgreSQL rejects in INSERT, UPDATE, DELETE and views ([#101](https://github.com/rak200/sql-builder/issues/101)) ([ceb2a90](https://github.com/rak200/sql-builder/commit/ceb2a90d313e865030579bef7fae9d239cba53e0))
* the PostgreSQL dialects render DDL in its own types, with identity columns and ALTER COLUMN ([#109](https://github.com/rak200/sql-builder/issues/109)) ([5a2de61](https://github.com/rak200/sql-builder/commit/5a2de6155f9a93b953544011d1ce53036a0bde71))

## [0.16.1](https://github.com/rak200/sql-builder/compare/0.16.0...0.16.1) (2026-12-10)


### Bug Fixes

* the MariaDB UUID simulation converts with UNHEX() and HEX(), which MariaDB has ([#95](https://github.com/rak200/sql-builder/issues/95)) ([f31de07](https://github.com/rak200/sql-builder/commit/f31de078de4d22cce8f0432bd370f91d29686300))

## [0.16.0](https://github.com/rak200/sql-builder/compare/0.15.1...0.16.0) (2026-12-08)


### ⚠ BREAKING CHANGES

* every placeholder is ?, and PreparedStatement::bind() rebinds a key wherever it appears ([#44](https://github.com/rak200/sql-builder/issues/44))

### Bug Fixes

* an alias renders only where it is a projection ([#42](https://github.com/rak200/sql-builder/issues/42)) ([da820b2](https://github.com/rak200/sql-builder/commit/da820b2591362829bebbdd70d5f58e780a171742))
* every placeholder is ?, and PreparedStatement::bind() rebinds a key wherever it appears ([#44](https://github.com/rak200/sql-builder/issues/44)) ([541bd24](https://github.com/rak200/sql-builder/commit/541bd2418e434476881f19776e46dc89b8e4883e))

## [0.15.1](https://github.com/rak200/sql-builder/compare/0.15.0...0.15.1) (2026-12-05)


### Bug Fixes

* the MariaDB dialects refuse what MariaDB rejects, and translate ROLLUP and NULLS placement ([#38](https://github.com/rak200/sql-builder/issues/38)) ([c15016f](https://github.com/rak200/sql-builder/commit/c15016f6defa1269ffd7ceb2f1953b864ea675f2))

## [0.15.0](https://github.com/rak200/sql-builder/compare/0.14.1...0.15.0) (2026-12-02)


### ⚠ BREAKING CHANGES

* PostgreSQL emits the placeholders PDO binds, and PostgresBinder is removed ([#32](https://github.com/rak200/sql-builder/issues/32))

### Bug Fixes

* identifier quoting doubles the quote character instead of collapsing it ([#26](https://github.com/rak200/sql-builder/issues/26)) ([f8d0b49](https://github.com/rak200/sql-builder/commit/f8d0b49cd4b7ffa28fcc3219f6d40e9cd67f235e))
* PostgreSQL emits the placeholders PDO binds, and PostgresBinder is removed ([#32](https://github.com/rak200/sql-builder/issues/32)) ([6c9fbe7](https://github.com/rak200/sql-builder/commit/6c9fbe7d92a920bde9b8902223e965ddd57bcee9))

## [0.14.1](https://github.com/rak200/sql-builder/compare/0.14.0...0.14.1) (2026-11-30)


### Bug Fixes

* **deps:** widen rak200/collections to ^0.8.0 || ^0.9.0 ([#19](https://github.com/rak200/sql-builder/issues/19)) ([671098a](https://github.com/rak200/sql-builder/commit/671098ac26e61be74e29cb7779432408f0a0b7e3))

## [0.14.0](https://github.com/rak200/sql-builder/compare/0.13.0...0.14.0) (2026-11-30)


### ⚠ BREAKING CHANGES

* a table's indexes render inside its statement, and PostgreSQL refuses them ([#12](https://github.com/rak200/sql-builder/issues/12))
* clear the analyser's 76 type errors and the two bugs they pointed at ([#6](https://github.com/rak200/sql-builder/issues/6))
* **deps:** move to rak200/utils 4 and collections 0.8, with each join still dropping blanks

### Bug Fixes

* a table's indexes render inside its statement, and PostgreSQL refuses them ([#12](https://github.com/rak200/sql-builder/issues/12)) ([07cce87](https://github.com/rak200/sql-builder/commit/07cce87a65b5ec3b4d7809a2246949b3edcdec5b))
* build vectors with Vector::of, the only way collections has allowed since 0.5.0 ([03d0a6b](https://github.com/rak200/sql-builder/commit/03d0a6b4f8620947e8876029d93e7afe5f7f7e06))
* build vectors with Vector::of, the only way collections has allowed since 0.5.0 ([4485623](https://github.com/rak200/sql-builder/commit/4485623bd9f286bf1a259d36f2c174ee657d351f))
* clear the analyser's 76 type errors and the two bugs they pointed at ([#6](https://github.com/rak200/sql-builder/issues/6)) ([4f73d4f](https://github.com/rak200/sql-builder/commit/4f73d4f4977108a06c83cadd880e0b852bc4a873))
* **deps:** move to rak200/utils 4 and collections 0.8, with each join still dropping blanks ([2c11961](https://github.com/rak200/sql-builder/commit/2c1196113842dcdaaa5e4a2f2d4d0745622579cc))

## [0.13.0] - 2026-05-24

### Added
- **`docs/` directory** — 11 markdown guides covering every public API surface, with runnable examples:
  - [`docs/README.md`](docs/README.md) — index
  - [`docs/getting-started.md`](docs/getting-started.md) — install, first query, mental model
  - [`docs/expressions.md`](docs/expressions.md) — the `Expr` factory in full
  - [`docs/select.md`](docs/select.md), `insert.md`, `update.md`, `delete.md`, `merge.md`, `set-operations.md` — DML
  - [`docs/ddl.md`](docs/ddl.md) — Table / Column / View / Sequence / Index / Schema and every constraint
  - [`docs/dialects.md`](docs/dialects.md) — dialect architecture, vendor gates table, schema/UUID simulation, writing your own dialect
  - [`docs/prepared-statements.md`](docs/prepared-statements.md) — `prepare(Dialect)`, `Expr::param()`, named vs positional placeholders, per-dialect binder semantics
- README points at `docs/` from the Overview section.
- PHPDoc one-liners added across `Common/`, `Dml/`, and `Ddl/` for public methods that previously had none. Aligns the codebase with the new "Documentation is mandatory" convention introduced in CLAUDE.md.

### Changed
- `CLAUDE.md` gained a `## Conventions` section codifying the project's documentation policy: class-level PHPDoc summary + `@author` tag on every class, PHPDoc on every public method (with `@param`/`@return`/`@throws` only when they add information beyond the type signature), `declare(strict_types=1)` at the top of every file.

## [0.12.0] - 2026-05-24

### Changed
- **BREAKING (0.x): `ExpressionInterface` now extends the native PHP `\Stringable`** (PHP 8.0+) instead of `Rak200\Caster\Contracts\ToString`. The shape of the contract is identical — `public function __toString(): string;` — so existing code that uses `ExpressionInterface` keeps working unchanged. Only consumers that wrote `$expression instanceof \Rak200\Caster\Contracts\ToString` directly need to switch to `instanceof \Stringable` (or, better, `instanceof ExpressionInterface`).
- `rak200/caster` removed from the direct `composer.json` requirements and from the documented dependency list. **Note**: `rak200/collections` still requires `rak200/caster` transitively, so it will still appear in `composer.lock` and `vendor/`; fully eliminating it requires updating `rak200/collections` to drop the dep. The VCS `repositories` entry for `rak200/caster` is kept so that transitive resolution still works.

## [0.11.2] - 2026-05-24

### Added
- **PDO smoke-test Integration suite** in `tests/Integration/PdoSmokeTest.php` — 13 tests that exercise each top-level builder against an in-memory SQLite database. Uses `DefaultDialect` (backticks for identifiers, `?` for positional placeholders — both natively tolerated by SQLite). Covers `Select` (basic, with JOIN, with CTE), `Insert` (basic, with `onConflict()->doUpdate()`, with `RETURNING`), `Update`, `Delete`, the `prepare(Dialect)` parameter-binding path, `Set` rendering, and DDL (`CREATE TABLE`, `CREATE INDEX`, `CREATE VIEW`). Tests skip cleanly when `pdo_sqlite` is missing. Vendor-specific features (`MERGE`, `LATERAL`, `GROUPING SETS`, `NULLS NOT DISTINCT`, `ON DUPLICATE KEY UPDATE`) are not exercised — their unit-level dialect tests already assert the produced string, and SQLite cannot parse them. Suite: 495 → 508.

### Changed
- `CLAUDE.md` "Planned: PDO smoke-test Integration suite" section removed (landed in this release). The 1.0.0 readiness checklist now has CI ✅ and Integration smoke tests ✅; remaining blockers are `rak200/collections` / `rak200/utils` reaching 1.0.0 and a stabilisation window without API churn.

## [0.11.1] - 2026-05-23

### Added
- Four new propagation cases in `tests/Unit/Dialect/DialectPropagationTest.php` covering the 0.11.0 features that previously only had vendor-specific dialect tests: `Merge` on `Postgres15Dialect` (target, USING-subquery, ON, MATCHED/NOT MATCHED branches all double-quoted), `Expr::groupingSets()` inside `GROUP BY` on `PostgresDialect`, `Select::leftLateralJoin()` with a correlated subquery on `PostgresDialect`, and `Insert::onConflict()->doUpdate()` translation to `ON DUPLICATE KEY UPDATE` on `MariaDbDialect`. Suite: 491 → 495.

### Changed
- `CLAUDE.md` doc sweep: the dependency line and the "Key Abstractions" entry both still referenced the pre-0.0.3 `Collection` class and the original `^0.0.1` version constraint. Updated to `rak200/collections 0.*` (matching `composer.json`) and to the `Vector` class that all DML/DDL builders actually use today.

## [0.11.0] - 2026-05-23

### Added
- **`MERGE` statement** (SQL:2003) — new `Rak200\SqlBuilder\Dml\Merge` builder with fluent `into()` / `using()` / `on()` and the four standard branch helpers: `whenMatchedUpdate(assignments, predicate?)`, `whenMatchedDelete(predicate?)`, `whenNotMatchedInsert(columns, values, predicate?)`, `whenDoNothing(matched, predicate?)`. Optional `RETURNING`. Accepted on the default dialect and on `Postgres15Dialect`; rejected with `UnsupportedFeatureException` on the base `PostgresDialect` (pre-15), on `MariaDbDialect`, and on `MariaDb105Dialect` since neither MariaDB nor MySQL implement the statement.
- **Portable `INSERT ... ON CONFLICT`** — `Insert::onConflict(string|string[])` followed by `doUpdate(assignments)` or `doNothing()`, plus optional `onConflictWhere(predicate)`. Default and Postgres dialects emit the SQL-standard `ON CONFLICT (cols) DO UPDATE SET ... [WHERE ...]` / `DO NOTHING`; MariaDB / MySQL transparently translate `doUpdate(...)` to `ON DUPLICATE KEY UPDATE`, and reject `doNothing()` / `onConflictWhere()` (suggesting `INSERT IGNORE` or `onDuplicateKeyUpdate()`). Mixing `onConflict()` and `onDuplicateKeyUpdate()` on the same statement throws.
- **`NULLS [NOT] DISTINCT` on `UniqueKey`** — new `UniqueKey::nullsDistinct()` / `nullsNotDistinct()` modifiers. Accepted on the default dialect and on `Postgres15Dialect`; rejected with `UnsupportedFeatureException` on the base `PostgresDialect` (<15) and on every MariaDB dialect (MariaDB and MySQL have no equivalent).
- **`LATERAL` joins** — new `Select::lateralJoin()`, `leftLateralJoin()`, and `crossLateralJoin()` family, plus a `Join::lateral()` modifier on the value object. Renders the join target prefixed with `LATERAL`, enabling the right-hand subquery to reference columns from earlier `FROM` items. Join validation rejects `LATERAL` combined with `NATURAL` or `USING`.
- **`GROUP BY` grouping extensions** — `Expr::rollup(...)`, `Expr::cube(...)`, and `Expr::groupingSets(...)` factories backed by a new `Common\Expression\Grouping` expression and `Common\Enum\GroupingMode` enum. Items passed to `groupingSets()` may be strings, expressions, or arrays (rendered as tuples; `[]` emits the grand-total grouping `()`). Plugs into the existing `Select::groupBy()` without a separate API.
- **`Dialect::renderMerge()` / `renderGroupingExpression()`** plus the matching `MergeRenderer` / `GroupingExpressionRenderer` slots, lazy accessors, and `__clone()` reset entries on `DefaultDialect`. Vendor dialects wire their overrides where needed (`MariaDb\Renderer\MergeRenderer`, `Postgres\Renderer\MergeRenderer`, `MariaDb\Renderer\UniqueKeyRenderer`, `Postgres\Renderer\UniqueKeyRenderer`, `MariaDb\Renderer\InsertRenderer105`).
- 46 new tests across `tests/Unit/Ddl/UniqueKeyTest.php`, `tests/Unit/Common/GroupingExpressionTest.php`, `tests/Unit/Dml/LateralJoinTest.php`, `tests/Unit/Dml/OnConflictTest.php`, `tests/Unit/Dml/MergeTest.php`, `tests/Unit/Dialect/NullsDistinctDialectTest.php`, and `tests/Unit/Dialect/MergeDialectTest.php`. Suite: 445 → 491 passing.

### Changed
- `MariaDb105Dialect::insertRenderer()` now wires `MariaDb\Renderer\InsertRenderer105` (a subclass of `MariaDb\Renderer\InsertRenderer` that re-enables RETURNING) instead of the default `InsertRenderer`. This keeps the `ON CONFLICT → ON DUPLICATE KEY UPDATE` translation on MariaDB 10.5+ while preserving `RETURNING` support.
- README and CLAUDE.md updated to document the new APIs; the README's `### Planned` section is removed (every item it listed shipped in this release).

## [0.10.1] - 2026-05-23

### Fixed
- `MariaDb\Renderer\UpdateRenderer105::renderReturning()` was referencing the removed `Rak200\SqlBuilder\Utils\Str` namespace (left over from the 0.10.0 extraction of `StringUtils` into `rak200/utils`), causing `Update::returning(...)->toSql(new MariaDb105Dialect())` to fail with a `Class not found` error. Switched to the new `Rak200\Utils\Str`. The sibling `DeleteRenderer105` was already correct.

### Added
- Two regression tests in `MariaDbDialectTest` covering `Update::returning()` and `Delete::returning()` on `MariaDb105Dialect` — the gap that let the 0.10.0 renderer regression ship undetected.
- `README.md` "Planned" subsection enumerating the roadmap items not yet implemented: `MERGE`, portable `INSERT ... ON CONFLICT` / `ON DUPLICATE KEY UPDATE`, `NULLS [NOT] DISTINCT`, `LATERAL` joins, and `GROUPING SETS` / `ROLLUP` / `CUBE`.

### Changed
- README version reference bumped to 0.10.1 (the 0.10.0 release commit forgot the README sweep).

## [0.10.0] - 2026-05-23

### Changed
- **Extracted `Utils\StringUtils` into the standalone `rak200/utils` package**. Internal helpers like blank checks, `join` (with `lastSeparator` and empty-element filtering) and `wrap` are now provided by `Rak200\Utils\Str`. The sql-builder gains `rak200/utils ^0.1.0` as a runtime dependency; renderers and DDL builders use `Str::join` / `Str::wrap` in place of the old `StringUtils::join` / `StringUtils::wrap`. No behavioural change — the new `Str` methods are direct ports of the old ones, with identical signatures and semantics.

### Removed
- `Rak200\SqlBuilder\Utils\StringUtils` and `src/Utils/`. Replace `use Rak200\SqlBuilder\Utils\StringUtils;` with `use Rak200\Utils\Str;`.

## [0.9.0] - 2026-05-23

### Changed
- **BREAKING (0.x) API density refactor**. Class and namespace renames to lighten verbose expression-building code. One-shot break — no `class_alias()` shim; downstream consumers must update their `use` statements. Tests assert on rendered SQL strings (not class names) so the suite passed without test-body changes — only imports moved.
- **Factory class**: `Rak200\SqlBuilder\Common\Expression` → `Rak200\SqlBuilder\Common\Expr`.
- **Expression subtypes** drop the `Expression` suffix and move under `Common\Expression\`:
  - `BinaryExpression` → `Expression\Binary`
  - `UnaryExpression` → `Expression\Unary`
  - `ColumnExpression` → `Expression\Column`
  - `ValueExpression` → `Expression\Value`
  - `RawExpression` → `Expression\Raw`
  - `ExistsExpression` → `Expression\Exists`
  - `SubqueryExpression` → `Expression\Subquery`
  - `ParameterExpression` → `Expression\Param`
  - `UuidInputExpression` → `Expression\UuidInput`
  - `UuidOutputExpression` → `Expression\UuidOutput`
  - `WindowExpression` → `Expression\Window`
  - `CaseExpression` → `Expression\CaseWhen` (`Case` is a PHP reserved word)
  - `FunctionExpression` → `Expression\Func` (`Function` is a PHP reserved word)
- **References** move under `Common\Reference\`:
  - `ColumnReference` → `Reference\Column`
  - `TableReference` → `Reference\Table`
  - `SimpleIdentifier` → `Reference\Identifier`
- **Operator enums** move under `Common\Enum\Operator\` with arithmetic adopting the domain name `Math`:
  - `BinaryOperator` → `Enum\Operator\Binary`
  - `ArithmeticOperator` → `Enum\Operator\Math` (so `Math::Mul`, `Math::Add`)
  - `UnaryOperator` → `Enum\Operator\Unary`
- **Sort enums** move under `Common\Enum\Sort\`:
  - `SortDirection` → `Enum\Sort\Direction`
  - `NullsPlacement` → `Enum\Sort\Nulls` (so `Nulls::FIRST` / `Nulls::LAST`, matching the SQL it produces)
- **Factory methods** on `Expr`: `column()` → `col()`, `value()` → `val()`. Every other method (`ref`, `param`, `raw`, `func`, `case`, `exists`, `subquery`, `identifier`, `uuid`, `uuidColumn`, `binary`, `not`, `and`, `or`, `sum/avg/count/min/max`, `add/sub/mul/div/mod`, `over`) kept its current name — they were already short enough or had unavoidable collisions (`uuid()` was already the input-side factory).
- README examples rewritten to use the new names (`use Common\Expr;`, `use Common\Enum\Operator\Binary;`, `Expr::col(...)`, `Binary::Eq`, `Direction::ASC`).
- `Dialect/` is unchanged externally — only `use` statements moved (internal renderers alias the new FQNs to the old short names, so renderer signatures stay readable).

### Removed
- All old class files at the top of `Common/` and `Common/Enum/` (22 files): the original `Expression.php`, `*Expression.php`, `*Reference.php`, `SimpleIdentifier.php`, `BinaryOperator.php`, `ArithmeticOperator.php`, `UnaryOperator.php`, `SortDirection.php`, `NullsPlacement.php`.

## [0.8.0] - 2026-05-23

### Changed
- **BREAKING (0.x) DDL output change — consistent identifier quoting**. Every DDL renderer now routes identifiers through `Dialect::quoteIdentifier()` instead of wrapping them in literal double quotes or skipping the dialect entirely. Emitted SQL is semantically equivalent and parses identically, but the surface form changes for every DDL statement on every dialect:
  - **Default dialect** — no more double-wrapped output: `CREATE TABLE \`users\` (...)` instead of `CREATE TABLE "\`users\`" (...)`, `CONSTRAINT \`pk_users\` PRIMARY KEY (\`id\`)` instead of `CONSTRAINT "pk_users" PRIMARY KEY ("id")`, and the same shape applies to `ALTER TABLE`, `DROP COLUMN`, `RENAME COLUMN ... TO ...`, `DROP CONSTRAINT`, `CREATE/DROP VIEW`, the view's explicit column list, `CREATE/DROP INDEX`, `CREATE/ALTER/DROP SEQUENCE`, `UNIQUE`, `FOREIGN KEY`, `REFERENCES`, and `CHECK` constraints.
  - **Postgres** — single-layer quoting: `DROP SEQUENCE IF EXISTS "order_id_seq" CASCADE` instead of `DROP SEQUENCE IF EXISTS ""order_id_seq"" CASCADE`.
  - **MariaDB** — `DROP INDEX` (and the rest of the constraint / index / sequence DDL surface) finally uses backticks instead of hard-coded double quotes: `` DROP INDEX `idx_users_email` ON `users` `` instead of `DROP INDEX "idx_users_email" ON "users"`. The same applies to the schema-prefix-flattening tests in `SchemaDialectTest` — flattened names like `reporting_events` are now emitted with the dialect's native quoting.
- Eight DDL renderer files swept: `TableRenderer`, `ViewRenderer`, `IndexRenderer` (default + `MariaDb/Renderer/IndexRenderer` override), `SequenceRenderer`, `PrimaryKeyRenderer`, `UniqueKeyRenderer`, `ForeignKeyRenderer`, `CheckRenderer`. `SchemaRenderer` was already correct. 31 test assertions updated across `tests/Unit/Ddl/{Check,DropTruncate,ForeignKey,Index,PrimaryKey,Table,UniqueKey,View}Test.php` and `tests/Unit/Dialect/{SchemaDialect,DropTruncateDialect}Test.php` to match the cleaned output.
- README "DDL drop / truncate" example comments updated to reflect the new emitted SQL on the default dialect.

### Removed
- The "Not yet implemented" subsection in the README is empty as of this release — `Consistent identifier quoting` was the last item on it.

## [0.7.0] - 2026-05-23

### Added
- **First-class UUID columns** — the long-standing `DataType::Uuid` enum case finally has end-to-end support across DDL and DML, including transparent input/output transformation on engines that lack a native UUID type.
  - **DDL**: `Column::create('id', DataType::Uuid)` renders as `UUID` on the default dialect and on PostgreSQL (native type), and as `BINARY(16)` on MariaDB / MySQL (the standard 16-byte simulation). All other modifiers (`NOT NULL`, `PRIMARY KEY`, `DEFAULT …`) flow through unchanged.
  - **DML wrappers**: two new expression types under `src/Common/` — `UuidInputExpression` and `UuidOutputExpression` — paired with `Expression::uuid(string|ExpressionInterface)` and `Expression::uuidColumn(string $name, ?string $alias)` factories.
    - **Default dialect**: pass-through (renders the inner expression verbatim).
    - **PostgreSQL**: appends an explicit `::uuid` cast only when the inner is a `ValueExpression` or `ParameterExpression` (`'aaaa-…'::uuid`, `$1::uuid`); column references and other expression types stay clean. The cast disambiguates contexts where PG cannot infer the type from a target column (e.g. `SELECT $1 AS id`).
    - **MariaDB / MySQL**: wraps values in `UUID_TO_BIN(<inner>)` and SELECT-projected columns in `BIN_TO_UUID(<column>)` (with the column's alias hoisted outside the call so the projected name is preserved). The optional `swap_flag` second argument is intentionally omitted — it changes the byte layout incompatibly with text-UUID ordering and would need a matching flag on the read side.
  - **Dialect contract**: two new abstract `renderUuidInputExpression()` / `renderUuidOutputExpression()` methods on `Dialect` plus polymorphic dispatch in `renderExpression()`. `DefaultDialect` adds renderer slots, lazy accessors, and `__clone()` resets for both. `MariaDbDialect` and `PostgresDialect` override only the accessors they need.
  - **`Dialect/Renderer/Ddl/ColumnRenderer`** refactored to expose a protected `renderType(Column)` hook so vendor column renderers (currently MariaDB's) can remap a logical `DataType` to a different physical storage type without rewriting the whole column body.
  - 28 new tests across `tests/Unit/Common/UuidExpressionTest.php` (7), `tests/Unit/Ddl/UuidColumnTest.php` (5) and `tests/Unit/Dialect/UuidDialectTest.php` (16) covering DDL type rendering, INSERT/UPDATE value wrapping, WHERE comparison, SELECT projection (with and without alias), JOIN-on-two-UUID-columns staying bare on all dialects, `prepare()` placeholder shape per dialect (named and Postgres positional), `Expression::uuid(Expression::param(...))` recursion through the renderer dispatch, and the Postgres no-cast guarantee on column-reference inputs.

## [0.6.0] - 2026-05-20

### Added
- **Parameter binding / prepared statements**. Opt-in via a new `prepare(Dialect): PreparedStatement` method on every DML builder (`Select`, `Insert`, `Update`, `Delete`, `Set`) and on `Expression`. Drops the long-standing "SQL injection risk if user input reaches value positions" caveat from the README.
  - `Rak200\SqlBuilder\Prepared\PreparedStatement` — final value object pairing the rendered `sql` with a mutable `parameters` array (suitable for `PDO::prepare()` / `PDOStatement::execute()` and for rebinding between runs).
  - `Rak200\SqlBuilder\Prepared\Binder` — stateful, keyed binder. Default emits MariaDB/MySQL-shaped positional `?` with no wire-level reuse; named placeholders (`:name`) are reusable on every dialect through PDO emulation.
  - `Rak200\SqlBuilder\Dialect\Postgres\PostgresBinder` — emits `$N`, reuses the same `$N` for repeated positional keys (native Postgres support).
  - `Expression::param(int|string $key, mixed $value = null)` factory and the `ParameterExpression` it returns. Int keys → positional (`?` / `$N`); string keys → named (`:name`). The optional default value is bound when the placeholder is first emitted; callers can override values per run via `PreparedStatement::$parameters`.
  - `Dialect` now carries a `public private(set) ?Binder $binder`, plus `newBinder()` / `withBinder()` and an abstract `renderParameterExpression()`. `DefaultDialect::__clone()` resets all renderer caches so a `withBinder()` clone's renderers point at the clone — the `Dialect::default()` singleton is never mutated.
  - `ValueExpressionRenderer` now consults `$dialect->binder`: in bind mode every `ValueExpression` becomes one anonymous placeholder; in inline mode the existing `quoteValue()` path is unchanged.
  - 24 new tests under `tests/Unit/Prepared/` covering: binder shapes (default `?`, Postgres `$N`, named `:name`), positional reuse semantics (Postgres reuses, MariaDB duplicates the value per occurrence), SELECT/WHERE, multi-row INSERT, UPDATE SET, DELETE WHERE, EXISTS subquery propagation, CASE WHEN branches, `RawExpression` / `NOW()` bypass, LIMIT/OFFSET inlining, six-placeholder Postgres JOIN, default-value binding, `ParameterExpression` rendered outside `prepare()` raises `LogicException`, and a guard that `prepare()` does not contaminate the shared default dialect.
- **Arithmetic operators in expressions.** New `ArithmeticOperator` enum (`Add`/`Sub`/`Mul`/`Div`/`Mod`), and `BinaryExpression::$operator` widened to `BinaryOperator|ArithmeticOperator` so the type system keeps predicate-producing operators separate from value-producing ones. Five new factories on `Expression` — `add()`, `sub()`, `mul()`, `div()`, `mod()` — combining operands left-associatively with operand normalization. 11 new tests under `tests/Unit/Common/{BinaryExpression,Expression}Test.php`.

### Changed
- `Expression::binary()` accepts `BinaryOperator|ArithmeticOperator` as its operator argument (previously `BinaryOperator` only). Backwards-compatible for existing callers.

## [0.5.0] - 2026-05-20

### Added
- **SELECT extensions** from the roadmap:
  - **Common Table Expressions**: `Cte` value object and `Select::with(name, query[, columns])` / `Select::withRecursive(...)` fluent methods. `SelectRenderer` now prefixes the statement with `WITH` (or `WITH RECURSIVE`) when CTEs are present. Multiple CTEs are comma-separated and recursive bodies typically use a `Set` UNION.
  - **Window functions**: `Window` value object with `partitionBy()`, `orderBy()`, and `rows()` / `range()` / `groups()` (or raw `frame()`) shorthands, plus a `WindowExpression` produced by `Expression::over(function, window)` for the `<function> OVER (<window>)` form.
  - **CASE WHEN**: `CaseExpression` for both searched (`CASE WHEN cond THEN val`) and simple (`CASE subj WHEN val THEN result`) forms with `when()`/`else()` chains and alias support. Factory: `Expression::case([subject])`. Searched form requires `ExpressionInterface` conditions; simple form auto-wraps scalars as literals.
- Wired four new renderers into the `Dialect` contract (`renderCte`, `renderWindow`, `renderWindowExpression`, `renderCaseExpression`) and the polymorphic dispatch in `Dialect::renderExpression()`. All inherit identifier quoting / value escaping from the dialect, so Postgres' double quotes and MariaDB's schema-prefix flattening apply automatically inside CTEs, windows and CASE branches.
- 25 new tests under `tests/Unit/Common/CaseExpressionTest.php`, `tests/Unit/Common/WindowTest.php`, `tests/Unit/Dml/CteTest.php`, and `tests/Unit/Dialect/SelectExtensionsDialectTest.php`.
- **Null-safe comparison operators**: `BinaryOperator::NullSafeEq` (default value `IS NOT DISTINCT FROM`) and `BinaryOperator::NullSafeNe` (`IS DISTINCT FROM`). The MariaDB dialect rewrites them to its native spaceship operator via a new `MariaDb\Renderer\BinaryExpressionRenderer`: `(a <=> b)` for equal and `NOT (a <=> b)` for not-equal. PostgreSQL and the default dialect emit the SQL-standard form. 9 new tests under `tests/Unit/Dialect/NullSafeOperatorTest.php`.

### Changed
- **BREAKING (0.x): comparison operator names shortened** to two-letter mnemonics. Migration: `BinaryOperator::Equal` → `Eq`, `NotEqual` → `Ne`, `GreaterThan` → `Gt`, `LessThan` → `Lt`, `GreaterThanOrEqual` → `Ge`, `LessThanOrEqual` → `Le`. Enum string values (`=`, `<>`, `>`, `<`, `>=`, `<=`) are unchanged, so emitted SQL is identical.

## [0.4.0] - 2026-05-20

### Added
- DDL drop / truncate operations: `Table::drop()`, `Table::truncate()`, `View::drop()`, `Index::drop()`, `Sequence::drop()`. Each supports the relevant SQL modifiers — `IF EXISTS`, `CASCADE` / `RESTRICT`, and (for TRUNCATE) `RESTART IDENTITY` / `CONTINUE IDENTITY` — as fluent methods.
- MariaDB `IndexRenderer` override: `DROP INDEX name ON table` (requires the parent table; rejects CASCADE).
- MariaDB `TableRenderer` override: rejects PostgreSQL-only TRUNCATE modifiers (`RESTART IDENTITY`, `CONTINUE IDENTITY`, `CASCADE`, `RESTRICT`).
- 43 new tests under `tests/Unit/Ddl/DropTruncateTest.php` and `tests/Unit/Dialect/DropTruncateDialectTest.php`.

### Changed
- `Table`, `View`, `Index` and `Sequence` builders now expose a `mode: string` property (constants `MODE_CREATE` / `MODE_ALTER` / `MODE_DROP` / `MODE_TRUNCATE` where applicable). The previous `Table::$alterMode` / `Sequence::$alterMode` boolean properties are gone — read `$component->mode === Table::MODE_ALTER` instead. The fluent setter API (`Table::alter()`, `Sequence::alter()`, etc.) is unchanged for callers.
- All four DDL renderers (`TableRenderer`, `ViewRenderer`, `IndexRenderer`, `SequenceRenderer`) now dispatch via `match` on the builder's `mode`.

## [0.3.0] - 2026-05-19

### Added
- `Schema` DDL builder under `src/Ddl/` for `CREATE SCHEMA`, `DROP SCHEMA` and `ALTER SCHEMA ... RENAME TO`, with `IF [NOT] EXISTS`, `AUTHORIZATION`, and `CASCADE`/`RESTRICT` modifiers. Wired into the `Dialect` contract via a new abstract `renderSchema()` and `Renderer/Ddl/SchemaRenderer.php`.
- Two new override points on `Dialect`: `resolveTableName(string)` and `resolveColumnReference(string)`. Default: identity. Every table-aware default renderer (TableRenderer, TableReferenceRenderer, InsertRenderer, IndexRenderer, ForeignKeyRenderer, ViewRenderer, SequenceRenderer, ColumnReferenceRenderer, ColumnExpressionRenderer) now runs identifiers through these hooks before quoting.
- MariaDB schema simulation: `MariaDbDialect::resolveTableName()` flattens `schema.table` to `schema_table`; `resolveColumnReference()` flattens the schema prefix in three-part column references (`schema.table.column` → `schema_table.column`). `MariaDb\Renderer\SchemaRenderer` throws `UnsupportedFeatureException` on CREATE/DROP/ALTER SCHEMA — MariaDB has no schema namespace independent of the database, so schema-level DDL is intentionally refused.
- 35 new tests under `tests/Unit/Ddl/SchemaTest.php` and `tests/Unit/Dialect/SchemaDialectTest.php` covering the builder, the default and Postgres rendering, MariaDB's refusal of schema DDL, and the MariaDB table-prefix simulation across SELECT/INSERT/UPDATE/DELETE/JOIN/Index/ForeignKey/View/Sequence.

## [0.2.0] - 2026-05-19

### Added
- Dialect architecture under `src/Dialect/` per the `CLAUDE.md` spec: abstract `Dialect` base, permissive `DefaultDialect`, one renderer class per renderable component (13 Common, 5 DML, 9 DDL under `Renderer/`), `UnsupportedFeatureException`, and `Dialect::default()` singleton.
- Vendor dialects: `MariaDb\MariaDbDialect` (rejects PostgreSQL-only `UPDATE ... FROM`, `DELETE ... USING`, and `RETURNING`), `MariaDb\MariaDb105Dialect` (re-enables `RETURNING`), `Postgres\PostgresDialect` (double-quoted identifiers, standard-conforming string escaping, rejects `ON DUPLICATE KEY UPDATE`), `Postgres\Postgres15Dialect` (placeholder).
- `Dialect::fromDsn(string $dsn)` and `Dsn\DsnParser` mapping `mariadb`/`mysql`/`postgres`/`pgsql`/`postgresql` schemes to dialects, with a `?version=` query-string hint that selects `MariaDb105Dialect` (≥10.5) or `Postgres15Dialect` (≥15). Unknown schemes fall back to `DefaultDialect`.
- `toSql(Dialect $dialect): string` on every renderable component (Common expressions, DML builders, DDL builders) for opt-in per-call dialect rendering.
- 35 new unit tests under `tests/Unit/Dialect/` covering default rendering parity, Postgres/MariaDB quoting and feature gates, DSN parsing, and dialect propagation through nested subqueries / JOIN / EXISTS / set operations / INSERT...SELECT / DDL.

### Changed
- Every builder is now a thin data carrier: `__toString()` delegates to `Dialect::default()->renderXxx($this)`; the private `buildXxx()` helpers are removed and the rendering logic lives in the per-component renderer classes.
- Builder state is exposed to renderers via PHP 8.4 asymmetric visibility (`public private(set)`) for fluent-mutable properties, and `public readonly` for value-object properties. Fluent setter API is unchanged.
- `Expression::quoteIdentifier()` and `Expression::quoteValue()` now delegate to `Dialect::default()`; behaviour is unchanged for callers.
- `Join::validate()` is now public so the `JoinRenderer` can invoke it before producing SQL.

### Removed
- Private `buildXxx()` helpers on `Select`, `Insert`, `Update`, `Delete`, `Set`, `Table`, `View`, `Sequence` (logic moved into the corresponding renderer classes).

## [0.1.1] - 2026-05-19

### Added
- Specification for the planned Dialect architecture in `CLAUDE.md`: a permissive `DefaultDialect` base, per-database subclasses (MariaDB, PostgreSQL, …) that override individual component renderers, optional per-version variants, one renderer class per renderable component, and runtime selection via `Dialect::fromDsn()`. No code yet — this is the contract for the upcoming implementation.

### Changed
- Renamed all PHPUnit test methods from snake_case (`test_some_thing`) to PSR-12 camelCase (`testSomeThing`). No behaviour change.

## [0.1.0] - 2026-05-18

### Added
- `Insert` builder: `INSERT INTO ... VALUES (...)` (single/multi-row), `INSERT INTO ... SELECT ...`, `ON DUPLICATE KEY UPDATE` (MySQL/MariaDB upsert) via `onDuplicateKeyUpdate()`, and `RETURNING` (PostgreSQL/MariaDB/SQLite) via `returning()`. Scalar values are auto-quoted; `ExpressionInterface` values (e.g. `Expression::raw('NOW()')`, `VALUES(col)`) pass through unchanged.
- `Update` builder: `UPDATE <table> [AS alias] SET ... [WHERE ...]` with chainable `where()` / `andWhere()` / `orWhere()` and per-column `set()` (scalars quoted, expressions pass through). Plus dialect extensions: multi-table `FROM` (PostgreSQL), `ORDER BY` and `LIMIT` (MySQL), and `RETURNING`.
- `Delete` builder is now functional: `DELETE FROM <table> [AS alias] [WHERE ...]` with chainable `where()` / `andWhere()` / `orWhere()`. Plus dialect extensions: multi-table `USING` (PostgreSQL), `ORDER BY` and `LIMIT` (MySQL), and `RETURNING`.
- 53 new unit tests under `tests/Unit/Dml/` covering Insert/Update/Delete happy paths, validation errors, multi-row INSERT, INSERT ... SELECT, ON DUPLICATE KEY UPDATE, RETURNING, multi-table FROM/USING, ORDER BY / LIMIT, AND/OR WHERE composition, and full-pipeline clause order.

### Changed
- Normalised `@author` tag in every source file under `src/` to `rak200 <rak.ricardo@windowslive.com>`.

## [0.0.3] - 2026-05-18

### Added
- PHPUnit 13 unit test suite under `tests/Unit/` covering `Common`, `Dml`, `Ddl` and `Utils` (194 tests, 244 assertions). Run with `composer test`.
- `Status & Roadmap` section in `README.md` documenting what works today and what is still pending — `Insert` / `Update` / `Delete` stubs, `DROP` / `TRUNCATE`, CTEs (`WITH`), window functions, `CASE WHEN`, parameter binding, unified identifier quoting.
- `CHANGELOG.md`, with retroactive entries for 0.0.1 and 0.0.2.

### Changed
- Migrated internal containers in `Select`, `Set` and `Table` from the deprecated `Rak200\Collections\Collection` to `Rak200\Collections\Vector`.
- Rewrote `README.md` examples to match the actual fluent API: correct enum cases (`BinaryOperator::Eq`, `SortDirection::ASC`, `DataType::BigInt`, …), join helpers (`Select::join()` / `leftJoin()` / `joinUsing()` / `naturalJoin()`), `Set::create($a)->union($b)`, `Table::create()->column()` / `->constraint()`, `View::query()`, and added a `Sequence` example.

### Fixed
- `Join::__toString()` no longer emits an empty string for joins without `ON` or `USING` (e.g. `NATURAL` joins, `CROSS JOIN` with no condition). Previously routed through `StringUtils::join()` with an empty list, which discarded the prefix.

## [0.0.2] - 2026-05-16

### Changed
- Extracted the typed `Collection` container into the standalone [`rak200/collections`](https://github.com/rak200/collections) package; this project now depends on it instead of vendoring the class.

## [0.0.1] - 2026-05-16

### Added
- Initial release of the fluent SQL query and schema builder for PHP 8.4+.
- **DML:** `Select` (DISTINCT, JOINs incl. NATURAL/USING, WHERE/GROUP BY/HAVING, ORDER BY with NULL placement, LIMIT/OFFSET, subqueries) and `Set` (`UNION` / `UNION ALL` / `EXCEPT` / `INTERSECT`).
- **DDL:** `Table` (CREATE and ALTER), `Column`, `View`, `Sequence`, `Index`, and constraints (`PrimaryKey`, `UniqueKey`, `ForeignKey`, `Check`).
- **Expressions:** binary/unary operators, AND/OR groups, EXISTS, subqueries, function calls, aggregates (`COUNT`, `SUM`, `AVG`, `MIN`, `MAX`), raw SQL escape hatch, identifier and value quoting via `Expression::quoteIdentifier()` / `Expression::quoteValue()`.

[0.13.0]: https://github.com/rak200/sql-builder/compare/0.12.0...0.13.0
[0.12.0]: https://github.com/rak200/sql-builder/compare/0.11.2...0.12.0
[0.11.2]: https://github.com/rak200/sql-builder/compare/0.11.1...0.11.2
[0.11.1]: https://github.com/rak200/sql-builder/compare/0.11.0...0.11.1
[0.11.0]: https://github.com/rak200/sql-builder/compare/0.10.1...0.11.0
[0.10.1]: https://github.com/rak200/sql-builder/compare/0.10.0...0.10.1
[0.10.0]: https://github.com/rak200/sql-builder/compare/0.9.0...0.10.0
[0.9.0]: https://github.com/rak200/sql-builder/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/rak200/sql-builder/compare/0.7.0...0.8.0
[0.7.0]: https://github.com/rak200/sql-builder/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/rak200/sql-builder/compare/0.5.0...0.6.0
[0.5.0]: https://github.com/rak200/sql-builder/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/rak200/sql-builder/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/rak200/sql-builder/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/rak200/sql-builder/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/rak200/sql-builder/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/rak200/sql-builder/compare/0.0.3...0.1.0
[0.0.3]: https://github.com/rak200/sql-builder/compare/0.0.2...0.0.3
[0.0.2]: https://github.com/rak200/sql-builder/compare/0.0.1...0.0.2
[0.0.1]: https://github.com/rak200/sql-builder/releases/tag/0.0.1
