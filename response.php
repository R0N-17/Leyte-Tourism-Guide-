<?php
// JSON helpers. Every response is {ok: true, ...} or {ok: false, message: "..."}.
class ApiError extends Exception {
    public function __construct(string $message, public int $status = 400) { parent::__construct($message); }
}

function json_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// Reads a text field from the request body ('' when missing or not text).
function str_in(array $in, string $key): string {
    return is_string($in[$key] ?? null) ? $in[$key] : '';
}

// A browser always sends Origin on a cross-site POST. No Origin (command-line tools, same-site navigations in old browsers) is allowed;
// an Origin whose host differs from the host that was asked is not. Default ports (80/443) are ignored in the comparison.
function same_origin_request(): bool {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if (!is_string($origin) || $origin === '') return true;
    $p = parse_url($origin);
    if (!is_array($p) || empty($p['host'])) return false;   // "null" and other junk
    $norm = fn(string $h) => preg_replace('/:(80|443)$/', '', strtolower($h));
    $oh = strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    return $norm($oh) === $norm(function_exists('leyte_request_host') ? leyte_request_host() : strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
}

// Runs one endpoint. The callback gets the decoded JSON body and returns an array.
function api_handle(callable $fn): void {
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
            throw new ApiError('Use POST.', 405);
        // Requiring JSON blocks plain cross-site form posts (basic CSRF protection), and a request that names another site as its Origin is refused as well.
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0)
            throw new ApiError('Send JSON.', 415);
        if (!same_origin_request())
            throw new ApiError('This request came from another website and was refused.', 403);
        $body = json_decode(file_get_contents('php://input'), true);
        json_out(['ok' => true] + $fn(is_array($body) ? $body : []));
    } catch (ApiError $e) {
        json_out(['ok' => false, 'message' => $e->getMessage()], $e->status);
    } catch (Throwable $e) {   // for example the database being unreachable: a clean JSON answer, details only in the server log
        error_log('[api] ' . get_class($e) . ': ' . $e->getMessage());
        json_out(['ok' => false, 'message' => 'Something went wrong on the server. Please try again in a moment.'], 500);
    }
}
