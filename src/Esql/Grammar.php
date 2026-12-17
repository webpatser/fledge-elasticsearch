<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Esql;

use InvalidArgumentException;

/**
 * Compiles an ES|QL Builder into a query string plus its named params.
 *
 * This is the query-injection boundary: values never reach the query text,
 * each one becomes a named param (`?p0`, `?p1`, ...) in the params array.
 * Identifiers (columns, aliases, indices) are checked against a strict
 * pattern and backtick-quoted when ES|QL needs it; operators, directions and
 * FUSE options are whitelisted. Expressions given to eval(), stats() and
 * whereRaw() are developer code (like selectRaw()) and may not start a new
 * pipe command or carry placeholders; raw() is the one escape hatch, and its
 * bindings are params as well.
 */
final class Grammar
{
    /**
     * Where operators as written by the caller => their ES|QL form.
     */
    public const array OPERATORS = [
        '=' => '==',
        '==' => '==',
        '!=' => '!=',
        '<>' => '!=',
        '<' => '<',
        '<=' => '<=',
        '>' => '>',
        '>=' => '>=',
        'like' => 'LIKE',
        'not like' => 'NOT LIKE',
        'rlike' => 'RLIKE',
        'not rlike' => 'NOT RLIKE',
    ];

    /**
     * Metadata fields FROM ... METADATA accepts.
     */
    public const array METADATA = ['_id', '_index', '_score', '_version', '_source', '_ignored', '_index_mode'];

    /**
     * ES|QL keywords; a name segment equal to one of these is backtick-quoted.
     */
    private const array KEYWORDS = [
        'and', 'as', 'asc', 'by', 'change_point', 'completion', 'dedup', 'desc', 'dissect', 'drop', 'enrich',
        'eval', 'false', 'first', 'fork', 'from', 'fuse', 'grok', 'in', 'inline', 'is', 'join', 'keep',
        'last', 'like', 'limit', 'lookup', 'metadata', 'mv_expand', 'not', 'null', 'nulls', 'on', 'or',
        'rename', 'rerank', 'rlike', 'row', 'sample', 'show', 'sort', 'stats', 'true', 'where', 'with',
        'explain', 'info', 'set', 'ts', 'promql', 'insist', 'inlinestats', 'functions', 'metrics',
    ];

    /**
     * One name segment: letters, digits, `_`, `@` and `-`.
     */
    private const string SEGMENT = '[A-Za-z0-9_@\-]+';

    /**
     * Names that need no quoting, per segment: a letter then letters, digits or `_`;
     * or a run of `_`/`@` followed by at least one letter or digit (`_id`, `@timestamp`).
     */
    private const string BARE = '/^(?:[A-Za-z][A-Za-z0-9_]*|[_@]+[A-Za-z0-9][A-Za-z0-9_]*)(?:\.(?:[A-Za-z][A-Za-z0-9_]*|[_@]+[A-Za-z0-9][A-Za-z0-9_]*))*$/D';

    /**
     * Index names and patterns, optionally behind a remote cluster (`cluster:index`).
     */
    private const string INDEX = '/^(?:[A-Za-z0-9_*\-]+:)?-?[a-z0-9_*.][a-z0-9_.*+\-]*$/D';

    /**
     * @var array<string, mixed>
     */
    private array $bindings = [];

    /**
     * Compile a builder: the ES|QL string and its named params.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function compile(Builder $builder): array
    {
        $this->bindings = [];

        $from = $builder->from;

        if ($from === []) {
            throw new \LogicException('An ES|QL query needs a source: call from() first.');
        }

        $source = 'FROM '.implode(', ', array_map(self::index(...), $from));

        if ($builder->metadata !== []) {
            $source .= ' METADATA '.implode(', ', $builder->metadata);
        }

        // One command per line, so a line comment in a raw() segment ends with its segment.
        $query = implode("\n| ", [$source, ...$this->commands($builder->commands)]);

        return [$query, $this->bindings];
    }

    /**
     * Validate a column or alias and backtick-quote it when ES|QL needs it.
     * Wildcards (`first*`) are only allowed where $wildcard is true (KEEP, DROP).
     *
     * @throws InvalidArgumentException
     */
    public static function column(string $name, bool $wildcard = false): string
    {
        $segment = $wildcard ? '[A-Za-z0-9_@\-*]+' : self::SEGMENT;

        if (preg_match('/^'.$segment.'(?:\.'.$segment.')*$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ES|QL identifier [%s].', $name));
        }

