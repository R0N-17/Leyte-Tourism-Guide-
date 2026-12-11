<?php
// Business Destination Requests.
// A business owner fills in the SAME destination fields the admin uses (js/dest-form.js on the page, dest_clean() here) and the request waits
// in the table destination_requests with status "pending". It is NOT in the destinations table, so it cannot appear on the public site,
// in category filters, on the map or in recommendations. Only an administrator's approval copies it into the live directory, through
// dest_insert(): the exact function the admin "Add destination" uses, so an approved request is an ordinary destination.
//
// Record: { id, ref, status: pending|approved|rejected, submitted, updated, ip (hash), contact: {name, email, phone},
//           dest: <output of dest_clean(): the destination fields, same names and types as a live destination>,
//           suggestedCategory: "Food & markets" (optional: the owner's proposal for a category that does not exist yet; NOTHING is created from it,
//                              an administrator decides, see req_clean_suggestion),
//           photo: {file, v} | null  (a private photo, bucket "requests"),
//           reviewedBy, reviewedAt, reason (rejections), destinationId (approvals) }
// Lock order: requests -> destinations (dest_insert takes its own lock). Nothing takes them the other way round.

function req_locked(callable $fn) { return storage_locked('requests', $fn); }

function req_load(): array { return storage_load('destination_requests', 'id', 'record', null, 'submitted_at, id'); }
function req_read_raw(): array { return array_filter(req_load()['records'], fn($r) => isset($r['id'])); }

// Writes the list: changed requests are rewritten, indexed copies (reference, status, contact_email, submitted_at) follow the record.
function req_save(array $all): void {
    $meta = req_load()['meta'];
    $wanted = [];
    foreach ($all as $id => $r)
        $wanted[(string)$id] = ['record' => $r, 'cols' => ['reference' => isset($r['ref']) ? (string)$r['ref'] : null, 'status' => (string)($r['status'] ?? 'pending'),
            'contact_email' => isset($r['contact']['email']) ? (string)$r['contact']['email'] : null, 'submitted_at' => storage_ts($r['submitted'] ?? null) ?? date('c')]];
    storage_sync('destination_requests', 'id', 'record', null, $wanted, $meta);
}

function req_all(): array { return req_read_raw(); }

function req_count_pending(): int {
    $n = 0;
    try { foreach (req_read_raw() as $r) if (($r['status'] ?? '') === 'pending') $n++; } catch (Throwable $e) { error_log('requests: ' . $e->getMessage()); }
    return $n;
}

/* ---------- photos (private bucket "requests": never served publicly, only through api/admin/request-photo.php) ---------- */

function req_photo_file(array $r): ?string {
    $f = $r['photo']['file'] ?? null;
    return is_string($f) && imgs_safe($f) && imgs_exists('requests', $f) ? $f : null;
}
// Kept under its old name: truthy when the request has a readable photo.
function req_photo_path(array $r): ?string { return req_photo_file($r); }

function req_photo_store(string $id, array $photo): array {
    if (!preg_match('/^r[a-f0-9]{12}$/', $id) || !preg_match('/^[a-z0-9]{3,4}$/', $photo['ext'])) throw new ApiError('Invalid photo name.', 500);
    $name = $id . '-' . dechex(time()) . bin2hex(random_bytes(2)) . '.' . $photo['ext'];
    imgs_put('requests', $name, $photo['bytes']);
    return ['file' => $name, 'v' => time()];
}

function req_photo_remove(?array $photo): void {
    $f = $photo['file'] ?? null;
    if (is_string($f) && imgs_safe($f)) { try { imgs_delete('requests', $f); } catch (Throwable $e) { error_log('requests: photo cleanup: ' . $e->getMessage()); } }
}

// A stored request photo in the form img_prepare() returns, re-validated (type, size, no code) before it is ever copied to the live site.
function req_photo_prepared(array $r): ?array {
    $f = req_photo_file($r);
    if ($f === null) return null;
    $g = imgs_get('requests', $f);
    if (!$g) return null;
    return img_prepare('data:' . $g['mime'] . ';base64,' . base64_encode($g['bytes']));
}

/* ---------- the owner's contact details (the ONLY fields that are not part of the destination) ---------- */

