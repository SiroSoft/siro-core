<?php

declare(strict_types=1);

// Composer resolution for scripts/release-check.php (audit #2 R3C-N9,
// hardened in audit #3 R1C-C2).
//
// Kept in its own file so the resolver is unit-testable without running
// the whole release gate (see tests/cli/Audit3CliFixTest.php).
//
// Fallback chain (first VERIFIED candidate wins):
//   1. The `COMPOSER` environment variable, when set (a path to the
//      composer binary/phar, or a bare name resolved from PATH). An
//      explicit $COMPOSER is honoured or fails loudly: a missing,
//      unusable or unverifiable value aborts resolution with a clear
//      error instead of silently falling through to another composer.
//   2. `composer` found on PATH.
//   3. `~/workspace/bin/composer` — the workspace composer shim.
//   4. `~/.local/bin/composer` — a per-user Composer install.
//   5. `bin/composer` found by walking up from the repository root —
//      but never past the repository boundary: the walk stops at the
//      first directory containing a `composer.json` or `.git`, so a
//      parent directory's `bin/composer` can never hijack the gate.
//
// Every candidate is verified before it is trusted: it must run with
// `--version`, exit 0, and print a `Composer version X.Y` line. A stub
// executable that merely exits 0 is rejected (and the resolver keeps
// looking at the later fallbacks, except for an explicit $COMPOSER,
// which fails loudly instead). The probe has a 10 s timeout so a
// hanging candidate cannot stall the gate.
//
// A `.phar` candidate without the executable bit is run through the same
// PHP interpreter that runs this script (PHP_BINARY).

function releaseCheckHomeDir(): string
{
    $home = getenv('HOME');
    if (is_string($home) && $home !== '') {
        return $home;
    }
    $home = $_SERVER['HOME'] ?? '';
    if (is_string($home) && $home !== '') {
        return $home;
    }
    // Last resort only: the passwd entry can disagree with $HOME on hosts
    // where the process runs as a different uid than the workspace owner.
    if (function_exists('posix_getpwuid') && function_exists('posix_getuid')) {
        $pw = posix_getpwuid(posix_getuid());
        if (is_array($pw) && !empty($pw['dir'])) {
            return (string) $pw['dir'];
        }
    }
    return '';
}

function releaseCheckExpandHome(string $path, string $home): string
{
    if ($home === '') {
        return $path;
    }
    if ($path === '~') {
        return $home;
    }
    if (str_starts_with($path, '~/')) {
        return $home . substr($path, 1);
    }
    return $path;
}

function releaseCheckFindOnPath(string $name): ?string
{
    $path = getenv('PATH');
    if (!is_string($path) || $path === '') {
        return null;
    }
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        if ($dir === '') {
            continue;
        }
        $candidate = rtrim($dir, '/') . '/' . $name;
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function releaseCheckComposerCommand(string $candidate): string
{
    if (str_ends_with($candidate, '.phar') && is_file($candidate) && !is_executable($candidate)) {
        return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($candidate);
    }
    return escapeshellarg($candidate);
}

/**
 * Check that a composer candidate really is Composer: run it with
 * `--version` and require exit 0 plus a `Composer version X.Y` line.
 *
 * @param string $command the escaped shell command for the candidate
 *   (as built by releaseCheckComposerCommand()).
 */
function releaseCheckVerifyComposer(string $command): bool
{
    $process = proc_open(
        $command . ' --version 2>&1',
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        return false;
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $output = '';
    $exitCode = null;
    $deadline = microtime(true) + 10.0;
    while (true) {
        $chunk = stream_get_contents($pipes[1]);
        if (is_string($chunk)) {
            $output .= $chunk;
        }
        $chunk = stream_get_contents($pipes[2]);
        if (is_string($chunk)) {
            $output .= $chunk;
        }
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process);
            break;
        }
        usleep(50_000);
    }
    // Drain whatever is left in the pipes before closing them.
    foreach ([$pipes[1], $pipes[2]] as $pipe) {
        $rest = stream_get_contents($pipe);
        if (is_string($rest)) {
            $output .= $rest;
        }
        fclose($pipe);
    }
    $closeCode = proc_close($process);
    if ($exitCode === null || $exitCode === -1) {
        $exitCode = (int) $closeCode;
    }
    return $exitCode === 0 && preg_match('/Composer version \d+\.\d+/i', $output) === 1;
}

/**
 * Resolve composer via the fallback chain documented at the top of this file.
 *
 * @return array{command: ?string, source: string, checked: string[], error: ?string, rejected: string[]}
 *   `command` is the escaped shell command for the resolved composer, or
 *   null when nothing was usable; `source` describes where it came from
 *   (or is empty when unresolved); `checked` lists every location tried
 *   (rejected candidates are annotated); `error` is set only when an
 *   explicit $COMPOSER was unusable (a loud failure, not a fall-through);
 *   `rejected` lists candidates that failed the --version check.
 */
