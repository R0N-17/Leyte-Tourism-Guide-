<?php
// Only for `php -S localhost:8000 router.php`. Blocks direct access to /data, /includes and /tools,
// and refuses to serve or run scripts from the photo folder.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(data|includes|tools|schema|\.git)(/|$)#', $path) || preg_match('#\.(md|sql|json\.bak)$#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
if (preg_match('#^/images/(places|login)/.*\.(php[0-9]?|phtml|phar|html?|js)$#i', $path)) {   // SCRUM-16: photos only
    http_response_code(403);
    exit('Forbidden');
}
// Photos kept in the database (LEYTE_IMAGE_STORE=db): when the file is not on disk, api/image.php serves it from there.
if (preg_match('#^/images/(places|login)/([^/]+)$#', $path, $m) && !is_file(__DIR__ . $path)) {
    $_GET['b'] = $m[1]; $_GET['f'] = rawurldecode($m[2]);
    require __DIR__ . '/api/image.php';
    return true;
}
return false;   // serve everything else normally
