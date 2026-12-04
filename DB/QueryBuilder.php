<?php

declare(strict_types=1);

namespace Siro\Core\DB;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Siro\Core\Cache;
use Siro\Core\Database;
use Siro\Core\DB\RawExpression;

/**
 * Fluent SQL query builder.
 *
 * Builds parameterized SELECT/INSERT/UPDATE/DELETE queries with
 * support for WHERE, JOIN, GROUP BY, HAVING, ORDER BY, pagination,
 * aggregations, and query caching.
 *
 * @package Siro\Core\DB
 */
class QueryBuilder
{
    protected string $table = '';
    /** @var array<int, string|RawExpression> */
    protected array $columns = ['*'];
    /** @var array<int, array{type:'basic', boolean:string, column:string, operator:string, param:string}|array{type:'raw', boolean:string, sql:string, bindings?:mixed}|array{type:'in', boolean:string, column:string, not:bool, params:array<int, string>}|array{type:'column', boolean:string, first:string, operator:string, second:string}|array{type:'nested', boolean:string, query:QueryBuilder}> */
    protected array $wheres = [];
    /** @var array<int, array{boolean:string, column:string, operator:string, param:string}> */
    protected array $havings = [];
    /** @var list<array{type:string,table:string,first?:string,operator?:string,second?:string,clause?:JoinClause}> */
    protected array $joins = [];
    /** @var array<int, string|RawExpression> */
    protected array $groups = [];
    /** @var array<int, array{column:string,direction:string,raw?:bool}> */
    protected array $orders = [];
    /** @var array<string, mixed> */
    protected array $bindings = [];
    protected ?int $limitValue = null;
    protected ?int $offsetValue = null;
    protected bool $lockForUpdate = false;
    protected bool $sharedLock = false;
    protected int $whereCounter = 0;
    protected int $havingCounter = 0;
    protected int $inCounter = 0;
    protected int $subCounter = 0;
    /** @var array<int|string, mixed> Subquery bindings (placeholders live in FROM/columns, unseen by where/having compilers) */
    protected array $subBindings = [];
    protected int $cacheTtl = 0;
    protected string $cacheTable = '';
    protected ?string $connectionName = null;
    protected string $primaryKey = 'id';

    private SqlCompiler $compiler;

    private const CHUNK_SIZE = 500;

    public function __construct(string $table)
    {
        $this->compiler = new SqlCompiler();
        $this->table($table);
    }

    public function connection(?string $name): self
    {
        $this->connectionName = $name;
        $this->compiler->setConnection($name);
        return $this;
    }

    public function table(string $table): self
    {
        $this->table = trim($table);
        if ($this->table === '') {
            throw new RuntimeException('QueryBuilder table name cannot be empty.');
        }
        $this->cacheTable = $this->compiler->detectTableName($this->table);
        $this->compiler->setTable($this->table);
        return $this;
    }

    /**
     * Set the FROM target. Alias of table() for Laravel familiarity.
     */
    public function from(string $table): self
    {
        return $this->table($table);
    }

    /**
     * Set the FROM target to a subquery, no Model required.
     *
     *   DB::table('orders')->fromSub(
     *       fn ($q) => $q->from('orders')->where('status', 'paid'),
     *       'paid_orders'
     *   )->get();
     *
     * @param QueryBuilder|Closure(QueryBuilder):void|string $query Builder,
     *        closure receiving a fresh builder (must call from() inside),
     *        or a raw SQL string (no bindings).
     */
    public function fromSub(QueryBuilder|Closure|string $query, string $alias): self
    {
        [$sql, $bindings] = $this->compileSubQuery($query);
        $alias = trim($alias);
        if ($alias === '') {
            throw new RuntimeException('Subquery alias cannot be empty.');
        }
        $this->table = '(' . $sql . ') AS ' . $this->compiler->quoteIdentifier($alias);
        $this->compiler->setTable($this->table);
        $this->cacheTable = $alias;
        $this->mergeSubBindings($bindings);
        return $this;
    }

    /**
     * Add a subquery column: SELECT *, (SELECT MAX(...) ...) AS alias.
     *
     * @param QueryBuilder|Closure(QueryBuilder):void|string $query
     */
    public function selectSub(QueryBuilder|Closure|string $query, string $alias): self
    {
        [$sql, $bindings] = $this->compileSubQuery($query);
        $alias = trim($alias);
        if ($alias === '') {
            throw new RuntimeException('Subquery alias cannot be empty.');
        }
        $this->columns[] = new RawExpression('(' . $sql . ') AS ' . $this->compiler->quoteIdentifier($alias));
        $this->mergeSubBindings($bindings);
        return $this;
    }

    /**
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    private function compileSubQuery(QueryBuilder|Closure|string $query): array
    {
        if ($query instanceof Closure) {
            $inner = new self('siro_subquery_placeholder');
            $query($inner);
            if ($inner->table === 'siro_subquery_placeholder') {
                throw new RuntimeException('Subquery closure must define its own table via from().');
            }
            $query = $inner;
        }

        if ($query instanceof self) {
            return $query->toCompiled();
        }

        $sql = trim($query);
        if ($sql === '') {
            throw new RuntimeException('Subquery SQL cannot be empty.');
        }
        return [$sql, []];
    }

    /**
     * Merge inner bindings under unique names. Builders use per-instance
     * counters (w_0, wi_0_0, ...), so two builders collide without renaming.
     * Renamed bindings go to $subBindings (merged into results by
     * withSubBindings()), because where/having compilers only return
     * bindings for placeholders they compiled themselves.
     *
     * @param array<int|string, mixed> $bindings
     */
    private function mergeSubBindings(array $bindings): void
    {
        if ($bindings === []) {
            return;
        }
        $prefix = 'sub' . $this->subCounter++ . '_';
        foreach ($bindings as $key => $value) {
            if (is_int($key)) {
                // Positional bindings cannot be renamed reliably; append as-is
                // (same limitation as whereRaw passthrough).
                $this->subBindings[] = $value;
                continue;
            }
            $new = $prefix . $key;
            $pattern = '/:' . preg_quote($key, '/') . '(?![A-Za-z0-9_])/';
            $this->table = (string) preg_replace($pattern, ':' . $new, $this->table);
            foreach ($this->columns as $i => $column) {
                if ($column instanceof RawExpression) {
                    // RawExpression is immutable: replace it with a rewritten
                    // one. This matters for selectSub() columns, which are
                    // builder-generated from the subquery being merged here
                    // — their placeholders are exactly the bindings renamed
                    // below. (Before v2.0.0 columns never held a
                    // RawExpression, so the old skip was dead code.)
                    $rewritten = (string) preg_replace($pattern, ':' . $new, $column->getValue());
                    if ($rewritten !== $column->getValue()) {
                        $this->columns[$i] = new RawExpression($rewritten);
                    }
                    continue;
                }
                $this->columns[$i] = (string) preg_replace($pattern, ':' . $new, $column);
            }
            $this->subBindings[$new] = $value;
        }
    }

