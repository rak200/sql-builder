[← Docs index](README.md)

# JSON documents

**A JSON document is read through `Expr::json()`**: at a path of keys and indexes, as JSON or as
text, tested for a key, searched for a scalar and counted, each written in its engine's form.
PostgreSQL reads the document as `jsonb`, MariaDB with its `JSON_*()` functions, and SQLite with `->`
and `json_each()`. The document is a column named by a string, or any expression that gives JSON
text.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Select;
```

## Contents

- [A value at a path](#a-value-at-a-path)
- [As text](#as-text)
- [Whether a key is there](#whether-a-key-is-there)
- [The length of an array](#the-length-of-an-array)
- [Searching for a scalar](#searching-for-a-scalar)
- [Keys, and how a document spells them](#keys-and-how-a-document-spells-them)
- [What each engine makes of a document](#what-each-engine-makes-of-a-document)
- [Indexes on PostgreSQL](#indexes-on-postgresql)

[↑ Back to top](#)

## A value at a path

**`path()` reads the JSON at a path**, a string for each key and an integer for each index, which
counts from 0. Each call appends to the path and returns a new `Json`, leaving the one it was called
on as it is, so one document can be read at several paths, and `Expr::json()` takes a `Json` as it
is. A path that finds nothing gives NULL:

```php
$data = Expr::json('data');

$data->path('address', 'city');
// default: (CAST(`data` AS JSONB) -> 'address' -> 'city')
// MariaDB: JSON_EXTRACT(`data`, '$."address"."city"')
// PostgreSQL: (CAST("data" AS JSONB) -> 'address' -> 'city')
// SQLite: (`data` -> '$."address"."city"')
$data->path('tags', 0);
// MariaDB: JSON_EXTRACT(`data`, '$."tags"[0]')
// PostgreSQL: (CAST("data" AS JSONB) -> 'tags' -> 0)
// SQLite: (`data` -> '$."tags"[0]')
$data->path('0');
// MariaDB: JSON_EXTRACT(`data`, '$."0"')
// PostgreSQL: (CAST("data" AS JSONB) -> '0')
$data->path('tags', -1);
// InvalidArgumentException: A JSON index counts from 0, so -1 reads no element.
```

**The string `'0'` reads a key and the integer `0` an element**, which no engine confuses: a key
gives NULL on an array. A negative index is refused, as the engines read one three ways: MariaDB
gives NULL up to 10.6, MariaDB from 10.11 and PostgreSQL give an element counted from the end, and
SQLite raises an error.

**PostgreSQL reads the document through a cast to `jsonb`**, so one form serves a `json` column, a
`jsonb` one and JSON given as text, and its search, `@>`, which only `jsonb` has, gets the type it
needs. On a `jsonb` column the cast is no cast at all.

[↑ Back to top](#)

## As text

**`text()` reads the value at the path as text**, a `JsonText`: a string as itself, a number as the
document writes it, `true` and `false` as those words, and an object or an array as its JSON text. A
JSON `null` gives NULL, as a path that finds nothing does, while the string `"null"` gives `null`:

```php
Select::create()
    ->select($data->path('address', 'city')->text()->as('city'))
    ->from('users')
    ->where(Expr::eq($data->path('name')->text(), 'Ann'));
