<?php
// Supabase PostgreSQL connection (PDO). Every module of the application stores its data through this file (there are no local data files any more).
//
// Credentials are NEVER stored in the project. They come from, in this order:
//   1. the PHP file named by the environment variable LEYTE_DB_CONFIG (it must live OUTSIDE this project folder, e.g. C:\xampp\leyte-private\supabase.php;
//      see tools/supabase.config.example.php for what it returns), or
//   2. the environment variables LEYTE_DB_HOST, LEYTE_DB_PORT, LEYTE_DB_NAME, LEYTE_DB_USER, LEYTE_DB_PASSWORD, LEYTE_DB_SSLMODE
//      (optional: LEYTE_DB_EMULATE_PREPARES=1|0; default = on only for the transaction pooler, port 6543).
// A config file found inside the project folder (which XAMPP serves) is refused.
//
// Row Level Security is left exactly as it is in Supabase. This file never runs ALTER TABLE, CREATE POLICY, or anything that changes it.

class SbConfigError extends RuntimeException {}

function sb_extension_ready(): bool {
    return extension_loaded('pdo_pgsql') && in_array('pgsql', PDO::getAvailableDrivers(), true);
}

// "C:\a\b/" and "c:/a/b" compare equal; used only for the "is the config inside the project?" check.
function sb_norm_path(string $p): string {
    $p = str_replace('\\', '/', $p);
    $p = rtrim($p, '/');
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p;
}

// Returns [host, port, dbname, user, password, sslmode, emulate_prepares, source]. Never logs or echoes the password.
function sb_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;

    $file = getenv('LEYTE_DB_CONFIG');
    if (is_string($file)) $file = trim($file, " \t\"'");   // cmd's  set X="path"  keeps the quotes as part of the value
    if (is_string($file) && $file !== '') {
        $real = realpath($file);
        if ($real === false || !is_file($real))
            throw new SbConfigError('LEYTE_DB_CONFIG points to a file that does not exist: ' . $file . '  (run tools\\pg-config-check.php for help)');
        $root = sb_norm_path((string)realpath(dirname(__DIR__)));
        $me = sb_norm_path($real);
        if ($me === $root || strpos($me, $root . '/') === 0)
            throw new SbConfigError('The database config file is inside the project folder. Move it outside (for example C:\\xampp\\leyte-private\\) so the web server can never serve it.');
        $c = (static function ($f) { return include $f; })($real);
        if (!is_array($c)) throw new SbConfigError('The database config file must return an array (see tools/supabase.config.example.php).');
        $source = 'config file';
    } else {
        $c = [
            'host' => getenv('LEYTE_DB_HOST'), 'port' => getenv('LEYTE_DB_PORT'), 'dbname' => getenv('LEYTE_DB_NAME'),
            'user' => getenv('LEYTE_DB_USER'), 'password' => getenv('LEYTE_DB_PASSWORD'), 'sslmode' => getenv('LEYTE_DB_SSLMODE'),
        ];
        $source = 'environment variables';
    }

    foreach (['host', 'dbname', 'user', 'password'] as $k)
        if (!isset($c[$k]) || !is_string($c[$k]) || $c[$k] === '')
            throw new SbConfigError("Database setting \"$k\" is missing. Set LEYTE_DB_CONFIG to your config file (see SUPABASE-SETUP.md).");

    $port = (string)($c['port'] ?? '') !== '' ? (int)$c['port'] : 5432;
    if ($port < 1 || $port > 65535) throw new SbConfigError('Database setting "port" is not a valid port number.');
    $ssl = (string)($c['sslmode'] ?? '') !== '' ? (string)$c['sslmode'] : 'require';
    $local = in_array($c['host'], ['localhost', '127.0.0.1', '::1'], true) || str_starts_with((string)$c['host'], '/');   // a socket path or this very machine
    if (!in_array($ssl, ['require', 'verify-ca', 'verify-full'], true) && !($ssl === 'disable' && $local))
        throw new SbConfigError('Database setting "sslmode" must be require, verify-ca or verify-full (Supabase needs an encrypted connection). "disable" is accepted only for a database on this same machine.');
    // Supabase's TRANSACTION pooler (port 6543) does not support server-side prepared statements, so PDO must emulate them there.
    $envEmu = getenv('LEYTE_DB_EMULATE_PREPARES');
    $emu = array_key_exists('emulate_prepares', $c) ? (bool)$c['emulate_prepares'] : (is_string($envEmu) && $envEmu !== '' ? in_array(strtolower($envEmu), ['1', 'true', 'yes', 'on'], true) : $port === 6543);

    return $cfg = ['host' => $c['host'], 'port' => $port, 'dbname' => $c['dbname'], 'user' => $c['user'], 'password' => $c['password'],
                   'sslmode' => $ssl, 'emulate_prepares' => $emu, 'source' => $source];
}

