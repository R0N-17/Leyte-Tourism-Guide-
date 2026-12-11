<?php
// Accounts (table app_users) and favourites (table user_favorites), stored in PostgreSQL.
// The function names and the account array are the same as when this was a text file, so auth.php and the endpoints did not have to change:
//   id, first_name, last_name, email, password (the bcrypt hash, from the password_hash column), theme, prefs, recent, role, created, favourites.
// Columns: id, email, role, created_at, password_hash. Everything else about the account lives in the jsonb "record" (never the password, never favourites).
// Favourites are rows of user_favorites with an explicit "position" (0 = newest), the single source of truth for them.

function db_unique_violation(Throwable $e): bool {
    $p = $e->getPrevious();
    return $p instanceof PDOException && (string)$p->getCode() === '23505';
}

// One row of app_users (+ its favourites) as the account array the application expects.
function db_build_user(array $r, array $favs): array {
    $u = storage_decode($r['record']);
    $u['id'] = (string)$r['id'];
    $u['email'] = (string)$r['email'];
    $u['role'] = (string)$r['role'];
    $u['password'] = (string)$r['password_hash'];
    if (empty($u['created'])) $u['created'] = storage_ts((string)($r['created_at'] ?? '')) ?? '';
    $u['favourites'] = $favs;
    $u += ['first_name' => '', 'last_name' => '', 'theme' => null, 'prefs' => null, 'recent' => []];
    return $u;
}

const DB_USER_COLS = 'id, email, role, password_hash, created_at, record::text as record';

function fav_list(string $uid): array {
    return array_column(sb_all('select destination_id from public.user_favorites where user_id = ? order by position, destination_id', [$uid]), 'destination_id');
}

function db_all(): array {
    $favs = [];
    foreach (sb_all('select user_id, destination_id from public.user_favorites order by user_id, position, destination_id') as $f) $favs[$f['user_id']][] = $f['destination_id'];
    $out = [];
    foreach (sb_all('select ' . DB_USER_COLS . ' from public.app_users order by created_at, id') as $r) $out[(string)$r['id']] = db_build_user($r, $favs[$r['id']] ?? []);
    return $out;
}

function db_find(string $id): ?array {
    $r = sb_one('select ' . DB_USER_COLS . ' from public.app_users where id = ?', [$id]);
    return $r ? db_build_user($r, fav_list($id)) : null;
}

function db_find_by_email(string $email): ?array {
    $r = sb_one('select ' . DB_USER_COLS . ' from public.app_users where lower(email) = lower(?)', [$email]);
    return $r ? db_build_user($r, fav_list((string)$r['id'])) : null;
}

// For login: a database that cannot be read is a server problem, not "this account doesn't exist".
function db_assert_readable(): void {
    try { sb_val('select 1 from public.app_users limit 1'); }
    catch (Throwable $e) {
        error_log('[db] account table unreadable: ' . $e->getMessage());
        throw new ApiError('The account data is unavailable right now (server configuration error). Please contact the administrator.', 500);
    }
}

// Only what is needed to show a name (reviews, the admin Activity feed): [id => ['first_name' => .., 'last_name' => ..]].
function db_names(array $ids): array {
    $ids = array_values(array_unique(array_filter($ids, 'is_string')));
    if (!$ids) return [];
    $out = [];
    foreach (sb_all('select id, record->>\'first_name\' as f, record->>\'last_name\' as l from public.app_users where id = any (cast(? as text[]))', [sb_array_literal($ids)]) as $r)
        $out[(string)$r['id']] = ['first_name' => (string)$r['f'], 'last_name' => (string)$r['l']];
    return $out;
}

function db_visitor_count(): int { return (int)sb_val("select count(*) from public.app_users where role <> 'admin'"); }

function db_insert(array $user): void {
    $favs = array_values(array_filter((array)($user['favourites'] ?? []), 'is_string'));
    $rec = $user;
    unset($rec['password'], $rec['favourites']);
    try {
        sb_tx(function () use ($user, $rec, $favs) {
            sb_exec('insert into public.app_users (id, email, role, password_hash, created_at, record) values (?, ?, ?, ?, coalesce(cast(? as timestamptz), now()), cast(? as jsonb))',
                    [(string)$user['id'], (string)$user['email'], (string)($user['role'] ?? 'user'), (string)$user['password'], storage_ts($user['created'] ?? null), storage_json($rec)]);
            foreach ($favs as $pos => $d) sb_exec('insert into public.user_favorites (user_id, destination_id, position) values (?, ?, ?)', [(string)$user['id'], $d, $pos]);
        });
    } catch (RuntimeException $e) {
        if (db_unique_violation($e)) throw new ApiError('That email is already registered. Try logging in instead.', 409);
        throw $e;
    }
}

