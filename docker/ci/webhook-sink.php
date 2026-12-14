<?php

/**
 * A webhook receiver for the integration suite, run with `php -S 0.0.0.0:8080 webhook-sink.php`.
 *
 *   POST   /hook         records the request and answers with the current status (default 200)
 *   HEAD   /hook         answers 200 (the console's probe)
 *   GET    /_requests    the recorded requests, oldest first
 *   DELETE /_requests    forgets them
 *   PUT    /_status/N    makes /hook answer N from now on
 */
$dir = sys_get_temp_dir().'/sbblog-webhook-sink';
@mkdir($dir, 0777, true);
$statusFile = $dir.'/status';
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

header('Content-Type: application/json');

if ($path === '/hook') {
    if ($method === 'POST') {
        $headers = [];
        foreach (getallheaders() as $name => $value) {
            $headers[strtolower($name)] = $value;
        }

        $entry = ['headers' => $headers, 'body' => file_get_contents('php://input'), 'at' => microtime(true)];
        file_put_contents(sprintf('%s/%.6f-%s.json', $dir, microtime(true), bin2hex(random_bytes(4))), json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
    }

    http_response_code(is_file($statusFile) ? (int) file_get_contents($statusFile) : 200);
    echo '{}';

    return true;
}

if ($path === '/_requests') {
    $files = glob($dir.'/*.json') ?: [];
    sort($files);

    if ($method === 'DELETE') {
        array_map('unlink', $files);
        echo '[]';

        return true;
    }

    echo '['.implode(',', array_map('file_get_contents', $files)).']';

    return true;
}

if ($method === 'PUT' && preg_match('#^/_status/(\d{3})$#', (string) $path, $match)) {
    file_put_contents($statusFile, $match[1]);
    echo '{}';

    return true;
}

if ($path === '/health') {
    echo '{"ok":true}';

    return true;
}

http_response_code(404);
echo '{}';

return true;
