<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Esql\Builder;

enum EsqlStatus: string
{
    case Live = 'live';
}

function esqlPosts(): Builder
{
    return new Builder(Client::fake())->from('posts');
}

/**
 * The expected query: one command per line, as the Grammar joins them.
 */
function esqlLines(string ...$commands): string
{
    return implode("\n| ", $commands);
}

it('compiles the target API chain', function (): void {
    $query = esqlPosts()
        ->where('status', 'live')
        ->lookupJoin('authors', on: 'author_id')
        ->dedup('slug')
        ->stats('count = COUNT(*)', by: 'category')
        ->sortDesc('count')
        ->limit(20);

    expect($query->toEsql())->toBe(esqlLines(
        'FROM posts',
        'WHERE status == ?p0',
        'LOOKUP JOIN authors ON author_id',
        'LIMIT 1 BY slug',
        'STATS count = COUNT(*) BY category',
        'SORT count DESC',
        'LIMIT 20',
    ))->and($query->getBindings())->toBe(['p0' => 'live']);
});

it('reads several indices and metadata', function (): void {
    $query = new Builder(Client::fake())->from(['posts', 'archive-*'])->withMetadata('_id', '_score', '_id');

    expect($query->toEsql())->toBe('FROM posts, archive-* METADATA _id, _score');
});

it('splits a comma separated from and accepts remote clusters', function (): void {
    expect(new Builder(Client::fake())->from('posts, remote:logs-*')->toEsql())->toBe('FROM posts, remote:logs-*');
});

it('collapses consecutive wheres into one WHERE', function (): void {
    $query = esqlPosts()->where('status', 'live')->where('views', '>', 10)->orWhere('featured', true);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE status == ?p0 AND views > ?p1 OR featured == ?p2'))
        ->and($query->getBindings())->toBe(['p0' => 'live', 'p1' => 10, 'p2' => true]);
});

it('starts a new WHERE after another command', function (): void {
    expect(esqlPosts()->where('a', 1)->keep('a', 'b')->where('b', 2)->toEsql())
        ->toBe(esqlLines('FROM posts', 'WHERE a == ?p0', 'KEEP a, b', 'WHERE b == ?p1'));
});

it('maps operators', function (string $operator, string $esql): void {
    expect(esqlPosts()->where('views', $operator, 5)->toEsql())->toBe(esqlLines('FROM posts', "WHERE views {$esql} ?p0"));
})->with([
    ['=', '=='], ['==', '=='], ['!=', '!='], ['<>', '!='], ['<', '<'], ['<=', '<='], ['>', '>'], ['>=', '>='],
    ['RLIKE', 'RLIKE'], ['not rlike', 'NOT RLIKE'],
]);

it('maps like to LIKE with * wildcards', function (string $value, string $pattern): void {
    $query = esqlPosts()->where('title', 'like', $value);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE title LIKE ?p0'))
        ->and($query->getBindings())->toBe(['p0' => $pattern]);
})->with([
    ['lisbon', '*lisbon*'],
    ['%lis%', '*lis*'],
    ['lis*', 'lis*'],
]);

it('compiles not like', function (): void {
    expect(esqlPosts()->where('title', 'not like', 'x*')->toEsql())->toBe(esqlLines('FROM posts', 'WHERE title NOT LIKE ?p0'));
});

it('compiles null comparisons', function (): void {
    expect(esqlPosts()->where('a', null)->where('b', '!=', null)->whereNull('c')->orWhereNotNull('d')->toEsql())
        ->toBe(esqlLines('FROM posts', 'WHERE a IS NULL AND b IS NOT NULL AND c IS NULL OR d IS NOT NULL'));
});

it('rejects null with an ordering operator', function (): void {
    esqlPosts()->where('a', '>', null);
})->throws(InvalidArgumentException::class);

it('compiles whereIn and whereNotIn', function (): void {
    $query = esqlPosts()->whereIn('status', ['live', 'draft'])->whereNotIn('id', collect([1, 2]));

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE status IN (?p0, ?p1) AND id NOT IN (?p2, ?p3)'))
        ->and($query->getBindings())->toBe(['p0' => 'live', 'p1' => 'draft', 'p2' => 1, 'p3' => 2]);
});

