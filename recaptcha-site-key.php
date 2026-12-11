<?php
// The reCAPTCHA SITE key (public by design: every visitor's browser needs it to draw the checkbox). The secret key is never sent anywhere.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$key = trim((string)getenv('LEYTE_RECAPTCHA_SITE_KEY'));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); echo json_encode(['ok' => false, 'message' => 'Use GET.']); exit; }
if ($key === '' || !preg_match('/^[A-Za-z0-9_-]{20,100}$/', $key)) { http_response_code(503); echo json_encode(['ok' => false, 'message' => 'Password reset is not available right now.']); exit; }
echo json_encode(['ok' => true, 'siteKey' => $key]);