function req_clean_contact(array $in): array {
    $name = dest_text($in, 'contactName', 'your name', true, 100);
    if (mb_strlen($name) < 2) throw new ApiError('Enter your name.', 422);
    $email = clean_email(str_in($in, 'contactEmail'));
    $phone = dest_text($in, 'contactPhone', 'phone number', false, 30);
    if ($phone !== '' && !preg_match('/^[0-9+()\-\s.]{7,30}$/', $phone)) throw new ApiError('The phone number can only have digits, spaces, + ( ) - and periods.', 422);
    if (empty($in['confirm'])) throw new ApiError('Please confirm that you own this business or may submit it on its behalf.', 422);
    return ['name' => $name, 'email' => $email, 'phone' => $phone];
}

/* ---------- "my category is not listed": a SUGGESTION, never a new category ---------- */
// Only an administrator may create categories (the list is public and drives filters and recommendations). The owner may only propose a name.
// Returns '' when there is none. Refuses a name that already exists, so the owner ticks the real one instead of creating a near-duplicate.
function req_clean_suggestion(array $in): string {
    $v = dest_text($in, 'suggestedCategory', 'suggested category', false, 40);
    if ($v === '') return '';
    if (mb_strlen($v) < 2 || cat_norm($v) === '') throw new ApiError('The suggested category needs at least two characters, including a letter or number.', 422);
    $n = cat_norm($v);
    foreach (cat_all() as $c)
        if (cat_norm((string)$c['label']) === $n || $c['key'] === $n)
            throw new ApiError('A category named "' . $c['label'] . '" already exists. Tick it in the list instead.', 422);
    return $v;
}

// Key of the existing category that now carries the suggested name (an administrator created it meanwhile), or null.
function req_suggestion_key(string $suggested): ?string {
    $n = cat_norm($suggested);
    if ($n === '') return null;
    foreach (cat_all() as $c) if (cat_norm((string)$c['label']) === $n || $c['key'] === $n) return (string)$c['key'];
    return null;
}

/* ---------- submit (public) ---------- */

function req_submit(array $in): array {
    // Hidden "website" field: people never see it, simple bots fill it. Answer as if it worked, store nothing.
    if (trim(str_in($in, 'website')) !== '') return ['ref' => 'BDR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)))];

    $contact = req_clean_contact($in);
    $suggested = req_clean_suggestion($in);
    $dest = dest_clean($in, $suggested !== '');      // the SAME validation as the admin form: required fields, limits, categories that exist now, ... (a suggested new category replaces "choose at least one")
    $photo = null;
    if (isset($in['photo']) && $in['photo'] !== '' && $in['photo'] !== null) {
        if (!is_string($in['photo'])) throw new ApiError('The photo could not be read.', 422);
        $photo = img_prepare($in['photo']);          // same photo rules as the admin form
    }
    $ip = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (string)getenv('LEYTE_IP_SALT') . '|leyte');   // not the address itself

    return req_locked(function () use ($dest, $contact, $photo, $ip, $suggested) {
        $all = req_read_raw();
        $slug = dest_slug($dest['name']);
        $pending = 0; $recentIp = 0; $sameEmail = 0;
        foreach ($all as $r) {
            if (($r['status'] ?? '') !== 'pending') continue;
            $pending++;
            if (strcasecmp((string)($r['contact']['email'] ?? ''), $contact['email']) === 0) {
                $sameEmail++;
                if (dest_slug((string)($r['dest']['name'] ?? '')) === $slug) throw new ApiError('You already sent a request for "' . $dest['name'] . '". It is waiting for review.', 409);
            }
        }
        foreach ($all as $r) if (($r['ip'] ?? '') === $ip && time() - (int)strtotime((string)($r['submitted'] ?? '')) < 3600) $recentIp++;
        if ($recentIp >= REQ_PER_IP_HOUR) throw new ApiError('Too many requests from this connection. Please try again in an hour.', 429);
        if ($sameEmail >= REQ_PER_EMAIL) throw new ApiError('This email already has ' . REQ_PER_EMAIL . ' requests waiting for review. Please wait for a decision first.', 429);
        if ($pending >= REQ_MAX_PENDING) throw new ApiError('We cannot accept new requests right now. Please try again later.', 503);
        if (dest_slug_taken(dest_all(), $slug, null)) throw new ApiError('A destination named "' . $dest['name'] . '" is already listed.', 409);

        $id = 'r' . bin2hex(random_bytes(6));
        $ref = 'BDR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stored = $photo ? req_photo_store($id, $photo) : null;
        $now = date('c');
        $all[$id] = ['id' => $id, 'ref' => $ref, 'status' => 'pending', 'submitted' => $now, 'updated' => $now, 'ip' => $ip,
                     'contact' => $contact, 'dest' => $dest, 'photo' => $stored] + ($suggested !== '' ? ['suggestedCategory' => $suggested] : []);
        try { req_save($all); }
        catch (Throwable $e) { req_photo_remove($stored); throw $e; }
        return ['ref' => $ref];
    });
}