    /**
     * Append subquery bindings to compiler-produced bindings.
     *
     * @param array<int|string, mixed> $compiled
     * @return array<int|string, mixed>
     */
    private function withSubBindings(array $compiled): array
    {
        if ($this->subBindings === []) {
            return $compiled;
        }
        return [...$this->subBindings, ...$compiled];
    }

    /**
     * Set the SELECT columns.
     *
     * Plain strings must be plain column names (optionally qualified,
     * e.g. `users.name`); `*`, `table.*` and numeric literals are also
     * accepted. A function-like string (`COUNT(*)`, `DATE_FORMAT(...)`) or
     * a keyword column expression (`id AS user_id`, `CASE ... END`) throws
     * InvalidArgumentException — pass an explicit raw expression instead:
     * `select(DB::raw('COUNT(*)'))` or `selectRaw('COUNT(*)')`.
     * RawExpression arguments are emitted verbatim.
     *
     * @param string|RawExpression|array<int, string|RawExpression> ...$columns
     */
    public function select(array|string|RawExpression ...$columns): self
    {
        if (count($columns) === 1 && is_array($columns[0])) {
            $columns = $columns[0];
        }

        $normalized = [];
        foreach ($columns as $column) {
            if ($column instanceof RawExpression) {
                $normalized[] = $column;
                continue;
            }
            if (is_array($column)) {
                continue;
            }
            $column = trim($column);
            if ($column !== '') {
                $this->assertPlainColumn($column, 'select');
                $normalized[] = $column;
            }
        }

        $hadDistinct = ($this->columns[0] ?? null) === 'DISTINCT';
        $this->columns = $normalized === [] ? ['*'] : $normalized;
        if ($hadDistinct) {
            array_unshift($this->columns, 'DISTINCT');
        }
        return $this;
    }

    /**
     * Reject a function-like or keyword column string in select()/groupBy().
     *
     * Before v2.0.0 such strings were silently compiled as raw SQL, so any
     * user-influenced column string was an injection sink. Only the
     * legitimate non-identifier forms pass: `*`, `table.*` and numeric
     * literals (e.g. `SELECT 1`).
     */
    private function assertPlainColumn(string $column, string $method): void
    {
        if ($column === '*' || str_contains($column, '.*') || is_numeric($column)) {
            return;
        }
        if (
            str_contains($column, '(') || str_contains($column, ')')
            || preg_match('/\b(AS|DISTINCT|CASE|WHEN|THEN|ELSE|END)\b/i', $column) === 1
        ) {
            $rawMethod = $method === 'groupBy' ? 'groupByRaw()' : 'selectRaw()';
            throw new InvalidArgumentException(
                "Invalid identifier in {$method}(): '{$column}' looks like a raw SQL expression. "
                . "{$method}() only accepts plain column names; use DB::raw('...') or {$rawMethod} for raw SQL.",
            );
        }
    }

    public function selectRaw(string $expression): self
    {
        $expression = trim($expression);
        if ($expression !== '') {
            $this->columns = [new RawExpression($expression)];
        }
        return $this;
    }

    /**
     * Add a WHERE condition, or a grouped set of conditions.
     *
     *   ->where(fn ($q) => $q->where('a', 1)->orWhere('b', 2))
     *   // ... WHERE (a = :w_0 OR b = :w_1)
     *
     * A grouped where() takes only the closure — no operator or value.
     *
     * A bare single-argument call, ->where('col'), throws: it used to
     * silently become `col IS NULL`, which hid typos and logic errors.
     * Use ->where('col', null) explicitly when IS NULL is what you mean.
     *
     * An array value also throws (InvalidArgumentException): it used to be
     * bound verbatim and stringified to "Array" by PDO. Use
     * ->whereIn('col', [...]) for a list of values.
     */
    public function where(string|Closure $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        if ($column instanceof Closure) {
            if (func_num_args() > 1) {
                throw new RuntimeException('Grouped where() does not accept an operator or value.');
            }
            return $this->addNestedWhere('AND', $column);
        }
        if (func_num_args() === 1) {
            throw new RuntimeException("where() requires a value: use where('col', \$value) or " .
                "where('col', '=', \$value). A bare where('col') would silently become IS NULL.");
        }
        $hasExplicitValue = func_num_args() >= 3;
        return $this->addWhere('AND', $column, $operatorOrValue, $value, $hasExplicitValue);
    }

    /**
     * Add an OR WHERE condition, or a grouped set of conditions.
     *
     *   ->orWhere(fn ($q) => $q->where('a', 1)->where('b', 2))
     *
     * Like where(), a bare single-argument call ->orWhere('col') throws
     * instead of silently becoming `col IS NULL`.
     */
    public function orWhere(string|Closure $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        if ($column instanceof Closure) {
            if (func_num_args() > 1) {
                throw new RuntimeException('Grouped orWhere() does not accept an operator or value.');
            }
            return $this->addNestedWhere('OR', $column);
        }
        if (func_num_args() === 1) {
            throw new RuntimeException("orWhere() requires a value: use orWhere('col', \$value) or " .
                "orWhere('col', '=', \$value). A bare orWhere('col') would silently become IS NULL.");
        }
        $hasExplicitValue = func_num_args() >= 3;
        return $this->addWhere('OR', $column, $operatorOrValue, $value, $hasExplicitValue);
    }

