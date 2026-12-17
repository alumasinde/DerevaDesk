#!/usr/bin/env php
<?php

declare(strict_types=1);

// Dev crawler: logs in and walks every same-origin GET link it can reach,
// recording non-2xx/3xx responses and pages containing an error banner.
//   php bin/crawl.php <base-url> <identifier> <password> <path-prefix...>
// Only GETs; never submits forms. Stops at 600 pages per prefix.

$base = rtrim((string) ($argv[1] ?? 'http://localhost:8081'), '/');
$identifier = (string) ($argv[2] ?? '');
$password = (string) ($argv[3] ?? '');
$prefixes = array_slice($argv, 4) ?: ['/'];

if ($identifier === '') {
    fwrite(STDERR, "Usage: php bin/crawl.php <base> <identifier> <password> [prefix...]\n");
    exit(1);
}

$jar = tempnam(sys_get_temp_dir(), 'crawl');

function req(string $url, string $jar, ?string $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    return [$status, $body, $loc];
}

// Login
[$s, $page] = req("$base/login", $jar);
preg_match('/_token" value="([^"]*)"/', $page, $m);
$token = $m[1] ?? '';
[$s, , $loc] = req("$base/login", $jar, http_build_query(['_token' => $token, 'identifier' => $identifier, 'password' => $password]));
if ($s !== 303) {
    fwrite(STDERR, "Login failed (HTTP {$s})\n");
    exit(1);
}
fwrite(STDOUT, "Logged in as {$identifier} -> {$loc}\n");

$seen = [];
$queue = [];
$bad = [];
// MSYS/Git Bash turns /s/foo args into S:/foo; normalise back to a URL path.
$prefixes = array_map(static fn (string $p): string => '/' . ltrim(preg_replace('#/{2,}|^[A-Za-z]:#', '/', $p), '/'), $prefixes);
foreach ($prefixes as $p) {
    $queue[] = $p;
}

while ($queue !== [] && count($seen) < 600) {
    $path = array_shift($queue);
    if (isset($seen[$path])) {
        continue;
    }
    $seen[$path] = true;
    [$status, $body, $loc] = req($base . $path, $jar);
    fwrite(STDOUT, "GET {$path} -> {$status}" . ($loc !== '' ? " -> {$loc}" : '') . "\n");
    if ($status >= 400) {
        $bad[] = [$status, $path];
        fwrite(STDOUT, "BAD {$status} {$path}\n");
    }
    if ($status === 200) {
        if (preg_match('/Something went wrong on our side|Reference:|error page/i', $body)) {
            $bad[] = ['500-page', $path];
        }
        preg_match_all('/href="(\/[^"#?]*)(?:\?[^"#]*)?"/', $body, $mm);
        foreach ($mm[1] as $href) {
            foreach ($prefixes as $p) {
                if (str_starts_with($href, $p) && !isset($seen[$href])) {
                    $queue[] = $href;
                }
            }
        }
    }
    if (in_array($status, [301, 302, 303, 307, 308], true) && $loc !== '' && str_starts_with($loc, $base)) {
        $locPath = parse_url($loc, PHP_URL_PATH);
        if (is_string($locPath) && !isset($seen[$locPath])) {
            $queue[] = $locPath;
        }
    }
}

fwrite(STDOUT, "\n=== " . count($seen) . " pages, " . count($bad) . " bad ===\n");
foreach ($bad as [$status, $path]) {
    fwrite(STDOUT, "{$status}\t{$path}\n");
}