/* ---------- what the admin screens get ---------- */

// 'destination' has exactly the shape of the admin Destinations API (dest_admin_view), so the shared form fills from it unchanged.
// Its 'image' is the request-photo URL (admin only), not a public photo URL.
function req_admin_view(array $r): array {
    $d = $r['dest'] ?? [];
    $d['image'] = req_photo_path($r) ? 'api/admin/request-photo.php?id=' . rawurlencode((string)$r['id']) . '&v=' . (int)($r['photo']['v'] ?? 0) : null;
    $d['slug'] = dest_slug((string)($d['name'] ?? ''));
    return [
        'id' => (string)$r['id'], 'ref' => (string)($r['ref'] ?? ''), 'status' => (string)($r['status'] ?? 'pending'),
        'submitted' => (string)($r['submitted'] ?? ''), 'updated' => (string)($r['updated'] ?? ''),
        'contact' => $r['contact'] ?? ['name' => '', 'email' => '', 'phone' => ''],
        'destination' => $d,
        'reviewedBy' => $r['reviewedBy'] ?? null, 'reviewedAt' => $r['reviewedAt'] ?? null,
        'reason' => (string)($r['reason'] ?? ''), 'destinationId' => $r['destinationId'] ?? null,
        'suggestedCategory' => (string)($r['suggestedCategory'] ?? ''), 'suggestedCategoryKey' => !empty($r['suggestedCategory']) ? req_suggestion_key((string)$r['suggestedCategory']) : null,
        'nameTaken' => ($r['status'] ?? '') === 'pending' && dest_slug_taken(dest_all(), dest_slug((string)($d['name'] ?? '')), null),
    ];
}

/* ---------- admin: correct, approve, reject ---------- */

function req_find_pending(array &$all, string $id): array {
    if (!isset($all[$id])) throw new ApiError('That request no longer exists. Refresh the list.', 404);
    if (($all[$id]['status'] ?? '') !== 'pending') throw new ApiError('That request was already ' . $all[$id]['status'] . '. Refresh the list.', 409);
    return $all[$id];
}

// Applies the administrator's corrections (same body the admin Add Destination form sends) to the stored request. Returns [record, newPhotoStoredOrNull].
// $strict = true (approval): the destination must have a category. false (saving corrections): a request that still carries the owner's suggestion may have none yet.
function req_apply_edit(array &$all, string $id, array $in, bool $strict = true): array {
    $r = req_find_pending($all, $id);
    $r['dest'] = dest_clean($in, !$strict && !empty($r['suggestedCategory']));   // the same validation again, on the corrected values
    $newPhoto = null; $oldPhoto = $r['photo'] ?? null;
    if (isset($in['photo']) && $in['photo'] !== '' && $in['photo'] !== null) {
        if (!is_string($in['photo'])) throw new ApiError('The photo could not be read.', 422);
        $newPhoto = req_photo_store($id, img_prepare($in['photo']));
        $r['photo'] = $newPhoto;
    } elseif (!empty($in['remove_photo'])) {
        $r['photo'] = null;
    }
    $r['updated'] = date('c');
    $all[$id] = $r;
    return [$r, $newPhoto, $oldPhoto];
}

function req_save_edit(string $id, array $in): array {
    return req_locked(function () use ($id, $in) {
        $all = req_read_raw();
        [$r, $newPhoto, $old] = req_apply_edit($all, $id, $in, false);
        try { req_save($all); } catch (Throwable $e) { req_photo_remove($newPhoto); throw $e; }
        if (($old['file'] ?? null) !== ($r['photo']['file'] ?? null)) req_photo_remove($old);
        return $r;
    });
}

