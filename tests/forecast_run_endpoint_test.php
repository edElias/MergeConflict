<?php
// MER-66: forecast_run.php acceptance tests. Run scripts/init_db.php first.
// Starts PHP's built-in server on a free local port, signs in with the local mock admin,
// and checks the endpoint's response against getCurrentForecast() (MER-68) for whatever is
// at the real path: 200 with the run when it is valid, 503 with the reason when it is
// missing or invalid. When the run is available, one test commitment is added to the
// database for a single request and deleted again.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/forecast_current_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

// Returns [status, headers (lower-case name => value), body]; never follows redirects.
function request(string $url, ?string $cookie = null, ?array $post = null): array
{
    $headers = $cookie ? "Cookie: $cookie\r\n" : '';
    $options = ['method' => 'GET', 'follow_location' => 0, 'ignore_errors' => true, 'header' => $headers];
    if ($post !== null) {
        $options = ['method' => 'POST', 'content' => http_build_query($post),
            'header' => $headers . "Content-Type: application/x-www-form-urlencoded\r\n"] + $options;
    }
    $stream = fopen($url, 'r', false, stream_context_create(['http' => $options]));
    $lines = stream_get_meta_data($stream)['wrapper_data'];
    $body = stream_get_contents($stream);
    fclose($stream);
    preg_match('/ (\d{3})/', $lines[0] ?? '', $m);
    $parsed = [];
    foreach (array_slice($lines, 1) as $line) {
        [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
        $parsed[strtolower($name)][] = $value;
    }
    return [(int) ($m[1] ?? 0), $parsed, $body];
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../public'],
    [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
$base = "http://127.0.0.1:$port";

try {
    echo '=== MER-66 Endpoint Tests ===' . PHP_EOL;
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }

    [$status, $headers] = request("$base/forecast_run.php");
    check($status === 302 && ($headers['location'][0] ?? '') === 'login.php?expired=1',
        'Without a session the endpoint redirects to the login page, like every page');

    [$status, $headers] = request("$base/authenticate.php", null, ['username' => 'admin', 'password' => 'password123']);
    $cookie = null;
    foreach ($headers['set-cookie'] ?? [] as $set) {
        if (str_starts_with($set, 'PHPSESSID=')) {
            $cookie = explode(';', $set)[0];
        }
    }
    check($status === 302 && ($headers['location'][0] ?? '') === 'dashboard.php' && $cookie !== null, 'The mock admin signs in');

    [$status, $headers, $body] = request("$base/forecast_run.php", $cookie);
    $expected = getCurrentForecast($pdo);
    $payload = json_decode((string) $body, true);
    check(str_starts_with($headers['content-type'][0] ?? '', 'application/json'), 'Content-Type is application/json');
    check(($headers['cache-control'][0] ?? '') === 'no-store', 'The response is not cached');
    check($payload === $expected, 'The body is the current forecast (' . ($expected['available'] ? 'available run' : $expected['reason']) . ')');
    if ($expected['available']) {
        check($status === 200 && $payload['run']['starting_cash_cents'] === $expected['run']['starting_cash_cents'], 'A valid run is returned with 200');
        check(is_int($payload['run']['totals']['ending_balance_with_ml_lower_cents'] ?? null)
            && is_int($payload['run']['totals']['ending_balance_with_ml_upper_cents'] ?? null)
            && is_string($payload['run']['weeks'][4]['ending_balance_with_ml_lower'] ?? null),
            'The ending balance range is in the response (strings and cents)');

        // MER-68: a commitment saved now is in the next response; no restart, no cache.
        $fund = (int) $pdo->query('SELECT id FROM funds WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
        $testCommitment = create_commitment($pdo, ['fund_id' => (string) $fund, 'name' => 'MER-68 endpoint test',
            'amount' => '1234.56', 'due_date' => $expected['run']['weeks'][2]['first_day'], 'description' => '']);
        [$status, , $body] = request("$base/forecast_run.php", $cookie);
        $after = json_decode((string) $body, true);
        check($status === 200 && $after === getCurrentForecast($pdo)
            && $after['run']['totals']['ending_balance_with_ml_cents'] === $expected['run']['totals']['ending_balance_with_ml_cents'] - 123456,
            'A commitment added in week 3 lowers the next response\'s ending balance by its amount');
    } else {
        check($status === 503 && $payload['run'] === null && $payload['state'] === 'unavailable'
            && is_string($payload['reason']) && str_starts_with($payload['message'], 'Forecast unavailable: '),
            'An unavailable run is returned with 503, a reason code and a message, and no numbers');
    }
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    if (isset($testCommitment)) {
        $pdo->prepare('DELETE FROM commitments WHERE id = ?')->execute([$testCommitment]);
    }
    proc_terminate($server);
    proc_close($server);
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
