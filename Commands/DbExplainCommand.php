<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * @deprecated Use `php siro db:why <query_hash>` or `php siro db:why --query="SELECT ..."` instead.
 * This command forwards to DbWhyCommand (which runs EXPLAIN) instead of
 * printing a hint and exiting 0 without doing anything.
 */
final class DbExplainCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $this->write('');
        $this->write('  db:explain is deprecated — running db:why instead.');
        $this->write('');

        // F11: an argument that looks like SQL was silently forwarded as a
        // query hash, so `db:explain "SELECT ..."` always answered
        // "No traces found". Route SQL to `db:why --query=...` instead;
        // anything else is still treated as a hash.
        $first = trim((string) ($args[0] ?? ''));
        if (
            $first !== '' && preg_match(
                '/^(SELECT|EXPLAIN|WITH|INSERT|UPDATE|DELETE|SHOW|DESCRIBE|DESC|VALUES)\b/i',
                $first
            ) === 1
        ) {
            $sql = implode(' ', array_map(static fn(string $a): string => trim($a), $args));
            // DbWhyCommand prepends EXPLAIN QUERY PLAN itself.
            $sql = (string) preg_replace('/^EXPLAIN\s+/i', '', $sql);
            return (new DbWhyCommand($this->basePath))->run(['--query=' . $sql]);
        }

        return (new DbWhyCommand($this->basePath))->run($args);
    }
}