// Approve = save the (possibly corrected) values, then add them to the live directory with dest_insert(): the same function and the same
// record format as the admin "Add destination". If the destination cannot be added (duplicate name, a category deleted meanwhile, ...)
// nothing changes and the request stays pending.
function req_approve(string $id, array $in, array $admin): array {
    return req_locked(function () use ($id, $in, $admin) {
        $all = req_read_raw();
        [$r, $newPhoto, $old] = req_apply_edit($all, $id, $in);
        $prepared = req_photo_prepared($r);          // null = no photo; a stored photo is re-validated before going live
        try { $rec = dest_insert($r['dest'], $prepared); }
        catch (Throwable $e) { req_photo_remove($newPhoto); throw $e; }   // nothing was saved: the request is untouched
        $r['status'] = 'approved'; $r['reviewedBy'] = $admin['email']; $r['reviewedAt'] = date('c'); $r['destinationId'] = $rec['id']; $r['updated'] = $r['reviewedAt'];
        $oldFile = $r['photo']['file'] ?? null;
        $r['photo'] = null;                          // the live destination has its own copy now
        $all[$id] = $r;
        try { req_save($all); }
        catch (Throwable $e) {
            try { dest_delete($rec['id']); } catch (Throwable $e2) { error_log('requests: could not undo an approval: ' . $e2->getMessage()); }   // keep the two files consistent
            req_photo_remove($newPhoto);
            throw $e;
        }
        req_photo_remove($old); if ($oldFile) req_photo_remove(['file' => $oldFile]);
        return [$r, $rec];
    });
}

function req_reject(string $id, string $reason, array $admin): array {
    $reason = trim(preg_replace('/\s+/u', ' ', $reason));
    if (mb_strlen($reason) > REQ_REASON_MAX) throw new ApiError('The reason must be ' . REQ_REASON_MAX . ' characters or fewer.', 422);
    if (preg_match('/[<>]/', $reason)) throw new ApiError("The reason can't contain the characters < or >.", 422);
    return req_locked(function () use ($id, $reason, $admin) {
        $all = req_read_raw();
        $r = req_find_pending($all, $id);
        $photo = $r['photo'] ?? null;
        $r['status'] = 'rejected'; $r['reason'] = $reason; $r['reviewedBy'] = $admin['email']; $r['reviewedAt'] = date('c'); $r['updated'] = $r['reviewedAt']; $r['photo'] = null;
        $all[$id] = $r;
        req_save($all);
        req_photo_remove($photo);
        return $r;
    });
}

/* ---------- the owner checks the decision with the reference code ---------- */
// The reference alone is not enough: the e-mail the request was sent with must match too, so a guessed or shared code reveals nothing.
// Only what the owner already knows or needs comes back: the status, the dates and the place's name. Never the admin's notes ("reason"), the reviewer,
// the phone number or any other request. A wrong reference and a wrong e-mail give the SAME answer, after the same short delay.
function req_status_lookup(string $ref, string $email): ?array {
    $ref = strtoupper(trim($ref));
    $email = strtolower(trim($email));
    $found = null;
    if (preg_match('/^BDR-\d{8}-[A-F0-9]{6}$/', $ref) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $row = sb_one('select record::text as record from public.destination_requests where reference = ?', [$ref]);
        $r = $row ? storage_decode($row['record']) : null;
        if ($r && hash_equals(strtolower((string)($r['contact']['email'] ?? '')), $email)) $found = $r;
    }
    if ($found === null) { usleep(400000); return null; }   // slows down guessing a little
    $status = (string)($found['status'] ?? 'pending');
    $listed = false;
    if ($status === 'approved' && !empty($found['destinationId'])) $listed = dest_find((string)$found['destinationId']) !== null;
    return ['ref' => (string)$found['ref'], 'status' => $status, 'name' => (string)($found['dest']['name'] ?? ''), 'submitted' => (string)($found['submitted'] ?? ''),
            'decidedAt' => $status === 'pending' ? null : ((string)($found['reviewedAt'] ?? '') ?: null), 'listed' => $listed];
}
