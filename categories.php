<?php
// Tourism categories (beaches, nature, ...). One JSON file (data/categories.json) holds them, in display order.
// Same approach as destinations.php: one exclusive lock around each read-modify-write, temp file + rename.
// Each category has a KEY that never changes (destinations and users' saved preferences refer to it), a display LABEL, a Bootstrap icon,
// and an "outdoor" flag (rain or rough-sea warnings apply to outdoor categories). Renaming only changes the label, so nothing can break.
// Lock order when several files are involved: categories -> destinations -> users. Always in that order, so two requests can't deadlock.

function cat_locked(callable $fn) { return storage_locked('categories', $fn); }

// The categories in display order (table destination_categories, ordered by position). Never seeds: an empty table is an empty list
// (a fresh install is filled once by `php tools/seed-defaults.php`).
function cat_read_raw(): array {
    $out = [];
    foreach (storage_load('destination_categories', 'key', 'record', 'position', 'position, key')['records'] as $k => $c)
        if (isset($c['key'], $c['label'])) $out[] = $c;
    return $out;
}

// Makes the table equal $list (same order). Call inside cat_locked().
function cat_save(array $list): void {
    $m = storage_load('destination_categories', 'key', 'record', 'position', 'position, key')['meta'];
    $wanted = [];
    foreach (array_values($list) as $c)
        $wanted[(string)$c['key']] = ['cols' => ['label' => (string)$c['label']], 'record' => $c];
    storage_sync('destination_categories', 'key', 'record', 'position', $wanted, $m);
}

function cat_ensure(): void {}   // kept for the callers; seeding is now explicit (tools/seed-defaults.php)

function cat_all(): array { cat_ensure(); return cat_read_raw(); }
function cat_keys(): array { return array_column(cat_all(), 'key'); }

// Same normalising as destination names: case, spacing and punctuation don't make two categories different.
function cat_norm(string $label): string { return dest_slug($label); }

function cat_public(array $c): array {
    return ['key' => $c['key'], 'label' => $c['label'], 'icon' => $c['icon'] ?? 'bi-geo-alt', 'outdoor' => !empty($c['outdoor'])];
}

/* ---------- validation ---------- */

function cat_clean(array $in): array {
    $label = dest_text($in, 'label', 'category name', true, 40);
    if (mb_strlen($label) < 2 || cat_norm($label) === '')
        throw new ApiError('The category name needs at least two characters, including a letter or number.', 422);
    $icon = str_in($in, 'icon');
    if (!preg_match('/^bi-[a-z0-9]+(-[a-z0-9]+){0,4}$/', $icon) || strlen($icon) > 40)
        throw new ApiError('Choose an icon from the list.', 422);
    return ['label' => $label, 'icon' => $icon, 'outdoor' => !empty($in['outdoor'])];
}

// $exceptKey: the category being edited (it may keep its own name).
function cat_check_unique(array $list, string $label, ?string $newKey, ?string $exceptKey): void {
    $n = cat_norm($label);
    foreach ($list as $c) {
        if ($c['key'] === $exceptKey) continue;
        if (cat_norm((string)$c['label']) === $n || $c['key'] === $n || ($newKey !== null && $c['key'] === $newKey))
            throw new ApiError('A category named "' . $c['label'] . '" already exists.', 409);
    }
}

/* ---------- create / update / delete ---------- */

function cat_create(array $in): array {
    cat_ensure();
    $d = cat_clean($in);
    return cat_locked(function () use ($d) {
        $list = cat_read_raw();
        if (count($list) >= CAT_MAX) throw new ApiError('You can have at most ' . CAT_MAX . ' categories.', 422);
        $key = substr(cat_norm($d['label']), 0, 40);
        $key = rtrim($key, '-');
        cat_check_unique($list, $d['label'], $key, null);
        $now = date('c');
        $rec = ['key' => $key, 'label' => $d['label'], 'icon' => $d['icon'], 'outdoor' => $d['outdoor'], 'created' => $now, 'updated' => $now];
        $list[] = $rec;
        cat_save($list);
        return $rec;
    });
}