    /** @param array<int|string, mixed> $values */
    public function whereIn(string $column, array $values): self
    {
        return $this->addWhereIn('AND', $column, $values, false);
    }

    public function distinct(): self
    {
        $this->columns = array_merge(['DISTINCT'], $this->columns);
        return $this;
    }

    /**
     * Compare two columns against each other.
     *
     * Usage: ->whereColumn('created_at', '>=', 'updated_at')
     */
    public function whereColumn(string $first, string $operator, string $second = ''): self
    {
        if ($second === '') {
            $second = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'column',
            'boolean' => 'AND',
            'first' => $first,
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => $second,
        ];

        return $this;
    }

    /**
     * Add a where clause on a date column.
     *
     * NOTE: the value binds through a generated *named* placeholder
     * (:wdate_N). A positional `?` here breaks PDO with HY093
     * ("mixed named and positional parameters") as soon as any other
     * where() exists in the same query.
     */
    public function whereDate(string $column, string $operator, ?string $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }
        $operator = $this->compiler->normalizeOperator($operator);
        $param = 'wdate_' . $this->whereCounter++;
        $safeColumn = $this->compiler->quoteIdentifier($column);
        return $this->whereRaw("DATE({$safeColumn}) {$operator} :{$param}", [$param => $value]);
    }

    public function whereMonth(string $column, string $operator, ?string $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }
        $operator = $this->compiler->normalizeOperator($operator);
        $param = 'wmonth_' . $this->whereCounter++;
        $safeColumn = $this->compiler->quoteIdentifier($column);
        return $this->whereRaw("MONTH({$safeColumn}) {$operator} :{$param}", [$param => $value]);
    }

    public function whereDay(string $column, string $operator, ?string $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }
        $operator = $this->compiler->normalizeOperator($operator);
        $param = 'wday_' . $this->whereCounter++;
        $safeColumn = $this->compiler->quoteIdentifier($column);
        return $this->whereRaw("DAY({$safeColumn}) {$operator} :{$param}", [$param => $value]);
    }

    public function whereYear(string $column, string $operator, ?string $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }
        $operator = $this->compiler->normalizeOperator($operator);
        $param = 'wyear_' . $this->whereCounter++;
        $safeColumn = $this->compiler->quoteIdentifier($column);
        return $this->whereRaw("YEAR({$safeColumn}) {$operator} :{$param}", [$param => $value]);
    }

    public function whereTime(string $column, string $operator, ?string $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }
        $operator = $this->compiler->normalizeOperator($operator);
        $param = 'wtime_' . $this->whereCounter++;
        $safeColumn = $this->compiler->quoteIdentifier($column);
        return $this->whereRaw("TIME({$safeColumn}) {$operator} :{$param}", [$param => $value]);
    }

    /**
     * Add a conditional clause — only applies the callback when the condition is truthy.
     *
     * Usage:
     *   ->when($request->search, fn($q, $v) => $q->where('name', 'LIKE', "%$v%"))
     */
    public function when(mixed $condition, callable $callback, ?callable $default = null): self
    {
        if ($condition) {
            $callback($this, $condition);
        } elseif ($default !== null) {
            $default($this, $condition);
        }

        return $this;
    }

    /**
     * Add a conditional clause — only applies the callback when the condition is falsy.
     */
    public function unless(mixed $condition, callable $callback, ?callable $default = null): self
    {
        if (!$condition) {
            $callback($this, $condition);
        } elseif ($default !== null) {
            $default($this, $condition);
        }

        return $this;
    }

    /**
     * @param array<int|string, int|string> $bindings
     */
    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'AND'): self
    {
        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => $boolean === 'OR' ? 'OR' : 'AND',
            'sql' => $sql,
            'bindings' => $bindings,
        ];
        return $this;
    }

    /** @param array<int|string, mixed> $values */
    public function orWhereIn(string $column, array $values): self
    {
        return $this->addWhereIn('OR', $column, $values, false);
    }

    /** @param array<int|string, mixed> $values */
    public function whereNotIn(string $column, array $values): self
    {
        return $this->addWhereIn('AND', $column, $values, true);
    }

    /**
     * Join with simple condition or Closure for complex conditions.
     *
     * Simple: ->join('orders', 'users.id', '=', 'orders.user_id')
     * Closure: ->join('orders', function (JoinClause $j) { $j->on(...)->where(...); })
     */
    public function join(string $table, Closure|string $first, string $operator = '', string $second = ''): self
    {
        $this->addJoin('INNER', $table, $first, $operator, $second);
        return $this;
    }

    /**
     * @see join()
     */
    public function leftJoin(string $table, Closure|string $first, string $operator = '', string $second = ''): self
    {
        $this->addJoin('LEFT', $table, $first, $operator, $second);
        return $this;
    }

    /**
     * @see join()
     */
    public function rightJoin(string $table, Closure|string $first, string $operator = '', string $second = ''): self
    {
        $this->addJoin('RIGHT', $table, $first, $operator, $second);
        return $this;
    }

    private function addJoin(string $type, string $table, Closure|string $first, string $operator, string $second): void
    {
        if ($first instanceof Closure) {
            $joinClause = new JoinClause($type, $table, $this->compiler);
            $first($joinClause);
            $this->joins[] = [
                'type' => $type,
                'table' => $joinClause->table,
                'clause' => $joinClause,
            ];
            return;
        }

        $this->joins[] = [
            'type' => $type,
            'table' => trim($table),
            'first' => trim($first),
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => trim($second),
        ];
    }

    public function crossJoin(string $table): self
    {
        $this->joins[] = [
            'type' => 'CROSS',
            'table' => trim($table),
            'first' => '',
            'operator' => '',
            'second' => '',
        ];
        return $this;
    }

    /**
     * Group by plain column names, or by an explicit raw expression.
     *
     * Like select(), a function-like string (`DATE(created_at)`) throws
     * InvalidArgumentException — use `groupByRaw('...')` or
     * `groupBy(DB::raw('...'))` for SQL functions.
     *
     * @param array<int, string|RawExpression>|string|RawExpression ...$columns
     */
    public function groupBy(array|string|RawExpression ...$columns): self
    {
        if (count($columns) === 1 && is_array($columns[0])) {
            $columns = $columns[0];
        }
        foreach ($columns as $column) {
            if ($column instanceof RawExpression) {
                $this->groups[] = $column;
                continue;
            }
            if (!is_string($column)) {
                continue;
            }
            $column = trim($column);
            if ($column !== '') {
                $this->assertPlainColumn($column, 'groupBy');
                $this->groups[] = $column;
            }
        }
        return $this;
    }

    public function groupByRaw(string $expression): self
    {
        $this->groups[] = new RawExpression($expression);
        return $this;
    }

    public function having(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        $hasExplicitValue = func_num_args() >= 3;
        return $this->addHaving('AND', $column, $operatorOrValue, $value, $hasExplicitValue);
    }

    public function orHaving(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        $hasExplicitValue = func_num_args() >= 3;
        return $this->addHaving('OR', $column, $operatorOrValue, $value, $hasExplicitValue);
    }

    /**
     * @param array<int|string, int|string> $bindings
     */
    public function havingRaw(string $expression, array $bindings = []): self
    {
        $this->havings[] = [
            'boolean' => 'AND',
            'column' => '1',
            'operator' => '=',
            'param' => '',
            'raw' => true,
            'sql' => $expression,
            'bindings' => $bindings,
        ];
        return $this;
    }

    public function orderBy(string|RawExpression $column, string $direction = 'asc'): self
    {
        $dir = strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC';
        if ($column instanceof RawExpression) {
            $this->orders[] = ['column' => (string) $column, 'direction' => $dir, 'raw' => true];
        } else {
            $this->orders[] = ['column' => trim($column), 'direction' => $dir];
        }
        return $this;
    }

    /**
     * Add a raw ORDER BY expression.
     *
     * The direction is optional: when the expression already ends with
     * ASC/DESC (e.g. orderByRaw('COALESCE(x, y) DESC')), the expression
     * wins and no extra direction is appended. Passing null explicitly
     * means "the expression carries its own direction" — nothing is
     * appended. Omitting the direction keeps the historic default ASC.
     */
    /**
     * Add a raw ORDER BY expression.
     *
     * Direction precedence (F2, v1.4.1): when the expression already ends
     * with ASC/DESC, that direction wins and $direction is ignored, so
     * orderByRaw('x DESC', 'asc') compiles to `ORDER BY x DESC` — never
     * to the invalid `x DESC ASC` (MySQL 1064). Pass null as $direction
     * when the expression carries its own direction, or omit $direction
     * (defaults to 'asc') for a bare expression.
     */
    public function orderByRaw(string $expression, ?string $direction = 'asc'): self
    {
        $dir = $direction === null ? '' : (strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC');
        $this->orders[] = ['column' => trim($expression), 'direction' => $dir, 'raw' => true];
        return $this;
    }

    public function orderByDesc(string $column): self
    {
        return $this->orderBy($column, 'desc');
    }

    public function latest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'desc');
    }

    public function oldest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'asc');
    }

    /**
     * Remove all existing order clauses.
     */
    public function reorder(): self
    {
        $this->orders = [];
        return $this;
    }

    public static function resetDriverNames(): void
    {
        SqlCompiler::resetDriverNames();
    }

    public function limit(int $limit): self
    {
        $this->limitValue = max(0, $limit);
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offsetValue = max(0, $offset);
        return $this;
    }

    public function cache(int $ttl = 60): self
    {
        $this->cacheTtl = max(0, $ttl);
        return $this;
    }

    public function lockForUpdate(): self
    {
        $this->lockForUpdate = true;
        $this->sharedLock = false;
        return $this;
    }

    public function sharedLock(): self
    {
        $this->sharedLock = true;
        $this->lockForUpdate = false;
        return $this;
    }

    private function resolveLockMode(): string
    {
        if (!$this->lockForUpdate && !$this->sharedLock) {
            return '';
        }
        $driver = 'mysql';
        try {
            $conn = Database::connection($this->connectionName);
            $driverAttr = $conn->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $driver = is_string($driverAttr) ? $driverAttr : 'mysql';
        } catch (\Throwable) {
        }
        if ($this->lockForUpdate) {
            return match ($driver) {
                'pgsql', 'postgres', 'postgresql' => 'FOR UPDATE',
                'sqlite' => '',
                default => 'FOR UPDATE',
            };
        }
        return match ($driver) {
            'pgsql', 'postgres', 'postgresql' => 'FOR SHARE',
            'sqlite' => '',
            default => 'LOCK IN SHARE MODE',
        };
    }

    /** @return array<int, array<string, mixed>> */
    public function get(): array
    {
        return $this->getRawRows();
    }

    /** @return array<int, array<string, mixed>> */
    protected function getRawRows(): array
    {
        $lockMode = $this->resolveLockMode();
        [$sql, $bindings] = $this->compiler->buildSelectQuery(
            $this->columns,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->orders,
            $this->limitValue,
            $this->offsetValue,
            $this->bindings,
            $lockMode
        );
        return $this->runSelect($sql, $this->withSubBindings($bindings));
    }

    /**
     * Memory-efficient row streaming using a Generator.
     *
     * Yields one row at a time instead of loading all results into memory.
     * Ideal for processing large datasets (exports, migrations, batch jobs).
     * Skips query cache — cursor is intended for uncached iteration.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function cursor(): \Generator
    {
        $lockMode = $this->resolveLockMode();
        [$sql, $bindings] = $this->compiler->buildSelectQuery(
            $this->columns,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->orders,
            $this->limitValue,
            $this->offsetValue,
            $this->bindings,
            $lockMode
        );
        $bindings = $this->withSubBindings($bindings);

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute($bindings);

        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    /** @return array<string, mixed>|null */
    public function first(): mixed
    {
        $clone = clone $this;
        $clone->limit(1);
        $rows = $clone->get();
        return $rows[0] ?? null;
    }

    /** @param array{0: mixed, 1: mixed} $range */
    public function whereBetween(string $column, array $range): self
    {
        $min = $range[0] ?? 0;
        $max = $range[1] ?? 0;
        $paramMin = 'wb_min_' . $this->whereCounter;
        $paramMax = 'wb_max_' . $this->whereCounter;
        $this->whereCounter++;

        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'AND',
            'sql' => $this->compiler->quoteIdentifier($column) . ' BETWEEN :' . $paramMin . ' AND :' . $paramMax,
        ];
        $this->bindings[$paramMin] = $min;
        $this->bindings[$paramMax] = $max;
        return $this;
    }

    /** @param array{0: mixed, 1: mixed} $range */
    public function whereNotBetween(string $column, array $range): self
    {
        $min = $range[0] ?? 0;
        $max = $range[1] ?? 0;
        $paramMin = 'wbn_min_' . $this->whereCounter;
        $paramMax = 'wbn_max_' . $this->whereCounter;
        $this->whereCounter++;

        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'AND',
            'sql' => $this->compiler->quoteIdentifier($column) . ' NOT BETWEEN :' . $paramMin . ' AND :' . $paramMax,
        ];
        $this->bindings[$paramMin] = $min;
        $this->bindings[$paramMax] = $max;
        return $this;
    }

    public function whereNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'AND',
            'sql' => $this->compiler->quoteIdentifier($column) . ' IS NULL',
        ];
        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'AND',
            'sql' => $this->compiler->quoteIdentifier($column) . ' IS NOT NULL',
        ];
        return $this;
    }

    public function orWhereNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'OR',
            'sql' => $this->compiler->quoteIdentifier($column) . ' IS NULL',
        ];
        return $this;
    }

    public function orWhereNotNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'raw',
            'boolean' => 'OR',
            'sql' => $this->compiler->quoteIdentifier($column) . ' IS NOT NULL',
        ];
        return $this;
    }

    /** @return array<int|string, mixed> */
    public function pluck(string $column, ?string $key = null): array
    {
        $rows = $this->select([$column, $key ?? $column])->get();
        $result = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $value = $row[$column] ?? null;
            if ($key !== null && isset($row[$key])) {
                /** @var string|int $rowKey */
                $rowKey = $row[$key];
                $result[strval($rowKey)] = $value;
            } else {
                $result[] = $value;
            }
        }
        return $result;
    }

    public function value(string $column): mixed
    {
        $row = $this->select([$column])->first();
        return $row[$column] ?? null;
    }

    public function chunk(int $size, callable $callback): bool
    {
        $page = 1;
        $offset = 0;

        do {
            $clone = clone $this;
            $rows = $clone->limit($size)->offset($offset)->get();

            if ($rows === []) {
                return true;
            }

            $callback($rows);
            $page++;
            $offset = ($page - 1) * $size;
        } while (count($rows) === $size);

        return true;
    }

    /**
     * Keyset-based chunking — efficient for large datasets, no OFFSET degradation.
     * Requires an ordered column (default: 'id').
     *
     * @param int $size Chunk size
     * @param callable $callback Receives each chunk's rows
     * @param string $column Column used for keyset pagination (must be unique, indexed)
     */
    public function chunkById(int $size, callable $callback, string $column = 'id'): bool
    {
        $lastValue = null;

        do {
            $clone = clone $this;
            $clone->orderBy($column, 'ASC');

            if ($lastValue !== null) {
                $clone->where($column, '>', $lastValue);
            }

            $rows = $clone->limit($size)->get();

            if ($rows === []) {
                return true;
            }

            $callback($rows);
            $lastRow = end($rows);
            $lastValue = isset($lastRow[$column]) && is_numeric($lastRow[$column]) ? (int) $lastRow[$column] : 0;
        } while (count($rows) === $size);

        return true;
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function doesntExist(): bool
    {
        return $this->count() === 0;
    }

    public function setPrimaryKey(string $key): self
    {
        $this->primaryKey = $key;
        return $this;
    }

    public function inRandomOrder(?int $seed = null): self
    {
        $driver = 'mysql';
        try {
            $driver = Database::connection($this->connectionName)->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
        }

        $sql = match ($driver) {
            'pgsql', 'postgres', 'postgresql' => 'RANDOM()',
            'sqlite' => 'RANDOM()',
            default => $seed !== null ? 'RAND(' . (int) $seed . ')' : 'RAND()',
        };

        $this->orders[] = ['column' => $sql, 'direction' => 'ASC', 'raw' => true];
        return $this;
    }

    public function dump(): self
    {
        [$sql, $bindings] = $this->compiler->buildSelectQuery(
            $this->columns,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->orders,
            $this->limitValue,
            $this->offsetValue,
            $this->bindings
        );
        $bindings = $this->withSubBindings($bindings);
        echo PHP_EOL . 'SQL: ' . $sql . PHP_EOL;
        echo 'Bindings: ' . json_encode($bindings, JSON_UNESCAPED_UNICODE) . PHP_EOL . PHP_EOL;
        return $this;
    }

    public function dd(): never
    {
        $this->dump();
        exit(1);
    }

    public function toSql(): string
    {
        [$sql] = $this->compiler->buildSelectQuery(
            $this->columns,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->orders,
            $this->limitValue,
            $this->offsetValue,
            $this->bindings
        );
        return $sql;
    }

    /**
     * Compile only the WHERE fragment (no leading ' WHERE ').
     *
     * Used by the SQL compiler for grouped (nested) where clauses.
     *
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    public function compileWhereClause(): array
    {
        return $this->compiler->compileWhereFragment($this->wheres, $this->bindings);
    }

    /**
     * Return a plain base query builder carrying this builder's
     * query state (conditions, orders, limits, bindings, ...).
     *
     * Model builders use this to run multi-table reports safely:
     * a model builder hydrates every row into a model and applies
     * the soft-delete filter, which is wrong for report queries
     * that join or aggregate across tables. toBase() drops the
     * model layer — results come back as plain arrays.
     *
     *   Order::query()->toBase()->fromSub(...)->get(); // plain arrays
     */
    public function toBase(): QueryBuilder
    {
        $base = $this->newBaseBuilder();
        $base->connection($this->connectionName);
        $base->columns = $this->columns;
        $base->wheres = $this->wheres;
        $base->havings = $this->havings;
        $base->joins = $this->joins;
        $base->groups = $this->groups;
        $base->orders = $this->orders;
        $base->bindings = $this->bindings;
        $base->limitValue = $this->limitValue;
        $base->offsetValue = $this->offsetValue;
        $base->lockForUpdate = $this->lockForUpdate;
        $base->sharedLock = $this->sharedLock;
        $base->whereCounter = $this->whereCounter;
        $base->havingCounter = $this->havingCounter;
        $base->inCounter = $this->inCounter;
        $base->subCounter = $this->subCounter;
        $base->subBindings = $this->subBindings;
        $base->cacheTtl = $this->cacheTtl;
        $base->cacheTable = $this->cacheTable;
        $base->primaryKey = $this->primaryKey;
        return $base;
    }

    protected function newBaseBuilder(): QueryBuilder
    {
        return new QueryBuilder($this->table);
    }

    /**
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    public function toCompiled(): array
    {
        [$sql, $bindings] = $this->compiler->buildSelectQuery(
            $this->columns,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->orders,
            $this->limitValue,
            $this->offsetValue,
            $this->bindings
        );
        $bindings = $this->withSubBindings($bindings);
        /** @var array<int|string, mixed> $bindings */
        return [$sql, $bindings];
    }

    public function count(string $column = '*'): int
    {
        return (int) $this->aggregate('COUNT', $column);
    }

    public function sum(string $column): float|int
    {
        return $this->aggregate('SUM', $column);
    }

    public function avg(string $column): float|int
    {
        return $this->aggregate('AVG', $column);
    }

    public function max(string $column): float|int
    {
        return $this->aggregate('MAX', $column);
    }

    public function min(string $column): float|int
    {
        return $this->aggregate('MIN', $column);
    }

    private function aggregate(string $function, string $column): float|int
    {
        [$sql, $bindings] = $this->compiler->buildAggregateQuery(
            $function,
            $column,
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->bindings
        );
        $rows = $this->runSelect($sql, $this->withSubBindings($bindings));
        $value = $rows[0]['aggregate'] ?? 0;

        if (is_numeric($value)) {
            return str_contains((string) $value, '.') ? (float) $value : (int) $value;
        }
        return 0;
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        if ($data === []) {
            return 0;
        }

        [$sql, $bindings, $returning] = $this->compiler->buildInsertSql($this->table, $data, $this->primaryKey);

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute($bindings);
        Cache::flushQueryBuilderTable($this->cacheTable);

        if ($returning !== '') {
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row !== false && isset($row['id'])) {
                /** @var int|string $id */
                $id = $row['id'];
                return intval($id);
            }
            return $stmt->rowCount();
        }

        $lastId = Database::connection($this->connectionName)->lastInsertId();
        return $lastId !== false && $lastId !== '0' ? (int) $lastId : $stmt->rowCount();
    }

    /** @param array<string, mixed> $data */
    public function insertGetId(array $data): int
    {
        $this->insert($data);
        $pdo = Database::connection($this->connectionName);
        $lastId = $pdo->lastInsertId();
        return $lastId !== false && $lastId !== '0' ? (int) $lastId : 0;
    }

    /** @param array<string, mixed> $data */
    public function update(array $data): int
    {
        if ($data === []) {
            return 0;
        }

        [$sql, $allBindings] = $this->compiler->buildUpdateSql($this->table, $data, $this->wheres, $this->bindings);

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute($allBindings);
        Cache::flushQueryBuilderTable($this->cacheTable);

        return $stmt->rowCount();
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE (MySQL) / UPSERT.
     * $data is the insert data, $update is the update-on-duplicate columns,
     * $conflict is the ON CONFLICT target columns (SQLite/PostgreSQL only;
     * MySQL resolves conflicts from its unique keys and ignores it).
     * When $conflict is null (or empty) it defaults to $update, preserving
     * the previous behaviour where the updated columns doubled as the
     * conflict target. Pass $conflict explicitly when the columns to
     * update differ from the unique key, e.g. upsert($data, ['val'], ['code']).
     *
     * @param array<string, mixed> $data
     * @param array<int, string> $update Column names to update on duplicate key
     * @param array<int, string>|null $conflict Conflict-target columns (sqlite/pgsql)
     */
    public function upsert(array $data, array $update, ?array $conflict = null): int
    {
        if ($data === [] || $update === []) {
            return 0;
        }

        $conflict = ($conflict === null || $conflict === []) ? $update : $conflict;
        $columns = array_keys($data);
        $placeholders = [];
        $values = [];
        foreach ($columns as $col) {
            $placeholders[] = '?';
            $values[] = $data[$col];
        }

        $cols = implode(', ', $columns);
        $vals = implode(', ', $placeholders);
        $pdo = Database::connection($this->connectionName);
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $sql = match ($driver) {
            'mysql', 'mariadb' => sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                $this->table, $cols, $vals,
                implode(', ', array_map(fn(string $c): string => "{$c} = VALUES({$c})", $update))
            ),
            'pgsql', 'postgres', 'postgresql' => sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO UPDATE SET %s',
                $this->table, $cols, $vals,
                implode(', ', $conflict),
                implode(', ', array_map(fn(string $c): string => "{$c} = EXCLUDED.{$c}", $update))
            ),
            default => sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT(%s) DO UPDATE SET %s',
                $this->table,
                $cols,
                $vals,
                implode(',', $conflict),
                implode(', ', array_map(fn(string $c): string => "{$c} = excluded.{$c}", $update))
            ),
        };
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        Cache::flushQueryBuilderTable($this->cacheTable);

        return $stmt->rowCount();
    }

    public function delete(): int
    {
        [$sql, $bindings] = $this->compiler->buildDeleteSql($this->table, $this->wheres, $this->bindings);

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute($bindings);
        Cache::flushQueryBuilderTable($this->cacheTable);

        return $stmt->rowCount();
    }

    /**
     * Bulk update where ids in array.
     *
     * @param array<int, int|string> $ids
     * @param array<string, mixed> $data
     * @return int Number of affected rows
     */
    public function updateWhereIn(array $ids, array $data): int
    {
        if ($ids === [] || $data === []) {
            return 0;
        }

        $sets = [];
        $bindings = [];
        foreach ($data as $column => $value) {
            $name = 'u_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $column);
            $sets[] = sprintf('%s = :%s', $this->compiler->quoteIdentifier($column), $name);
            $bindings[$name] = $value;
        }

        $placeholders = [];
        $idBindings = [];
        foreach ($ids as $i => $id) {
            $key = 'id_' . $i;
            $placeholders[] = ':' . $key;
            $idBindings[$key] = $id;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE id IN (%s)',
            $this->compiler->quoteIdentifier($this->table),
            implode(', ', $sets),
            implode(', ', $placeholders)
        );

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute([...$bindings, ...$idBindings]);
        Cache::flushQueryBuilderTable($this->cacheTable);

        return $stmt->rowCount();
    }

    /**
     * Bulk delete where ids in array.
     *
     * @param array<int, int|string> $ids
     * @return int Number of deleted rows
     */
    public function deleteWhereIn(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $placeholders = [];
        $bindings = [];
        foreach ($ids as $i => $id) {
            $key = 'id_' . $i;
            $placeholders[] = ':' . $key;
            $bindings[$key] = $id;
        }

        $sql = sprintf(
            'DELETE FROM %s WHERE id IN (%s)',
            $this->compiler->quoteIdentifier($this->table),
            implode(', ', $placeholders)
        );

        $stmt = Database::connection($this->connectionName)->prepare($sql);
        $stmt->execute($bindings);
        Cache::flushQueryBuilderTable($this->cacheTable);

        return $stmt->rowCount();
    }

    /**
     * Bulk insert multiple rows with chunking to prevent max_allowed_packet issues.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return int Number of inserted rows
     */
    public function insertMany(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $totalInserted = 0;
        $chunks = array_chunk($rows, self::CHUNK_SIZE);

        foreach ($chunks as $chunk) {
            [$sql, $allBindings] = $this->compiler->buildInsertManySql($this->table, $chunk);

            $stmt = Database::connection($this->connectionName)->prepare($sql);
            $stmt->execute($allBindings);
            $totalInserted += $stmt->rowCount();
        }

        Cache::flushQueryBuilderTable($this->cacheTable);
        return $totalInserted;
    }

    /**
     * Cursor-based pagination for large datasets.
     *
     * @param int $perPage Items per page
     * @param array{id?: int|string, created_at?: string}|null $cursor
     * @param string $order 'asc' or 'desc'
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>, next_cursor: array<string,
     * mixed>|null}
     */
    public function cursorPaginate(int $perPage = 15, ?array $cursor = null, string $order = 'asc'): array
    {
        $perPage = max(1, $perPage);
        $order = strtolower($order) === 'desc' ? 'DESC' : 'ASC';

        $total = $this->count();

        $clone = clone $this;

        if ($cursor !== null && isset($cursor['id'], $cursor['created_at'])) {
            $cursorId = (int) $cursor['id'];
            $cursorCreatedAt = (string) $cursor['created_at'];

            if ($order === 'ASC') {
                $clone = $clone->whereRaw(
                    "(created_at > :cursor_created_at_1 OR (created_at = :cursor_created_at_2 AND id > :cursor_id_3))",
                    [
                        'cursor_created_at_1' => $cursorCreatedAt,
                        'cursor_created_at_2' => $cursorCreatedAt,
                        'cursor_id_3' => $cursorId
                    ]
                );
            } else {
                $clone = $clone->whereRaw(
                    "(created_at < :cursor_created_at_1 OR (created_at = :cursor_created_at_2 AND id < :cursor_id_3))",
                    [
                        'cursor_created_at_1' => $cursorCreatedAt,
                        'cursor_created_at_2' => $cursorCreatedAt,
                        'cursor_id_3' => $cursorId
                    ]
                );
            }
        }

        $countRows = $clone->limit($perPage + 1)->getRawRows();
        $hasMore = count($countRows) > $perPage;

        if ($hasMore) {
            array_pop($countRows);
        }

        $lastRow = $countRows[count($countRows) - 1] ?? null;
        $nextCursor = null;
        if ($hasMore && $lastRow !== null) {
            /** @var array<string, mixed> $lastRow */
            /** @var int|string $idVal */
            $idVal = $lastRow['id'] ?? 0;
            /** @var string|int|float|null $createdAtVal */
            $createdAtVal = $lastRow['created_at'] ?? date('Y-m-d H:i:s');
            $nextCursor = [
                'id' => intval($idVal),
                'created_at' => strval($createdAtVal),
            ];
        }

        $rows = $countRows;

        return [
            'data' => $rows,
            'meta' => [
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $hasMore,
                'order' => $order,
                'cursor' => $cursor,
            ],
            'next_cursor' => $nextCursor,
        ];
    }

    /** @return array<string, mixed> */
    public function paginate(int $perPage, ?int $page = null): array
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page ?? 1);
        $offset = ($page - 1) * $perPage;

        [$countSql, $countBindings] = $this->compiler->buildCountQuery(
            $this->table,
            $this->wheres,
            $this->havings,
            $this->joins,
            $this->groups,
            $this->bindings
        );
        $countRows = $this->runSelect($countSql, $this->withSubBindings($countBindings));
        /** @var int|string $aggregate */
        $aggregate = $countRows[0]['aggregate'] ?? 0;
        $total = intval($aggregate);

        $clone = clone $this;
        $rows = $clone->limit($perPage)->offset($offset)->get();

        $lastPage = $total > 0 ? (int) ceil($total / $perPage) : 1;

        return [
            'data' => $rows,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    private function addWhere(
        string $boolean,
        string $column,
        mixed $operatorOrValue,
        mixed $value,
        bool $hasExplicitValue
    ): self {
        [$operator, $resolvedValue] = $this->resolveOperatorAndValue($operatorOrValue, $value, $hasExplicitValue);

        // L14-1: an array bound as a scalar was stringified to "Array" by
        // PDO, returned [] with a PHP warning and no error. There is no
        // silent expansion to whereIn(): the caller must say what they mean.
        if (is_array($resolvedValue)) {
            throw new \InvalidArgumentException(
                "where() does not accept an array value for '{$column}': " .
                "use whereIn('{$column}', [...]) instead."
            );
        }

        // Handle null comparisons: = NULL → IS NULL, !=/<> NULL → IS NOT NULL
        if ($resolvedValue === null && in_array($operator, ['=', '!=', '<>'], true)) {
            $this->wheres[] = [
                'type' => 'raw',
                'boolean' => $boolean,
                'sql' => $this->compiler
                    ->quoteIdentifier(trim($column)) . ' IS' . ($operator === '=' ? '' : ' NOT') . ' NULL',
            ];
            return $this;
        }

        $param = 'w_' . $this->whereCounter;
        $this->whereCounter++;

        $this->wheres[] = [
            'type' => 'basic',
            'boolean' => $boolean,
            'column' => trim($column),
            'operator' => $operator,
            'param' => $param,
        ];
        $this->bindings[$param] = $resolvedValue;

        return $this;
    }

    /**
     * Run a closure against a fresh builder sharing this builder's
     * placeholder counters, and store the result as a grouped
     * (parenthesised) where clause.
     */
    private function addNestedWhere(string $boolean, Closure $callback): self
    {
        $nested = $this->newNestedBuilder();
        $callback($nested);
        // Sync the shared placeholder counters back so conditions added
        // after the group never reuse a placeholder name.
        $this->whereCounter = $nested->whereCounter;
        $this->havingCounter = $nested->havingCounter;
        $this->inCounter = $nested->inCounter;
        $this->subCounter = $nested->subCounter;
        $this->wheres[] = [
            'type' => 'nested',
            'boolean' => $boolean,
            'query' => $nested,
        ];
        return $this;
    }

    /**
     * Create the builder a grouped where() closure runs against.
     * It shares this builder's table, connection and placeholder
     * counters, so placeholders stay unique across the group.
     */
    protected function newNestedBuilder(): self
    {
        $nested = $this->createNestedBuilder();
        $nested->connection($this->connectionName);
        $nested->whereCounter = $this->whereCounter;
        $nested->havingCounter = $this->havingCounter;
        $nested->inCounter = $this->inCounter;
        $nested->subCounter = $this->subCounter;
        return $nested;
    }

    protected function createNestedBuilder(): self
    {
        // `new self` is deliberate: the only subclass (ModelQueryBuilder,
        // final) overrides this method, so the parent never needs
        // late static binding here. `new static` would trip PHPStan's
        // unsafe-static check on this non-final class.
        return new self($this->table);
    }

    /** @param array<int|string, mixed> $values */
    private function addWhereIn(string $boolean, string $column, array $values, bool $not): self
    {
        if ($values === []) {
            $this->wheres[] = [
                'type' => 'raw',
                'boolean' => $boolean,
                'sql' => $not ? '1 = 1' : '1 = 0',
            ];
            return $this;
        }

        $prefix = 'wi_' . $this->inCounter;
        $this->inCounter++;
        $params = [];

        foreach (array_values($values) as $idx => $value) {
            $param = $prefix . '_' . $idx;
            $params[] = $param;
            $this->bindings[$param] = $value;
        }

        $this->wheres[] = [
            'type' => 'in',
            'boolean' => $boolean,
            'column' => trim($column),
            'not' => $not,
            'params' => $params,
        ];

        return $this;
    }

    private function addHaving(
        string $boolean,
        string $column,
        mixed $operatorOrValue,
        mixed $value,
        bool $hasExplicitValue
    ): self {
        [$operator, $resolvedValue] = $this->resolveOperatorAndValue($operatorOrValue, $value, $hasExplicitValue);

        // Mirror of the L14-1 where() guard: an array bound as a scalar was
        // stringified to "Array" by PDO, returned [] with a PHP warning and
        // no error. There is no silent expansion to an IN list: the caller
        // must say what they mean.
        if (is_array($resolvedValue)) {
            throw new \InvalidArgumentException(
                "having() does not accept an array value for '{$column}': " .
                "use havingRaw('{$column} ...', [...]) instead."
            );
        }

        $param = 'h_' . $this->havingCounter;
        $this->havingCounter++;

        $this->havings[] = [
            'boolean' => $boolean,
            'column' => trim($column),
            'operator' => $operator,
            'param' => $param,
        ];
        $this->bindings[$param] = $resolvedValue;

        return $this;
    }

    /** @return array{0:string,1:mixed} */
    private function resolveOperatorAndValue(mixed $operatorOrValue, mixed $value, bool $hasExplicitValue): array
    {
        if (!$hasExplicitValue) {
            return ['=', $operatorOrValue];
        }
        /** @var string $operatorOrValue */
        $operator = $this->compiler->normalizeOperator($operatorOrValue);
        return [$operator, $value];
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    private function runSelect(string $sql, array $bindings): array
    {
        $cachePrefix = 'qb:' . $this->cacheTable . ':';
        return Database::selectCached($sql, $bindings, $this->cacheTtl, $cachePrefix);
    }
}
