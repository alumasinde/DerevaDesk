<?php

declare(strict_types=1);

// Helpers shared by the local-development scripts (bin/serve, bin/dev, bin/worker,
// bin/setup, bin/tailwind, bin/db-create, bin/key-generate, bin/lint). They run the
// same on Windows, Linux and macOS, so nothing here calls a shell.

use App\Core\Config;

const DD_BASE_PATH = __DIR__ . '/..';

function dd_base_path(string $path = ''): string
{
    $base = (string) realpath(DD_BASE_PATH);
    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/'));
}

/** Stops with a message when `composer install` has not been run yet. */
function dd_require_vendor(): void
{
    $autoload = dd_base_path('vendor/autoload.php');
    if (!is_file($autoload)) {
        fwrite(STDERR, "Composer packages are missing. Run `composer install` first.\n");
        exit(1);
    }
    require_once $autoload;
}

/**
 * Runs a command with this terminal's output, without a shell, and returns its exit code.
 *
 * @param list<string> $command
 */
function dd_run(array $command, ?string $cwd = null): int
{
    $process = dd_start($command, $cwd);
    return $process === null ? 1 : proc_close($process);
}

/**
 * Starts a command in the background, sharing this terminal's output.
 *
 * @param list<string> $command
 * @return resource|null
 */
function dd_start(array $command, ?string $cwd = null)
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $cwd ?? dd_base_path());
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . implode(' ', $command) . "\n");
        return null;
    }
    return $process;
}

/** The PHP that is running this script, so Composer's `@php` and plain `php` both work. */
function dd_php(): string
{
    return PHP_BINARY;
}

/** Writes KEY=value into .env, replacing the line if it exists. */
function dd_set_env_value(string $envFile, string $key, string $value): void
{
    $contents = is_file($envFile) ? (string) file_get_contents($envFile) : '';
    $line = $key . '=' . $value;
    $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
    $contents = preg_match($pattern, $contents) === 1
        ? (string) preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $contents, 1)
        : rtrim($contents, "\r\n") . PHP_EOL . $line . PHP_EOL;
    file_put_contents($envFile, $contents);
}

/** Reads one value straight from a .env file (without loading it into the environment). */
function dd_env_file_value(string $envFile, string $key): ?string
{
    if (!is_file($envFile)) {
        return null;
    }
    $value = null;
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^' . preg_quote($key, '/') . '=(.*)$/', $line, $m) === 1) {
            $value = trim($m[1]);
        }
    }
    if ($value === null) {
        return null;
    }
    return preg_match('/^"(.*)"$|^\'(.*)\'$/', $value, $m) === 1 ? ($m[1] !== '' ? $m[1] : ($m[2] ?? '')) : $value;
}

/**
 * The command that runs PHP's built-in web server on public/, after the checks that help a
 * first run (no .env, no built styles, port already taken). Null means it cannot start.
 *
 * @param array<string, string|false> $options host and port from the command line
 * @return list<string>|null
 */
function dd_serve_command(array $options): ?array
{
    $basePath = dd_base_path();
    $config = Config::load($basePath);
    $host = (string) ($options['host'] ?? $config->string('SERVE_HOST', '127.0.0.1'));
    $urlPort = parse_url($config->string('APP_URL'), PHP_URL_PORT);
    $port = (int) ($options['port'] ?? $config->get('SERVE_PORT') ?? ($urlPort ?: 8080));

    if (!is_file($basePath . '/.env')) {
        fwrite(STDERR, "Warning: there is no .env file. Run `composer setup` (or copy .env.example to .env).\n");
    }
    if (!is_file($basePath . '/public/assets/app.css')) {
        fwrite(STDERR, "Warning: styles are not built yet, so pages will look plain. Run `composer css` (or use `composer dev`).\n");
    }

    $shown = $host === '0.0.0.0' ? '127.0.0.1' : $host;
    $probe = @fsockopen($shown, $port, $errno, $errstr, 0.5);
    if (is_resource($probe)) {
        fclose($probe);
        fwrite(STDERR, "Port {$port} is already in use. Stop the other server or pass --port=8081.\n");
        return null;
    }

    // Several workers let HTMX requests run side by side. PHP supports this on Linux and macOS only.
    if (PHP_OS_FAMILY !== 'Windows' && getenv('PHP_CLI_SERVER_WORKERS') === false) {
        putenv('PHP_CLI_SERVER_WORKERS=4');
    }

    echo "DerevaDesk is running on http://{$shown}:{$port} (press Ctrl+C to stop)\n";
    if (is_int($urlPort) && $urlPort !== $port) {
        echo "Note: APP_URL in .env uses port {$urlPort}. Set it to http://{$shown}:{$port} so links and SMS texts point here.\n";
    }

    // The same limits as docker/php.ini, so uploads and memory behave as they do in Docker.
    $public = $basePath . DIRECTORY_SEPARATOR . 'public';
    return [
        dd_php(),
        '-d', 'memory_limit=256M',
        '-d', 'upload_max_filesize=8M',
        '-d', 'post_max_size=10M',
        '-d', 'date.timezone=UTC',
        '-d', 'session.use_strict_mode=1',
        '-d', 'expose_php=Off',
        '-S', "{$host}:{$port}",
        '-t', $public,
        $public . DIRECTORY_SEPARATOR . 'index.php',
    ];
}

