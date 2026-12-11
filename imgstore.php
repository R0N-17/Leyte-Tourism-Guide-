<?php
// Where photos are kept. One small interface, two backends, chosen by LEYTE_IMAGE_STORE (see config.php):
//   db   (default)  the app_images table. Works on every host, even one whose disk is wiped on restart. A photo that is not in the table but exists as a
//                   file in the project (for example the slide photo that ships in images/login/) is still found and served: the disk is a read-only fallback.
//   disk            plain files in images/places, images/login and data/request-photos, exactly as before the migration. Needs a persistent, writable disk.
// Buckets: places (public destination photos), login (public login-slide photos), requests (PRIVATE photos of pending requests), trash (archived photos of
// deleted destinations, private). File names are always built by the application (never from an upload's own name) and checked with IMG_FILE_RE.
require_once __DIR__ . '/pg.php';

function imgs_dir(string $bucket): string {
    return match ($bucket) {
        'places'   => PLACE_IMG_DIR,
        'login'    => __DIR__ . '/../images/login',
        'requests' => REQ_PHOTO_DIR,
        'trash'    => DEST_TRASH_DIR,
        default    => throw new InvalidArgumentException('Unknown image bucket.'),
    };
}
function imgs_mime_of(string $file): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif'][$ext] ?? 'application/octet-stream';
}
function imgs_safe(string $file): bool { return preg_match(IMG_FILE_RE, $file) === 1 && !str_contains($file, '..'); }

// Names of the files in a bucket (database rows + disk fallback), cached for the request so a list of 50 destinations costs one query, not 50.
function imgs_list(string $bucket, bool $refresh = false): array {
    static $cache = [];
    if ($refresh) unset($cache[$bucket]);
    if (isset($cache[$bucket])) return $cache[$bucket];
    $set = [];
    if (LEYTE_IMAGE_STORE === 'db')
        foreach (sb_all('select file from public.app_images where bucket = ?', [$bucket]) as $r) $set[(string)$r['file']] = true;
    $dir = imgs_dir($bucket);
    if (($bucket !== 'trash') && is_dir($dir))
        foreach (scandir($dir) ?: [] as $f) if ($f !== '' && $f[0] !== '.' && imgs_safe($f) && is_file($dir . '/' . $f)) $set[$f] = true;
    return $cache[$bucket] = $set;
}
function imgs_exists(string $bucket, string $file): bool { return imgs_safe($file) && isset(imgs_list($bucket)[$file]); }

// ['bytes' => string, 'mime' => string] or null.
function imgs_get(string $bucket, string $file): ?array {
    if (!imgs_safe($file)) return null;
    if (LEYTE_IMAGE_STORE === 'db') {
        $r = sb_one("select mime, encode(data, 'hex') as hex from public.app_images where bucket = ? and file = ?", [$bucket, $file]);
        if ($r) return ['bytes' => (string)hex2bin((string)$r['hex']), 'mime' => (string)$r['mime']];
    }
    $p = imgs_dir($bucket) . '/' . $file;
    if ($bucket !== 'trash' && is_file($p)) return ['bytes' => (string)file_get_contents($p), 'mime' => imgs_mime_of($file)];
    return null;
}

// Stores bytes that img_prepare() already validated.
function imgs_put(string $bucket, string $file, string $bytes): void {
    if (!imgs_safe($file)) throw new ApiError('Invalid photo name.', 500);
    if (LEYTE_IMAGE_STORE === 'db') {
        sb_exec('insert into public.app_images (bucket, file, mime, byte_size, data) values (?, ?, ?, ?, decode(?, \'hex\')) on conflict (bucket, file) do update set mime = excluded.mime, byte_size = excluded.byte_size, data = excluded.data',
                [$bucket, $file, imgs_mime_of($file), strlen($bytes), bin2hex($bytes)]);
    } else {
        $dir = imgs_dir($bucket);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new ApiError('Could not create the ' . basename($dir) . ' folder.', 500);
        $tmp = $dir . '/.upload-' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $bytes) === false) { @unlink($tmp); throw new ApiError('Could not save the photo. Check that ' . basename($dir) . ' is writable.', 500); }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $dir . '/' . $file)) { @unlink($tmp); throw new ApiError('Could not save the photo. Check that ' . basename($dir) . ' is writable.', 500); }
    }
    imgs_list($bucket, true);
}

function imgs_delete(string $bucket, string $file): void {
    if (!imgs_safe($file)) return;
    if (LEYTE_IMAGE_STORE === 'db') sb_exec('delete from public.app_images where bucket = ? and file = ?', [$bucket, $file]);
    $p = imgs_dir($bucket) . '/' . $file;
    if (LEYTE_IMAGE_STORE === 'disk' && is_file($p)) @unlink($p);   // db mode never deletes project files: they belong to the deployment, not to the data
    imgs_list($bucket, true);
}

// Moves a destination photo to the private archive instead of destroying it (database: bucket "trash"; disk: data/deleted-photos with a time stamp).
function imgs_archive(string $file): void {
    if (!imgs_safe($file)) return;
    if (LEYTE_IMAGE_STORE === 'db') {
        $moved = sb_exec("update public.app_images set bucket = 'trash' where bucket = 'places' and file = ? and not exists (select 1 from public.app_images t where t.bucket = 'trash' and t.file = ?)", [$file, $file]);
        if (!$moved) sb_exec("delete from public.app_images where bucket = 'places' and file = ?", [$file]);
    } else {
        $path = PLACE_IMG_DIR . '/' . $file;
        if (!is_file($path)) return;
        if (!is_dir(DEST_TRASH_DIR)) @mkdir(DEST_TRASH_DIR, 0755, true);
        if (@rename($path, DEST_TRASH_DIR . '/' . pathinfo($file, PATHINFO_FILENAME) . '-' . date('Ymd-His') . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION)))) { imgs_list('places', true); return; }
        @unlink($path);
    }
    imgs_list('places', true);
}

// Cache-busting version for a photo whose record has no "v": the file's modified time, or 0.
function imgs_fallback_version(string $bucket, string $file): int {
    $p = imgs_dir($bucket) . '/' . $file;
    return is_file($p) ? (int)@filemtime($p) : 0;
}
