<?php
// Forgot password: reCAPTCHA v2 + Gmail API + a single-use reset link (table password_resets, migration 007).
// Loaded only by api/forgot-password.php and api/reset-password.php (after includes/bootstrap.php); no other file uses it.
//
// SECRETS come only from the host's environment (Render > Environment), never from the project and never from the browser:
//   LEYTE_RECAPTCHA_SITE_KEY      public by design: the browser needs it to draw the checkbox (served by api/recaptcha-site-key.php)
//   LEYTE_RECAPTCHA_SECRET        secret: used server-side to verify the checkbox with Google
//   LEYTE_GMAIL_CLIENT_ID, LEYTE_GMAIL_CLIENT_SECRET, LEYTE_GMAIL_REFRESH_TOKEN   secret: OAuth2 credentials of the ONE Gmail account that sends the mail
//   LEYTE_GMAIL_SENDER            that Gmail address (the From address)
//   LEYTE_PUBLIC_URL              the site's own address, e.g. https://leyte-tourism.onrender.com  (used for the link in the e-mail; the Host header is
//                                 never trusted for this, so nobody can make the site e-mail a link to another domain)
// If anything is missing the feature switches itself off ("not available right now"); the rest of the site is not affected.
// (Names start with LEYTE_ on purpose: deploy/docker-entrypoint.sh only passes LEYTE_* variables on to PHP.)

const PWR_TTL_MIN        = 60;     // minutes a reset link works
const PWR_PER_EMAIL_HOUR = 3;      // reset e-mails per address per hour (more are silently ignored)
const PWR_PER_IP_HOUR    = 10;     // requests per network address per hour
const PWR_GLOBAL_HOUR    = 300;    // requests in total per hour (a last-resort brake)
const PWR_GENERIC        = 'If that email belongs to an account, a reset link is on its way. It works for 60 minutes. Check your spam folder too.';

function pwr_env(string $k): string { return trim((string)getenv($k)); }
function pwr_is_production(): bool { return strtolower(pwr_env('LEYTE_ENV')) === 'production'; }

// The Google addresses. They can be pointed at a local stand-in ONLY outside production (the Docker image sets LEYTE_ENV=production), for the tests.
function pwr_endpoint(string $envKey, string $default): string {
    $o = pwr_env($envKey);
    return (!pwr_is_production() && $o !== '') ? $o : $default;
}

// Everything the feature needs, or null when something is missing or malformed (then the feature is off).
function pwr_config(): ?array {
    static $c = false;
    if ($c !== false) return $c;
    $v = [
        'site'   => pwr_env('LEYTE_RECAPTCHA_SITE_KEY'), 'secret' => pwr_env('LEYTE_RECAPTCHA_SECRET'),
        'cid'    => pwr_env('LEYTE_GMAIL_CLIENT_ID'),    'csec'   => pwr_env('LEYTE_GMAIL_CLIENT_SECRET'), 'refresh' => pwr_env('LEYTE_GMAIL_REFRESH_TOKEN'),
        'sender' => strtolower(pwr_env('LEYTE_GMAIL_SENDER')), 'url' => rtrim(pwr_env('LEYTE_PUBLIC_URL'), '/'),
    ];
    foreach ($v as $val) if ($val === '') return $c = null;
    if (!filter_var($v['sender'], FILTER_VALIDATE_EMAIL)) return $c = null;
    $p = parse_url($v['url']);
    if (!is_array($p) || empty($p['host']) || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || isset($p['path']) && $p['path'] !== '' || isset($p['query']) || isset($p['fragment'])) return $c = null;
    $local = in_array($p['host'], ['localhost', '127.0.0.1'], true);
    if (($p['scheme'] ?? '') !== 'https' && !(!pwr_is_production() && $local)) return $c = null;   // a reset link must be https on the real site
    return $c = $v;
}
function pwr_ready(): bool { return pwr_config() !== null; }

// The visitor's network address: the one the proxy saw (Render/Cloud Run put it first in X-Forwarded-For), only when LEYTE_TRUST_PROXY is on.
function pwr_client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array(strtolower(pwr_env('LEYTE_TRUST_PROXY')), ['1', 'true', 'yes', 'on'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) $ip = $first;
    }
    return $ip;
}
function pwr_hash_ip(string $ip): string    { return hash('sha256', $ip . '|' . pwr_env('LEYTE_IP_SALT') . '|pwreset'); }
function pwr_hash_email(string $e): string  { return hash('sha256', strtolower($e) . '|' . pwr_env('LEYTE_IP_SALT') . '|pwreset'); }
function pwr_hash_token(string $t): string  { return hash('sha256', $t); }   // the token is 256 random bits, so a plain hash is enough