// Changes some fields of one account under a row lock. email, role and password go to their own columns (and email/role are mirrored in the record);
// 'favourites' replaces the favourites rows; everything else (names, theme, prefs, recent, ...) is merged into the record.
function db_update(string $id, array $changes): void {
    try {
        sb_tx(function () use ($id, $changes) {
            $r = sb_one('select ' . DB_USER_COLS . ' from public.app_users where id = ? for update', [$id]);
            if (!$r) return;
            $rec = storage_decode($r['record']);
            $email = (string)$r['email']; $role = (string)$r['role']; $hash = (string)$r['password_hash'];
            foreach ($changes as $k => $v) {
                if ($k === 'password') { $hash = (string)$v; continue; }
                if ($k === 'favourites') { fav_replace($id, array_values(array_filter((array)$v, 'is_string'))); continue; }
                if ($k === 'email') $email = (string)$v;
                if ($k === 'role') $role = (string)$v;
                $rec[$k] = $v;
            }
            unset($rec['password'], $rec['favourites'], $rec['id']);
            sb_exec('update public.app_users set email = ?, role = ?, password_hash = ?, record = cast(? as jsonb) where id = ?', [$email, $role, $hash, storage_json($rec), $id]);
        });
    } catch (RuntimeException $e) {
        if (db_unique_violation($e)) throw new ApiError('That email is already used by another account.', 409);
        throw $e;
    }
}

// Deletes the account, and (also when the database has no cascading foreign keys) its favourites. Reviews, trips and activity are removed by api/delete.php.
function db_delete(string $id): void {
    sb_tx(function () use ($id) {
        sb_exec('delete from public.user_favorites where user_id = ?', [$id]);
        sb_exec('delete from public.app_users where id = ?', [$id]);
    });
}

/* ---------- favourites (user_favorites, ordered by position: 0 = newest) ---------- */

function fav_replace(string $uid, array $ids): void {
    sb_exec('delete from public.user_favorites where user_id = ?', [$uid]);
    foreach (array_values(array_unique($ids)) as $pos => $d) sb_exec('insert into public.user_favorites (user_id, destination_id, position) values (?, ?, ?)', [$uid, $d, $pos]);
}

// Explicit state, never a toggle (a repeated request cannot flip it the wrong way). Returns ['favourites' => ids newest first, 'changed' => bool].
// Adding puts the destination at position 0 and moves the others down by one, in one transaction under a per-account lock.
function fav_set(string $uid, string $destId, bool $on): array {
    return storage_locked('favs:' . $uid, function () use ($uid, $destId, $on) {
        $favs = fav_list($uid);
        $has = in_array($destId, $favs, true);
        if ($on && !$has) {
            if (count($favs) >= FAV_MAX) throw new ApiError('You can save up to ' . FAV_MAX . ' favourites. Remove one first.', 422);
            sb_exec('update public.user_favorites set position = position + 1 where user_id = ?', [$uid]);
            try { sb_exec('insert into public.user_favorites (user_id, destination_id, position) values (?, ?, 0)', [$uid, $destId]); }
            catch (RuntimeException $e) {
                $c = $e->getPrevious() instanceof PDOException ? (string)$e->getPrevious()->getCode() : '';
                if ($c === '23503') throw new ApiError('That destination no longer exists. Refresh the page.', 404);
                throw $e;
            }
            return ['favourites' => fav_list($uid), 'changed' => true];
        }
        if (!$on && $has) {
            sb_exec('delete from public.user_favorites where user_id = ? and destination_id = ?', [$uid, $destId]);
            $i = 0;
            foreach (fav_list($uid) as $d) sb_exec('update public.user_favorites set position = ? where user_id = ? and destination_id = ?', [$i++, $uid, $d]);
            return ['favourites' => fav_list($uid), 'changed' => true];
        }
        return ['favourites' => $favs, 'changed' => false];
    });
}

// [destinationId => number of accounts that favourited it] (admin Activity page).
function fav_counts(): array {
    $out = [];
    foreach (sb_all('select destination_id, count(*) as n from public.user_favorites group by destination_id') as $r) $out[(string)$r['destination_id']] = (int)$r['n'];
    return $out;
}

// Category deleted: every saved preference that lists $key is rewritten with $remap (a function of the category-key list). Returns how many accounts changed.
function db_remap_pref_categories(string $key, callable $remap): int {
    $n = 0;
    $rows = sb_all('select id, record::text as record from public.app_users where record->\'prefs\'->\'cats\' @> cast(? as jsonb)', [storage_json([$key])]);
    foreach ($rows as $r) {
        $rec = storage_decode($r['record']);
        $cats = $rec['prefs']['cats'] ?? null;
        if (!is_array($cats) || !in_array($key, $cats, true)) continue;
        $rec['prefs']['cats'] = $remap(array_values($cats));
        sb_exec('update public.app_users set record = cast(? as jsonb) where id = ?', [storage_json($rec), (string)$r['id']]);
        $n++;
    }
    return $n;
}