// One shared connection per request. Errors become a short RuntimeException: the real PDO message goes to the PHP error log (it never contains the password).
function sb(): PDO {
    if (!empty($GLOBALS['__sb_pdo'])) return $GLOBALS['__sb_pdo'];
    if (!sb_extension_ready())
        throw new RuntimeException('The PHP extension pdo_pgsql is not enabled. See SUPABASE-SETUP.md, step 2.');
    $c = sb_config();
    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=8;application_name=leyte-tourism', $c['host'], $c['port'], $c['dbname'], $c['sslmode']);
    try {
        $pdo = new PDO($dsn, $c['user'], $c['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => $c['emulate_prepares'],
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (PDOException $e) {
        error_log('[leyte-pg] connect failed: SQLSTATE ' . $e->getCode() . ' ' . $e->getMessage());
        throw new RuntimeException('Could not connect to the database (SQLSTATE ' . $e->getCode() . '). Check the host, port, user and password in your config file.');
    }
    return $GLOBALS['__sb_pdo'] = $pdo;
}

// Drops the shared connection so the next sb() call opens a new one (used after the server or the pooler closed it).
function sb_reset(): void { $GLOBALS['__sb_pdo'] = null; }

// True for errors that mean "the connection itself is gone" (pooler restart, idle timeout, network blip), as opposed to a real SQL error.
function sb_is_connection_lost(Throwable $e): bool {
    $m = strtolower($e->getMessage());
    foreach (['server closed the connection', 'no connection to the server', 'connection has been closed', 'terminating connection', 'could not receive data from server',
              'could not send data to server', 'ssl syscall error', 'connection reset', 'broken pipe', 'server has gone away'] as $needle)
        if (str_contains($m, $needle)) return true;
    $code = (string)$e->getCode();
    return in_array($code, ['57P01', '57P02', '57P03', '08000', '08003', '08006'], true);
}

// Binds with the right PDO type so booleans, integers and NULLs reach PostgreSQL as such. Arrays/objects must be json_encode()d by the caller.
// Database errors are re-thrown as a RuntimeException that names the SQLSTATE and the START of the query (never its values), so a failure such as
// "server closed the connection unexpectedly" shows WHICH statement it happened on. The original PDOException is available via getPrevious().
function sb_query(string $sql, array $params = []): PDOStatement {
    try { return sb_query_raw($sql, $params); }
    catch (PDOException $e) {
        throw new RuntimeException('SQLSTATE ' . $e->getCode() . ': ' . trim(preg_replace('/\s+/', ' ', $e->getMessage())) . '  [query: ' . substr(trim(preg_replace('/\s+/', ' ', $sql)), 0, 140) . ']', 0, $e);
    }
}
function sb_query_raw(string $sql, array $params = []): PDOStatement {
    try { return sb_run($sql, $params); }
    catch (PDOException $e) {
        // A dropped connection OUTSIDE a transaction is safe to retry once on a fresh connection (nothing half-done can be left behind).
        // Inside a transaction the transaction died with the connection, so the error must reach the caller (and roll everything back).
        $inTx = !empty($GLOBALS['__sb_pdo']) && $GLOBALS['__sb_pdo']->inTransaction();
        if (!$inTx && sb_is_connection_lost($e)) {
            error_log('[leyte-pg] connection lost (' . trim($e->getMessage()) . '); reconnecting once');
            sb_reset();
            return sb_run($sql, $params);
        }
        throw $e;
    }
}
function sb_run(string $sql, array $params): PDOStatement {
    $st = sb()->prepare($sql);
    foreach ($params as $k => $v) {
        $name = is_int($k) ? $k + 1 : (string)$k;
        if ($v === null)      $st->bindValue($name, null, PDO::PARAM_NULL);
        elseif (is_bool($v))  $st->bindValue($name, $v, PDO::PARAM_BOOL);
        elseif (is_int($v))   $st->bindValue($name, $v, PDO::PARAM_INT);
        elseif (is_float($v)) $st->bindValue($name, (string)$v, PDO::PARAM_STR);
        elseif (is_string($v)) $st->bindValue($name, $v, PDO::PARAM_STR);
        else throw new InvalidArgumentException('pg_query: parameter ' . $name . ' must be scalar or null (json_encode arrays first).');
    }
    $st->execute();
    return $st;
}
function sb_all(string $sql, array $params = []): array { return sb_query($sql, $params)->fetchAll(); }
function sb_one(string $sql, array $params = []): ?array { $r = sb_query($sql, $params)->fetch(); return $r === false ? null : $r; }
function sb_val(string $sql, array $params = []) { $r = sb_query($sql, $params)->fetch(PDO::FETCH_NUM); return $r === false ? null : $r[0]; }
function sb_exec(string $sql, array $params = []): int { return sb_query($sql, $params)->rowCount(); }

// Runs $fn inside one transaction: commits when it returns, rolls back when it throws. Nested calls join the outer transaction.
function sb_tx(callable $fn) {
    $pdo = sb();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try { $r = $fn(); $pdo->commit(); return $r; }
    catch (Throwable $e) { sb_rollback_quietly($pdo); throw $e; }
}

// Table and column names cannot be bound as parameters. Only ever pass names that come from the verified map, never from a request.
function sb_ident(string $name): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $name)) throw new InvalidArgumentException('Unsafe SQL identifier.');
    return '"' . $name . '"';
}

// PHP list -> PostgreSQL text[] literal such as {"a","b"} (bind it as a string and CAST(? AS text[]) in the SQL).
function sb_array_literal(array $vals): string {
    $o = []; foreach ($vals as $v) $o[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"';
    return '{' . implode(',', $o) . '}';
}

// Rolls back without ever hiding the error that caused the rollback (when the connection has dropped, rollBack() itself throws).
function sb_rollback_quietly(PDO $pdo): void {
    try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e) { /* the connection is already gone; the original error is what matters */ }
}