// ---------------------------------------------------------------- HTTP (curl), used for Google only
// Returns [status, decoded JSON array or null]. Throws RuntimeException when Google cannot be reached. Never logs request bodies or secrets.
function pwr_http_post(string $url, $body, array $headers = [], int $timeout = 10): array {
    if (!function_exists('curl_init')) throw new RuntimeException('curl extension missing');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => pwr_is_production() ? CURLPROTO_HTTPS : (CURLPROTO_HTTPS | CURLPROTO_HTTP),
    ]);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($out === false) throw new RuntimeException('request to ' . (parse_url($url, PHP_URL_HOST) ?: 'host') . ' failed: ' . $err);
    $j = json_decode((string)$out, true);
    return [$status, is_array($j) ? $j : null];
}

// ---------------------------------------------------------------- reCAPTCHA v2
// true = the visitor passed, false = they did not. Throws ApiError 503 when Google cannot be reached (the request is refused: fail closed).
function pwr_verify_captcha(string $token, string $ip): bool {
    $c = pwr_config();
    if ($token === '' || strlen($token) > 4096) return false;
    try {
        [$st, $j] = pwr_http_post(pwr_endpoint('LEYTE_RECAPTCHA_VERIFY_URL', 'https://www.google.com/recaptcha/api/siteverify'),
            http_build_query(['secret' => $c['secret'], 'response' => $token, 'remoteip' => $ip]), ['Content-Type: application/x-www-form-urlencoded'], 8);
    } catch (RuntimeException $e) {
        error_log('[pwreset] reCAPTCHA check could not reach Google: ' . $e->getMessage());
        throw new ApiError('We could not check the reCAPTCHA right now. Please try again in a moment.', 503);
    }
    if ($st !== 200 || $j === null) { error_log('[pwreset] reCAPTCHA check: unexpected answer HTTP ' . $st); throw new ApiError('We could not check the reCAPTCHA right now. Please try again in a moment.', 503); }
    if (($j['success'] ?? false) !== true) {
        $codes = (array)($j['error-codes'] ?? []);
        // A wrong secret or key pair is OUR configuration problem, not the visitor's: say so in the log (never the secret itself).
        if (array_intersect($codes, ['invalid-input-secret', 'missing-input-secret'])) error_log('[pwreset] reCAPTCHA secret key rejected by Google: check LEYTE_RECAPTCHA_SECRET');
        return false;
    }
    return true;
}