// Tailwind standalone CLI: the version and checksums match the Dockerfile and CI.
const TAILWIND_VERSION = 'v4.1.18';
const TAILWIND_SHA256 = [
    'tailwindcss-linux-arm64' => '7a7702db6c93718a9b6655d455304edda18600f5a4f195242342ed3b5b70ebe8',
    'tailwindcss-linux-arm64-musl' => 'd91db14d9fd70292cc4b924e26242499219d998c2e8ee57aaafbd75edb0602f7',
    'tailwindcss-linux-x64' => '737becf8d4ad1115ea98df69fa94026d402ca8feb91306a035b5b004167da8dd',
    'tailwindcss-linux-x64-musl' => '23ccf6c95db9161e4dbff19b5a2d4bb3be12d40067e2d0463ba794b0d9d1bd66',
    'tailwindcss-macos-arm64' => '7f27711dceac1a580b6ad58ddac46e59202c85a6c16f2f08f6fdcdee261008e1',
    'tailwindcss-macos-x64' => '1e8a77fd796a3a4aa3d8727887de926ef9d38477aba113fd7c32c0d31a32a3ab',
    'tailwindcss-windows-x64.exe' => '55bc5a2e294520a74fe3523eaa11915ef50047e7228a545aa181ec413cf52612',
];

/**
 * The Tailwind command that builds public/assets/app.css once (minified) or on every change.
 * Uses TAILWIND_BIN from .env when set, otherwise the pinned standalone CLI.
 *
 * @return list<string>
 */
function dd_tailwind_command(bool $watch): array
{
    $basePath = dd_base_path();
    $binary = Config::load($basePath)->get('TAILWIND_BIN');
    if ($binary === null) {
        $binary = tailwind_binary($basePath);
    } elseif (!is_file($binary)) {
        fwrite(STDERR, "TAILWIND_BIN in .env points at {$binary}, which does not exist.\n");
        exit(1);
    }
    return [$binary, '-i', 'resources/css/app.css', '-o', 'public/assets/app.css', $watch ? '--watch=always' : '--minify'];
}

/** Returns the path of the pinned Tailwind CLI, downloading and checking it the first time. */
function tailwind_binary(string $basePath): string
{
    $asset = tailwind_asset();
    $target = $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'bin'
        . DIRECTORY_SEPARATOR . TAILWIND_VERSION . '-' . $asset;
    if (is_file($target)) {
        return $target;
    }

    $url = 'https://github.com/tailwindlabs/tailwindcss/releases/download/' . TAILWIND_VERSION . '/' . $asset;
    echo "Downloading Tailwind " . TAILWIND_VERSION . " ({$asset}) once...\n";
    @mkdir(dirname($target), 0775, true);
    $part = $target . '.part';
    $file = fopen($part, 'wb');
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_FILE => $file,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 300,
    ]);
    $ok = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);
    fclose($file);

    if ($ok !== true) {
        @unlink($part);
        fwrite(STDERR, "Could not download Tailwind: {$error}\n"
            . "Download {$url}\nand save it as {$target}\n"
            . "(on Windows a 'certificate' error usually means curl.cainfo is not set in php.ini).\n");
        exit(1);
    }
    if (!hash_equals(TAILWIND_SHA256[$asset], (string) hash_file('sha256', $part))) {
        @unlink($part);
        fwrite(STDERR, "The downloaded Tailwind file did not match its expected SHA-256, so it was deleted.\n");
        exit(1);
    }
    rename($part, $target);
    chmod($target, 0755);
    return $target;
}

/** The release file for this operating system and processor. */
function tailwind_asset(): string
{
    $machine = strtolower(php_uname('m'));
    $arm = str_contains($machine, 'arm') || str_contains($machine, 'aarch64');
    return match (PHP_OS_FAMILY) {
        'Windows' => 'tailwindcss-windows-x64.exe',
        'Darwin' => $arm ? 'tailwindcss-macos-arm64' : 'tailwindcss-macos-x64',
        default => 'tailwindcss-linux-' . ($arm ? 'arm64' : 'x64') . (is_file('/etc/alpine-release') ? '-musl' : ''),
    };
}