function releaseCheckResolveComposer(string $repoRoot): array
{
    $checked = [];
    $rejected = [];
    $home = releaseCheckHomeDir();

    // Composer needs HOME (or COMPOSER_HOME) to run the --version probe;
    // a bare `env -i` shell provides neither. Supply the resolved home
    // dir, mirroring what the audit step does for the real run below.
    if ($home !== ''
        && (getenv('HOME') === false || getenv('HOME') === '')
        && (getenv('COMPOSER_HOME') === false || getenv('COMPOSER_HOME') === '')
    ) {
        putenv('HOME=' . $home);
    }

    // 1. An explicit $COMPOSER is honoured or fails loudly (audit #3
    //    R1C-C2): a bad explicit setting must never be silently
    //    overridden by a different composer.
    $envComposer = getenv('COMPOSER');
    if (is_string($envComposer) && trim($envComposer) !== '') {
        $envComposer = trim($envComposer);
        $checked[] = "\$COMPOSER={$envComposer}";
        $candidate = str_contains($envComposer, '/')
            ? releaseCheckExpandHome($envComposer, $home)
            : releaseCheckFindOnPath($envComposer);
        if (!is_string($candidate) || !is_file($candidate)
            || (!is_executable($candidate) && !str_ends_with($candidate, '.phar'))
        ) {
            return [
                'command' => null,
                'source' => '',
                'checked' => $checked,
                'error' => "explicit \$COMPOSER '{$envComposer}' does not point at a usable composer",
                'rejected' => $rejected,
            ];
        }
        $command = releaseCheckComposerCommand($candidate);
        if (!releaseCheckVerifyComposer($command)) {
            return [
                'command' => null,
                'source' => '',
                'checked' => $checked,
                'error' => "explicit \$COMPOSER '{$envComposer}' failed the --version check"
                    . ' (it is not really Composer)',
                'rejected' => $rejected,
            ];
        }
        return [
            'command' => $command,
            'source' => "\$COMPOSER ({$candidate})",
            'checked' => $checked,
            'error' => null,
            'rejected' => $rejected,
        ];
    }

    // 2. `composer` found on PATH — verified, not trusted blindly. A
    //    candidate that fails the check is rejected and the chain moves on.
    $checked[] = 'composer on PATH';
    $onPath = releaseCheckFindOnPath('composer');
    if ($onPath !== null) {
        $command = releaseCheckComposerCommand($onPath);
        if (releaseCheckVerifyComposer($command)) {
            return [
                'command' => $command,
                'source' => "composer on PATH ({$onPath})",
                'checked' => $checked,
                'error' => null,
                'rejected' => $rejected,
            ];
        }
        $rejected[] = $onPath;
        $checked[] = "{$onPath} (rejected: failed the --version check)";
    }

    // 3./4. Home shims.
    foreach (['~/workspace/bin/composer', '~/.local/bin/composer'] as $relative) {
        $candidate = releaseCheckExpandHome($relative, $home);
        $checked[] = $candidate;
        if (!is_file($candidate)
            || (!is_executable($candidate) && !str_ends_with($candidate, '.phar'))
        ) {
            continue;
        }
        $command = releaseCheckComposerCommand($candidate);
        if (releaseCheckVerifyComposer($command)) {
            return [
                'command' => $command,
                'source' => $candidate,
                'checked' => $checked,
                'error' => null,
                'rejected' => $rejected,
            ];
        }
        $rejected[] = $candidate;
        $checked[] = "{$candidate} (rejected: failed the --version check)";
    }

    // 5. Walk up from the repository root — but never past the repository
    //    boundary: stop at the first directory containing a composer.json
    //    or .git, so a parent directory's bin/composer can never hijack
    //    the gate (audit #3 R1C-C2). The workspace-shim case this walk
    //    used to serve is covered by step 3 via the passwd home dir when
    //    the gate runs as the workspace owner; a bare `env -i` run as a
    //    different user (e.g. root) no longer resolves and fails loudly
    //    with the locations checked instead of running a stranger's
    //    composer from a parent directory.
    $dir = $repoRoot;
    while (true) {
        $candidate = ($dir === '/' ? '' : $dir) . '/bin/composer';
        $checked[] = $candidate;
        if (is_file($candidate)
            && (is_executable($candidate) || str_ends_with($candidate, '.phar'))
        ) {
            $command = releaseCheckComposerCommand($candidate);
            if (releaseCheckVerifyComposer($command)) {
                return [
                    'command' => $command,
                    'source' => $candidate . ' (found by walking up from the repository root)',
                    'checked' => $checked,
                    'error' => null,
                    'rejected' => $rejected,
                ];
            }
            $rejected[] = $candidate;
            $checked[] = "{$candidate} (rejected: failed the --version check)";
        }
        if (is_file($dir . '/composer.json') || is_dir($dir . '/.git')) {
            break;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }

    return ['command' => null, 'source' => '', 'checked' => $checked, 'error' => null, 'rejected' => $rejected];
}
