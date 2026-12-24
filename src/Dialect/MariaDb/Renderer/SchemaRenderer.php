<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SchemaRenderer as BaseSchemaRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB Schema renderer, which always refuses.
 *
 * MariaDB has no schemas inside a database — `SCHEMA` is an alias for `DATABASE` — and this dialect
 * creates, drops and renames no database. A schema is honoured in a table's name alone, which
 * {@see MariaDbDialect::resolveTableName()} writes as {@see SchemaNames} says: under the schema as a
 * prefix, or in the database of its name.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SchemaRenderer extends BaseSchemaRenderer
{
    protected function renderCreate(Schema $component): string
    {
        throw new UnsupportedFeatureException(
            'MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, and this dialect creates none. '
            . "The schema in a table's name is a prefix of it, which takes no statement, "
            . 'or with SchemaNames::Database a database, which has to be there already.'
        );
    }

    protected function renderDrop(Schema $component): string
    {
        throw new UnsupportedFeatureException(
            'MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, which it drops with every table in it, '
            . "and this dialect drops none. Drop the schema's tables instead."
        );
    }

    protected function renderAlter(Schema $component): string
    {
        throw new UnsupportedFeatureException(
            'MariaDB has no schemas inside a database: SCHEMA is its alias for DATABASE, and no statement renames one. '
            . "Rename the schema's tables instead, each with a new name in the other schema."
        );
    }
}
