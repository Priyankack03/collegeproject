<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * Pure PHP static Flutter Web server + /api reverse proxy on Port 3000.
 * Replaces legacy Dart web_server.dart so zero Dart backend processes are needed.
 */

$projectRoot = dirname(__DIR__, 2);
$webDir = $projectRoot . DIRECTORY_SEPARATOR . 'flutter_web' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'web';

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($rawUri, PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

// Proxy /api/* requests to PHP REST API backend (127.0.0.1:5000)
if ($path === '/api' || str_starts_with($path, '/api/')) {
    $apiPort = getenv('PORT') ?: '5000';
    $query = parse_url($rawUri, PHP_URL_QUERY);
    $targetUrl = 'http://127.0.0.1:' . $apiPort . $path . ($query ? '?' . $query : '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $body = file_get_contents('php://input');

    $reqHeaders = [];
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            $lk = strtolower((string) $k);
            if ($lk === 'host' || $lk === 'content-length') {
                continue;
            }
            if ($isMultipart && $lk === 'content-type') {
                continue;
            }
            $reqHeaders[] = "{$k}: {$v}";
        }
    }

    if ($isMultipart) {
        $boundary = '----PhpProxyBoundary' . bin2hex(random_bytes(8));
        $multipartBody = '';
        foreach ($_POST as $k => $v) {
            $multipartBody .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
        }
        foreach ($_FILES as $field => $file) {
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                continue;
            }
            $fname = (string) ($file['name'] ?? 'upload.bin');
            $ftype = (string) ($file['type'] ?? 'application/octet-stream');
            $fbytes = file_get_contents((string) $file['tmp_name']);
            if ($fbytes !== false) {
                $multipartBody .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"; filename=\"{$fname}\"\r\nContent-Type: {$ftype}\r\n\r\n{$fbytes}\r\n";
            }
        }
        $multipartBody .= "--{$boundary}--\r\n";
        $reqHeaders[] = "Content-Type: multipart/form-data; boundary={$boundary}";
        $payload = $multipartBody;
    } else {
        $payload = $body !== false ? $body : '';
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $reqHeaders),
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => 30,
        ],
    ]);

    $resp = @file_get_contents($targetUrl, false, $ctx);
    if ($resp === false) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"Backend API server is offline (port 5000). Start php_backend first."}';
        exit;
    }

    $statusLine = $http_response_header[0] ?? 'HTTP/1.1 200 OK';
    if (preg_match('/\s(\d{3})\s/', $statusLine, $m) === 1) {
        http_response_code((int) $m[1]);
    }
    foreach ($http_response_header as $idx => $hdr) {
        if ($idx === 0) {
            continue;
        }
        $lower = strtolower($hdr);
        if (str_starts_with($lower, 'transfer-encoding:') || str_starts_with($lower, 'connection:')) {
            continue;
        }
        header($hdr, false);
    }
    echo $resp;
    exit;
}

if ($path === '/app-debug.apk' || $path === '/download/app.apk') {
    $apkFile = $projectRoot . DIRECTORY_SEPARATOR . 'driver_app' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'outputs' . DIRECTORY_SEPARATOR . 'flutter-apk' . DIRECTORY_SEPARATOR . 'app-debug.apk';
    if (!is_file($apkFile)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Android APK not built yet. Run: cd driver_app && flutter build apk --debug';
        exit;
    }
    $size = filesize($apkFile);
    http_response_code(200);
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="GMU_Bus_Fuel_App.apk"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if ($size !== false) {
        header('Content-Length: ' . $size);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        readfile($apkFile);
    }
    exit;
}

if (!is_dir($webDir)) {
    http_response_code(500);
    echo "Flutter Web build not found at {$webDir}. Run: cd flutter_web && flutter build web --release";
    exit;
}

$rel = $path === '/' ? '/index.html' : $path;
$candidate = realpath($webDir . str_replace('/', DIRECTORY_SEPARATOR, $rel));
$baseReal = realpath($webDir);

$targetFile = null;
if ($candidate !== false && $baseReal !== false && str_starts_with($candidate, $baseReal) && is_file($candidate)) {
    $targetFile = $candidate;
} else {
    $fallback = $webDir . DIRECTORY_SEPARATOR . 'index.html';
    if (is_file($fallback)) {
        $targetFile = $fallback;
    }
}

if ($targetFile === null) {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

$ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
$mime = match ($ext) {
    'html' => 'text/html; charset=utf-8',
    'js', 'mjs' => 'application/javascript; charset=utf-8',
    'css' => 'text/css; charset=utf-8',
    'json' => 'application/json; charset=utf-8',
    'png' => 'image/png',
    'jpg', 'jpeg' => 'image/jpeg',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
    'wasm' => 'application/wasm',
    'ttf' => 'font/ttf',
    'otf' => 'font/otf',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    default => 'application/octet-stream',
};

http_response_code(200);
header('Content-Type: ' . $mime);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Content-Length: ' . filesize($targetFile));
readfile($targetFile);
exit;
