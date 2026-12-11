<?php
// SCRUM-20: destination ratings and reviews.
// Table destination_reviews holds every review. Its record column is {id, dest, uid, rating, comment, created, updated[, trip]}; destination_id, user_id,
// rating, comment, created_at and updated_at are indexed copies (one review per user and destination; rating 1-5).
//   dest = the destination's id        uid = the reviewer's account id (never sent to the browser)
// A visitor has AT MOST ONE review per destination: posting again edits it. A NEW review needs a completed trip that includes the destination (includes/trips.php). Same storage approach as destinations.php / db.php:
// one exclusive lock around each read-modify-write, and writes go to a temp file that is renamed over the real one.
// Lock order (see categories.php): categories -> destinations -> users -> reviews. Nothing in here takes another lock while holding this one.
// Browsing destinations must never depend on reviews: rev_summaries() swallows a damaged file and returns "no ratings".

function rev_locked(callable $fn) { return storage_locked('reviews', $fn); }

function rev_rows(string $where = '', array $params = []): array {
    $out = [];
    foreach (sb_all('select record::text as record from public.destination_reviews ' . $where, $params) as $r) {
        $rec = storage_decode($r['record']);
        if (isset($rec['id'], $rec['dest'], $rec['uid'], $rec['rating'])) $out[(string)$rec['id']] = $rec;
    }
    return $out;
}
// [reviewId => record] for every review. (Hot paths use the narrower queries below.)
function rev_read_raw(): array { return rev_rows('order by created_at, id'); }

/* ======================= Validation ======================= */

// 1 to 5, whole stars only.
function rev_clean_rating(array $in): int {
    $r = $in['rating'] ?? null;
    if (is_string($r) && preg_match('/^[1-5]$/', $r)) $r = (int)$r;
    if (!is_int($r) || $r < 1 || $r > 5) throw new ApiError('Choose a rating from 1 to 5 stars.', 422);
    return $r;
}

// Optional text. Line breaks are kept (unlike dest_text); < and > and control characters are rejected, like everywhere else in the app.
function rev_clean_comment(array $in): string {
    $v = $in['comment'] ?? '';
    if ($v === null) $v = '';
    if (!is_string($v)) throw new ApiError('The review text is not valid.', 422);
    $v = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $v);
    $v = trim($v);
    if (preg_match('/[<>]/', $v)) throw new ApiError("The review can't contain the characters < or >.", 422);
    if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $v)) throw new ApiError('The review contains characters that are not allowed.', 422);
    $v = preg_replace('/ {2,}/', ' ', $v);
    $v = preg_replace("/\n{3,}/", "\n\n", $v);
    if (mb_strlen($v) > REV_COMMENT_MAX) throw new ApiError('Keep your review to ' . REV_COMMENT_MAX . ' characters or fewer.', 422);
    return $v;
}

/* ======================= Writes ======================= */

// Creates the visitor's review of a destination, or edits it if they already wrote one. Returns the saved record.
// $tripId (optional) = the completed trip the review was written from; it is kept on a NEW review for traceability.
// The returned record also says 'new' => true when it was created, false when an existing review was edited.
// $createOnly = true (reviews written from a trip) never edits: when the visitor already has a review of the destination it returns null, decided inside the same lock.
function rev_upsert(string $destId, string $uid, int $rating, string $comment, ?string $tripId = null, bool $createOnly = false): ?array {
    return rev_locked(function () use ($destId, $uid, $rating, $comment, $tripId, $createOnly) {
        $found = array_values(rev_rows('where destination_id = ? and user_id = ?', [$destId, $uid]))[0] ?? null;
        $now = date('c');
        if ($found !== null && $createOnly) return null;
        if ($found !== null) {
            $rec = ['rating' => $rating, 'comment' => $comment, 'updated' => $now] + $found;
            sb_exec('update public.destination_reviews set rating = ?, comment = ?, updated_at = ?, record = cast(? as jsonb) where id = ?', [$rating, $comment, $now, storage_json($rec), (string)$found['id']]);
            return $rec + ['new' => false];
        }
        $id = 'r' . bin2hex(random_bytes(6));
        $rec = ['id' => $id, 'dest' => $destId, 'uid' => $uid, 'rating' => $rating, 'comment' => $comment, 'created' => $now, 'updated' => $now];
        if ($tripId !== null) $rec['trip'] = $tripId;
        try {
            sb_exec('insert into public.destination_reviews (id, destination_id, user_id, rating, comment, created_at, updated_at, record) values (?, ?, ?, ?, ?, ?, ?, cast(? as jsonb))',
                    [$id, $destId, $uid, $rating, $comment, $now, $now, storage_json($rec)]);
        } catch (RuntimeException $e) {
            $c = $e->getPrevious() instanceof PDOException ? (string)$e->getPrevious()->getCode() : '';
            if ($c === '23505') return $createOnly ? null : throw new ApiError('You already reviewed this destination. Reload and edit your review.', 409);
            if ($c === '23503') throw new ApiError('That destination no longer exists. Refresh the page.', 404);
            throw $e;
        }
        return $rec + ['new' => true];
    });
}

function rev_delete_mine(string $destId, string $uid): int { return rev_locked(fn() => sb_exec('delete from public.destination_reviews where destination_id = ? and user_id = ?', [$destId, $uid])); }
function rev_delete_for_user(string $uid): int            { return rev_locked(fn() => sb_exec('delete from public.destination_reviews where user_id = ?', [$uid])); }           // account deleted
function rev_delete_for_destination(string $destId): int  { return rev_locked(fn() => sb_exec('delete from public.destination_reviews where destination_id = ?', [$destId])); }      // destination deleted

