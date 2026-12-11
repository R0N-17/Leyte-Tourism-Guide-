<?php
// Admin only: shows the photo of a request (the photo is stored privately, never at a public URL). GET ?id=<request id>.
require __DIR__ . '/../../includes/bootstrap.php';
header_remove('Content-Type');
try {
    auth_require_admin();
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $r = req_all()[$id] ?? null;
    $f = $r ? req_photo_file($r) : null;
    $img = $f !== null ? imgs_get('requests', $f) : null;
    if ($img === null) { http_response_code(404); header('Content-Type: text/plain'); exit('No photo.'); }
    header('Content-Type: ' . $img['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: default-src \'none\'; sandbox');
    header('Cache-Control: private, max-age=3600');
    echo $img['bytes'];
} catch (ApiError $e) {
    http_response_code($e->status); header('Content-Type: text/plain'); echo $e->getMessage();
}
