<?php

declare(strict_types=1);

/**
 * End-to-End Integration, RBAC, Validation & Student Schedule Verification Suite
 * against the PHP 8.2+ REST API + Local MySQL Community Server.
 */

require_once dirname(__DIR__) . '/src/Config/Env.php';
require_once dirname(__DIR__) . '/src/Config/Database.php';

use App\Config\Database;
use App\Config\Env;

Env::load(dirname(__DIR__));
Database::connection();

$port = Env::port();
$baseUrl = "http://127.0.0.1:{$port}";

echo "====================================================\n";
echo "PHP + MYSQL END-TO-END VERIFICATION SUITE\n";
echo "Target: {$baseUrl}\n";
echo "====================================================\n\n";

$passed = 0;
$failed = 0;

$report = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
};

$req = static function (string $method, string $path, ?array $body = null, ?string $token = null, ?array $query = null, ?string $rawBody = null) use ($baseUrl): array {
    $url = $baseUrl . $path;
    if ($query !== null && $query !== []) {
        $url .= '?' . http_build_query($query);
    }

    $headers = ["Content-Type: application/json; charset=utf-8"];
    if ($token !== null) {
        $headers[] = "Authorization: Bearer {$token}";
    }

    $content = $rawBody ?? ($body !== null ? json_encode($body) : '');
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);

    $respBody = @file_get_contents($url, false, $ctx);
    $respBody = $respBody === false ? '' : $respBody;
    $statusLine = $http_response_header[0] ?? 'HTTP/1.1 0';
    $status = 0;
    if (preg_match('/\s(\d{3})\s/', $statusLine, $m) === 1) {
        $status = (int) $m[1];
    }

    $contentType = '';
    foreach ($http_response_header ?? [] as $h) {
        if (stripos($h, 'content-type:') === 0) {
            $contentType = trim(substr($h, 13));
            break;
        }
    }

    $decoded = null;
    if (!str_starts_with($contentType, 'image/') && !str_starts_with($contentType, 'application/pdf')) {
        $tmp = json_decode($respBody, true);
        $decoded = is_array($tmp) ? $tmp : $respBody;
    }

    return [
        'statusCode' => $status,
        'contentType' => $contentType,
        'body' => $decoded,
        'raw' => $respBody,
    ];
};

$uploadMultipart = static function (string $path, string $token, string $field, string $filename, string $bytes) use ($baseUrl): array {
    $boundary = '----PhpParityBoundary' . bin2hex(random_bytes(6));
    $payload = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$filename}\"\r\n"
        . "Content-Type: image/png\r\n\r\n"
        . $bytes . "\r\n--{$boundary}--\r\n";

    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer {$token}\r\nContent-Type: multipart/form-data; boundary={$boundary}",
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);

    $respBody = @file_get_contents($baseUrl . $path, false, $ctx);
    $respBody = $respBody === false ? '' : $respBody;
    $status = 0;
    if (preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $m) === 1) {
        $status = (int) $m[1];
    }
    return ['statusCode' => $status, 'body' => json_decode($respBody, true), 'raw' => $respBody];
};

$testDriverId = null;
$testStudentId = null;
$testBunkId = null;
$testBusId = null;
$createdTicketIds = [];
$createdRecordIds = [];
$createdScheduleIds = [];
$uploadedFilename = null;

