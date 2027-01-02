<?php

declare(strict_types=1);

// Composer resolution (audit #2 R3C-N9, hardened in audit #3 R1C-C2).
// See scripts/release-check-composer.php for the resolver itself.
//
// The Composer audit step used to run bare `composer`, which fails with
// exit 127 in non-interactive shells where `composer` is not on PATH.
// Resolve it with this fallback chain instead (first VERIFIED candidate wins):
//   1. The `COMPOSER` environment variable, when set (a path to the
//      composer binary/phar, or a bare name resolved from PATH). An
//      explicit $COMPOSER is honoured or fails loudly: a missing,
//      unusable or unverifiable value aborts resolution with a clear
//      error instead of silently falling through to another composer.
//   2. `composer` found on PATH.
//   3. `~/workspace/bin/composer` — the workspace composer shim.
//   4. `~/.local/bin/composer` — a per-user Composer install.
//   5. `bin/composer` found by walking up from the repository root —
//      but never past the repository boundary (the walk stops at the
//      first directory containing a `composer.json` or `.git`), so a
//      parent directory's `bin/composer` can never hijack the gate.
// Every candidate must pass a `--version` check (exit 0 plus a
// `Composer version X.Y` line) before it is trusted; a stub executable
// that merely exits 0 is rejected.
// A `.phar` candidate without the executable bit is run through the same
// PHP interpreter that runs this script (PHP_BINARY).
// Composer itself also needs HOME (or COMPOSER_HOME) to run; when the audit
// step runs in a bare environment that provides neither (e.g. `env -i`),
// the resolved home dir is supplied to the child process so the audit can
// run instead of failing inside Composer. This is a no-op when HOME or
// COMPOSER_HOME is already set, so normal runs are unaffected.
// If no candidate is usable, the audit step fails with a clear actionable
// error (naming every location checked) instead of a bare exit 127, and
// the remaining steps still run.

$strict = in_array('--strict', $argv ?? [], true);
$withProdDoctor = in_array('--with-prod-doctor', $argv ?? [], true);

// Use the interpreter running this script (PHP_BINARY), not a bare `php`
// from PATH — the check must run PHPStan/PHPUnit with the same PHP that
// runs the check itself (e.g. php8.4 on a host where `php` is 8.3).
$php = escapeshellarg(PHP_BINARY);

require_once __DIR__ . '/release-check-composer.php';

$repoRoot = dirname(__DIR__);
$composer = releaseCheckResolveComposer($repoRoot);
$composerMissing = $composer['command'] === null;

$steps = [
    [
        'name' => 'Composer audit',
        'cmd' => $composerMissing ? null : $composer['command'] . ' audit --no-interaction',
        'composer' => true,
    ],
    ['name' => 'PHPStan (Level Max)', 'cmd' => $php . ' vendor/bin/phpstan analyse --level=max --no-progress'
        . ' --memory-limit=1G'],
    // G4: redirect phpunit's stdin from /dev/null inside the script
    // itself — a TTY-less stdin left open made the gate hang ~17 min
    // waiting on phpunit (QC's first gate attempt); callers must not
    // have to remember to pipe stdin in.
    ['name' => 'PHPUnit', 'cmd' => $php . ' vendor/bin/phpunit --no-progress < /dev/null'],
    // Live-MySQL migration gate (audit #3 M20): the PHPUnit suite runs on
    // SQLite, so a migration MySQL rejects — e.g. a Blueprint auto index
    // name over the 64-byte identifier limit (ERROR 1059, live-proven) —
    // stays green without this step. The gate script runs the repo
    // migrations + generated DDL against real MySQL 8.0 in a scratch DB
    // (exit 0 PASS / 1 FAIL / 2 BLOCKED when no MySQL is reachable).
    // A BLOCKED result fails the gate: production equivalence cannot be
    // verified without a reachable MySQL. Configure it with
    // MYSQL_GATE_HOST/PORT/USER/PASSWORD (see the script's header).
    ['name' => 'MySQL migration gate', 'cmd' => $php . ' scripts/mysql-migration-gate.php'],
];

if ($strict) {
    $steps = array_merge($steps, [
        ['name' => 'Psalm Taint Analysis', 'cmd' => $php . ' vendor/bin/psalm --taint-analysis --no-progress'
            . ' --show-info=false --php-version=8.4'],
        ['name' => 'Fuzz Tests', 'cmd' => $php . ' scripts/fuzz.php'],
        ['name' => 'Chaos Tests', 'cmd' => $php . ' scripts/chaos-test.php'],
        ['name' => 'Mutation Tests (≥80% MSI)', 'cmd' => $php . ' vendor/bin/infection --min-msi=80'
            . ' --threads=4 --no-progress'],
        ['name' => 'Benchmark Regression', 'cmd' => $php . ' scripts/benchmark-ci.php'],
        ['name' => 'SBOM Generation', 'cmd' => $php . ' scripts/generate-sbom.php'],
        ['name' => 'Load Test', 'cmd' => $php . ' scripts/loadtest.php'],
    ]);
}

if ($withProdDoctor) {
    $steps[] = ['name' => 'Production Doctor', 'cmd' => $php . ' siro doctor --prod'];
}

$failures = 0;

