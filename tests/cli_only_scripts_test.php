<?php
// Command-line maintenance scripts must refuse web requests before running any code.
// Serves the repository with PHP's built-in web server (a non-CLI SAPI) and
// expects an empty 404 from each script. The DSN points at a throwaway
// in-memory database in case a guard is ever missing.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$scripts = [
    '/php_backend/create_tables.php',
    '/tests/run_tests.php',
    '/scripts/check-mortgage-rates.php',
];

$root = dirname(__DIR__);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

$env = array_merge(getenv(), ['DB_DSN' => 'sqlite::memory:']);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $root,
    $env
);
if (!is_resource($server)) {
    fwrite(STDERR, "Could not start the PHP built-in server.\n");
    exit(1);
}

$failures = 0;
try {
    $deadline = microtime(true) + 5;
    while (!@fsockopen('127.0.0.1', $port) && microtime(true) < $deadline) {
        usleep(50000);
    }
    foreach ($scripts as $path) {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = @file_get_contents("http://127.0.0.1:$port$path", false, $context);
        $status = isset($http_response_header[0]) ? (int)explode(' ', $http_response_header[0])[1] : 0;
        if ($status === 404 && $body === '') {
            echo "PASS $path refuses web requests\n";
        } else {
            echo "FAIL $path returned HTTP $status with " . strlen((string)$body) . " bytes\n";
            $failures++;
        }
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}

exit($failures === 0 ? 0 : 1);
