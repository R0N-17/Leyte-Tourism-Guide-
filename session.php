<?php
// PHP login sessions stored in PostgreSQL (table app_sessions), so a visitor stays signed in when the host restarts or when several servers run the site.
// Only used when LEYTE_SESSION_STORE is "db" (the default). With "files", PHP's own session files are used instead.
// The session holds nothing but the account id ($_SESSION['uid']); a visitor who never signs in never creates a row (an empty session is not saved).
require_once __DIR__ . '/pg.php';

final class LeyteDbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
    private const LIFETIME_DAYS = 30;   // matches REMEMBER_DAYS; the browser cookie (not this row) decides whether a session ends when the browser closes
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false {
        $r = sb_one('select data from public.app_sessions where id = ? and expires_at > now()', [$id]);
        return $r ? (string)$r['data'] : '';
    }
    public function write(string $id, string $data): bool {
        if ($data === '' && !sb_one('select 1 as x from public.app_sessions where id = ?', [$id])) return true;   // anonymous visitor: store nothing
        sb_exec("insert into public.app_sessions (id, data, expires_at) values (?, ?, now() + (? * interval '1 day')) on conflict (id) do update set data = excluded.data, expires_at = excluded.expires_at",
                [$id, $data, self::LIFETIME_DAYS]);
        return true;
    }
    public function destroy(string $id): bool { sb_exec('delete from public.app_sessions where id = ?', [$id]); return true; }
    public function gc(int $max_lifetime): int|false { return sb_exec('delete from public.app_sessions where expires_at < now()'); }
    // Strict mode: an id the browser sends that we never issued (or that expired) is replaced by a fresh one instead of being adopted (blocks session fixation).
    public function validateId(string $id): bool { return preg_match('/^[A-Za-z0-9,-]{22,255}$/', $id) === 1 && (bool)sb_one('select 1 as x from public.app_sessions where id = ? and expires_at > now()', [$id]); }
    public function updateTimestamp(string $id, string $data): bool { return $this->write($id, $data); }
}

function leyte_session_store(): string { return strtolower(trim((string)getenv('LEYTE_SESSION_STORE'))) === 'files' ? 'files' : 'db'; }

// True when the browser reached us over HTTPS (directly, or through a trusted proxy that says so).
function leyte_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (in_array(strtolower(trim((string)getenv('LEYTE_TRUST_PROXY'))), ['1', 'true', 'yes', 'on'], true)) {
        $p = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        if ($p === 'https') return true;
    }
    return false;
}

// Host name the browser used (through a trusted proxy: the forwarded one). Used for the Origin check on state-changing requests.
function leyte_request_host(): string {
    $h = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (in_array(strtolower(trim((string)getenv('LEYTE_TRUST_PROXY'))), ['1', 'true', 'yes', 'on'], true) && !empty($_SERVER['HTTP_X_FORWARDED_HOST']))
        $h = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
    return strtolower($h);
}

function leyte_session_start(): void {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)(30 * 86400));
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => leyte_is_https()]);
    if (leyte_session_store() === 'db') session_set_save_handler(new LeyteDbSessionHandler(), true);
    session_start();
}
