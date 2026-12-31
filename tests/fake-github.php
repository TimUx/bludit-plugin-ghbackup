<?php

/**
 * Minimal local stand-in for the GitHub REST API, used by bludit-test.php as
 * router script for PHP's built-in web server. Stores everything in FAKE_GITHUB_DIR.
 */

$dir = getenv('FAKE_GITHUB_DIR') . '/';
$method = $_SERVER['REQUEST_METHOD'];
$path = preg_replace('#^/repos/[^/]+/[^/]+#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$body = json_decode(file_get_contents('php://input'), true);

file_put_contents($dir . 'auth', $_SERVER['HTTP_AUTHORIZATION'] ?? '');

function respond($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

if (is_file($dir . 'fail')) {
    respond(['message' => 'Simulated outage'], 502);
}
if ($path === '') {
    respond(['full_name' => 'owner/repo', 'default_branch' => 'main']);
}
if ($path === '/branches') {
    respond([]);
}
if ($path === '/git/blobs') {
    $content = base64_decode($body['content']);
    file_put_contents($dir . 'blob-' . sha1($content), $content);
    respond(['sha' => sha1($content)], 201);
}
if ($path === '/git/trees') {
    $tree = isset($body['base_tree']) ? json_decode(file_get_contents($dir . 'tree-' . $body['base_tree']), true) : [];
    foreach ($body['tree'] as $entry) {
        if ($entry['sha'] === null) {
            unset($tree[$entry['path']]);
        } else {
            $tree[$entry['path']] = $entry['sha'];
        }
    }
    ksort($tree);
    $json = json_encode($tree);
    file_put_contents($dir . 'tree-' . sha1($json), $json);
    respond(['sha' => sha1($json)], 201);
}
if (preg_match('#^/git/trees/(\w+)$#', $path, $match)) {
    $entries = [];
    foreach (json_decode(file_get_contents($dir . 'tree-' . $match[1]), true) as $file => $sha) {
        $entries[] = ['path' => $file, 'type' => 'blob', 'sha' => $sha];
    }
    respond(['tree' => $entries]);
}
if ($path === '/git/commits') {
    $sha = sha1(uniqid('', true));
    file_put_contents($dir . 'commit-' . $sha, $body['tree']);
    respond(['sha' => $sha], 201);
}
if (preg_match('#^/git/commits/(\w+)$#', $path, $match)) {
    respond(['tree' => ['sha' => file_get_contents($dir . 'commit-' . $match[1])]]);
}
if (strpos($path, '/git/ref') === 0) {
    if ($method !== 'GET') {
        file_put_contents($dir . 'ref', $body['sha']);
    }
    if (!is_file($dir . 'ref')) {
        respond(['message' => 'Not Found'], 404);
    }
    respond(['object' => ['sha' => file_get_contents($dir . 'ref')]]);
}
if ($path === '/actions/secrets/public-key') {
    respond(['key' => base64_encode(random_bytes(32)), 'key_id' => '1']);
}
if (strpos($path, '/actions/secrets/') === 0) {
    http_response_code(204);
    exit;
}
if (strpos($path, '/contents/') === 0) {
    if ($method === 'GET') {
        respond(['message' => 'Not Found'], 404);
    }
    file_put_contents($dir . 'workflow', base64_decode($body['content']));
    respond([], 201);
}
respond(['message' => 'Unexpected request: ' . $method . ' ' . $path], 500);