try {
    // 1. Health & Auth
    $health = $req('GET', '/api/health');
    $report('Health endpoint returns 200 and PHP + MySQL engine', $health['statusCode'] === 200 && ($health['body']['status'] ?? '') === 'healthy', $health['raw']);

    $setup = $req('GET', '/api/auth/setup-status');
    $report('Auth setup-status returns needs_initial_setup', $setup['statusCode'] === 200 && array_key_exists('needs_initial_setup', $setup['body'] ?? []));

    $adminLogin = $req('POST', '/api/auth/login', ['identifier' => 'admin', 'password' => 'admin123']);
    $adminToken = $adminLogin['body']['access_token'] ?? null;
    $report('Admin login succeeds (200)', $adminLogin['statusCode'] === 200 && is_string($adminToken), $adminLogin['raw']);
    if (!is_string($adminToken)) {
        throw new RuntimeException('Admin login failed; aborting remaining authenticated API tests.');
    }

    $tag = (string) time();
    $bunkLogin = $req('POST', '/api/auth/login', ['identifier' => 'bunk_ioc_test', 'password' => 'Bunk@2026']);
    $bunkToken = $bunkLogin['body']['access_token'] ?? null;
    if (!is_string($bunkToken)) {
        $createBunk = $req('POST', '/api/users', [
            'username' => "php_bunk_{$tag}",
            'email' => "php_bunk_{$tag}@gmu.ac.in",
            'full_name' => 'PHP Parity Bunk',
            'phone_number' => '9999900010',
            'role' => 'PETROL_BUNK',
            'password' => 'BunkPass@2026',
        ], $adminToken);
        $testBunkId = $createBunk['body']['user']['id'] ?? null;
        $bunkLogin = $req('POST', '/api/auth/login', ['identifier' => "php_bunk_{$tag}", 'password' => 'BunkPass@2026']);
        $bunkToken = $bunkLogin['body']['access_token'] ?? null;
    }
    $report('Petrol Bunk login succeeds (200)', $bunkLogin['statusCode'] === 200 && is_string($bunkToken), $bunkLogin['raw']);

    $stuDemoLogin = $req('POST', '/api/student/login', ['identifier' => 'student_demo', 'password' => 'Student@2026']);
    $report('Demo Student login succeeds (200)', $stuDemoLogin['statusCode'] === 200 && ($stuDemoLogin['body']['user']['role'] ?? '') === 'STUDENT', $stuDemoLogin['raw']);

    $meResp = $req('GET', '/api/auth/me', null, $adminToken);
    $report('Current user profile (/api/auth/me)', $meResp['statusCode'] === 200 && ($meResp['body']['user']['role'] ?? '') === 'ADMIN');

    // 2. Provision isolated Driver, Student, Bus
    $createDrv = $req('POST', '/api/users', [
        'username' => "php_drv_{$tag}",
        'email' => "php_drv_{$tag}@gmu.ac.in",
        'full_name' => 'PHP Parity Driver',
        'phone_number' => '9999900011',
        'role' => 'DRIVER',
        'password' => 'TestPass@2026',
    ], $adminToken);
    $testDriverId = $createDrv['body']['user']['id'] ?? null;
    $report('Admin creates DRIVER account (201)', $createDrv['statusCode'] === 201 && is_int($testDriverId), $createDrv['raw']);

    $drvLogin = $req('POST', '/api/auth/login', ['identifier' => "php_drv_{$tag}", 'password' => 'TestPass@2026']);
    $driverToken = $drvLogin['body']['access_token'] ?? null;
    $report('Created Driver logs in (200)', $drvLogin['statusCode'] === 200 && is_string($driverToken));

    $createStu = $req('POST', '/api/users', [
        'username' => "php_stu_{$tag}",
        'email' => "php_stu_{$tag}@gmu.ac.in",
        'full_name' => 'PHP Parity Student',
        'phone_number' => '9999900012',
        'role' => 'STUDENT',
        'password' => 'StuPass@2026',
    ], $adminToken);
    $testStudentId = $createStu['body']['user']['id'] ?? null;
    $report('Admin creates STUDENT account (201)', $createStu['statusCode'] === 201 && is_int($testStudentId), $createStu['raw']);

    $stuLogin = $req('POST', '/api/student/login', ['identifier' => "php_stu_{$tag}", 'password' => 'StuPass@2026']);
    $stuToken = $stuLogin['body']['access_token'] ?? null;
    $report('Created Student logs in via /api/student/login (200)', $stuLogin['statusCode'] === 200 && is_string($stuToken));

    $busNum = substr("PHP-{$tag}", 0, 12);
    $createBus = $req('POST', '/api/buses', [
        'bus_number' => $busNum,
        'registration_number' => 'KA-99-PH-' . substr($tag, -4),
        'model_name' => 'PHP Parity Coach',
        'fuel_tank_capacity' => 150.0,
        'fuel_type' => 'DIESEL',
        'current_odometer' => 10000.0,
        'status' => 'ACTIVE',
        'assigned_driver_id' => $testDriverId,
        'bus_route' => 'GMIT – Bhagirathi Circle / Ramanagara Route',
    ], $adminToken);
    $testBusId = $createBus['body']['bus']['id'] ?? null;
    $report('Admin creates Bus with canonical Route 7 (201)', $createBus['statusCode'] === 201 && is_int($testBusId), $createBus['raw']);

    $myAssigned = $req('GET', '/api/buses/my-assigned', null, $driverToken);
    $report(
        'Driver /api/buses/my-assigned returns bus & 8 route stops',
        $myAssigned['statusCode'] === 200
            && ($myAssigned['body']['bus']['id'] ?? null) === $testBusId
            && count($myAssigned['body']['assigned_route']['stops'] ?? []) === 8,
        $myAssigned['raw']
    );

    // 3. Fuel Ticket -> Approval -> QR -> Bunk Verify & Dispense -> Bill Upload & Approval
    $raiseTicket = $req('POST', '/api/tickets', [
        'bus_id' => $testBusId,
        'fuel_type' => 'DIESEL',
        'requested_litres' => 40.0,
        'reason' => 'PHP parity test',
        'odometer_reading' => 10085.0,
    ], $driverToken);
    $ticketId = $raiseTicket['body']['ticket']['id'] ?? null;
    if (is_int($ticketId)) $createdTicketIds[] = $ticketId;
    $report('Driver raises fuel ticket (201 PENDING)', $raiseTicket['statusCode'] === 201 && is_int($ticketId), $raiseTicket['raw']);

    $dupTicket = $req('POST', '/api/tickets', [
        'bus_id' => $testBusId,
        'fuel_type' => 'DIESEL',
        'requested_litres' => 10.0,
    ], $driverToken);
    $report('Concurrent ticket rejected while active ticket exists (409)', $dupTicket['statusCode'] === 409);

    $appTicket = $req('POST', "/api/tickets/{$ticketId}/approve", null, $adminToken);
    $qrToken = $appTicket['body']['ticket']['qr_token'] ?? null;
    $hexPart = is_string($qrToken) ? preg_replace('/^QTK-\d+-/', '', $qrToken) : '';
    $report('Admin approves ticket & issues 64-hex QR token (200)', $appTicket['statusCode'] === 200 && strlen((string) $hexPart) === 64, $appTicket['raw']);

    $verifyQr = $req('GET', "/api/bunk/verify-ticket/{$qrToken}", null, $bunkToken);
    $report('Bunk verifies QR & records scanned status (200)', $verifyQr['statusCode'] === 200 && ($verifyQr['body']['valid'] ?? false) === true, $verifyQr['raw']);

    $dispense = $req('POST', '/api/bunk/confirm-dispense', [
        'qr_token' => $qrToken,
        'dispensed_litres' => 40.0,
    ], $bunkToken);
    $report('Bunk confirms dispense (200)', $dispense['statusCode'] === 200 && (float) ($dispense['body']['dispensed_litres'] ?? 0) === 40.0, $dispense['raw']);

    $replayQr = $req('GET', "/api/bunk/verify-ticket/{$qrToken}", null, $bunkToken);
    $report('Replay QR verification rejected with 409 Conflict', $replayQr['statusCode'] === 409);

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $upload = $uploadMultipart('/api/fuel/scan-receipt', $driverToken, 'bill_image', 'parity.png', $pngBytes);
    $uploadedFilename = $upload['body']['bill_image_filename'] ?? null;
    $report('Receipt upload (/api/fuel/scan-receipt)', $upload['statusCode'] === 200 && is_string($uploadedFilename) && $uploadedFilename !== '', $upload['raw']);

    $viewBill = $req('GET', "/api/bills/{$uploadedFilename}", null, $adminToken);
    $report('Authorized receipt download (/api/bills/<file>)', $viewBill['statusCode'] === 200 && strlen($viewBill['raw']) > 0);

    $submitBill = $req('POST', '/api/fuel/submit', [
        'ticket_id' => $ticketId,
        'bus_id' => $testBusId,
        'fuel_litres' => 40.0,
        'rate_per_litre' => 90.0,
        'odometer_reading' => 10095.0,
        'fuel_station_name' => 'IOC DEALERS, DSS FUEL SOUK',
        'fuel_type' => 'DIESEL',
        'bill_image_filename' => $uploadedFilename,
    ], $driverToken);
    $billId = $submitBill['body']['fuel_record']['id'] ?? null;
    if (is_int($billId)) $createdRecordIds[] = $billId;
    $report('Driver submits fuel bill (201)', $submitBill['statusCode'] === 201 && (float) ($submitBill['body']['fuel_record']['total_cost'] ?? 0) === 3600.0, $submitBill['raw']);

    $reqCorr = $req('POST', "/api/approvals/{$billId}/request-correction", ['correction_notes' => 'Confirm odometer'], $adminToken);
    $report('Admin requests correction (200)', $reqCorr['statusCode'] === 200 && ($reqCorr['body']['fuel_record']['status'] ?? '') === 'CORRECTION_REQUIRED');

    $resubmit = $req('PUT', "/api/fuel/records/{$billId}/correct", ['fuel_litres' => 40.0, 'odometer_reading' => 10100.0], $driverToken);
    $report('Driver resubmits corrected bill (200)', $resubmit['statusCode'] === 200 && ($resubmit['body']['fuel_record']['status'] ?? '') === 'PENDING');

    $appBill = $req('POST', "/api/approvals/{$billId}/approve", ['remarks' => 'Verified'], $adminToken);
    $report('Admin approves fuel bill (200 APPROVED)', $appBill['statusCode'] === 200 && ($appBill['body']['fuel_record']['status'] ?? '') === 'APPROVED');

    // 4. Student Portal & Schedules
    $stops = $req('GET', '/api/student/stops', null, $stuToken);
    $report('Student stops catalog loaded', $stops['statusCode'] === 200 && count($stops['body']['stops'] ?? []) > 0);

    $pickStop = $req('PUT', '/api/student/pickup-stop', ['stop_name' => 'Bhagirathi Circle'], $stuToken);
    $report('Student saves pickup stop in MySQL (200)', $pickStop['statusCode'] === 200 && ($pickStop['body']['selected_stop_name'] ?? '') === 'Bhagirathi Circle');

    $stuScheds = $req('GET', '/api/student/schedules', null, $stuToken, ['shift_period' => 'MORNING']);
    $foundBus = false;
    foreach ($stuScheds['body']['buses'] ?? [] as $b) {
        if (($b['bus_id'] ?? null) === $testBusId) {
            $foundBus = true;
            break;
        }
    }
    $report('Student sees matching fleet-assigned bus at Bhagirathi Circle', $stuScheds['statusCode'] === 200 && $foundBus, $stuScheds['raw']);

    // 5. Analytics, PDFs, Audit Logs, RBAC
    $overview = $req('GET', '/api/analytics/overview', null, $adminToken);
    $report('Admin analytics overview (200)', $overview['statusCode'] === 200);

    $periodic = $req('GET', '/api/analytics/periodic-report', null, $adminToken, ['period' => 'monthly', 'offset' => '0']);
    $report('Periodic analytics report (200)', $periodic['statusCode'] === 200);

    $bunkAna = $req('GET', '/api/bunk/analytics', null, $bunkToken, ['period' => 'monthly', 'offset' => '0']);
    $report('Bunk analytics (200)', $bunkAna['statusCode'] === 200);

    $adminPdf = $req('GET', '/api/reports/fuel-pdf', null, $adminToken, ['period' => 'monthly']);
    $report('Admin Fuel PDF starts with %PDF-1.4 (200)', $adminPdf['statusCode'] === 200 && str_starts_with($adminPdf['raw'], '%PDF-'));

    $bunkPdf = $req('GET', '/api/bunk/reports/pdf', null, $bunkToken, ['period' => 'monthly']);
    $report('Bunk Fuel PDF starts with %PDF-1.4 (200)', $bunkPdf['statusCode'] === 200 && str_starts_with($bunkPdf['raw'], '%PDF-'));

    $audit = $req('GET', '/api/audit-logs', null, $adminToken);
    $report('Audit logs retrieved (200)', $audit['statusCode'] === 200 && count($audit['body']['audit_logs'] ?? []) > 0);

    $rbacDeny = $req('GET', '/api/users', null, $stuToken);
    $report('RBAC: Student denied /api/users (403)', $rbacDeny['statusCode'] === 403);

    $badJson = $req('POST', '/api/buses', null, $adminToken, null, '{bad-json');
    $report('Malformed JSON returns 400', $badJson['statusCode'] === 400);
} finally {
    try {
        foreach ($createdRecordIds as $rid) {
            Database::execute("DELETE FROM audit_logs WHERE entity_type = 'FUEL_RECORD' AND entity_id = :id", ['id' => $rid]);
            Database::execute('DELETE FROM fuel_records WHERE id = :id', ['id' => $rid]);
        }
        foreach ($createdTicketIds as $tid) {
            Database::execute("DELETE FROM audit_logs WHERE entity_type = 'FUEL_TICKET' AND entity_id = :id", ['id' => $tid]);
            Database::execute('DELETE FROM bunk_scanned_bills WHERE ticket_id = :id', ['id' => $tid]);
            Database::execute('DELETE FROM fuel_tickets WHERE id = :id', ['id' => $tid]);
        }
        foreach ($createdScheduleIds as $sid) {
            Database::execute('DELETE FROM bus_schedules WHERE id = :id', ['id' => $sid]);
        }
        if ($testBusId !== null) {
            Database::execute("DELETE FROM audit_logs WHERE entity_type = 'BUS' AND entity_id = :id", ['id' => $testBusId]);
            Database::execute('DELETE FROM buses WHERE id = :id', ['id' => $testBusId]);
        }
        if ($testDriverId !== null) {
            Database::execute("DELETE FROM audit_logs WHERE actor_id = :id1 OR (entity_type = 'USER' AND entity_id = :id2)", ['id1' => $testDriverId, 'id2' => $testDriverId]);
            Database::execute('DELETE FROM users WHERE id = :id', ['id' => $testDriverId]);
        }
        if ($testStudentId !== null) {
            Database::execute("DELETE FROM audit_logs WHERE actor_id = :id1 OR (entity_type = 'USER' AND entity_id = :id2)", ['id1' => $testStudentId, 'id2' => $testStudentId]);
            Database::execute('DELETE FROM student_profiles WHERE user_id = :id', ['id' => $testStudentId]);
            Database::execute('DELETE FROM users WHERE id = :id', ['id' => $testStudentId]);
        }
        if ($testBunkId !== null) {
            Database::execute("DELETE FROM audit_logs WHERE actor_id = :id1 OR (entity_type = 'USER' AND entity_id = :id2)", ['id1' => $testBunkId, 'id2' => $testBunkId]);
            Database::execute('DELETE FROM users WHERE id = :id', ['id' => $testBunkId]);
        }
        if ($uploadedFilename !== null && $uploadedFilename !== '') {
            $f = Env::uploadFolder() . DIRECTORY_SEPARATOR . $uploadedFilename;
            if (is_file($f)) {
                @unlink($f);
            }
        }
    } catch (Throwable $cleanupErr) {
        echo "[Cleanup Warning] {$cleanupErr->getMessage()}\n";
    }
}

echo "\n====================================================\n";
echo "PARITY SUMMARY: {$passed} PASSED, {$failed} FAILED (TOTAL: " . ($passed + $failed) . ")\n";
echo "====================================================\n";
exit($failed > 0 ? 1 : 0);
