<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// PSR-4-style autoloader for App\* classes (zero Composer dependency required)
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Config\Database;
use App\Config\Env;
use App\Routes\AnalyticsRoutes;
use App\Routes\ApprovalRoutes;
use App\Routes\AuditRoutes;
use App\Routes\AuthRoutes;
use App\Routes\BillRoutes;
use App\Routes\BunkRoutes;
use App\Routes\BusRoutes;
use App\Routes\DriverRoutes;
use App\Routes\FuelRoutes;
use App\Routes\ReportRoutes;
use App\Routes\ScheduleRoutes;
use App\Routes\StudentRoutes;
use App\Routes\TicketRoutes;
use App\Routes\TrackingRoutes;
use App\Routes\UserRoutes;
use App\Services\StudentSchemaService;
use App\Services\TrackingSchemaService;
use App\Utils\ResponseUtils;

Env::load(dirname(__DIR__));

// CORS headers for Flutter Web & Mobile clients
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Origin, Content-Type, Authorization, Accept, X-Requested-With');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($rawUri, PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
if ($path !== '/') {
    $path = rtrim($path, '/');
    if ($path === '') {
        $path = '/';
    }
}

// Serve static Flutter Web / Driver Web builds when running directly on port 5000 (non-/api routes)
if (!str_starts_with($path, '/api')) {
    $projectRoot = dirname(__DIR__, 2);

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

    $driverDist = $projectRoot . DIRECTORY_SEPARATOR . 'driver_app' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'web';
    $frontendDist = $projectRoot . DIRECTORY_SEPARATOR . 'flutter_web' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'web';

    if ($path === '/driver' || str_starts_with($path, '/driver/')) {
        $sub = substr($path, strlen('/driver'));
        $sub = $sub === '' || $sub === '/' ? '/index.html' : $sub;
        $candidate = realpath($driverDist . str_replace('/', DIRECTORY_SEPARATOR, $sub));
        $baseReal = realpath($driverDist);
        if ($candidate !== false && $baseReal !== false && str_starts_with($candidate, $baseReal) && is_file($candidate)) {
            serveStaticAsset($candidate);
        }
        $fallback = $driverDist . DIRECTORY_SEPARATOR . 'index.html';
        if (is_file($fallback)) {
            serveStaticAsset($fallback);
        }
        http_response_code(404);
        echo 'Driver App build not found.';
        exit;
    }

    if (is_dir($frontendDist)) {
        $rel = $path === '/' ? '/index.html' : $path;
        $candidate = realpath($frontendDist . str_replace('/', DIRECTORY_SEPARATOR, $rel));
        $baseReal = realpath($frontendDist);
        if ($candidate !== false && $baseReal !== false && str_starts_with($candidate, $baseReal) && is_file($candidate)) {
            serveStaticAsset($candidate);
        }
        $indexFile = $frontendDist . DIRECTORY_SEPARATOR . 'index.html';
        if (is_file($indexFile)) {
            serveStaticAsset($indexFile);
        }
    }

    ResponseUtils::error('Not found.', 404);
}

try {
    Database::connection();
    StudentSchemaService::ensureInitialized();
    TrackingSchemaService::ensureInitialized();

    if ($path === '/api/health' && $method === 'GET') {
        $adminRow = Database::queryOne("SELECT COUNT(*) as cnt FROM users WHERE role = 'ADMIN' AND is_active = 1");
        $adminCount = (int) ($adminRow['cnt'] ?? 0);
        ResponseUtils::json([
            'status' => 'healthy',
            'service' => 'College Bus Fuel Management System API (PHP + MySQL)',
            'engine' => 'PHP ' . PHP_VERSION . ' (PDO MySQL)',
            'needs_initial_setup' => $adminCount === 0,
        ]);
    }

    $routes = [
        '/api/auth' => [AuthRoutes::class, 'dispatch'],
        '/api/tickets' => [TicketRoutes::class, 'dispatch'],
        '/api/bunk' => [BunkRoutes::class, 'dispatch'],
        '/api/fuel' => [FuelRoutes::class, 'dispatch'],
        '/api/approvals' => [ApprovalRoutes::class, 'dispatch'],
        '/api/buses' => [BusRoutes::class, 'dispatch'],
        '/api/drivers' => [DriverRoutes::class, 'dispatch'],
        '/api/users' => [UserRoutes::class, 'dispatch'],
        '/api/bills' => [BillRoutes::class, 'dispatch'],
        '/api/analytics' => [AnalyticsRoutes::class, 'dispatch'],
        '/api/reports' => [ReportRoutes::class, 'dispatch'],
        '/api/audit-logs' => [AuditRoutes::class, 'dispatch'],
        '/api/student' => [StudentRoutes::class, 'dispatch'],
        '/api/schedules' => [ScheduleRoutes::class, 'dispatch'],
        '/api/tracking' => [TrackingRoutes::class, 'dispatch'],
    ];

    foreach ($routes as $prefix => $handler) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            $subPath = substr($path, strlen($prefix));
            if ($subPath === false) {
                $subPath = '';
            }
            $handler($method, $subPath);
            exit;
        }
    }

    ResponseUtils::error('API endpoint not found.', 404);
} catch (Throwable $e) {
    error_log('[PHP API Error] ' . $e->getMessage());
    ResponseUtils::error('Internal server error: ' . $e->getMessage(), 500);
}

function serveStaticAsset(string $filePath): never
{
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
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
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
    exit;
}
