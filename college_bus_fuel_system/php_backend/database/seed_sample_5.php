<?php

declare(strict_types=1);

/**
 * Idempotently inserts 5 realistic fictional demo records per relevant table
 * without deleting or overwriting any existing records.
 */

require dirname(__DIR__) . '/src/Config/Env.php';
require dirname(__DIR__) . '/src/Config/Database.php';
require dirname(__DIR__) . '/src/Utils/AuthHelpers.php';

use App\Config\Database;
use App\Config\Env;
use App\Utils\AuthHelpers;

Env::load(dirname(__DIR__));
$pdo = Database::connection();

// Ensure demo receipt placeholder PNG exists so receipt preview works
$uploadsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'bills';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0775, true);
}
$samplePngPath = $uploadsDir . DIRECTORY_SEPARATOR . 'demo_receipt_sample.png';
if (!is_file($samplePngPath)) {
    // 1x1 transparent PNG
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN9cAAAAASUVORK5CYII=');
    if ($pngBytes !== false) {
        file_put_contents($samplePngPath, $pngBytes);
    }
}

$pdo->beginTransaction();
try {
    $adminRow = Database::queryOne("SELECT id FROM users WHERE role = 'ADMIN' ORDER BY id ASC LIMIT 1");
    $adminId = (int) ($adminRow['id'] ?? 1);
    $bunkRow = Database::queryOne("SELECT id, full_name FROM users WHERE role = 'PETROL_BUNK' ORDER BY id ASC LIMIT 1");
    $bunkId = (int) ($bunkRow['id'] ?? 3);
    $bunkName = (string) ($bunkRow['full_name'] ?? 'IOC DEALERS, DSS FUEL SOUK');
    $rajeshRow = Database::queryOne("SELECT id FROM users WHERE username = 'driver_rajesh' LIMIT 1");
    $rajeshId = (int) ($rajeshRow['id'] ?? 2);

    // 1. Users (5 fictional accounts: 4 drivers + 1 student)
    $demoUsers = [
        ['driver_manoj', 'manoj.driver@gmu.edu.in', 'Manoj Gowda', '+91 98450 11003', 'DRIVER', 'Driver@2026'],
        ['driver_kiran', 'kiran.driver@gmu.edu.in', 'Kiran Patil', '+91 98450 11004', 'DRIVER', 'Driver@2026'],
        ['driver_suresh', 'suresh.driver@gmu.edu.in', 'Suresh Naik', '+91 98450 11005', 'DRIVER', 'Driver@2026'],
        ['driver_anand', 'anand.driver@gmu.edu.in', 'Anand Kulkarni', '+91 98450 11006', 'DRIVER', 'Driver@2026'],
        ['student_kavya', 'kavya.student@gmu.ac.in', 'Kavya Deshmukh (Student)', '+91 98450 22002', 'STUDENT', 'Student@2026'],
    ];
    $userIds = [];
    foreach ($demoUsers as [$uname, $email, $fname, $phone, $role, $pw]) {
        $existing = Database::queryOne('SELECT id FROM users WHERE username = :u', ['u' => $uname]);
        if ($existing !== null) {
            $userIds[$uname] = (int) $existing['id'];
            continue;
        }
        Database::execute(
            'INSERT INTO users (username, email, password_hash, full_name, phone_number, role, is_active, created_at, updated_at) '
            . 'VALUES (:u, :e, :h, :fn, :pn, :r, 1, NOW(), NOW())',
            [
                'u' => $uname,
                'e' => $email,
                'h' => AuthHelpers::hashPassword($pw),
                'fn' => $fname,
                'pn' => $phone,
                'r' => $role,
            ]
        );
        $userIds[$uname] = Database::lastInsertId();
    }

    if (isset($userIds['student_kavya'])) {
        Database::execute(
            'INSERT IGNORE INTO student_profiles (user_id, selected_stop_name) VALUES (:uid, :sn)',
            ['uid' => $userIds['student_kavya'], 'sn' => 'Vidyanagar Petrol Bunk']
        );
    }

    // 2. Buses (5 fictional buses linked to existing routes & drivers)
    $demoBuses = [
        ['BUS-02', 'KA-17-GM-1002', 'Tata Starbus Ultra', 160.00, 'DIESEL', 64120.00, 'ACTIVE', $userIds['driver_manoj'], 1],
        ['BUS-03', 'KA-17-GM-1003', 'Ashok Leyland Lynx', 150.00, 'DIESEL', 71890.00, 'ACTIVE', $userIds['driver_kiran'], 2],
        ['BUS-04', 'KA-17-GM-1004', 'Eicher Skyline Pro 3008', 140.00, 'DIESEL', 52340.00, 'ACTIVE', $userIds['driver_suresh'], 4],
        ['BUS-05', 'KA-17-GM-1005', 'BharatBenz 1017 Staff Bus', 160.00, 'DIESEL', 48910.00, 'ACTIVE', $userIds['driver_anand'], 5],
        ['BUS-06', 'KA-17-GM-1006', 'Tata LPO 1512 Express', 160.00, 'DIESEL', 91450.00, 'MAINTENANCE', $rajeshId, 8],
    ];
    $busIds = ['BUS-01' => (int) (Database::queryOne("SELECT id FROM buses WHERE bus_number = 'BUS-01'")['id'] ?? 1)];
    foreach ($demoBuses as [$bnum, $reg, $model, $cap, $ftype, $odo, $st, $did, $rid]) {
        $existing = Database::queryOne('SELECT id FROM buses WHERE bus_number = :bn', ['bn' => $bnum]);
        if ($existing !== null) {
            $busIds[$bnum] = (int) $existing['id'];
            continue;
        }
        $routeRow = Database::queryOne('SELECT route_name FROM bus_routes WHERE id = :rid', ['rid' => $rid]);
        $rname = $routeRow['route_name'] ?? 'GMIT – Alur Route';
        Database::execute(
            'INSERT INTO buses (bus_number, registration_number, model_name, fuel_tank_capacity, fuel_type, current_odometer, status, assigned_driver_id, route_id, bus_route, created_at, updated_at) '
            . 'VALUES (:bn, :rn, :mn, :cap, :ft, :odo, :st, :did, :rid, :br, NOW(), NOW())',
            [
                'bn' => $bnum,
                'rn' => $reg,
                'mn' => $model,
                'cap' => $cap,
                'ft' => $ftype,
                'odo' => $odo,
                'st' => $st,
                'did' => $did,
                'rid' => $rid,
                'br' => $rname,
            ]
        );
        $busIds[$bnum] = Database::lastInsertId();
    }

    // 3. Bus Schedules (5 fictional shifts + real ordered stop arrival times)
    $demoSchedules = [
        [$busIds['BUS-02'], 1, 'MORNING', 1, '07:30:00'],
        [$busIds['BUS-03'], 2, 'MORNING', 1, '07:40:00'],
        [$busIds['BUS-04'], 4, 'MORNING', 1, '07:35:00'],
        [$busIds['BUS-05'], 5, 'EVENING', 1, '16:45:00'],
        [$busIds['BUS-01'], 3, 'EVENING', 1, '16:50:00'],
    ];
    foreach ($demoSchedules as [$bid, $rid, $sp, $sn, $baseTime]) {
        $existing = Database::queryOne(
            'SELECT id FROM bus_schedules WHERE bus_id = :bid AND shift_period = :sp AND shift_number = :sn',
            ['bid' => $bid, 'sp' => $sp, 'sn' => $sn]
        );
        if ($existing !== null) {
            continue;
        }
        Database::execute(
            'INSERT INTO bus_schedules (bus_id, route_id, shift_period, shift_number, is_active, created_by) '
            . 'VALUES (:bid, :rid, :sp, :sn, 1, :cb)',
            ['bid' => $bid, 'rid' => $rid, 'sp' => $sp, 'sn' => $sn, 'cb' => $adminId]
        );
        $schedId = Database::lastInsertId();
        $stops = Database::queryRows(
            'SELECT id FROM route_stops WHERE route_id = :rid ORDER BY stop_order ASC',
            ['rid' => $rid]
        );
        $dt = new DateTimeImmutable('2026-12-16 ' . $baseTime);
        foreach ($stops as $idx => $s) {
            $arr = $dt->modify('+' . ($idx * 5) . ' minutes')->format('H:i:s');
            Database::execute(
                'INSERT INTO bus_schedule_stop_times (schedule_id, route_stop_id, arrival_time) VALUES (:scid, :rsid, :at)',
                ['scid' => $schedId, 'rsid' => (int) $s['id'], 'at' => $arr]
            );
        }
    }

    // 4. Fuel Tickets (5 fictional tickets)
    $demoTickets = [
        [
            'tn' => 'TK-2026-DEMO01',
            'did' => $userIds['driver_manoj'],
            'bid' => $busIds['BUS-02'],
            'litres' => 40.00,
            'reason' => 'Scheduled morning Alur route diesel refill',
            'odo' => 64120.00,
            'status' => 'BILL_SUBMITTED',
            'qr' => 'QTK-2026-demo01a1b2c3d4e5f601',
            'scanned' => 1,
            'dispStatus' => 'DISPENSED',
            'dispLitres' => 40.00,
            'dt' => '2026-12-08 08:15:00',
        ],
        [
            'tn' => 'TK-2026-DEMO02',
            'did' => $userIds['driver_kiran'],
            'bid' => $busIds['BUS-03'],
            'litres' => 50.00,
            'reason' => 'Budihal route full-tank diesel replenishment',
            'odo' => 71890.00,
            'status' => 'BILL_SUBMITTED',
            'qr' => 'QTK-2026-demo02a1b2c3d4e5f602',
            'scanned' => 1,
            'dispStatus' => 'DISPENSED',
            'dispLitres' => 48.50,
            'dt' => '2026-12-10 09:00:00',
        ],
        [
            'tn' => 'TK-2026-DEMO03',
            'did' => $userIds['driver_suresh'],
            'bid' => $busIds['BUS-04'],
            'litres' => 45.00,
            'reason' => 'Guttur route weekly diesel fill-up',
            'odo' => 52340.00,
            'status' => 'BILL_SUBMITTED',
            'qr' => 'QTK-2026-demo03a1b2c3d4e5f603',
            'scanned' => 1,
            'dispStatus' => 'DISPENSED',
            'dispLitres' => 45.00,
            'dt' => '2026-12-12 10:20:00',
        ],
        [
            'tn' => 'TK-2026-DEMO04',
            'did' => $userIds['driver_anand'],
            'bid' => $busIds['BUS-05'],
            'litres' => 55.00,
            'reason' => 'Kumarapatnam express evening trip refueling',
            'odo' => 48910.00,
            'status' => 'APPROVED',
            'qr' => 'QTK-2026-demo04a1b2c3d4e5f604',
            'scanned' => 1,
            'dispStatus' => 'DISPENSED',
            'dispLitres' => 52.00,
            'dt' => '2026-12-14 14:30:00',
        ],
        [
            'tn' => 'TK-2026-DEMO05',
            'did' => $userIds['driver_manoj'],
            'bid' => $busIds['BUS-02'],
            'litres' => 35.00,
            'reason' => 'Reserve fuel check before weekend campus shuttle',
            'odo' => 64260.00,
            'status' => 'APPROVED',
            'qr' => 'QTK-2026-demo05a1b2c3d4e5f605',
            'scanned' => 1,
            'dispStatus' => 'NOT_DISPENSED',
            'dispLitres' => null,
            'dt' => '2026-12-16 11:00:00',
        ],
    ];

    $ticketIds = [];
    foreach ($demoTickets as $t) {
        $existing = Database::queryOne('SELECT id FROM fuel_tickets WHERE ticket_number = :tn', ['tn' => $t['tn']]);
        if ($existing !== null) {
            $ticketIds[$t['tn']] = (int) $existing['id'];
            continue;
        }
        $expDt = (new DateTimeImmutable($t['dt']))->modify('+48 hours')->format('Y-m-d H:i:s');
        $dispAt = $t['dispStatus'] === 'DISPENSED' ? $t['dt'] : null;
        Database::execute(
            'INSERT INTO fuel_tickets (ticket_number, driver_id, bus_id, fuel_type, requested_litres, reason, odometer_reading, status, reviewed_by, reviewed_at, qr_token, qr_expires_at, bunk_user_id, is_scanned, scanned_at, dispense_status, dispensed_litres, dispensed_at, created_at, updated_at) '
            . "VALUES (:tn, :did, :bid, 'DIESEL', :rl, :rsn, :odo, :st, :rb, :ra, :qr, :qexp, :bk, :isc, :sa, :ds, :dl, :da, :ca, :ua)",
            [
                'tn' => $t['tn'],
                'did' => $t['did'],
                'bid' => $t['bid'],
                'rl' => $t['litres'],
                'rsn' => $t['reason'],
                'odo' => $t['odo'],
                'st' => $t['status'],
                'rb' => $adminId,
                'ra' => $t['dt'],
                'qr' => $t['qr'],
                'qexp' => $expDt,
                'bk' => $bunkId,
                'isc' => $t['scanned'],
                'sa' => $t['dt'],
                'ds' => $t['dispStatus'],
                'dl' => $t['dispLitres'],
                'da' => $dispAt,
                'ca' => $t['dt'],
                'ua' => $t['dt'],
            ]
        );
        $ticketIds[$t['tn']] = Database::lastInsertId();
    }

    // 5. Bunk Scanned Bills (5 fictional rows matching the 5 tickets)
    $demoBunkBills = [
        ['SB-2026-DEMO01', $ticketIds['TK-2026-DEMO01'], 'TK-2026-DEMO01', $userIds['driver_manoj'], 'Manoj Gowda', $busIds['BUS-02'], 'BUS-02', 40.00, 90.00, 3600.00, 'DISPENSED', '2026-12-08 08:25:00'],
        ['SB-2026-DEMO02', $ticketIds['TK-2026-DEMO02'], 'TK-2026-DEMO02', $userIds['driver_kiran'], 'Kiran Patil', $busIds['BUS-03'], 'BUS-03', 48.50, 90.50, 4389.25, 'DISPENSED', '2026-12-10 09:10:00'],
        ['SB-2026-DEMO03', $ticketIds['TK-2026-DEMO03'], 'TK-2026-DEMO03', $userIds['driver_suresh'], 'Suresh Naik', $busIds['BUS-04'], 'BUS-04', 45.00, 90.00, 4050.00, 'DISPENSED', '2026-12-12 10:30:00'],
        ['SB-2026-DEMO04', $ticketIds['TK-2026-DEMO04'], 'TK-2026-DEMO04', $userIds['driver_anand'], 'Anand Kulkarni', $busIds['BUS-05'], 'BUS-05', 52.00, 90.00, 4680.00, 'DISPENSED', '2026-12-14 14:40:00'],
        ['SB-2026-DEMO05', $ticketIds['TK-2026-DEMO05'], 'TK-2026-DEMO05', $userIds['driver_manoj'], 'Manoj Gowda', $busIds['BUS-02'], 'BUS-02', 35.00, 90.00, 3150.00, 'SCANNED', '2026-12-16 11:10:00'],
    ];
    foreach ($demoBunkBills as [$sbn, $tid, $tn, $did, $dname, $bid, $bnum, $qty, $rate, $amt, $st, $sa]) {
        Database::execute(
            'INSERT IGNORE INTO bunk_scanned_bills (bill_number, ticket_id, ticket_number, driver_id, driver_name, bus_id, bus_number, bunk_user_id, fuel_station_name, fuel_type, fuel_quantity, rate_per_litre, fuel_amount, bill_details, status, scanned_at) '
            . "VALUES (:bn, :tid, :tn, :did, :dname, :bid, :bnum, :bk, :stname, 'DIESEL', :qty, :rate, :amt, :det, :st, :sa)",
            [
                'bn' => $sbn,
                'tid' => $tid,
                'tn' => $tn,
                'did' => $did,
                'dname' => $dname,
                'bid' => $bid,
                'bnum' => $bnum,
                'bk' => $bunkId,
                'stname' => $bunkName,
                'qty' => $qty,
                'rate' => $rate,
                'amt' => $amt,
                'det' => "Sample {$qty} L DIESEL @ Rs. {$rate}/L for {$tn} ({$bnum})",
                'st' => $st,
                'sa' => $sa,
            ]
        );
    }

    // 6. Fuel Records (5 fictional records for Admin Analytics, Approvals, Mileage & Reports)
    $demoFuelRecords = [
        ['FR-2026-DEMO01', null, $busIds['BUS-02'], $userIds['driver_manoj'], 42.00, 89.50, 3759.00, 63800.00, '2026-12-03 08:30:00', 'APPROVED', 'Verified receipt', $adminId, '2026-12-03 10:00:00', null, null, 0],
        ['FR-2026-DEMO02', $ticketIds['TK-2026-DEMO01'], $busIds['BUS-02'], $userIds['driver_manoj'], 40.00, 90.00, 3600.00, 64120.00, '2026-12-08 08:45:00', 'APPROVED', 'Odometer mileage verified', $adminId, '2026-12-08 11:00:00', 320.00, 8.00, 1],
        ['FR-2026-DEMO03', null, $busIds['BUS-03'], $userIds['driver_kiran'], 46.00, 90.00, 4140.00, 71510.00, '2026-12-05 09:00:00', 'APPROVED', 'Opening December refill', $adminId, '2026-12-05 11:30:00', null, null, 0],
        ['FR-2026-DEMO04', $ticketIds['TK-2026-DEMO02'], $busIds['BUS-03'], $userIds['driver_kiran'], 48.50, 90.50, 4389.25, 71890.00, '2026-12-10 09:30:00', 'APPROVED', 'Matches bunk dispensed volume', $adminId, '2026-12-10 12:00:00', 380.00, 7.84, 1],
        ['FR-2026-DEMO05', $ticketIds['TK-2026-DEMO03'], $busIds['BUS-04'], $userIds['driver_suresh'], 45.00, 90.00, 4050.00, 52340.00, '2026-12-12 10:50:00', 'PENDING', null, null, null, null, null, 0],
    ];
    foreach ($demoFuelRecords as [$ref, $tid, $bid, $did, $lit, $rate, $tot, $odo, $bdate, $st, $rem, $rb, $ra, $dist, $kmpl, $rel]) {
        Database::execute(
            'INSERT IGNORE INTO fuel_records (reference_code, ticket_id, bus_id, driver_id, fuel_litres, rate_per_litre, total_cost, odometer_reading, fuel_station_name, fuel_type, bill_date, bill_image_filename, status, admin_remarks, reviewed_by, reviewed_at, distance_travelled_km, calculated_kmpl, is_mileage_reliable, created_at, updated_at) '
            . "VALUES (:rc, :tid, :bid, :did, :lit, :rate, :tot, :odo, :stn, 'DIESEL', :bd, 'demo_receipt_sample.png', :st, :rem, :rb, :ra, :dist, :kmpl, :rel, :ca, :ua)",
            [
                'rc' => $ref,
                'tid' => $tid,
                'bid' => $bid,
                'did' => $did,
                'lit' => $lit,
                'rate' => $rate,
                'tot' => $tot,
                'odo' => $odo,
                'stn' => $bunkName,
                'bd' => $bdate,
                'st' => $st,
                'rem' => $rem,
                'rb' => $rb,
                'ra' => $ra,
                'dist' => $dist,
                'kmpl' => $kmpl,
                'rel' => $rel,
                'ca' => $bdate,
                'ua' => $bdate,
            ]
        );
    }

    // 7. Audit Logs (5 fictional activity entries, idempotent via details prefix check)
    $demoAudits = [
        [$adminId, 'ADMIN', 'BUS_CREATED', 'BUS', $busIds['BUS-02'], 'Fleet Management', 'GMIT – Alur Route', '[DEMO] Registered BUS-02 (KA-17-GM-1002) for Alur Route.'],
        [$userIds['driver_manoj'], 'DRIVER', 'FUEL_TICKET_RAISED', 'FUEL_TICKET', $ticketIds['TK-2026-DEMO01'], 'Fuel Tickets', 'GMIT – Alur Route', '[DEMO] Driver Manoj Gowda raised fuel ticket TK-2026-DEMO01 (40L DIESEL).'],
        [$adminId, 'ADMIN', 'FUEL_TICKET_APPROVED', 'FUEL_TICKET', $ticketIds['TK-2026-DEMO02'], 'Fuel Tickets', 'GMIT – Budihal Route', '[DEMO] Approved fuel ticket TK-2026-DEMO02 for BUS-03.'],
        [$bunkId, 'PETROL_BUNK', 'BUNK_FUEL_DISPENSED', 'FUEL_TICKET', $ticketIds['TK-2026-DEMO04'], 'Fuel Tickets', 'GMIT – Kumarapatnam Route', '[DEMO] Confirmed dispensing 52.00L DIESEL for TK-2026-DEMO04 (BUS-05).'],
        [$adminId, 'ADMIN', 'FUEL_BILL_APPROVED', 'FUEL_RECORD', 1, 'Fuel Approvals', 'GMIT – Budihal Route', '[DEMO] Approved fuel bill FR-2026-DEMO04 (48.50L @ Rs. 90.50/L).'],
    ];
    foreach ($demoAudits as [$aid, $arole, $act, $et, $eid, $mod, $br, $det]) {
        $exists = Database::queryOne('SELECT id FROM audit_logs WHERE details = :d LIMIT 1', ['d' => $det]);
        if ($exists !== null) {
            continue;
        }
        Database::execute(
            'INSERT INTO audit_logs (actor_id, actor_role, action, entity_type, entity_id, module_name, bus_route, details, ip_address, created_at) '
            . "VALUES (:aid, :ar, :act, :et, :eid, :mod, :br, :det, '127.0.0.1', NOW())",
            ['aid' => $aid, 'ar' => $arole, 'act' => $act, 'et' => $et, 'eid' => $eid, 'mod' => $mod, 'br' => $br, 'det' => $det]
        );
    }

    $pdo->commit();
    echo "SAMPLE_SEED_OK\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'SAMPLE_SEED_ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
