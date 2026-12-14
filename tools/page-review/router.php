<?php
// Optional loopback-only router for local page review. Default serving uses the Scaffold router.
$requestPath = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
// Attach the local review tool only on the two registered development origins.
if (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
    && in_array($_SERVER['HTTP_HOST'] ?? '', ['127.0.0.1:5020', 'platform.module.localhost:5020'], true)) {
    if (in_array($requestPath, ['/__page-review', '/__page-review/list', '/__page-review.js'], true)) {
        require __DIR__ . '/endpoint.php';
        return true;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#^/(admin|platform)/(?:[^.]*|index\.html)$#D', $requestPath)) {
        ob_start(static function (string $html): string {
            if (stripos(ltrim($html), '<!doctype html') !== 0) return $html;
            return preg_replace('~</body\s*>~i', '<script defer src="/__page-review.js"></script></body>', $html, 1);
        });
        // Directory indexes and explicit HTML entries normally bypass PHP buffering.
        $site = $_SERVER['HTTP_HOST'] === '127.0.0.1:5020' ? 'admin' : 'platform';
        if (in_array($requestPath, ["/$site/", "/$site/index.html"], true)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile(dirname(__DIR__, 2) . "/server/public/$site/index.html");
            return true;
        }
    }
}

return require dirname(__DIR__, 2) . '/server/public/router.php';