// Renames / changes the icon. The key never changes, so destinations and saved preferences stay valid.
function cat_update(string $key, array $in): array {
    cat_ensure();
    $d = cat_clean($in);
    return cat_locked(function () use ($key, $d) {
        $list = cat_read_raw();
        $i = null;
        foreach ($list as $j => $c) if ($c['key'] === $key) $i = $j;
        if ($i === null) throw new ApiError('That category no longer exists. Refresh the list.', 404);
        cat_check_unique($list, $d['label'], null, $key);
        $list[$i] = ['key' => $key, 'label' => $d['label'], 'icon' => $d['icon'], 'outdoor' => $d['outdoor'],
                     'created' => $list[$i]['created'] ?? date('c'), 'updated' => date('c')];
        cat_save($list);
        return $list[$i];
    });
}

// How many destinations use each category: [key => count].
function cat_usage(): array {
    $use = [];
    foreach (dest_all() as $d)
        foreach (array_unique((array)($d['cats'] ?? [])) as $k) $use[$k] = ($use[$k] ?? 0) + 1;
    return $use;
}

// Deletes a category. If destinations still use it, $moveTo (another existing category) is required and they are reassigned first.
// Users' saved preferences are migrated too: the deleted key is replaced by $moveTo (or dropped when nothing is in use / no target).
// The category itself is removed LAST, so if anything fails half-way it still exists and the delete can simply be repeated.
function cat_delete(string $key, string $moveTo): array {
    cat_ensure();
    return cat_locked(function () use ($key, $moveTo) {
        $list = cat_read_raw();
        $found = null;
        foreach ($list as $c) if ($c['key'] === $key) $found = $c;
        if (!$found) throw new ApiError('That category was already deleted. Refresh the list.', 404);
        if (count($list) <= 1) throw new ApiError('You need at least one category. Add another before deleting this one.', 422);

        $keys = array_column($list, 'key');
        if ($moveTo !== '') {
            if ($moveTo === $key) throw new ApiError('Choose a different category to move the destinations to.', 422);
            if (!in_array($moveTo, $keys, true)) throw new ApiError('The category to move destinations to does not exist.', 422);
        }
        $inUse = cat_usage()[$key] ?? 0;
        if ($inUse > 0 && $moveTo === '')
            throw new ApiError("$inUse destination" . ($inUse === 1 ? ' still uses' : 's still use') . ' this category. Choose another category to move ' . ($inUse === 1 ? 'it' : 'them') . ' to first.', 409);

        $after = array_values(array_filter($keys, fn($k) => $k !== $key));   // category order without the deleted one
        $remap = function (array $cats) use ($key, $moveTo, $after): array {
            if (!in_array($key, $cats, true)) return $cats;
            $cats = array_values(array_filter($cats, fn($k) => $k !== $key));
            if ($moveTo !== '' && !in_array($moveTo, $cats, true)) $cats[] = $moveTo;
            return array_values(array_intersect($after, $cats));               // keep the categories' display order
        };

        // 1. destinations (lock order: categories -> destinations -> users)
        $moved = 0;
        dest_locked(function () use ($remap, $key, &$moved) {
            $all = dest_read_raw();
            foreach ($all as $id => $d) {
                $cats = array_values((array)($d['cats'] ?? []));
                if (!in_array($key, $cats, true)) continue;
                $all[$id]['cats'] = $remap($cats);
                $all[$id]['updated'] = date('c');
                $moved++;
            }
            if ($moved) dest_save($all);
        });

        // 2. users' saved preferences
        $fixedUsers = db_remap_pref_categories($key, $remap);

        // 3. finally the category itself
        cat_save(array_values(array_filter($list, fn($c) => $c['key'] !== $key)));
        return ['category' => $found, 'moved' => $moved, 'users' => $fixedUsers];
    });
}