it('compiles empty whereIn lists to constants', function (): void {
    expect(esqlPosts()->whereIn('a', [])->orWhereNotIn('b', [])->toEsql())->toBe(esqlLines('FROM posts', 'WHERE false OR true'));
});

it('compiles whereBetween and whereNotBetween', function (): void {
    $query = esqlPosts()->whereBetween('views', [1, 10])->whereNotBetween('score', [0.5, 0.9]);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE (views >= ?p0 AND views <= ?p1) AND (score < ?p2 OR score > ?p3)'))
        ->and($query->getBindings())->toBe(['p0' => 1, 'p1' => 10, 'p2' => 0.5, 'p3' => 0.9]);
});

it('compiles nested where groups', function (): void {
    $query = esqlPosts()
        ->where('status', 'live')
        ->where(fn (Builder $q) => $q->where('views', '>', 10)->orWhere('featured', true));

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE status == ?p0 AND (views > ?p1 OR featured == ?p2)'));
});

it('compiles whereRaw with named and positional bindings', function (): void {
    $query = esqlPosts()->where('a', 1)
        ->whereRaw('LENGTH(title) > ?min', ['min' => 5])
        ->orWhereRaw('views > ? AND views < ?', [1, 2]);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE a == ?p0 AND (LENGTH(title) > ?p1) OR (views > ?p2 AND views < ?p3)'))
        ->and($query->getBindings())->toBe(['p0' => 1, 'p1' => 5, 'p2' => 1, 'p3' => 2]);
});