// Version-consistency gate: Console::VERSION is the single source of truth.
// Guards against drift like APP_VERSION=0.28.1 while VERSION=1.0.0.
$versionGate = function (): bool {
    $root = dirname(__DIR__);
    $consoleFile = $root . '/Console.php';
    $content = is_file($consoleFile) ? (string) file_get_contents($consoleFile) : '';
    if (!preg_match("/const VERSION = '([^']+)'/", $content, $m)) {
        fwrite(STDERR, "[FAIL] Version gate: cannot parse Console::VERSION\n");
        return false;
    }
    $version = $m[1];
    if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
        fwrite(STDERR, "[FAIL] Version gate: malformed VERSION '{$version}'\n");
        return false;
    }
    $changelog = is_file($root . '/CHANGELOG.md') ? (string) file_get_contents($root . '/CHANGELOG.md') : '';
    if (!preg_match('/^## v(\d+\.\d+\.\d+)/m', $changelog, $cm) || $cm[1] !== $version) {
        fwrite(
            STDERR,
            "[FAIL] Version gate: CHANGELOG head '" . ($cm[1] ?? '?') . "' != Console::VERSION '{$version}'\n"
        );
        return false;
    }
    foreach (['.env.siro', '.env.bench'] as $envFile) {
        $path = $root . '/' . $envFile;
        if (!is_file($path)) {
            continue;
        }
        $env = (string) file_get_contents($path);
        if (preg_match('/^APP_VERSION=(.+)$/m', $env, $em) && trim($em[1], "\"' ") !== $version) {
            fwrite(STDERR, "[FAIL] Version gate: {$envFile} APP_VERSION '" . trim($em[1]) . "' != '{$version}'\n");
            return false;
        }
    }
    // Tag gate (#99): on a release build the git tag must equal VERSION.
    // The surfaces above can all agree with each other and still lag the
    // tag (v1.3.1 shipped reporting 1.3.0), so compare against the tag
    // itself: GITHUB_REF_NAME in CI, else a vX.Y.Z tag pointing at HEAD.
    $tag = getenv('GITHUB_REF_NAME');
    if (!is_string($tag) || !preg_match('/^v\d+\.\d+\.\d+$/', $tag)) {
        $tag = '';
        if (function_exists('shell_exec')) {
            $pointing = trim((string) shell_exec(
                'git -C ' . escapeshellarg($root) . ' tag --points-at HEAD 2>/dev/null'
            ));
            foreach (explode("\n", $pointing) as $candidate) {
                if (preg_match('/^v\d+\.\d+\.\d+$/', trim($candidate))) {
                    $tag = trim($candidate);
                    break;
                }
            }
        }
    }
    if ($tag !== '' && ltrim($tag, 'v') !== $version) {
        fwrite(STDERR, "[FAIL] Version gate: git tag '{$tag}' != Console::VERSION '{$version}'\n");
        return false;
    }
    fwrite(STDOUT, "[OK] Version gate ({$version})\n");
    return true;
};

fwrite(STDOUT, "\n==> Version gate\n");
if (!$versionGate()) {
    $failures++;
}

foreach ($steps as $step) {
    fwrite(STDOUT, "\n==> {$step['name']}\n");

    if (($step['composer'] ?? false) && $composerMissing) {
        // An explicit $COMPOSER that is unusable fails loudly (audit #3
        // R1C-C2) instead of being silently overridden; the plain
        // not-found message below is only for "nothing resolved at all".
        if (($composer['error'] ?? null) !== null && $composer['error'] !== '') {
            fwrite(STDERR, "[FAIL] Composer audit: {$composer['error']}.\n");
        } else {
            fwrite(STDERR, "[FAIL] Composer audit: `composer` not found.\n");
        }
        fwrite(STDERR, "Checked:\n  - " . implode("\n  - ", $composer['checked']) . "\n");
        fwrite(
            STDERR,
            "To fix: install Composer (https://getcomposer.org/download/) and either add it to your PATH,"
            . " set COMPOSER=/path/to/composer, or place it at ~/workspace/bin/composer"
            . " or ~/.local/bin/composer — then re-run scripts/release-check.php.\n"
        );
        $failures++;
        continue;
    }

    if (($step['composer'] ?? false) && $composer['source'] !== '') {
        fwrite(STDOUT, "(using {$composer['source']})\n");
        if (($composer['rejected'] ?? []) !== []) {
            fwrite(
                STDOUT,
                '(note: rejected candidate(s) that failed the --version check: '
                . implode(', ', $composer['rejected']) . ")\n"
            );
        }
        // Composer needs HOME (or COMPOSER_HOME) to run; a bare `env -i`
        // shell provides neither. Supply the resolved home dir to the child
        // process so the audit can run instead of failing inside Composer.
        // No-op when HOME or COMPOSER_HOME is already set.
        if ((getenv('HOME') === false || getenv('HOME') === '')
            && (getenv('COMPOSER_HOME') === false || getenv('COMPOSER_HOME') === '')) {
            $fallbackHome = releaseCheckHomeDir();
            if ($fallbackHome !== '') {
                putenv('HOME=' . $fallbackHome);
            }
        }
    }

    passthru($step['cmd'], $code);

    if ($code !== 0) {
        $failures++;
        fwrite(STDERR, "[FAIL] {$step['name']} exited with code {$code}\n");
    } else {
        fwrite(STDOUT, "[OK] {$step['name']}\n");
    }
}

if ($failures > 0) {
    fwrite(STDERR, "\nRelease check completed with {$failures} failure(s).\n");
    exit(1);
}

fwrite(STDOUT, "\nRelease check passed.\n");
exit(0);
