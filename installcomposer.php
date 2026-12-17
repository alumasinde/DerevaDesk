<?php
/**
 * installcomposer.php: installs Composer and your dependencies on shared
 * hosting where allow_url_fopen is off and memory limits are tight.
 *
 * Usage (run from the project root, where composer.json lives):
 *   php installcomposer.php                 # install composer if needed, then `composer install`
 *   php installcomposer.php update          # run `composer update` instead
 *   php installcomposer.php "require twig/twig"   # any composer command
 *
 * Safe to leave in a webroot: it refuses to run over HTTP.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(__DIR__);
$php = PHP_BINARY; // run child processes with the same PHP binary you invoked
$cmd = trim(implode(' ', array_map('escapeshellarg', array_slice($argv, 1))));
if ($cmd === '') {
    $cmd = 'install --no-dev -o';
}
$env = 'COMPOSER_ALLOW_SUPERUSER=1 ';

say("== installcomposer: " . getcwd());

// 1) Composer already available?
$global = trim((string) shell_exec('command -v composer 2>/dev/null'));
if ($global !== '') {
    say("Found global composer at $global");
    $composer = $global;
} elseif (is_file(__DIR__ . '/composer.phar')) {
    $composer = __DIR__ . '/composer.phar';
} else {
    // 2) Download the installer with curl (allow_url_fopen is off) and check
    // it against the signature composer.github.io publishes.
    say('Downloading composer installer...');
    run('curl -sS https://getcomposer.org/installer -o composer-setup.php', true)
        || run('wget -q https://getcomposer.org/installer -O composer-setup.php', true)
        || fail('Could not download composer-setup.php (no curl/wget).');
    $expected = trim((string) shell_exec('curl -sS https://composer.github.io/installer.sig 2>/dev/null'));
    if ($expected !== '' && hash_file('sha384', 'composer-setup.php') !== strtolower($expected)) {
        @unlink('composer-setup.php');
        fail('composer-setup.php signature mismatch; refusing to run a tampered installer.');
    }
    run(escapeshellarg($php) . ' -d allow_url_fopen=1 composer-setup.php', true)
        || fail('Composer installer failed.');
    @unlink('composer-setup.php');
    is_file(__DIR__ . '/composer.phar') || fail('composer.phar missing after install.');
    $composer = __DIR__ . '/composer.phar';
    say('Composer installed -> composer.phar');
}

// 3) Run the composer command with fopen + memory fixes baked in.
$code = run($env . escapeshellarg($php) . ' -d allow_url_fopen=1 -d memory_limit=-1 '
    . escapeshellarg($composer) . ' ' . $cmd);
exit($code === 0 ? 0 : $code);

function run(string $command, bool $quiet = false): bool|int
{
    if (!$quiet) {
        say('$ ' . $command);
    }
    passthru($command, $code);
    return $quiet ? ($code === 0) : $code;
}

function say(string $m): void
{
    fwrite(STDOUT, $m . "\n");
}

function fail(string $m): void
{
    fwrite(STDERR, "FAIL: $m\n");
    exit(1);
}
