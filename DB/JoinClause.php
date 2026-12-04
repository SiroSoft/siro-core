<?php

declare(strict_types=1);

namespace Siro\Core\DB;

/**
 * Join clause builder for complex join conditions.
 *
 * Used when a Closure is passed to join(), leftJoin(), or rightJoin():
 *   ->leftJoin('orders', function (JoinClause $join) {
 *       $join->on('users.id', '=', 'orders.user_id');
 *       $join->where('orders.status', '=', 'active');
 *   })
 *
 * on()/orOn() compare two columns; where()/orWhere() compare a column
 * against a value. The value is bound as a named placeholder (:join_N)
 * by compileWithBindings(); SqlCompiler threads those bindings into the
 * query in SQL order (join bindings before WHERE bindings).
 */
final class JoinClause
{
    /** @var string */
    public string $type;
    /** @var string */
    public string $table;
    /**
     * @var list<array{first:string, operator:string, second:string, boolean:string, kind:string,
     *     bindings?:array<int, mixed>}>
     */
    public array $conditions = [];

    private SqlCompiler $compiler;

    public function __construct(string $type, string $table, SqlCompiler $compiler)
    {
        $this->type = $type;
        $this->table = $table;
        $this->compiler = $compiler;
    }

    public function on(string $first, string $operator, string $second): self
    {
        $this->conditions[] = [
            'first' => trim($first),
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => trim($second),
            'boolean' => 'AND',
            'kind' => 'column',
        ];
        return $this;
    }

    public function orOn(string $first, string $operator, string $second): self
    {
        $this->conditions[] = [
            'first' => trim($first),
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => trim($second),
            'boolean' => 'OR',
            'kind' => 'column',
        ];
        return $this;
    }

    /**
     * Compare a column against a value, e.g. where('orders.status', '=', 'active').
     * The value is bound as a named placeholder; see compileWithBindings().
     */
    public function where(string $first, string $operator, mixed $second): self
    {
        $this->conditions[] = [
            'first' => trim($first),
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => '?',
            'boolean' => 'AND',
            'kind' => 'value',
            'bindings' => [$second],
        ];
        return $this;
    }

    /**
     * @see where()
     */
    public function orWhere(string $first, string $operator, mixed $second): self
    {
        $this->conditions[] = [
            'first' => trim($first),
            'operator' => $this->compiler->normalizeOperator($operator),
            'second' => '?',
            'boolean' => 'OR',
            'kind' => 'value',
            'bindings' => [$second],
        ];
        return $this;
    }

    /**
     * Compile the ON conditions, assigning unique named placeholders
     * (:join_N) for value conditions.
     *
     * @param int $startIndex first placeholder index to use; callers
     *     compiling several clauses for one query must chain the returned
     *     next index so placeholders never collide across joins.
     * @return array{0: string, 1: array<string, mixed>, 2: int}
     *     [sql, bindings, nextPlaceholderIndex]
     */
    public function compileWithBindings(int $startIndex = 0): array
    {
        $parts = [];
        /** @var array<string, mixed> $bindings */
        $bindings = [];
        $index = $startIndex;
        foreach ($this->conditions as $i => $c) {
            $prefix = $i === 0 ? '' : ' ' . $c['boolean'] . ' ';
            $first = $this->compiler->quoteIdentifier($c['first']);
            if (($c['kind'] ?? 'column') === 'value') {
                $param = 'join_' . $index++;
                $parts[] = $prefix . $first . ' ' . $c['operator'] . ' :' . $param;
                $bindings[$param] = $c['bindings'][0] ?? null;
            } else {
                $second = $this->compiler->quoteIdentifier($c['second']);
                $parts[] = $prefix . $first . ' ' . $c['operator'] . ' ' . $second;
            }
        }
        return [implode('', $parts), $bindings, $index];
    }

    /**
     * Compile the ON conditions to SQL.
     *
     * NOTE: when the clause has value conditions (where()/orWhere()),
     * the SQL contains named :join_N placeholders — fetch the matching
     * bindings via compileWithBindings(), or compile through
     * SqlCompiler::compileJoinsWithBindings(), which does both.
     */
    public function compile(): string
    {
        return $this->compileWithBindings(0)[0];
    }
}
