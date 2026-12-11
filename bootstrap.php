<?php
// Start of every api/*.php endpoint.
ini_set('display_errors', '0');                          // PHP warnings must never end up inside the JSON, and error details never reach the browser
ini_set('log_errors', '1');                              // they go to the server's error log instead
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// Anything not caught elsewhere (a fatal error, an exception thrown before api_handle runs) still gets a clean JSON answer with no details.
set_exception_handler(function (Throwable $e) {
    error_log('[bootstrap] uncaught ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Something went wrong on the server. Please try again in a moment.']);
});

// The app uses mb_strlen / mb_strtolower (names, destinations). Without the mbstring extension PHP would die with a fatal error and the browser
// would get no JSON, so answer clearly instead. Enable it: Debian/Ubuntu `sudo apt install php-mbstring`; Windows/XAMPP: uncomment `extension=mbstring` in php.ini.
if (!extension_loaded('mbstring')) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'The PHP mbstring extension is not enabled on this server. Enable it (see README.txt) and reload.']);
    exit;
}
require __DIR__ . '/config.php';
require __DIR__ . '/response.php';
require __DIR__ . '/session.php';
try { leyte_session_start(); }
catch (Throwable $e) {   // the database (where sessions live) is unreachable
    error_log('[bootstrap] session start failed: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'The service is temporarily unavailable. Please try again in a moment.']);
    exit;
}
require __DIR__ . '/storage.php';
require __DIR__ . '/imgstore.php';
require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/categories.php';
require __DIR__ . '/destinations.php';
require __DIR__ . '/requests.php';
require __DIR__ . '/reviews.php';
require __DIR__ . '/activity.php';
require __DIR__ . '/trips.php';
require __DIR__ . '/loginslides.php';
