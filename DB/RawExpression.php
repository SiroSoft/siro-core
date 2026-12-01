<?php

declare(strict_types=1);

namespace Siro\Core\DB;

final class RawExpression
{
    /**
     * Explicit raw SQL. This is the supported escape hatch for expressions
     * the query builder cannot represent (e.g. `COUNT(*)`, `YEAR(x)`) —
     * since L13, `select()`/`groupBy()` direct callers here instead of
     * accepting function-like strings. The value bypasses parameter
     * binding, so it must only ever hold trusted, sanitized SQL; never
     * interpolate user input into it.
     */
    public function __construct(private readonly string $value)
    {
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
