<?php
// Shared storage helpers. Every module keeps its data in PostgreSQL (Supabase) through includes/pg.php.
// Pattern used by every module: the "record" column of each table is the application's own record, exactly as the old JSON files held it,
// and the other columns are indexed copies of the fields that are queried or need a constraint. The record is the source of truth for what
// the website shows; the copies exist for ordering, uniqueness, foreign keys and fast lookups (tools/schema-verify.php checks they agree).
require_once __DIR__ . '/pg.php';

// Kept so older code that asks "is this Supabase?" still works: the answer is always yes now.
function storage_is_supabase(): bool { return true; }

// One writer at a time per $name (like the flock() the local files used). The lock is released automatically when the transaction ends,
// and everything $fn does through sb_* runs inside that same transaction, so it either all happens or none of it does.
// A nested call for a DIFFERENT name inside $fn joins the same transaction and takes its own lock. Lock order (always this order, so two requests
// cannot deadlock): categories -> destinations -> users -> reviews -> trips -> requests.   (weather, slides, activity: never nested.)
function storage_locked(string $name, callable $fn) {
    return sb_tx(function () use ($name, $fn) {
        sb_exec('select pg_advisory_xact_lock(hashtext(?))', ['leyte:' . $name]);
        return $fn();
    });
}

function storage_json($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
function storage_decode($s): array { $a = is_string($s) ? json_decode($s, true) : null; return is_array($a) ? $a : []; }

// Timestamp for a column from a record's own ISO string ('c' format); null/garbage -> null so the column default (now()) can apply.
function storage_ts($v): ?string {
    if (is_string($v) && $v !== '' && ($t = strtotime($v)) !== false) return date('c', $t);
    return null;
}

// Canonical JSON text (object keys sorted, lists untouched): two records that mean the same thing give the same text, whatever order PostgreSQL's jsonb
// or PHP happens to list their keys in. Used only to decide whether a row really changed.
function storage_canon($v): string {
    $walk = function ($x) use (&$walk) {
        if (!is_array($x)) return $x;
        if (!array_is_list($x)) ksort($x);
        foreach ($x as $k => $y) $x[$k] = $walk($y);
        return $x;
    };
    return storage_json($walk($v));
}

// Reads one small table in display order: ['records' => [key => record array], 'meta' => [key => ['record' => canonical text, 'position' => int]]].
// The table needs the key column, the jsonb record column and (optionally) an integer position column. Call it inside storage_locked() before a storage_sync().
function storage_load(string $table, string $keyCol, string $recCol, ?string $posCol, string $orderBy): array {
    $cols = sb_ident($keyCol) . ' as k, ' . sb_ident($recCol) . '::text as r' . ($posCol !== null ? ', ' . sb_ident($posCol) . ' as p' : '');
    $out = ['records' => [], 'meta' => []];
    foreach (sb_all('select ' . $cols . ' from public.' . sb_ident($table) . ' order by ' . $orderBy) as $row) {
        $rec = storage_decode($row['r']);
        $out['records'][(string)$row['k']] = $rec;
        $out['meta'][(string)$row['k']] = ['record' => storage_canon($rec), 'position' => $posCol !== null ? (int)$row['p'] : 0];
    }
    return $out;
}

// Makes the table equal $wanted, writing only rows that changed or moved, and deleting rows that are gone.
// $wanted = [key => ['cols' => [column => value, ...extra indexed copies], 'record' => array]] in display order (the position column becomes 1, 2, 3 ...).
// $meta = the 'meta' part of storage_load(). Must run inside storage_locked(), so nobody else changes the table in between.
function storage_sync(string $table, string $keyCol, string $recCol, ?string $posCol, array $wanted, array $meta): void {
    $T = 'public.' . sb_ident($table);
    $i = 0;
    foreach ($wanted as $key => $row) {
        $i++;
        $key = (string)$key;
        $old = $meta[$key] ?? null;
        if ($old !== null && $old['record'] === storage_canon($row['record']) && ($posCol === null || $old['position'] === $i) && empty($row['force'])) continue;
        $cols = [$keyCol => $key] + $row['cols'];
        if ($posCol !== null) $cols[$posCol] = $i;
        $cols[$recCol] = storage_json($row['record']);
        $names = array_map('sb_ident', array_keys($cols));
        $marks = array_map(fn($c) => $c === $recCol ? 'cast(? as jsonb)' : '?', array_keys($cols));
        $sets = []; foreach (array_keys($cols) as $c) if ($c !== $keyCol) $sets[] = sb_ident($c) . ' = excluded.' . sb_ident($c);
        sb_exec("insert into $T (" . implode(', ', $names) . ') values (' . implode(', ', $marks) . ') on conflict (' . sb_ident($keyCol) . ') do update set ' . implode(', ', $sets), array_values($cols));
    }
    foreach ($meta as $key => $_) if (!isset($wanted[$key])) sb_exec("delete from $T where " . sb_ident($keyCol) . ' = ?', [(string)$key]);
}
