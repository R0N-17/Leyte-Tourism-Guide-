<?php
// SCRUM-21: add or remove a destination from the signed-in visitor's favourites: {destination: "<id>", on: true|false}.
// "on" is an explicit state (not a toggle), so a repeated or retried request can never flip it the wrong way.
// Favourites are stored on the account (table user_favorites, newest first), so they follow the visitor to any device.
require __DIR__ . '/../includes/bootstrap.php';
api_handle(function (array $in) {
    $user = auth_require();
    $id = trim(str_in($in, 'destination'));
    if ($id === '' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) throw new ApiError('Choose a destination.', 422);
    $on = $in['on'] ?? null;
    if (!is_bool($on)) throw new ApiError('Say whether to add or remove this favourite.', 422);
    if ($on && !dest_find($id)) throw new ApiError('That destination no longer exists. Refresh the page.', 404);

    $res = fav_set($user['id'], $id, $on);   // one transaction under a per-account lock; position 0 = newest
    if ($res['changed']) act_log($user['id'], $on ? 'favourite_add' : 'favourite_remove', $id);
    return ['favourites' => $res['favourites']];
});