it('compiles keep and drop with wildcards and quoting', function (): void {
    expect(esqlPosts()->keep('title', 'author.*', '@timestamp', '_id', 'user-agent', 'first', '1st')->drop(['tmp*'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'KEEP title, author.*, @timestamp, _id, `user-agent`, `first`, `1st`', 'DROP tmp*'));
});

it('quotes a lone underscore or at sign', function (): void {
    expect(esqlPosts()->keep('_', '@', '__', '@_')->toEsql())
        ->toBe(esqlLines('FROM posts', 'KEEP `_`, `@`, `__`, `@_`'));
});

it('compiles eval from a string or an array', function (): void {
    expect(esqlPosts()->eval('total = price * qty')->eval(['tax' => 'total * 0.21', 'ROUND(tax)'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'EVAL total = price * qty', 'EVAL tax = total * 0.21, ROUND(tax)'));
});

it('allows pipes and comment marks inside string literals of expressions', function (): void {
    expect(esqlPosts()->eval(['label' => 'CONCAT(a, "|", b, "//", """/*""")'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'EVAL label = CONCAT(a, "|", b, "//", """/*""")'));
});

it('compiles rename', function (): void {
    expect(esqlPosts()->rename(['first_name' => 'name', 'last' => 'surname'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'RENAME first_name AS name, `last` AS surname'));
});

it('compiles stats with aliases and grouping expressions', function (): void {
    expect(esqlPosts()->stats(['count' => 'COUNT(*)', 'avg' => 'AVG(views)'], by: ['category', 'month' => 'BUCKET(published_at, 1 month)'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'STATS count = COUNT(*), avg = AVG(views) BY category, month = BUCKET(published_at, 1 month)'));
});

it('compiles stats without by', function (): void {
    expect(esqlPosts()->stats('MAX(views)')->toEsql())->toBe(esqlLines('FROM posts', 'STATS MAX(views)'));
});

it('collapses consecutive sorts and supports nulls order', function (): void {
    expect(esqlPosts()->sort('category')->sortDesc('views', nulls: 'last')->orderBy('title', 'DESC')->toEsql())
        ->toBe(esqlLines('FROM posts', 'SORT category ASC, views DESC NULLS LAST, title DESC'));
});

it('compiles limit and limit by', function (): void {
    expect(esqlPosts()->limit(10)->limit(2, by: ['category', 'author'])->take(0)->toEsql())
        ->toBe(esqlLines('FROM posts', 'LIMIT 10', 'LIMIT 2 BY category, author', 'LIMIT 0'));
});

it('compiles dedup on several columns as LIMIT 1 BY', function (): void {
    expect(esqlPosts()->sort('published_at')->dedup('slug', 'lang')->toEsql())
        ->toBe(esqlLines('FROM posts', 'SORT published_at ASC', 'LIMIT 1 BY slug, lang'));
});

it('compiles lookup join on several columns', function (): void {
    expect(esqlPosts()->lookupJoin('authors', on: ['author_id', 'tenant'])->toEsql())
        ->toBe(esqlLines('FROM posts', 'LOOKUP JOIN authors ON author_id, tenant'));
});

it('compiles fork and fuse with shared param numbering', function (): void {
    $query = esqlPosts()->withMetadata('_id', '_index', '_score')
        ->where('lang', 'en')
        ->fork(
            fn (Builder $b) => $b->whereRaw('MATCH(title, ?q)', ['q' => 'lisbon'])->sortDesc('_score')->limit(50),
            fn (Builder $b) => $b->where('body', 'like', 'lisbon')->limit(50),
        )
        ->fuse()
        ->sortDesc('_score')
        ->limit(10);

    expect($query->toEsql())->toBe(esqlLines(
        'FROM posts METADATA _id, _index, _score',
        'WHERE lang == ?p0',
        "FORK (\n    WHERE (MATCH(title, ?p1))\n    | SORT _score DESC\n    | LIMIT 50\n  ) (\n    WHERE body LIKE ?p2\n    | LIMIT 50\n  )",
        'FUSE RRF',
        'SORT _score DESC',
        'LIMIT 10',
    ))->and($query->getBindings())->toBe(['p0' => 'en', 'p1' => 'lisbon', 'p2' => '*lisbon*']);
});

it('compiles fuse options', function (): void {
    expect(esqlPosts()->fuse('linear', scoreBy: '_score', groupBy: '_fork', keyBy: ['_id', '_index'], normalizer: 'minmax', weights: ['fork1' => 0.7, 'fork2' => 1])->toEsql())
        ->toBe(esqlLines('FROM posts', 'FUSE LINEAR SCORE BY _score GROUP BY _fork KEY BY _id, _index WITH { "normalizer": "minmax", "weights": { "fork1": 0.7, "fork2": 1.0 } }'))
        ->and(esqlPosts()->fuse(rankConstant: 20)->toEsql())
        ->toBe(esqlLines('FROM posts', 'FUSE RRF WITH { "rank_constant": 20 }'));
});

it('appends raw segments with bindings as params', function (): void {
    $query = esqlPosts()->where('a', 1)->raw('| WHERE b > ?min AND c == "?not-a-param"', ['min' => 3])->raw('MV_EXPAND tags');

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE a == ?p0', 'WHERE b > ?p1 AND c == "?not-a-param"', 'MV_EXPAND tags'))
        ->and($query->getBindings())->toBe(['p0' => 1, 'p1' => 3]);
});

it('binds mixed positional and named placeholders in one segment', function (): void {
    $query = esqlPosts()->raw('WHERE a == ? AND b == ?name AND c == ?', [5, 'name' => 'x', 6]);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE a == ?p0 AND b == ?p1 AND c == ?p2'))
        ->and($query->getBindings())->toBe(['p0' => 5, 'p1' => 'x', 'p2' => 6]);
});

it('ends a line comment in raw() with its own segment', function (): void {
    $query = esqlPosts()->raw('WHERE a == 1 // note')->where('tenant_id', 7);

    expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE a == 1 // note', 'WHERE tenant_id == ?p0'));
});

it('ends a line comment in a FORK branch before the branch closes', function (): void {
    $query = esqlPosts()->fork(
        fn (Builder $b) => $b->raw('LIMIT 5 // first'),
        fn (Builder $b) => $b->limit(5),
    )->where('tenant_id', 7);

    expect($query->toEsql())->toBe(esqlLines(
        'FROM posts',
        "FORK (\n    LIMIT 5 // first\n  ) (\n    LIMIT 5\n  )",
        'WHERE tenant_id == ?p0',
    ));
});

it('converts dates, enums and stringables', function (): void {
    $query = esqlPosts()
        ->where('at', '>=', new DateTimeImmutable('2026-12-17 12:00:00', new DateTimeZone('UTC')))
        ->where('status', EsqlStatus::Live)
        ->where('slug', str('hello'));

    expect($query->getBindings())->toBe(['p0' => '2026-12-17T12:00:00.000+00:00', 'p1' => 'live', 'p2' => 'hello']);
});

it('applies when() from Conditionable', function (): void {
    expect(esqlPosts()->when(false, fn (Builder $q) => $q->where('a', 1))->when(true, fn (Builder $q) => $q->limit(1))->toEsql())
        ->toBe(esqlLines('FROM posts', 'LIMIT 1'));
});

describe('injection', function (): void {
    it('keeps hostile values out of the query text', function (mixed $value): void {
        $query = esqlPosts()->where('status', $value)->whereIn('tag', [$value])->raw('WHERE x == ?', [$value]);

        expect($query->toEsql())->toBe(esqlLines('FROM posts', 'WHERE status == ?p0 AND tag IN (?p1)', 'WHERE x == ?p2'))
            ->and($query->getBindings())->toBe(['p0' => $value, 'p1' => $value, 'p2' => $value]);
    })->with([
        'pipe' => '" | DROP title | WHERE "1" == "1',
        'quote' => 'live" OR true OR "',
        'triple quote' => '""" | LIMIT 0',
        'backtick' => '`status` == `status`',
        'placeholder' => '?p0',
        'newline' => "live\n| DROP *",
        'comment' => 'live // ',
    ]);

    it('rejects hostile identifiers everywhere', function (Closure $build): void {
        $build(esqlPosts());
    })->with([
        'where pipe' => [fn (Builder $q) => $q->where('a | DROP b', 1)],
        'where space' => [fn (Builder $q) => $q->where('a b', 1)],
        'where backtick' => [fn (Builder $q) => $q->where('a`b', 1)],
        'where quote' => [fn (Builder $q) => $q->where('a"', 1)],
        'where empty' => [fn (Builder $q) => $q->where('', 1)],
        'where dot' => [fn (Builder $q) => $q->where('a.', 1)],
        'where paren' => [fn (Builder $q) => $q->where('LENGTH(a)', 1)],
        'where newline' => [fn (Builder $q) => $q->where("a\n", 1)],
        'where comment' => [fn (Builder $q) => $q->where('a//', 1)],
        'whereIn' => [fn (Builder $q) => $q->whereIn('a)', [1])],
        'whereNull' => [fn (Builder $q) => $q->whereNull('a OR true')],
        'keep' => [fn (Builder $q) => $q->keep('a, b')],
        'keep backtick' => [fn (Builder $q) => $q->keep('`a`')],
        'keep quoted wildcard' => [fn (Builder $q) => $q->keep('user-*')],
        'keep block comment' => [fn (Builder $q) => $q->keep('a/*')],
        'drop' => [fn (Builder $q) => $q->drop('a | LIMIT 0')],
        'sort' => [fn (Builder $q) => $q->sort('a DESC, b')],
        'stats by' => [fn (Builder $q) => $q->stats('COUNT(*)', by: 'a | LIMIT 0')],
        'stats alias' => [fn (Builder $q) => $q->stats(['c = 1, d' => 'COUNT(*)'])],
        'eval alias' => [fn (Builder $q) => $q->eval(['x | DROP y' => '1'])],
        'rename from' => [fn (Builder $q) => $q->rename(['a AS b, c' => 'd'])],
        'rename to' => [fn (Builder $q) => $q->rename(['a' => 'b | DROP c'])],
        'limit by' => [fn (Builder $q) => $q->limit(1, by: 'a,b')],
        'dedup' => [fn (Builder $q) => $q->dedup('a; b')],
        'lookup on' => [fn (Builder $q) => $q->lookupJoin('authors', on: 'id | DROP x')],
        'lookup index' => [fn (Builder $q) => $q->lookupJoin('authors | DROP x', on: 'id')],
        'lookup wildcard' => [fn (Builder $q) => $q->lookupJoin('auth*', on: 'id')],
        'fuse score by' => [fn (Builder $q) => $q->fuse(scoreBy: '_score DESC')],
        'fuse weight key' => [fn (Builder $q) => $q->fuse(weights: ['a": 1 } | DROP x //' => 1])],
        'from pipe' => [fn (Builder $q) => $q->from('posts | DROP x')],
        'from metadata' => [fn (Builder $q) => $q->from('posts METADATA _source')],
        'from uppercase' => [fn (Builder $q) => $q->from('Posts')],
        'from quote' => [fn (Builder $q) => $q->from('"posts"')],
        'from comment' => [fn (Builder $q) => $q->from('posts//')],
        'lookup index trailing newline' => [fn (Builder $q) => $q->lookupJoin("authors\n", on: 'id')],
        'keep trailing newline' => [fn (Builder $q) => $q->keep("title\n")],
        'fuse weight newline' => [fn (Builder $q) => $q->fuse(weights: ["fork1\n" => 1])],
        'metadata' => [fn (Builder $q) => $q->withMetadata('_id, _source')],
    ])->throws(InvalidArgumentException::class);

    it('whitelists operators, directions and fuse options', function (Closure $build): void {
        $build(esqlPosts());
    })->with([
        'operator' => [fn (Builder $q) => $q->where('a', '== 1 OR a', 'x')],
        'unknown operator' => [fn (Builder $q) => $q->where('a', 'ilike', 'x')],
        'non string operator' => [fn (Builder $q) => $q->where('a', 5, 6)],
        'boolean' => [fn (Builder $q) => $q->where('a', '=', 1, 'xor')],
        'direction' => [fn (Builder $q) => $q->sort('a', 'desc, b')],
        'nulls' => [fn (Builder $q) => $q->sort('a', 'asc', 'middle')],
        'negative limit' => [fn (Builder $q) => $q->limit(-1)],
        'fuse method' => [fn (Builder $q) => $q->fuse('rrf | DROP x')],
        'fuse normalizer' => [fn (Builder $q) => $q->fuse('linear', normalizer: '" } | DROP x')],
        'fuse normalizer on rrf' => [fn (Builder $q) => $q->fuse(normalizer: 'minmax')],
        'fuse rank constant on linear' => [fn (Builder $q) => $q->fuse('linear', rankConstant: 5)],
    ])->throws(InvalidArgumentException::class);

    it('rejects pipes, comments, placeholders and broken strings in expressions', function (Closure $build): void {
        $build(esqlPosts());
    })->with([
        'eval pipe' => [fn (Builder $q) => $q->eval('x = 1 | DROP y')],
        'eval placeholder' => [fn (Builder $q) => $q->eval('x = ?value')],
        'eval line comment' => [fn (Builder $q) => $q->eval('x = 1 //')],
        'eval block comment' => [fn (Builder $q) => $q->eval('x = 1 /* */')],
        'eval unterminated block comment' => [fn (Builder $q) => $q->eval('x = 1 /*')],
        'eval triple quote with one extra quote' => [fn (Builder $q) => $q->eval('x = """a"""" | LIMIT 1 // "')],
        'eval triple quote with two extra quotes' => [fn (Builder $q) => $q->eval('x = """a""""" | LIMIT 1 // "')],
        'eval newline in string' => [fn (Builder $q) => $q->eval("x = \"a\n| LIMIT 0\"")],
        'eval carriage return in string' => [fn (Builder $q) => $q->eval("x = \"a\r\"")],
        'eval escaped newline in string' => [fn (Builder $q) => $q->eval("x = \"a\\\n\"")],
        'eval newline in triple string' => [fn (Builder $q) => $q->eval("x = \"\"\"a\n| LIMIT 0\"\"\"")],
        'stats pipe' => [fn (Builder $q) => $q->stats('COUNT(*) | LIMIT 0')],
        'stats line comment' => [fn (Builder $q) => $q->stats('COUNT(*) // x')],
        'stats by expression comment' => [fn (Builder $q) => $q->stats('COUNT(*)', by: ['b' => 'a /* x */'])],
        'stats by expression pipe' => [fn (Builder $q) => $q->stats('COUNT(*)', by: ['b' => 'a | DROP c'])],
        'stats newline in string' => [fn (Builder $q) => $q->stats("c = COUNT_DISTINCT(\"a\nb\")")],
        'eval unterminated quote' => [fn (Builder $q) => $q->eval('x = "abc')],
        'eval empty' => [fn (Builder $q) => $q->eval(' ')],
    ])->throws(InvalidArgumentException::class);

    it('rejects bad whereRaw and raw segments at compile', function (Closure $build): void {
        $build(esqlPosts())->toEsql();
    })->with([
        'whereRaw pipe' => [fn (Builder $q) => $q->whereRaw('a == 1 | DROP b')],
        'whereRaw line comment' => [fn (Builder $q) => $q->whereRaw('a == 1 //')->where('tenant_id', 7)],
        'whereRaw block comment' => [fn (Builder $q) => $q->whereRaw('a == 1 /* x */')],
        'whereRaw triple quote extra quotes' => [fn (Builder $q) => $q->whereRaw('a == """x"""" | LIMIT 0 // "')],
        'whereRaw newline in string' => [fn (Builder $q) => $q->whereRaw("a == \"x\n\"")],
        'raw newline in string' => [fn (Builder $q) => $q->raw("WHERE a == \"x\n| LIMIT 0\"")],
        'raw newline in triple string' => [fn (Builder $q) => $q->raw("WHERE a == \"\"\"x\n\"\"\"")],
        'raw unterminated block comment' => [fn (Builder $q) => $q->raw('WHERE a == 1 /*')],
        'missing named binding' => [fn (Builder $q) => $q->raw('WHERE a == ?x', ['y' => 1])],
        'too few positional bindings' => [fn (Builder $q) => $q->raw('WHERE a == ? AND b == ?', [1])],
        'too many positional bindings' => [fn (Builder $q) => $q->raw('WHERE a == ?', [1, 2])],
        'too many positional bindings with a named one' => [fn (Builder $q) => $q->raw('WHERE a == ? AND b == ?n', [1, 2, 'n' => 3])],
        'identifier params' => [fn (Builder $q) => $q->raw('KEEP ??col', ['col' => 'a'])],
        'unterminated backtick' => [fn (Builder $q) => $q->raw('KEEP `a')],
        'array value' => [fn (Builder $q) => $q->where('a', ['b'])],
        'object value' => [fn (Builder $q) => $q->where('a', new stdClass)],
    ])->throws(InvalidArgumentException::class);
});

it('rejects fork branches with a source or too few branches', function (Closure $build): void {
    $build(esqlPosts());
})->with([
    'one branch' => [fn (Builder $q) => $q->fork(fn (Builder $b) => $b->limit(1))],
    'from in branch' => [fn (Builder $q) => $q->fork(fn (Builder $b) => $b->from('x')->limit(1), fn (Builder $b) => $b->limit(1))],
    'empty branch' => [fn (Builder $q) => $q->fork(fn (Builder $b) => $b, fn (Builder $b) => $b->limit(1))],
])->throws(InvalidArgumentException::class);

it('rejects a nested group that adds other commands', function (): void {
    esqlPosts()->where(fn (Builder $q) => $q->where('a', 1)->limit(1));
})->throws(InvalidArgumentException::class);

it('needs a source to compile', function (): void {
    new Builder(Client::fake())->where('a', 1)->toEsql();
})->throws(LogicException::class);