// ---------------------------------------------------------------- Gmail API (OAuth2 refresh token -> access token -> users.messages.send)
function pwr_gmail_access_token(): string {
    static $tok = null, $until = 0;
    if ($tok !== null && time() < $until) return $tok;
    $c = pwr_config();
    [$st, $j] = pwr_http_post(pwr_endpoint('LEYTE_GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        http_build_query(['client_id' => $c['cid'], 'client_secret' => $c['csec'], 'refresh_token' => $c['refresh'], 'grant_type' => 'refresh_token']),
        ['Content-Type: application/x-www-form-urlencoded'], 10);
    if ($st !== 200 || !is_string($j['access_token'] ?? null))
        throw new RuntimeException('Google refused the Gmail credentials (HTTP ' . $st . ', ' . (is_string($j['error'] ?? null) ? $j['error'] : 'no error code') . '). Check the Gmail client id/secret/refresh token; a refresh token from an app in "Testing" mode expires after 7 days.');
    $until = time() + max(60, (int)($j['expires_in'] ?? 3600) - 120);
    return $tok = $j['access_token'];
}

function pwr_b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function pwr_header_safe(string $s): string { return trim(preg_replace('/[\r\n]+/', ' ', $s)); }   // no header injection through a name

// A plain RFC 5322 message: text + HTML alternatives, UTF-8, base64 bodies.
function pwr_build_mime(string $fromAddr, string $fromName, string $to, string $subject, string $text, string $html): string {
    $b = 'leyte_' . bin2hex(random_bytes(12));
    $enc = static fn(string $s): string => chunk_split(base64_encode($s), 76, "\r\n");
    return implode("\r\n", [
        'From: =?UTF-8?B?' . base64_encode(pwr_header_safe($fromName)) . '?= <' . $fromAddr . '>',
        'To: <' . pwr_header_safe($to) . '>',
        'Subject: =?UTF-8?B?' . base64_encode(pwr_header_safe($subject)) . '?=',
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@leyte-tourism.invalid>',
        'MIME-Version: 1.0',
        'Auto-Submitted: auto-generated',
        'Content-Type: multipart/alternative; boundary="' . $b . '"',
        '',
        '--' . $b, 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', rtrim($enc($text)),
        '--' . $b, 'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', rtrim($enc($html)),
        '--' . $b . '--', '',
    ]);
}

// Sends one message. Throws RuntimeException on failure (callers log it and carry on: sending happens after the visitor already got their answer).
function pwr_gmail_send(string $to, string $subject, string $text, string $html): void {
    $c = pwr_config();
    $raw = pwr_b64url(pwr_build_mime($c['sender'], 'Leyte Tourism Guide', $to, $subject, $text, $html));
    $attempt = 0;
    while (true) {
        $attempt++;
        [$st, $j] = pwr_http_post(pwr_endpoint('LEYTE_GMAIL_SEND_URL', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send'), json_encode(['raw' => $raw]),
            ['Authorization: Bearer ' . pwr_gmail_access_token(), 'Content-Type: application/json'], 15);
        if ($st >= 200 && $st < 300) return;
        if ($attempt < 2 && $st >= 500) { usleep(400000); continue; }   // one retry for a Google-side hiccup
        $why = is_array($j['error'] ?? null) ? (string)($j['error']['status'] ?? $j['error']['message'] ?? '') : '';
        throw new RuntimeException('Gmail send failed: HTTP ' . $st . ' ' . substr($why, 0, 120));
    }
}

// ---------------------------------------------------------------- the e-mails
function pwr_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function pwr_send_reset_mail(array $job): void {
    $c = pwr_config();
    $link = $c['url'] . '/reset-password.html#t=' . $job['token'];
    $name = trim((string)($job['first_name'] ?? ''));
    $hi = $name !== '' ? "Hi $name," : 'Hi,';
    $text = "$hi\n\nSomeone asked to reset the password of your Leyte Tourism Guide account. To choose a new password, open this link within " . PWR_TTL_MIN
          . " minutes:\n\n$link\n\nThe link works once. If you did not ask for this, ignore this email: your password stays the same.\n\nLeyte Tourism Guide";
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:auto;color:#1f1b2e;line-height:1.5">'
          . '<h2 style="margin:0 0 12px">Reset your password</h2><p>' . pwr_h($hi) . '</p>'
          . '<p>Someone asked to reset the password of your Leyte Tourism Guide account. The link below works for ' . PWR_TTL_MIN . ' minutes and only once.</p>'
          . '<p style="margin:24px 0"><a href="' . pwr_h($link) . '" style="background:#5b3fd1;color:#fff;text-decoration:none;padding:12px 22px;border-radius:8px;display:inline-block">Choose a new password</a></p>'
          . '<p style="font-size:13px;color:#555">If the button does not work, copy this address into your browser:<br><span style="word-break:break-all">' . pwr_h($link) . '</span></p>'
          . '<p style="font-size:13px;color:#555">If you did not ask for this, ignore this email: your password stays the same.</p></div>';
    pwr_gmail_send((string)$job['email'], 'Reset your Leyte Tourism Guide password', $text, $html);
}

function pwr_send_changed_mail(array $job): void {
    $name = trim((string)($job['first_name'] ?? ''));
    $hi = $name !== '' ? "Hi $name," : 'Hi,';
    $text = "$hi\n\nThe password of your Leyte Tourism Guide account was just changed, and you were signed out everywhere. If this was you, nothing more to do.\n\n"
          . "If it was not you, reset your password again right away from the log-in page (Forgot password?) and make sure nobody else can read your email.\n\nLeyte Tourism Guide";
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:auto;color:#1f1b2e;line-height:1.5"><h2 style="margin:0 0 12px">Your password was changed</h2><p>' . pwr_h($hi) . '</p>'
          . '<p>The password of your Leyte Tourism Guide account was just changed, and you were signed out everywhere. If this was you, nothing more to do.</p>'
          . '<p>If it was not you, reset your password again right away from the log-in page (<em>Forgot password?</em>) and make sure nobody else can read your email.</p></div>';
    pwr_gmail_send((string)$job['email'], 'Your Leyte Tourism Guide password was changed', $text, $html);
}

// ---------------------------------------------------------------- tokens (table password_resets)
// Records the request and, when the address belongs to an account, makes a fresh single-use token (older unused ones stop working).
// Returns the job for the e-mail ['email','first_name','token'], or null when nothing is to be sent (unknown address, or over a limit).
// Throws ApiError 429 only for the per-network-address limit (it says nothing about any account).
function pwr_request(string $email, string $ip): ?array {
    return storage_locked('pwreset', function () use ($email, $ip) {
        sb_exec("delete from public.password_resets where created_at < now() - interval '1 day'");
        $ipH = pwr_hash_ip($ip); $emH = pwr_hash_email($email);
        if ((int)sb_val("select count(*) from public.password_resets where ip_hash = ? and created_at > now() - interval '1 hour'", [$ipH]) >= PWR_PER_IP_HOUR)
            throw new ApiError('Too many requests from this connection. Please try again in an hour.', 429);
        $silent = (int)sb_val("select count(*) from public.password_resets where email_hash = ? and created_at > now() - interval '1 hour'", [$emH]) >= PWR_PER_EMAIL_HOUR
               || (int)sb_val("select count(*) from public.password_resets where created_at > now() - interval '1 hour'") >= PWR_GLOBAL_HOUR;
        $user = $silent ? null : db_find_by_email($email);
        $id = bin2hex(random_bytes(8));
        if (!$user) {   // a row anyway, so the limits count unknown addresses too
            sb_exec('insert into public.password_resets (id, user_id, email_hash, ip_hash, token_hash, expires_at) values (?, null, ?, ?, null, now())', [$id, $emH, $ipH]);
            return null;
        }
        sb_exec('update public.password_resets set used_at = now() where user_id = ? and used_at is null and token_hash is not null', [(string)$user['id']]);
        $token = bin2hex(random_bytes(32));
        sb_exec("insert into public.password_resets (id, user_id, email_hash, ip_hash, token_hash, expires_at) values (?, ?, ?, ?, ?, now() + (? * interval '1 minute'))",
                [$id, (string)$user['id'], $emH, $ipH, pwr_hash_token($token), PWR_TTL_MIN]);
        return ['email' => (string)$user['email'], 'first_name' => (string)($user['first_name'] ?? ''), 'token' => $token];
    });
}

function pwr_token_ok(string $t): bool { return preg_match('/^[0-9a-f]{64}$/', $t) === 1; }

// Is this link still usable? (read only; the reset page asks before showing the form)
function pwr_token_valid(string $token): bool {
    if (!pwr_token_ok($token)) return false;
    return (bool)sb_one('select 1 as x from public.password_resets where token_hash = ? and used_at is null and expires_at > now() and user_id is not null', [pwr_hash_token($token)]);
}

// Spends the token and sets the new password in ONE transaction: a failure anywhere leaves the token unspent and the password unchanged.
// Also ends every login session of that account. Returns the job for the "password changed" e-mail.
function pwr_reset(string $token, string $newPassword): array {
    check_password($newPassword);   // before the token is touched, so a too-weak password does not burn the link
    $bad = new ApiError('This reset link is invalid or has expired. Please request a new one.', 400);
    if (!pwr_token_ok($token)) throw $bad;
    return storage_locked('pwreset', function () use ($token, $newPassword, $bad) {
        $row = sb_one('update public.password_resets set used_at = now() where token_hash = ? and used_at is null and expires_at > now() and user_id is not null returning user_id', [pwr_hash_token($token)]);
        if (!$row) throw $bad;
        $uid = (string)$row['user_id'];
        $user = db_find($uid);
        if (!$user) throw $bad;
        db_update($uid, ['password' => password_hash($newPassword, PASSWORD_DEFAULT)]);
        sb_exec('update public.password_resets set used_at = now() where user_id = ? and used_at is null', [$uid]);
        // PHP stores the session as  uid|s:<length>:"<id>";  : drop every session row of this account (anyone holding an old login is signed out).
        sb_exec('delete from public.app_sessions where position(? in data) > 0', ['uid|s:' . strlen($uid) . ':"' . $uid . '";']);
        return ['email' => (string)$user['email'], 'first_name' => (string)($user['first_name'] ?? '')];
    });
}

// Sends the answer to the browser FIRST, then runs $after (the e-mail), so the visitor never waits for Gmail and the response time does not
// reveal whether an account exists. Call inside the endpoint callback, BEFORE it returns; $body must equal what json_out() will print.
function pwr_after_response(array $result, callable $after): void {
    $body = json_encode(['ok' => true] + $result);
    ignore_user_abort(true);
    @set_time_limit(60);
    if (!headers_sent()) { header('Content-Length: ' . strlen($body)); header('Connection: close'); }
    register_shutdown_function(static function () use ($after) {
        while (ob_get_level() > 0) @ob_end_flush();
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); else @flush();
        try { $after(); } catch (Throwable $e) { error_log('[pwreset] ' . get_class($e) . ': ' . $e->getMessage()); }
    });
}
