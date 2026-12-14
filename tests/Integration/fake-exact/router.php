<?php

declare(strict_types=1);

/*
 * A fake Exact Online for the integration suite, served by
 *
 *     PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:$PORT tests/Integration/fake-exact/router.php
 *
 * FAKE_EXACT_DIR names the run directory that holds the control files and the logs:
 *
 * - FAKE_EXACT_TOKEN_DELAY     seconds every token request waits before it is answered
 * - FAKE_EXACT_BUSINESS_DELAY  seconds every API request waits before it is answered
 * - FAKE_EXACT_TOKEN_HOLD      while it exists, a refresh_token grant waits after its arrival
 *                              until FAKE_EXACT_TOKEN_RELEASE exists (at most 30 seconds)
 * - FAKE_EXACT_TOKEN_SCRIPT    a JSON list of token answers, used in order: a pair
 *                              ({access_token, refresh_token, expires_in}) or {status, body}.
 *                              Past its end, pairs are generated: "refreshed-access-N" /
 *                              "refreshed-refresh-N" for a refresh, "connected-…-N" for a
 *                              code exchange, N counting every token answer of the run.
 * - arrivals.log               one JSON line per token request as it arrives
 * - requests.log               one JSON line per answered request: path, method,
 *                              grant_type, refresh_token and bearer (sha256), issued (sha256
 *                              of the refresh token answered), status, start, end, pid
 *
 * Lines are appended under an exclusive lock, so concurrent server workers never mix them.
 * Every wait is bounded.
 */

$directory = getenv('FAKE_EXACT_DIR');

if (! is_string($directory) || ! is_dir($directory)) {
    http_response_code(500);
    echo 'FAKE_EXACT_DIR is not set.';

    return;
}

$start = microtime(true);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

$hash = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? hash('sha256', $value) : null;

$control = static function (string $name) use ($directory): ?string {
    $file = "{$directory}/{$name}";

    return is_file($file) ? trim((string) file_get_contents($file)) : null;
};

$append = static function (string $file, array $line) use ($directory): void {
    file_put_contents("{$directory}/{$file}", json_encode($line, JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND | LOCK_EX);
};

$pause = static function (?string $seconds): void {
    $seconds = is_numeric($seconds) ? min((float) $seconds, 30.0) : 0.0;

    if ($seconds > 0) {
        usleep((int) round($seconds * 1_000_000));
    }
};

$counter = static function () use ($directory): int {
    $handle = fopen("{$directory}/token-counter", 'c+');
    flock($handle, LOCK_EX);
    $count = (int) stream_get_contents($handle) + 1;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) $count);
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $count;
};

$respond = static function (int $status, array $body, array $fields = []) use ($append, $start, $method, $path): void {
    $append('requests.log', [
        'path' => $path,
        'method' => $method,
        ...$fields,
        'status' => $status,
        'start' => $start,
        'end' => microtime(true),
        'pid' => getmypid(),
    ]);

    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
};

if ($path === '/__ready') {
    echo 'ready';

    return;
}

if ($method === 'POST' && $path === '/api/oauth2/token') {
    $grant = is_string($_POST['grant_type'] ?? null) ? $_POST['grant_type'] : null;
    $fields = ['grant_type' => $grant, 'refresh_token' => $hash($_POST['refresh_token'] ?? null)];
    $append('arrivals.log', [...$fields, 'at' => microtime(true), 'pid' => getmypid()]);

    $pause($control('FAKE_EXACT_TOKEN_DELAY'));

    if ($grant === 'refresh_token' && $control('FAKE_EXACT_TOKEN_HOLD') !== null) {
        $deadline = microtime(true) + 30;

        while ($control('FAKE_EXACT_TOKEN_RELEASE') === null) {
            if (microtime(true) >= $deadline) {
                $respond(504, ['error' => 'held_too_long'], $fields);

                return;
            }

            usleep(10_000);
        }
    }

    $count = $counter();
    $script = json_decode($control('FAKE_EXACT_TOKEN_SCRIPT') ?? '[]', true);
    $answer = is_array($script) && is_array($script[$count - 1] ?? null) ? $script[$count - 1] : null;

    if (is_array($answer) && isset($answer['status'])) {
        $respond((int) $answer['status'], is_array($answer['body'] ?? null) ? $answer['body'] : [], $fields);

        return;
    }

    $kind = $grant === 'authorization_code' ? 'connected' : 'refreshed';
    $pair = $answer ?? ['access_token' => "{$kind}-access-{$count}", 'refresh_token' => "{$kind}-refresh-{$count}", 'expires_in' => '600'];

    $respond(200, [...$pair, 'token_type' => 'bearer'], [...$fields, 'issued' => $hash($pair['refresh_token'] ?? null)]);

    return;
}

if (str_starts_with($path, '/api/v1/')) {
    $pause($control('FAKE_EXACT_BUSINESS_DELAY'));

    $authorization = '';

    foreach (getallheaders() as $name => $value) {
        if (strcasecmp((string) $name, 'Authorization') === 0) {
            $authorization = (string) $value;
        }
    }

    $fields = ['bearer' => $hash(preg_match('/^Bearer\s+(\S+)$/', $authorization, $match) === 1 ? $match[1] : null)];

    if ($method === 'GET' && $path === '/api/v1/current/Me') {
        $respond(200, ['d' => ['results' => [['CurrentDivision' => 1]]]], $fields);
    } elseif ($method === 'GET' && preg_match('#^/api/v1/(\d+)/system/Divisions$#', $path, $match) === 1) {
        $respond(200, ['d' => ['results' => [['Code' => (int) $match[1], 'Description' => 'Integration division']]]], $fields);
    } elseif ($method === 'GET' && preg_match('#^/api/v1/\d+/crm/Accounts$#', $path) === 1) {
        $respond(200, ['d' => ['results' => []]], $fields);
    } elseif ($method === 'POST' && preg_match('#^/api/v1/\d+/salesinvoice/SalesInvoices$#', $path) === 1) {
        $respond(201, ['d' => ['InvoiceID' => '00000000-0000-0000-0000-00000000000a']], $fields);
    } else {
        $respond(404, ['error' => ['code' => '', 'message' => ['lang' => '', 'value' => 'Not found.']]], $fields);
    }

    return;
}

$respond(404, ['error' => 'not_found']);
