<?php

declare(strict_types=1);

// Composer resolution (audit #2 R3C-N9).
//
// The Composer audit step used to run bare `composer`, which fails with
// exit 127 in non-interactive shells where `composer` is not on PATH.
// Resolve it with this fallback chain instead (first usable candidate wins):
//   1. `composer` found on PATH.
//   2. The `COMPOSER` environment variable, when set (a path to the
//      composer binary/phar, or a bare name resolved from PATH).
//   3. `~/workspace/bin/composer` — the workspace composer shim.
//   4. `~/.local/bin/composer` — a per-user Composer install.
//   5. `bin/composer` found by walking up from the repository root — the
//      same workspace shim as (3), for shells where HOME is unset
//      (e.g. `env -i`), so `~` cannot be expanded.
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
 * Resolve composer via the fallback chain documented at the top of this file.
 *
 * @return array{command: ?string, source: string, checked: string[]}
 *   `command` is the escaped shell command for the resolved composer, or
 *   null when nothing was usable; `source` describes where it came from
 *   (or is empty when unresolved); `checked` lists every location tried.
 */
function releaseCheckResolveComposer(string $repoRoot): array
{
    $checked = [];

    $checked[] = 'composer on PATH';
    $onPath = releaseCheckFindOnPath('composer');
    if ($onPath !== null) {
        return [
            'command' => releaseCheckComposerCommand($onPath),
            'source' => "composer on PATH ({$onPath})",
            'checked' => $checked,
        ];
    }

    $envComposer = getenv('COMPOSER');
    if (is_string($envComposer) && trim($envComposer) !== '') {
        $envComposer = trim($envComposer);
        $checked[] = "\$COMPOSER={$envComposer}";
        $candidate = str_contains($envComposer, '/')
            ? releaseCheckExpandHome($envComposer, releaseCheckHomeDir())
            : releaseCheckFindOnPath($envComposer);
        if (is_string($candidate) && is_file($candidate)
            && (is_executable($candidate) || str_ends_with($candidate, '.phar'))) {
            return [
                'command' => releaseCheckComposerCommand($candidate),
                'source' => "\$COMPOSER ({$candidate})",
                'checked' => $checked,
            ];
        }
        // An explicit $COMPOSER that points nowhere is not fatal on its
        // own: keep looking at the documented fallbacks, and report it
        // in the error message if nothing else resolves either.
    }

    $home = releaseCheckHomeDir();
    foreach (['~/workspace/bin/composer', '~/.local/bin/composer'] as $relative) {
        $candidate = releaseCheckExpandHome($relative, $home);
        $checked[] = $candidate;
        if (is_file($candidate)
            && (is_executable($candidate) || str_ends_with($candidate, '.phar'))) {
            return [
                'command' => releaseCheckComposerCommand($candidate),
                'source' => $candidate,
                'checked' => $checked,
            ];
        }
    }

    // Walk up from the repository root: the workspace shim lives at
    // <workspace>/bin/composer, and this finds it even when HOME is unset.
    $dir = $repoRoot;
    while (true) {
        $candidate = ($dir === '/' ? '' : $dir) . '/bin/composer';
        $checked[] = $candidate;
        if (is_file($candidate)
            && (is_executable($candidate) || str_ends_with($candidate, '.phar'))) {
            return [
                'command' => releaseCheckComposerCommand($candidate),
                'source' => $candidate . ' (found by walking up from the repository root)',
                'checked' => $checked,
            ];
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }

    return ['command' => null, 'source' => '', 'checked' => $checked];
}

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
    ['name' => 'PHPUnit', 'cmd' => $php . ' vendor/bin/phpunit --no-progress'],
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
        fwrite(STDERR, "[FAIL] Composer audit: `composer` not found.\n");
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
