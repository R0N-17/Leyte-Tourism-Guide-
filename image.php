<?php
// Public photo delivery for the database image store: images/places/<file> and images/login/<file> are routed here (router.php, .htaccess, nginx)
// when the file does not exist on disk. GET only. No session, no login: these buckets are public by design. Private buckets are never served here.
ini_set('display_errors', '0');
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/response.php';
require __DIR__ . '/../includes/pg.php';
require __DIR__ . '/../includes/imgstore.php';
require __DIR__ . '/../includes/destinations.php';   // IMG_FILE_RE
$b = is_string($_GET['b'] ?? null) ? $_GET['b'] : '';
$f = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
try {
    $img = in_array($b, ['places', 'login'], true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && imgs_safe($f) ? imgs_get($b, $f) : null;
} catch (Throwable $e) { error_log('[image] ' . $e->getMessage()); http_response_code(503); header('Content-Type: text/plain'); exit('Unavailable.'); }
if ($img === null) { http_response_code(404); header('Content-Type: text/plain'); exit('Not found.'); }
$etag = '"' . md5($img['bytes']) . '"';
header('Content-Type: ' . $img['mime']);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: public, max-age=31536000, immutable');   // file names are unique per upload and the page URLs carry ?v=
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
header('Content-Length: ' . strlen($img['bytes']));
echo $img['bytes'];