// PostgreSQL: SELECT (CAST("data" AS JSONB) -> 'address' ->> 'city') AS "city" FROM "users" WHERE ((CAST("data" AS JSONB) ->> 'name') = 'Ann')
// parameters: ['Ann']
$data->path('name')->text();
// MariaDB: CASE JSON_TYPE(JSON_EXTRACT(`data`, '$."name"')) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(`data`, '$."name"')) END
// SQLite: CASE json_type((`data` -> '$."name"')) WHEN 'text' THEN (`data` -> '$."name"') ->> '$' WHEN 'null' THEN NULL ELSE (`data` -> '$."name"') END
$data->text();
// PostgreSQL: (CAST("data" AS JSONB) #>> '{}')
```

MariaDB's `JSON_UNQUOTE()` alone would give a JSON `null` as the text `null`, and its `JSON_VALUE()`
gives `true` as `1` and an object as NULL. SQLite's `->>` gives its own values: `true` as 1, `1.50` as
the number 1.5, and a number too large for an integer as a float that has lost digits. So each
dialect reads the type first, and SQLite's reads only a string with `->>`.

**A number arrives as text, `1.50` included**: compare one through
[`Expr::cast()`](expressions.md#portable-functions), as SQLite would compare the text `'1.50'` with
the number 1.5 as two values of different types.

A dialect that writes the JSON more than once renders it once for each place, so a value in it,
such as a document given through `Expr::val()`, binds once for each placeholder.

[↑ Back to top](#)

## Whether a key is there

**`hasKey()` tests the value at the path for a key**, a string, or for an index, an integer from 0,
and gives a `JsonHasKey`. A key whose value is a JSON `null` is there, and nothing is in a NULL
document, which gives false rather than NULL:

```php
$data->path('address')->hasKey('zip');
// default: ((CAST(`data` AS JSONB) -> 'address' -> 'zip') IS NOT NULL)
// MariaDB: (JSON_EXTRACT(`data`, '$."address"."zip"') IS NOT NULL)
// SQLite: ((`data` -> '$."address"."zip"') IS NOT NULL)
$data->hasKey('tags');
// PostgreSQL: ((CAST("data" AS JSONB) -> 'tags') IS NOT NULL)
```

PostgreSQL's `?` would test a key too, but PDO takes a lone `?` for a placeholder, and the operator
also finds a string among an array's elements, where no other engine finds a key.

[↑ Back to top](#)

## The length of an array

**`Expr::jsonLength()` counts the elements of an array, and gives NULL for anything else**, on every
engine, as a `JsonLength`. The document is a column, an expression, or a `Json` read at a path:

```php
Expr::jsonLength($data->path('tags'));
// default: CASE WHEN jsonb_typeof((CAST(`data` AS JSONB) -> 'tags')) = 'array' THEN jsonb_array_length((CAST(`data` AS JSONB) -> 'tags')) END
// MariaDB: CASE WHEN JSON_TYPE(JSON_EXTRACT(`data`, '$."tags"')) = 'ARRAY' THEN JSON_LENGTH(JSON_EXTRACT(`data`, '$."tags"')) END
// SQLite: CASE WHEN json_type((`data` -> '$."tags"')) = 'array' THEN json_array_length((`data` -> '$."tags"')) END
Expr::jsonLength('tags');
// PostgreSQL: CASE WHEN jsonb_typeof(CAST("tags" AS JSONB)) = 'array' THEN jsonb_array_length(CAST("tags" AS JSONB)) END
```

Left to themselves the engines disagree on anything but an array: MariaDB counts an object's members
and gives 1 for a scalar, SQLite gives 0 for both, and PostgreSQL raises an error, which would end a
query over a column that holds both kinds. So each dialect tests the type first.

[↑ Back to top](#)

## Searching for a scalar

**`Expr::jsonContains()` tests whether a document holds a scalar**, as a `JsonContains`: whether it
is that scalar, or an
array with the scalar as one of its own elements. An object's members are not searched. The scalar
is a string, a number, a boolean or `null`, given as JSON text that binds like any other value, and
the types must match, so the string `'1'` is not the number 1, while 1 and 1.0 are one number. A NULL
document gives NULL:

```php
Expr::jsonContains($data->path('tags'), 'php');
// default: ((CAST(`data` AS JSONB) -> 'tags') @> CAST('"php"' AS JSONB))
// MariaDB: JSON_CONTAINS(JSON_EXTRACT(`data`, '$."tags"'), '"php"')
// SQLite: CASE WHEN json_type((`data` -> '$."tags"')) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each((`data` -> '$."tags"')) WHERE typeof(`key`) <> 'text' AND `type` = 'text' AND `value` = 'php') END
// parameters: ['"php"']
Expr::jsonContains('ids', 7);
// PostgreSQL: (CAST("ids" AS JSONB) @> CAST('7' AS JSONB))
// SQLite: CASE WHEN json_type(`ids`) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each(`ids`) WHERE typeof(`key`) <> 'text' AND `type` IN ('integer', 'real') AND `value` = CAST(7 AS INTEGER)) END
Expr::jsonContains('ids', NAN);
// InvalidArgumentException: A JSON number must be finite.
```

**SQLite has no such operator**, so its dialect searches with `json_each()`, which walks an array's
elements, keyed by their index, and gives a scalar as its one row, with no key; an object's members,
keyed by their name, are left out. The value a number is compared with is cast, as `json_each()`
gives its value no type affinity and PDO binds every value of `execute()` as text. That search gave
PostgreSQL's answer for every pair of document and scalar measured, on SQLite 3.40, 3.46 and 3.54.

**MariaDB also searches an array inside the array**, which PostgreSQL and SQLite do not: there
`[["php"]]` holds `'php'`, and `[{"a": 1, "b": 2}]` holds what `{"a": 1}` would.

[↑ Back to top](#)

## Keys, and how a document spells them

**A key is written in the path as a JSON string**, with nothing escaped that need not be, and a key
that holds a quote or a backslash reads as it is:

```php
$data->path("it's", 'say "hi"');
// MariaDB: JSON_EXTRACT(`data`, '$."it''s"."say \\"hi\\""')
// PostgreSQL: (CAST("data" AS JSONB) -> 'it''s' -> 'say "hi"')
// SQLite: UnsupportedFeatureException: SQLite 3.46 and earlier find no JSON key that holds a double quote, so the SQLite dialect refuses one.
```

**MariaDB and SQLite 3.40 find a key only as the document spells it**, escapes included. PHP's
`json_encode()` writes `é` as `\u00e9` and `/` as `\/` unless it is told not to, so a key that holds
either is not found in a document it encoded with its defaults. Encode a document with
`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, which is how the path writes its keys:

