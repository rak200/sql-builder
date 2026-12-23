<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

use Rak200\SqlBuilder\Ddl\Index;

/**
 * The structure an index is built as, which {@see Index::using()} names.
 *
 * Each case is PostgreSQL's access method of that name, written as `USING` takes it. PostgreSQL builds
 * every one of them. MariaDB builds an InnoDB index as a B-tree, and SQLite builds every index as one,
 * so their dialects refuse the others.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum IndexMethod: string
{
    /** A B-tree, the structure every engine builds by default: ordered, for equality, ranges and sorting. */
    case BTree = 'BTREE';

    /** A hash of each key, for equality alone. */
    case Hash = 'HASH';

    /** GiST, a balanced tree over operators a type defines, such as those of geometry and ranges. */
    case Gist = 'GIST';

    /** SP-GiST, a tree that partitions its space, such as a quadtree or a radix tree. */
    case SpGist = 'SPGIST';

    /** GIN, an inverted index of the elements of each value, such as those of an array or a `jsonb`. */
    case Gin = 'GIN';

    /** BRIN, a summary of each range of a table's blocks, for a large table stored in the key's order. */
    case Brin = 'BRIN';
}