/* ======================= Reads ======================= */

// Average and count from a list of records: ['avg' => 4.3 (1 decimal, or null with no reviews), 'count' => n, 'dist' => [1 => n, ..., 5 => n]].
function rev_stats(array $records): array {
    $dist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
    $sum = 0; $n = 0;
    foreach ($records as $r) {
        $s = (int)$r['rating'];
        if ($s < 1 || $s > 5) continue;
        $dist[$s]++; $sum += $s; $n++;
    }
    return ['avg' => $n ? round($sum / $n, 1) : null, 'count' => $n, 'dist' => $dist];
}

// [destId => ['avg' => .., 'count' => ..]] for every destination that has reviews. Used by the public destination list.
function rev_summaries(): array {
    try {
        $out = [];
        foreach (sb_all('select destination_id, count(*) as n, round(avg(rating)::numeric, 1) as a from public.destination_reviews group by destination_id') as $r)
            $out[(string)$r['destination_id']] = ['avg' => (float)$r['a'], 'count' => (int)$r['n']];
        return $out;
    } catch (Throwable $e) {
        error_log('reviews: ' . $e->getMessage());
        return [];   // browsing destinations must never depend on reviews
    }
}

// [destId => ['n' => reviews, 'sum' => total stars]] for the admin Activity page.
function rev_counts(): array {
    $out = [];
    foreach (sb_all('select destination_id, count(*) as n, sum(rating) as s from public.destination_reviews group by destination_id') as $r) $out[(string)$r['destination_id']] = ['n' => (int)$r['n'], 'sum' => (int)$r['s']];
    return $out;
}

// "Maria S." Only the first name and the first letter of the last name are ever shown to other visitors. The account id and email never leave the server.
function rev_author(?array $u): string {
    if (!$u) return 'Former visitor';
    $first = trim((string)($u['first_name'] ?? ''));
    $last = trim((string)($u['last_name'] ?? ''));
    $initial = $last !== '' ? ' ' . mb_strtoupper(mb_substr($last, 0, 1, 'UTF-8'), 'UTF-8') . '.' : '';
    return ($first !== '' ? $first : 'Visitor') . $initial;
}

// [destId => the review record] for one account's own reviews (used by the History Log to show Reviewed / Not Reviewed).
function rev_mine_map(string $uid): array {
    $out = [];
    foreach (rev_rows('where user_id = ?', [$uid]) as $r) $out[(string)$r['dest']] = $r;
    return $out;
}

// Everything the details popup needs for one destination.
// $viewerId = the signed-in account (or null): marks "mine" so the popup can show the edit form.
function rev_view(string $destId, ?string $viewerId, int $onlyRating = 0): array {   // $onlyRating 1-5 lists only reviews with that many stars (the summary always counts all of them)
    $all = array_values(rev_rows('where destination_id = ?', [$destId]));
    usort($all, fn($a, $b) => strcmp((string)($b['updated'] ?? ''), (string)($a['updated'] ?? '')));   // newest first
    $users = $all ? db_names(array_column($all, 'uid')) : [];
    $mine = null;
    $list = [];
    foreach ($all as $r) {
        $isMine = $viewerId !== null && $r['uid'] === $viewerId;
        $row = [
            'id'      => (string)$r['id'],
            'rating'  => (int)$r['rating'],
            'comment' => (string)($r['comment'] ?? ''),
            'author'  => rev_author($users[$r['uid']] ?? null),
            'date'    => (string)($r['updated'] ?? $r['created'] ?? ''),
            'edited'  => ($r['updated'] ?? '') !== ($r['created'] ?? ''),
            'mine'    => $isMine,
        ];
        if ($isMine) $mine = $row;
        $list[] = $row;
    }
    // The visitor's own review is always sent, even when it is older than the newest REV_LIST_MAX.
    $onlyRating = $onlyRating >= 1 && $onlyRating <= 5 ? $onlyRating : 0;
    $matching = $onlyRating ? array_values(array_filter($list, fn($r) => $r['rating'] === $onlyRating)) : $list;
    $shown = array_slice($matching, 0, REV_LIST_MAX);
    if (!$onlyRating && $mine && !in_array($mine['id'], array_column($shown, 'id'), true)) $shown[] = $mine;
    // canReview: the popup shows the review form only to a visitor who already has a review here (so they can edit it) or who has a COMPLETED trip
    // that includes this destination. The server enforces the same rule in api/review-save.php; this flag only decides what the popup shows.
    $can = false;
    if ($viewerId !== null) {
        try { $can = $mine !== null || trip_completed_with($viewerId, $destId) !== null; }
        catch (Throwable $e) { error_log('reviews: ' . $e->getMessage()); }
    }
    return ['summary' => rev_stats($all), 'reviews' => $shown, 'mine' => $mine, 'canReview' => $can, 'filter' => $onlyRating, 'matching' => count($matching)];
}

// The destination id from a request body. It must be a real destination, so reviews can never be attached to something that does not exist.
function rev_destination_id(array $in): string {
    $id = trim(str_in($in, 'destination'));
    if ($id === '' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) throw new ApiError('Choose a destination.', 422);
    if (!dest_find($id)) throw new ApiError('That destination no longer exists. Refresh the page.', 404);
    return $id;
}