        $needsQuoting = preg_match(self::BARE, str_replace('*', 'x', $name)) !== 1
            || array_any(explode('.', $name), static fn (string $part): bool => in_array(strtolower($part), self::KEYWORDS, true));

        if (! $needsQuoting) {
            return $name;
        }

        if ($wildcard && str_contains($name, '*')) {
            throw new InvalidArgumentException(sprintf('The ES|QL pattern [%s] would need quoting, which disables its wildcard.', $name));
        }

        return '`'.$name.'`';
    }

    /**
     * Validate an index name or pattern (`posts`, `logs-*`, `remote:posts`).
     *
     * @throws InvalidArgumentException
     */
    public static function index(string $index): string
    {
        if (preg_match(self::INDEX, $index) !== 1 || trim($index, '.') === '') {
            throw new InvalidArgumentException(sprintf('Invalid ES|QL index [%s].', $index));
        }

        return $index;
    }

    /**
     * Normalize and whitelist a where operator.
     *
     * @throws InvalidArgumentException
     */
    public static function operator(string $operator): string
    {
        $normalized = strtolower(preg_replace('/\s+/', ' ', trim($operator)) ?? '');

        return array_key_exists($normalized, self::OPERATORS)
            ? $normalized
            : throw new InvalidArgumentException(sprintf('Unsupported ES|QL operator [%s].', $operator));
    }

    /**
     * Whitelist a sort direction.
     *
     * @throws InvalidArgumentException
     */
    public static function direction(string $direction): string
    {
        $upper = strtoupper(trim($direction));

        return in_array($upper, ['ASC', 'DESC'], true)
            ? $upper
            : throw new InvalidArgumentException(sprintf('Unsupported ES|QL sort direction [%s].', $direction));
    }

    /**
     * Check a developer expression (eval, stats, whereRaw): it may not start a
     * new pipe command and may not carry placeholders (bind values via where()
     * or raw()).
     *
     * @throws InvalidArgumentException
     */
    public static function expression(string $expression): string
    {
        $expression = trim($expression);

        if ($expression === '') {
            throw new InvalidArgumentException('An ES|QL expression cannot be empty.');
        }

        [$pipes, $placeholders, $comments] = self::scan($expression);

        if ($pipes !== []) {
            throw new InvalidArgumentException(sprintf('An ES|QL expression cannot contain a pipe: [%s]. Chain builder methods or use raw().', $expression));
        }

        if ($comments !== []) {
            throw new InvalidArgumentException(sprintf('An ES|QL expression cannot contain a comment: [%s].', $expression));
        }

        if ($placeholders !== []) {
            throw new InvalidArgumentException(sprintf('An ES|QL expression cannot contain placeholders: [%s]. Use whereRaw() or raw() with bindings.', $expression));
        }

        return $expression;
    }

    /**
     * Turn one value into a named param and return its placeholder.
     */
    public function bind(mixed $value): string
    {
        $name = 'p'.count($this->bindings);
        $this->bindings[$name] = self::value($value);

        return '?'.$name;
    }

    /**
     * @param  list<array<string, mixed>>  $commands
     * @return list<string>
     */
    private function commands(array $commands): array
    {
        return array_map($this->command(...), $commands);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    private function command(array $command): string
    {
        return match ($command['type']) {
            'where' => 'WHERE '.$this->wheres($command['wheres']),
            'keep' => 'KEEP '.implode(', ', array_map(static fn (string $c): string => self::column($c, true), $command['columns'])),
            'drop' => 'DROP '.implode(', ', array_map(static fn (string $c): string => self::column($c, true), $command['columns'])),
            'eval' => 'EVAL '.$this->fields($command['fields']),
            'rename' => 'RENAME '.implode(', ', array_map(
                static fn (array $pair): string => self::column($pair[0]).' AS '.self::column($pair[1]),
                $command['pairs'],
            )),
            'stats' => 'STATS '.$this->fields($command['aggregations'])
                .($command['by'] === [] ? '' : ' BY '.$this->fields($command['by'])),
            'sort' => 'SORT '.implode(', ', array_map(
                static fn (array $order): string => self::column($order['column']).' '.$order['direction']
                    .($order['nulls'] === null ? '' : ' NULLS '.$order['nulls']),
                $command['orders'],
            )),
            'limit' => 'LIMIT '.$command['count']
                .($command['by'] === [] ? '' : ' BY '.implode(', ', array_map(self::column(...), $command['by']))),
            'lookup_join' => 'LOOKUP JOIN '.self::index($command['index']).' ON '.implode(', ', array_map(self::column(...), $command['on'])),
            'fork' => 'FORK '.implode(' ', array_map(
                fn (Builder $branch): string => "(\n    ".implode("\n    | ", $this->commands($branch->commands))."\n  )",
                $command['branches'],
            )),
            'fuse' => $this->fuse($command),
            'raw' => $this->placeholders($command['segment'], $command['bindings']),
            default => throw new \LogicException(sprintf('Unknown ES|QL command [%s].', $command['type'])),
        };
    }

    /**
     * `alias = expression` or a bare expression or column, comma separated.
     *
     * @param  list<array{alias: string|null, expression: string, column?: bool}>  $fields
     */
    private function fields(array $fields): string
    {
        return implode(', ', array_map(
            static fn (array $field): string => match (true) {
                $field['column'] ?? false => self::column($field['expression']),
                $field['alias'] === null => self::expression($field['expression']),
                default => self::column($field['alias']).' = '.self::expression($field['expression']),
            },
            $fields,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $wheres
     */
    private function wheres(array $wheres): string
    {
        $sql = '';

        foreach ($wheres as $i => $where) {
            $clause = $this->where($where);
            $sql .= $i === 0 ? $clause : ' '.strtoupper($where['boolean']).' '.$clause;
        }

        return $sql;
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function where(array $where): string
    {
        return match ($where['type']) {
            'basic' => $this->basicWhere($where),
            'null' => self::column($where['column']).($where['not'] ? ' IS NOT NULL' : ' IS NULL'),
            'in' => $this->inWhere($where),
            'between' => sprintf(
                $where['not'] ? '(%1$s < %2$s OR %1$s > %3$s)' : '(%1$s >= %2$s AND %1$s <= %3$s)',
                self::column($where['column']),
                $this->bind($where['values'][0]),
                $this->bind($where['values'][1]),
            ),
            'nested' => '('.$this->wheres($where['wheres']).')',
            'raw' => '('.$this->placeholders($where['expression'], $where['bindings'], expression: true).')',
            default => throw new \LogicException(sprintf('Unknown ES|QL where type [%s].', $where['type'])),
        };
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function basicWhere(array $where): string
    {
        $column = self::column($where['column']);
        $operator = $where['operator'];
        $value = $where['value'];

        if ($value === null) {
            return match ($operator) {
                '=', '==' => $column.' IS NULL',
                '!=', '<>' => $column.' IS NOT NULL',
                default => throw new InvalidArgumentException(sprintf('The ES|QL operator [%s] cannot compare with null.', $operator)),
            };
        }

        if ($operator === 'like' || $operator === 'not like') {
            $value = self::likePattern($value);
        }

        return $column.' '.self::OPERATORS[$operator].' '.$this->bind($value);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function inWhere(array $where): string
    {
        if ($where['values'] === []) {
            return $where['not'] ? 'true' : 'false';
        }

        $placeholders = implode(', ', array_map($this->bind(...), $where['values']));

        return self::column($where['column']).($where['not'] ? ' NOT IN (' : ' IN (').$placeholders.')';
    }

    /**
     * FUSE [RRF|LINEAR] [SCORE BY col] [GROUP BY col] [KEY BY cols] [WITH {...}].
     * Options are numbers and whitelisted words only, so the map holds no strings.
     *
     * @param  array<string, mixed>  $command
     */
    private function fuse(array $command): string
    {
        $esql = 'FUSE '.$command['method'];

        if ($command['scoreBy'] !== null) {
            $esql .= ' SCORE BY '.self::column($command['scoreBy']);
        }

        if ($command['groupBy'] !== null) {
            $esql .= ' GROUP BY '.self::column($command['groupBy']);
        }

        if ($command['keyBy'] !== []) {
            $esql .= ' KEY BY '.implode(', ', array_map(self::column(...), $command['keyBy']));
        }

        $options = [];

        if ($command['rankConstant'] !== null) {
            $options[] = '"rank_constant": '.$command['rankConstant'];
        }

        if ($command['normalizer'] !== null) {
            $options[] = '"normalizer": "'.$command['normalizer'].'"';
        }

        if ($command['weights'] !== []) {
            $options[] = '"weights": { '.implode(', ', array_map(
                static fn (array $weight): string => '"'.$weight[0].'": '.self::number($weight[1]),
                $command['weights'],
            )).' }';
        }

        return $options === [] ? $esql : $esql.' WITH { '.implode(', ', $options).' }';
    }

    /**
     * Rewrite a raw segment's placeholders into this query's named params:
     * `?name` takes $bindings['name'], `?` and `?1` take list entries. Quoted
     * strings, identifiers and comments are skipped.
     *
     * @param  array<array-key, mixed>  $bindings
     *
     * @throws InvalidArgumentException
     */
    private function placeholders(string $segment, array $bindings, bool $expression = false): string
    {
        [$pipes, $placeholders, $comments] = self::scan($segment);

        if ($expression && $pipes !== []) {
            throw new InvalidArgumentException(sprintf('An ES|QL expression cannot contain a pipe: [%s].', $segment));
        }

        if ($expression && $comments !== []) {
            throw new InvalidArgumentException(sprintf('An ES|QL expression cannot contain a comment: [%s].', $segment));
        }

        $output = '';
        $offset = 0;
        $next = 0;

        foreach ($placeholders as [$start, $length, $name]) {
            $output .= substr($segment, $offset, $start - $offset);
            $offset = $start + $length;

            $key = match (true) {
                $name === '' => $next++,
                ctype_digit($name) => (int) $name - 1,
                default => $name,
            };

            if (! array_key_exists($key, $bindings)) {
                throw new InvalidArgumentException(sprintf('No binding for the ES|QL placeholder [?%s] in [%s].', $name, $segment));
            }

            $output .= $this->bind($bindings[$key]);
        }

        $positional = count(array_filter(array_keys($bindings), is_int(...)));

        if ($next > 0 && $next !== $positional) {
            throw new InvalidArgumentException(sprintf('The ES|QL segment [%s] has %d positional placeholders but %d positional bindings.', $segment, $next, $positional));
        }

        return trim($output.substr($segment, $offset));
    }

    /**
     * Find the unquoted pipes, placeholders and comments in a fragment.
     *
     * @return array{0: list<int>, 1: list<array{0: int, 1: int, 2: string}>, 2: list<int>} pipe offsets; [offset, length, name] per placeholder; comment offsets
     *
     * @throws InvalidArgumentException on identifier params (`??`) or an unterminated quote
     */
    private static function scan(string $fragment): array
    {
        $pipes = [];
        $placeholders = [];
        $comments = [];
        $length = strlen($fragment);
        $i = 0;

        while ($i < $length) {
            $char = $fragment[$i];

            if (str_starts_with(substr($fragment, $i, 3), '"""')) {
                $i = self::skipTripleString($fragment, $i);
            } elseif ($char === '"') {
                $i = self::skipString($fragment, $i);
            } elseif ($char === '`') {
                $i = self::skipBackticks($fragment, $i);
            } elseif (str_starts_with(substr($fragment, $i, 2), '//')) {
                $comments[] = $i;
                $end = strpos($fragment, "\n", $i);
                $i = $end === false ? $length : $end + 1;
            } elseif (str_starts_with(substr($fragment, $i, 2), '/*')) {
                $comments[] = $i;
                $end = strpos($fragment, '*/', $i + 2);
                $i = $end === false ? self::unterminated($fragment) : $end + 2;
            } elseif ($char === '|') {
                $pipes[] = $i++;
            } elseif ($char === '?') {
                if (($fragment[$i + 1] ?? '') === '?') {
                    throw new InvalidArgumentException(sprintf('ES|QL identifier params (??) are not supported: [%s].', $fragment));
                }

                preg_match('/\G\?([A-Za-z_][A-Za-z0-9_]*|[0-9]+)?/', $fragment, $match, 0, $i);
                $token = $match[0] ?? '?';
                $placeholders[] = [$i, strlen($token), $match[1] ?? ''];
                $i += strlen($token);
            } else {
                $i++;
            }
        }

        return [$pipes, $placeholders, $comments];
    }

    /**
     * A `"..."` string as the ES|QL lexer reads it: backslash escapes, no line breaks.
     */
    private static function skipString(string $fragment, int $start): int
    {
        $length = strlen($fragment);

        for ($i = $start + 1; $i < $length; $i++) {
            $char = $fragment[$i];

            if ($char === "\n" || $char === "\r") {
                self::lineBreakInString($fragment);
            }

            if ($char === '\\') {
                $i++;

                if (in_array($fragment[$i] ?? '', ["\n", "\r"], true)) {
                    self::lineBreakInString($fragment);
                }
            } elseif ($char === '"') {
                return $i + 1;
            }
        }

        return self::unterminated($fragment);
    }

    /**
     * A `"""..."""` string as the ES|QL lexer reads it: `'"""' (~[\r\n])*? '"""' '"'? '"'?`,
     * so up to two quotes right after the closing `"""` still belong to it.
     */
    private static function skipTripleString(string $fragment, int $start): int
    {
        $end = strpos($fragment, '"""', $start + 3);

        if ($end === false) {
            self::unterminated($fragment);
        }

        if (strpbrk(substr($fragment, $start + 3, $end - $start - 3), "\r\n") !== false) {
            self::lineBreakInString($fragment);
        }

        $i = $end + 3;

        for ($extra = 0; $extra < 2 && ($fragment[$i] ?? '') === '"'; $extra++) {
            $i++;
        }

        return $i;
    }

    private static function lineBreakInString(string $fragment): never
    {
        throw new InvalidArgumentException(sprintf('An ES|QL string cannot contain a line break: [%s].', $fragment));
    }

    private static function skipBackticks(string $fragment, int $start): int
    {
        $length = strlen($fragment);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($fragment[$i] === '`') {
                if (($fragment[$i + 1] ?? '') === '`') {
                    $i++;

                    continue;
                }

                return $i + 1;
            }
        }

        return self::unterminated($fragment);
    }

    private static function unterminated(string $fragment): never
    {
        throw new InvalidArgumentException(sprintf('Unterminated quote or comment in the ES|QL fragment [%s].', $fragment));
    }

    /**
     * `%` becomes `*`; a pattern without wildcards matches anywhere, as on the DSL builder.
     */
    private static function likePattern(mixed $value): string
    {
        $pattern = str_replace('%', '*', (string) self::value($value));

        return str_contains($pattern, '*') ? $pattern : '*'.$pattern.'*';
    }

    /**
     * A param value: scalars and null as is, dates as ISO 8601, enums by value.
     *
     * @throws InvalidArgumentException
     */
    private static function value(mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339_EXTENDED),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \Stringable => (string) $value,
            default => throw new InvalidArgumentException(sprintf('An ES|QL param must be a scalar, null, date, enum or Stringable, %s given.', get_debug_type($value))),
        };
    }

    private static function number(float $value): string
    {
        return is_finite($value)
            ? (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION)
            : throw new InvalidArgumentException('A FUSE weight must be a finite number.');
    }
}
