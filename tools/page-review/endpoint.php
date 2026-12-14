<?php
// Included only from the loopback development router.
header('Cache-Control: no-store');
if ($requestPath === '/__page-review.js' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile(__DIR__ . '/widget.js');
    return;
}
if (!in_array($requestPath, ['/__page-review', '/__page-review/list'], true) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    return;
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'http://' . $_SERVER['HTTP_HOST']
    || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
    http_response_code(403);
    return;
}
$data = json_decode(file_get_contents('php://input', false, null, 0, 65537), true);
$site = $_SERVER['HTTP_HOST'] === '127.0.0.1:5020' ? 'admin' : 'platform';
$id = $data['id'] ?? '';
$route = $data['route'] ?? '';
$note = $data['note'] ?? '';
$title = $data['title'] ?? '';
$replyTo = $data['reply_to'] ?? null;
$dir = dirname(__DIR__, 2) . '/.local/page-issues';
if (!is_string($route) || !str_starts_with($route, "/$site/") || strlen($route) > 2048) {
    http_response_code(422);
    return;
}
if ($requestPath === '/__page-review/list') {
    $issues = [];
    foreach (glob($dir . '/*.json') ?: [] as $path) {
        $issue = json_decode(file_get_contents($path), true);
        if (($issue['site'] ?? null) === $site && ($issue['route'] ?? null) === $route) {
            $issues[] = array_intersect_key($issue, array_flip([
                'id', 'note', 'status', 'created_at', 'started_at', 'processed_at', 'result', 'replies',
            ]));
        }
    }
    usort($issues, static fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($issues, JSON_UNESCAPED_UNICODE);
    return;
}
if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
    || !is_string($note) || trim($note) === '' || mb_strlen($note) > 4000
    || !is_string($title) || mb_strlen($title) > 300
    || ($replyTo !== null && (!is_string($replyTo) || !preg_match('/^[a-f0-9]{32}$/D', $replyTo)))) {
    http_response_code(422);
    return;
}
$record = ['id' => $id, 'site' => $site, 'route' => $route, 'title' => $title,
    'note' => trim($note), 'status' => 'pending', 'created_at' => date(DATE_ATOM)];
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    http_response_code(500);
    return;
}
$file = "$dir/" . ($replyTo ?? $id) . '.json';
$lock = $replyTo === null ? null : fopen("$dir/.write.lock", 'c');
if ($replyTo !== null && (!$lock || !flock($lock, LOCK_EX))) {
    http_response_code(500);
    return;
}
$tmp = tempnam($dir, '.pending-');
if (!$tmp) { http_response_code(500); return; }
try {
    if ($replyTo !== null) {
        $reply = array_intersect_key($record, array_flip(['id', 'note', 'created_at']));
        $record = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        if (($record['id'] ?? null) !== $replyTo || $record['site'] !== $site || $record['route'] !== $route) {
            http_response_code(404);
            return;
        }
        foreach ($record['replies'] ?? [] as $existing) {
            if ($existing['id'] === $id) {
                http_response_code($existing['note'] === $reply['note'] ? 204 : 409);
                return;
            }
        }
        $record['replies'][] = $reply;
        $record['status'] = 'pending';
    }
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    if (file_put_contents($tmp, $json) !== strlen($json)) { http_response_code(500); return; }
    if ($replyTo !== null) {
        http_response_code(rename($tmp, $file) ? 204 : 500);
        return;
    }
    if (!@link($tmp, $file)) {
        $existing = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        if (!$existing) { http_response_code(500); return; }
        foreach (['site', 'route', 'title', 'note'] as $key) {
            if ($existing[$key] !== $record[$key]) { http_response_code(409); return; }
        }
    }
    http_response_code(204);
} finally {
    if (is_file($tmp)) unlink($tmp);
    if ($lock) fclose($lock);
}