```php
json_encode(['é/ü' => 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// {"é/ü":1}
```

MariaDB's `JSON_VALUE()`, `JSON_QUERY()` and `JSON_EXISTS()` would decode such a key, but
`JSON_EXTRACT()` does not, on any version from 10.4 to 13.1, and the dialect reads every path with
it, so that one key is found or missed alike wherever it is read. SQLite decodes the key from 3.46,
and PostgreSQL always. A key that is not valid UTF-8 is refused on every dialect.

[↑ Back to top](#)

## What each engine makes of a document

**The SQL is portable; what each engine makes of the document is its own.** Measured on MariaDB
10.4 to 13.1, PostgreSQL 17 and SQLite 3.40, 3.46 and 3.54:

| Case | MariaDB | PostgreSQL | SQLite |
|------|---------|------------|--------|
| The text of an object or an array at a path | `{"k": "v", "n": [1, 2]}` | `{"k": "v", "n": [1, 2]}`, its keys reordered | `{"k":"v","n":[1,2]}` |
| The text of the document itself, an object or an array | as it is stored | as `jsonb` writes it | as it is stored |
| The text of the number `1e2` | `1e2` | `100` | `1e2` |
| An object that repeats a key | the first value | the last value | the first value |
| Index 0 on a scalar | the scalar | the scalar | NULL |
| Index 0 on an object | the object | NULL | NULL |
| A document that is not valid JSON | no error, and an answer not to rely on | an error | an error |
| A search or a key test, projected | `1` or `0` | `true` or `false` | `1` or `0` |

PostgreSQL orders an object's keys by their length, then by their bytes. **The answers part only where
a document is not what its reads expect**: an index on a value that is not an array, a key given
twice, text that is not JSON. MariaDB's `JSON` type is text that the server checks, and SQLite keeps
JSON as text, the type the DDL's `Json` gives it, so a column of either can hold a document that
only a read finds wrong.

[↑ Back to top](#)

## Indexes on PostgreSQL

**An index serves a read where it indexes the same expression.** On a `jsonb` column, which
[`DataType::Jsonb`](ddl.md#data-types) declares, the cast vanishes, so an index on `(doc ->> 'name')` serves `text()` at that key, and a GIN index on
`(doc -> 'tags')` serves `Expr::jsonContains()` at that path, a bound scalar included. On a `json`
column the index takes the cast as the read writes it, `((CAST(doc AS JSONB) ->> 'name'))`, which
PostgreSQL accepts, the cast being immutable. Both were measured with PostgreSQL's planner choosing
the index.

[↑ Back to top](#)
