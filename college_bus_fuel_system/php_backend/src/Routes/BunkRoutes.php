<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Middleware\UserContext;
use App\Services\PdfReportService;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;
use DateInterval;
use DateTimeImmutable;

final class BunkRoutes
{
    private const BUNK_TICKET_QUERY = '
        SELECT t.*,
               u.full_name as driver_name, u.username as driver_username, u.phone_number as driver_phone,
               b.bus_number, b.registration_number, b.fuel_tank_capacity, b.fuel_type as bus_fuel_type,
               r.full_name as reviewer_name,
               bunk.full_name as bunk_name
        FROM fuel_tickets t
        LEFT JOIN users u ON t.driver_id = u.id
        LEFT JOIN buses b ON t.bus_id = b.id
        LEFT JOIN users r ON t.reviewed_by = r.id
        LEFT JOIN users bunk ON t.bunk_user_id = bunk.id
    ';

    private const SCANNED_BILLS_QUERY = '
        SELECT sb.*,
               u.username as driver_username, u.phone_number as driver_phone,
               b.registration_number as bus_registration
        FROM bunk_scanned_bills sb
        LEFT JOIN users u ON sb.driver_id = u.id
        LEFT JOIN buses b ON sb.bus_id = b.id
    ';

    private static function latestFuelRateForType(string $fuelType): float
    {
        $ft = strtoupper(trim($fuelType));
        $row = Database::queryOne(
            'SELECT rate_per_litre FROM fuel_records WHERE UPPER(fuel_type) = :ft AND rate_per_litre > 0 ORDER BY id DESC LIMIT 1',
            ['ft' => $ft]
        );
        $parsed = isset($row['rate_per_litre']) ? (float) $row['rate_per_litre'] : 0.0;
        if ($parsed > 0.0) {
            return $parsed;
        }
        if ($ft === 'PETROL') return 102.0;
        if ($ft === 'CNG') return 85.0;
        return 90.0;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function mapScannedBill(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'bill_number' => (string) ($r['bill_number'] ?? ''),
            'ticket_id' => (int) $r['ticket_id'],
            'ticket_number' => (string) ($r['ticket_number'] ?? ''),
            'driver_id' => (int) $r['driver_id'],
            'driver_name' => (string) ($r['driver_name'] ?? ''),
            'driver_username' => (string) ($r['driver_username'] ?? ''),
            'driver_phone' => (string) ($r['driver_phone'] ?? ''),
            'bus_id' => (int) $r['bus_id'],
            'bus_number' => (string) ($r['bus_number'] ?? ''),
            'bus_registration' => (string) ($r['bus_registration'] ?? ''),
            'bunk_user_id' => (int) $r['bunk_user_id'],
            'fuel_station_name' => (string) ($r['fuel_station_name'] ?? ''),
            'fuel_type' => (string) ($r['fuel_type'] ?? 'DIESEL'),
            'fuel_quantity' => isset($r['fuel_quantity']) ? (float) $r['fuel_quantity'] : 0.0,
            'rate_per_litre' => isset($r['rate_per_litre']) ? (float) $r['rate_per_litre'] : 0.0,
            'fuel_amount' => isset($r['fuel_amount']) ? (float) $r['fuel_amount'] : 0.0,
            'bill_details' => (string) ($r['bill_details'] ?? ''),
            'status' => (string) ($r['status'] ?? 'SCANNED'),
            'scanned_at' => DateUtils::formatIsoUtc($r['scanned_at'] ?? null),
            'scanned_at_ist' => DateUtils::formatIstDateTime($r['scanned_at'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private static function computeBunkAnalytics(UserContext $attendant, string $period, int $offset): array
    {
        $normalizedPeriod = ($period === 'weekly' || $period === 'yearly') ? $period : 'monthly';
        $isAdmin = $attendant->role === 'ADMIN';
        $bunkFilter = $isAdmin ? '1=1' : 'sb.bunk_user_id = :bunk_id';
        $baseParams = $isAdmin ? [] : ['bunk_id' => $attendant->id];

        $latestRow = Database::queryOne(
            "SELECT sb.scanned_at FROM bunk_scanned_bills sb WHERE {$bunkFilter} ORDER BY sb.scanned_at DESC LIMIT 1",
            $baseParams
        );
        $anchorDate = DateUtils::parseDate($latestRow['scanned_at'] ?? null) ?? DateUtils::nowUtc();

        $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $monthAbbr = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $dayAbbr = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $fmtCalDate = static fn (DateTimeImmutable $dt): string =>
            sprintf('%02d %s %d', (int) $dt->format('j'), $monthAbbr[(int) $dt->format('n')], (int) $dt->format('Y'));

        $bucketStats = static function (DateTimeImmutable $bStart, DateTimeImmutable $bEnd) use ($bunkFilter, $baseParams): array {
            $p = array_merge($baseParams, ['s' => DateUtils::sqlUtc($bStart), 'e' => DateUtils::sqlUtc($bEnd)]);
            $row = Database::queryOne(
                "SELECT COUNT(*) as cnt, COALESCE(SUM(sb.fuel_quantity), 0) as qty, COALESCE(SUM(sb.fuel_amount), 0) as amt "
                . "FROM bunk_scanned_bills sb WHERE {$bunkFilter} AND sb.scanned_at >= :s AND sb.scanned_at <= :e",
                $p
            );
            return [
                'cnt' => (int) ($row['cnt'] ?? 0),
                'qty' => round((float) ($row['qty'] ?? 0.0), 2),
                'amt' => round((float) ($row['amt'] ?? 0.0), 2),
            ];
        };

        $timeSeries = [];
        if ($normalizedPeriod === 'weekly') {
            $daysShift = 7 * $offset;
            $target = $daysShift >= 0
                ? $anchorDate->add(new DateInterval("P{$daysShift}D"))
                : $anchorDate->sub(new DateInterval('P' . abs($daysShift) . 'D'));
            $weekday = (int) $target->format('N'); // 1=Mon..7=Sun
            $monday = $target->sub(new DateInterval('P' . ($weekday - 1) . 'D'));
            $startDt = $monday->setTime(0, 0, 0);
            $endDt = $startDt->add(new DateInterval('P6DT23H59M59S'));
            $rangeLabel = 'Week of ' . $fmtCalDate($startDt) . ' – ' . $fmtCalDate($endDt);
            $chartTitle = 'Day-wise Fuel Consumption & Amount';

            for ($d = 0; $d < 7; $d++) {
                $dStart = $startDt->add(new DateInterval("P{$d}D"));
                $dEnd = $dStart->setTime(23, 59, 59);
                $b = $bucketStats($dStart, $dEnd);
                $wd = (int) $dStart->format('N');
                $mo = (int) $dStart->format('n');
                $dy = (int) $dStart->format('j');
                $timeSeries[] = [
                    'label' => "{$dayAbbr[$wd]}, {$monthAbbr[$mo]} {$dy}",
                    'short_label' => "{$dayAbbr[$wd]} {$dy}",
                    'quantity' => $b['qty'],
                    'amount' => $b['amt'],
                    'tickets_count' => $b['cnt'],
                ];
            }
        } elseif ($normalizedPeriod === 'yearly') {
            $y = (int) $anchorDate->format('Y') + $offset;
            $startDt = new DateTimeImmutable("{$y}-01-01 00:00:00", DateUtils::utcTz());
            $endDt = new DateTimeImmutable("{$y}-12-31 23:59:59", DateUtils::utcTz());
            $rangeLabel = "Year {$y}";
            $chartTitle = 'Year-wise Fuel Consumption & Amount';

            for ($yr = $y - 4; $yr <= $y; $yr++) {
                $yStart = new DateTimeImmutable("{$yr}-01-01 00:00:00", DateUtils::utcTz());
                $yEnd = new DateTimeImmutable("{$yr}-12-31 23:59:59", DateUtils::utcTz());
                $b = $bucketStats($yStart, $yEnd);
                $timeSeries[] = [
                    'label' => "Year {$yr}",
                    'short_label' => (string) $yr,
                    'quantity' => $b['qty'],
                    'amount' => $b['amt'],
                    'tickets_count' => $b['cnt'],
                ];
            }
        } else {
            $y = (int) $anchorDate->format('Y');
            $m = (int) $anchorDate->format('n') + $offset;
            while ($m > 12) {
                $m -= 12;
                $y += 1;
            }
            while ($m < 1) {
                $m += 12;
                $y -= 1;
            }
            $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), DateUtils::utcTz()))->format('t');
            $startDt = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $m), DateUtils::utcTz());
            $endDt = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $m, $lastDay), DateUtils::utcTz());
            $rangeLabel = "{$monthNames[$m]} {$y}";
            $chartTitle = "Month-wise Fuel Consumption & Amount ({$y})";

            for ($mo = 1; $mo <= 12; $mo++) {
                $moLast = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mo), DateUtils::utcTz()))->format('t');
                $mStart = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $mo), DateUtils::utcTz());
                $mEnd = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $mo, $moLast), DateUtils::utcTz());
                $b = $bucketStats($mStart, $mEnd);
                $timeSeries[] = [
                    'label' => "{$monthNames[$mo]} {$y}",
                    'short_label' => $monthAbbr[$mo],
                    'quantity' => $b['qty'],
                    'amount' => $b['amt'],
                    'tickets_count' => $b['cnt'],
                ];
            }
        }

        $periodParams = array_merge($baseParams, ['s' => DateUtils::sqlUtc($startDt), 'e' => DateUtils::sqlUtc($endDt)]);
        $periodRows = Database::queryRows(
            self::SCANNED_BILLS_QUERY . " WHERE {$bunkFilter} AND sb.scanned_at >= :s AND sb.scanned_at <= :e ORDER BY sb.scanned_at DESC, sb.id DESC",
            $periodParams
        );

        $records = array_map([self::class, 'mapScannedBill'], $periodRows);
        $distinctDrivers = [];
        $distinctBuses = [];
        $totalQty = 0.0;
        $totalAmt = 0.0;
        $dispensedCount = 0;
        $scannedOnlyCount = 0;
        $ftMap = [];

        foreach ($records as $rec) {
            $distinctDrivers[(int) $rec['driver_id']] = true;
            $distinctBuses[(int) $rec['bus_id']] = true;
            $qty = (float) $rec['fuel_quantity'];
            $amt = (float) $rec['fuel_amount'];
            $st = strtoupper((string) ($rec['status'] ?? ''));
            $ft = strtoupper((string) ($rec['fuel_type'] ?? 'DIESEL'));

            $totalQty += $qty;
            $totalAmt += $amt;
            if ($st === 'DISPENSED') {
                $dispensedCount++;
            } else {
                $scannedOnlyCount++;
            }

            if (!isset($ftMap[$ft])) {
                $ftMap[$ft] = [
                    'fuel_type' => $ft,
                    'tickets_count' => 0,
                    'total_quantity' => 0.0,
                    'total_amount' => 0.0,
                ];
            }
            $ftMap[$ft]['tickets_count']++;
            $ftMap[$ft]['total_quantity'] += $qty;
            $ftMap[$ft]['total_amount'] += $amt;
        }

        $fuelTypeStats = [];
        foreach ($ftMap as $ft) {
            $q = (float) $ft['total_quantity'];
            $a = (float) $ft['total_amount'];
            $share = $totalQty > 0.0 ? ($q / $totalQty) * 100.0 : 0.0;
            $fuelTypeStats[] = [
                'fuel_type' => $ft['fuel_type'],
                'tickets_count' => $ft['tickets_count'],
                'total_quantity' => round($q, 2),
                'total_amount' => round($a, 2),
                'share_percent' => round($share, 1),
            ];
        }
        usort($fuelTypeStats, static fn (array $a, array $b): int => $b['total_quantity'] <=> $a['total_quantity']);

        $avgQty = $records !== [] ? ($totalQty / count($records)) : 0.0;
        $avgRate = $totalQty > 0.0 ? ($totalAmt / $totalQty) : 0.0;

        return [
            'period' => $normalizedPeriod,
            'offset' => $offset,
            'range_label' => $rangeLabel,
            'chart_title' => $chartTitle,
            'start_date' => $startDt->format('Y-m-d'),
            'end_date' => $endDt->format('Y-m-d'),
            'summary' => [
                'total_drivers_served' => count($distinctDrivers),
                'total_tickets_scanned' => count($records),
                'total_fuel_quantity' => round($totalQty, 2),
                'total_fuel_amount' => round($totalAmt, 2),
                'average_quantity' => round($avgQty, 2),
                'average_rate' => round($avgRate, 2),
                'buses_fueled' => count($distinctBuses),
                'dispensed_count' => $dispensedCount,
                'scanned_only_count' => $scannedOnlyCount,
            ],
            'fuel_type_stats' => $fuelTypeStats,
            'time_series' => $timeSeries,
            'records' => $records,
        ];
    }

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && preg_match('#^/verify-ticket/(.*)$#', $subPath, $m) === 1) {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $trimmedToken = trim(urldecode($m[1]));
            if ($trimmedToken === '') {
                ResponseUtils::error('QR token is required.', 400);
            }

            $row = Database::queryOne(self::BUNK_TICKET_QUERY . ' WHERE t.qr_token = :token', ['token' => $trimmedToken]);
            if ($row === null) {
                ResponseUtils::error('Invalid or unrecognized QR code.', 404);
            }

            $status = (string) ($row['status'] ?? '');
            $ticketNumber = (string) ($row['ticket_number'] ?? '');
            $ticketId = (int) $row['id'];

            if ($status === 'REJECTED') {
                $reason = isset($row['rejection_reason']) && $row['rejection_reason'] !== null
                    ? ' Reason: ' . $row['rejection_reason']
                    : '';
                ResponseUtils::error("This fuel ticket has been rejected by Fleet Administration.{$reason}", 403);
            }
            if ($status === 'PENDING') {
                ResponseUtils::error('This fuel ticket is currently pending Administrator approval.', 400);
            }
            if ($status !== 'APPROVED' && $status !== 'BILL_SUBMITTED') {
                ResponseUtils::error("Ticket status is {$status}; not eligible for fuel dispensing.", 400);
            }

            $rawExpiry = $row['qr_expires_at'] ?? null;
            if ($rawExpiry === null) {
                ResponseUtils::error('This fuel ticket does not have a valid QR expiration date. Verification rejected.', 410);
            }
            $expiresAt = DateUtils::parseDate($rawExpiry);
            if ($expiresAt === null || !(DateUtils::nowUtc() < $expiresAt)) {
                $formattedExp = $expiresAt !== null
                    ? DateUtils::formatIstDateTime($expiresAt) . ' IST'
                    : 'the specified deadline';
                ResponseUtils::error("This fuel ticket QR expired on {$formattedExp}. Please ask the driver to request a new ticket.", 410);
            }

            $dispenseStatus = (string) ($row['dispense_status'] ?? 'NOT_DISPENSED');
            if ($dispenseStatus === 'DISPENSED') {
                $dispTime = DateUtils::formatIstDateTime($row['dispensed_at'] ?? null);
                $bunkStation = (string) ($row['bunk_name'] ?? 'Authorized Station');
                ResponseUtils::error("This QR code was already fulfilled on {$dispTime} by {$bunkStation}. Duplicate use is prohibited.", 409);
            }

            $requestedLitres = isset($row['requested_litres']) ? (float) $row['requested_litres'] : 0.0;
            $fuelType = strtoupper((string) ($row['fuel_type'] ?? 'DIESEL'));
            $rate = self::latestFuelRateForType($fuelType);
            $estimatedAmount = round($requestedLitres * $rate, 2);
            $busNumber = (string) ($row['bus_number'] ?? '');
            $busReg = (string) ($row['registration_number'] ?? '');
            $driverName = (string) ($row['driver_name'] ?? 'Driver');
            $driverId = (int) $row['driver_id'];
            $busId = (int) $row['bus_id'];
            $stationName = $attendant->fullName !== '' ? $attendant->fullName : $attendant->username;
            $billNumber = 'SB-' . str_replace('TK-', '', $ticketNumber);
            $odo = isset($row['odometer_reading']) ? (float) $row['odometer_reading'] : 0.0;

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            $scanDetails = sprintf(
                'QR scanned for %s • Vehicle %s (%s) • Authorized %.2f L %s @ Rs. %.2f/L • Odometer %.0f km',
                $ticketNumber,
                $busNumber,
                $busReg,
                $requestedLitres,
                $fuelType,
                $rate,
                $odo
            );

            $insertStmt = Database::execute(
                "INSERT IGNORE INTO bunk_scanned_bills
                    (bill_number, ticket_id, ticket_number, driver_id, driver_name, bus_id, bus_number, bunk_user_id, fuel_station_name, fuel_type, fuel_quantity, rate_per_litre, fuel_amount, bill_details, status, scanned_at)
                 VALUES
                    (:bn, :tid, :tn, :did, :dname, :bid, :bnum, :bkid, :stname, :ft, :qty, :rate, :amt, :det, 'SCANNED', :sa)",
                [
                    'bn' => $billNumber,
                    'tid' => $ticketId,
                    'tn' => $ticketNumber,
                    'did' => $driverId,
                    'dname' => $driverName,
                    'bid' => $busId,
                    'bnum' => $busNumber,
                    'bkid' => $attendant->id,
                    'stname' => $stationName,
                    'ft' => $fuelType,
                    'qty' => $requestedLitres,
                    'rate' => $rate,
                    'amt' => $estimatedAmount,
                    'det' => $scanDetails,
                    'sa' => $nowStr,
                ]
            );
            $affected = $insertStmt->rowCount();

            Database::execute(
                'UPDATE fuel_tickets SET is_scanned = 1, scanned_at = COALESCE(scanned_at, :sa) WHERE id = :tid',
                ['sa' => $nowStr, 'tid' => $ticketId]
            );

            if ($affected === 1) {
                AuthHelpers::logAuditAction(
                    userId: $attendant->id,
                    action: 'BUNK_QR_SCANNED',
                    entityType: 'FUEL_TICKET',
                    entityId: $ticketId,
                    userRole: $attendant->role,
                    moduleName: 'Fuel Tickets',
                    details: "Station '{$stationName}' scanned QR for Ticket {$ticketNumber} (Driver #{$driverId} {$driverName}, Bus #{$busNumber}).",
                    previousState: ['scan_status' => 'Not Scanned'],
                    newState: ['scan_status' => 'Scanned', 'station' => $stationName]
                );
            }

            $billRow = Database::queryOne(self::SCANNED_BILLS_QUERY . ' WHERE sb.ticket_id = :tid', ['tid' => $ticketId]);

            ResponseUtils::json([
                'valid' => true,
                'already_scanned' => $affected === 0,
                'scanned_bill' => $billRow !== null ? self::mapScannedBill($billRow) : null,
                'ticket' => [
                    'id' => $ticketId,
                    'ticket_number' => $ticketNumber,
                    'driver_id' => $driverId,
                    'bus_id' => $busId,
                    'bus_number' => $busNumber,
                    'bus_registration' => $busReg,
                    'fuel_type' => $fuelType,
                    'driver_name' => $driverName,
                    'driver_phone' => (string) ($row['driver_phone'] ?? ''),
                    'requested_litres' => $requestedLitres,
                    'approved_litres' => $requestedLitres,
                    'rate_per_litre' => $rate,
                    'estimated_amount' => $estimatedAmount,
                    'fuel_station_name' => $stationName,
                    'odometer_reading' => $odo,
                    'dispense_status' => $dispenseStatus,
                    'qr_expires_at' => DateUtils::formatIsoUtc($rawExpiry),
                    'qr_expires_at_ist' => DateUtils::formatIstDateTime($rawExpiry),
                ],
            ]);
        }

        if ($method === 'POST' && $subPath === '/confirm-dispense') {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $data = ResponseUtils::readJsonBody(true);

            $token = trim((string) ($data['qr_token'] ?? ''));
            if ($token === '') {
                ResponseUtils::error('qr_token is required.', 400);
            }

            $rawLitres = $data['dispensed_litres'] ?? null;
            if ($rawLitres !== null && (float) $rawLitres <= 0.0) {
                ResponseUtils::error('Dispensed fuel quantity must be greater than 0 litres.', 400);
            }

            $row = Database::queryOne(self::BUNK_TICKET_QUERY . ' WHERE t.qr_token = :token', ['token' => $token]);
            if ($row === null) {
                ResponseUtils::error('Invalid or unrecognized QR token.', 404);
            }

            $ticketId = (int) $row['id'];
            $status = (string) ($row['status'] ?? '');
            $ticketNumber = (string) ($row['ticket_number'] ?? '');
            $requestedLitres = isset($row['requested_litres']) ? (float) $row['requested_litres'] : 0.0;
            $dispensedLitres = $rawLitres !== null ? (float) $rawLitres : $requestedLitres;
            $busNumber = (string) ($row['bus_number'] ?? '');
            $busReg = (string) ($row['registration_number'] ?? '');
            $driverId = (int) $row['driver_id'];
            $driverName = (string) ($row['driver_name'] ?? 'Driver');
            $busId = (int) $row['bus_id'];
            $fuelType = strtoupper((string) ($row['fuel_type'] ?? 'DIESEL'));

            if ($status !== 'APPROVED') {
                ResponseUtils::error("Ticket status is {$status}; cannot confirm fuel dispensing.", 400);
            }

            $rawExpiry = $row['qr_expires_at'] ?? null;
            if ($rawExpiry === null) {
                ResponseUtils::error('Cannot dispense: This fuel ticket does not have a valid QR expiration date.', 410);
            }
            $expiresAt = DateUtils::parseDate($rawExpiry);
            if ($expiresAt === null || !(DateUtils::nowUtc() < $expiresAt)) {
                $formattedExp = $expiresAt !== null
                    ? DateUtils::formatIstDateTime($expiresAt) . ' IST'
                    : 'the specified deadline';
                ResponseUtils::error("Cannot dispense: This fuel ticket QR code expired on {$formattedExp}.", 410);
            }

            $dispenseStatus = (string) ($row['dispense_status'] ?? 'NOT_DISPENSED');
            if ($dispenseStatus === 'DISPENSED') {
                $dispTime = DateUtils::formatIstDateTime($row['dispensed_at'] ?? null);
                $bunkStation = (string) ($row['bunk_name'] ?? 'Authorized Station');
                ResponseUtils::error("This QR code was already fulfilled on {$dispTime} by {$bunkStation}. Duplicate confirmation is rejected.", 409);
            }

            if ($dispensedLitres > $requestedLitres) {
                ResponseUtils::error(
                    "Dispensed quantity ({$dispensedLitres} L) exceeds maximum approved limit ({$requestedLitres} L).",
                    400
                );
            }

            $suppliedRate = isset($data['rate_per_litre']) ? (float) $data['rate_per_litre'] : 0.0;
            $rate = $suppliedRate > 0.0 ? $suppliedRate : self::latestFuelRateForType($fuelType);
            $suppliedAmount = isset($data['fuel_amount']) ? (float) $data['fuel_amount'] : 0.0;
            $finalAmount = $suppliedAmount > 0.0 ? round($suppliedAmount, 2) : round($dispensedLitres * $rate, 2);

            $now = DateUtils::nowUtc();
            $nowStr = DateUtils::sqlUtc($now);

            $stmt = Database::execute(
                'UPDATE fuel_tickets '
                . 'SET dispense_status = "DISPENSED", '
                . '    is_scanned = 1, '
                . '    scanned_at = COALESCE(scanned_at, :now1), '
                . '    dispensed_litres = :litres, '
                . '    bunk_user_id = :bunk_uid, '
                . '    dispensed_at = :now2, '
                . '    updated_at = :now3 '
                . 'WHERE qr_token = :token '
                . '  AND status = "APPROVED" '
                . '  AND dispense_status = "NOT_DISPENSED" '
                . '  AND qr_expires_at IS NOT NULL '
                . '  AND qr_expires_at > :now4',
                [
                    'litres' => $dispensedLitres,
                    'bunk_uid' => $attendant->id,
                    'now1' => $nowStr,
                    'now2' => $nowStr,
                    'now3' => $nowStr,
                    'now4' => $nowStr,
                    'token' => $token,
                ]
            );

            if ($stmt->rowCount() !== 1) {
                ResponseUtils::error('Dispense confirmation failed: The ticket was already fulfilled, expired, or modified concurrently.', 409);
            }

            $stationName = $attendant->fullName !== '' ? $attendant->fullName : $attendant->username;
            $billNumber = 'SB-' . str_replace('TK-', '', $ticketNumber);
            $suppliedOdo = isset($data['odometer_reading']) ? (float) $data['odometer_reading'] : 0.0;
            $ticketOdo = isset($row['odometer_reading']) ? (float) $row['odometer_reading'] : 0.0;
            $odo = $suppliedOdo > 0.0 ? $suppliedOdo : $ticketOdo;

            $finalDetails = sprintf(
                'Dispensed %.2f L %s @ Rs. %.2f/L (Total Rs. %.2f) for Ticket %s • Vehicle %s (%s) • Odometer %.0f km',
                $dispensedLitres,
                $fuelType,
                $rate,
                $finalAmount,
                $ticketNumber,
                $busNumber,
                $busReg,
                $odo
            );

            if ($odo > 0.0) {
                Database::execute(
                    'UPDATE buses SET current_odometer = :odo, updated_at = :now WHERE id = :bid',
                    ['odo' => $odo, 'now' => $nowStr, 'bid' => $busId]
                );
            }

            Database::execute(
                "INSERT INTO bunk_scanned_bills
                    (bill_number, ticket_id, ticket_number, driver_id, driver_name, bus_id, bus_number, bunk_user_id, fuel_station_name, fuel_type, fuel_quantity, rate_per_litre, fuel_amount, bill_details, status, scanned_at)
                 VALUES
                    (:bn, :tid, :tn, :did, :dname, :bid, :bnum, :bkid, :stname, :ft, :qty, :rate, :amt, :det, 'DISPENSED', :sa)
                 ON DUPLICATE KEY UPDATE
                    fuel_quantity = VALUES(fuel_quantity),
                    rate_per_litre = VALUES(rate_per_litre),
                    fuel_amount = VALUES(fuel_amount),
                    bill_details = VALUES(bill_details),
                    fuel_station_name = VALUES(fuel_station_name),
                    bunk_user_id = VALUES(bunk_user_id),
                    status = 'DISPENSED'",
                [
                    'bn' => $billNumber,
                    'tid' => $ticketId,
                    'tn' => $ticketNumber,
                    'did' => $driverId,
                    'dname' => $driverName,
                    'bid' => $busId,
                    'bnum' => $busNumber,
                    'bkid' => $attendant->id,
                    'stname' => $stationName,
                    'ft' => $fuelType,
                    'qty' => $dispensedLitres,
                    'rate' => $rate,
                    'amt' => $finalAmount,
                    'det' => $finalDetails,
                    'sa' => $nowStr,
                ]
            );

            AuthHelpers::logAuditAction(
                userId: $attendant->id,
                action: 'BUNK_FUEL_DISPENSED',
                entityType: 'FUEL_TICKET',
                entityId: $ticketId,
                userRole: $attendant->role,
                details: "Station '{$stationName}' (User #{$attendant->id}) confirmed dispensing {$dispensedLitres}L of {$fuelType} (Rs. {$finalAmount}) for Ticket {$ticketNumber} (Bus #{$busNumber})."
            );

            ResponseUtils::json([
                'message' => "{$fuelType} dispensing successfully recorded.",
                'bill_number' => $billNumber,
                'ticket_number' => $ticketNumber,
                'driver_id' => $driverId,
                'driver_name' => $driverName,
                'bus_number' => $busNumber,
                'fuel_type' => $fuelType,
                'dispensed_litres' => $dispensedLitres,
                'odometer_reading' => $odo,
                'rate_per_litre' => $rate,
                'fuel_amount' => $finalAmount,
                'dispensed_at' => $nowStr,
                'dispensed_at_ist' => DateUtils::formatIstDateTime($now),
                'station_name' => $stationName,
            ]);
        }

        if ($method === 'GET' && $subPath === '/scanned-bills') {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $isAdmin = $attendant->role === 'ADMIN';
            $whereClause = $isAdmin ? '1=1' : 'sb.bunk_user_id = :bunk_id';
            $params = $isAdmin ? [] : ['bunk_id' => $attendant->id];

            $rows = Database::queryRows(
                self::SCANNED_BILLS_QUERY . " WHERE {$whereClause} ORDER BY sb.scanned_at DESC, sb.id DESC",
                $params
            );
            $bills = array_map([self::class, 'mapScannedBill'], $rows);
            ResponseUtils::json(['scanned_bills' => $bills, 'count' => count($bills)]);
        }

        if ($method === 'GET' && $subPath === '/analytics') {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $period = strtolower((string) ($_GET['period'] ?? 'monthly'));
            $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

            $payload = self::computeBunkAnalytics($attendant, $period, $offset);
            ResponseUtils::json($payload);
        }

        if ($method === 'GET' && $subPath === '/reports/pdf') {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $period = strtolower((string) ($_GET['period'] ?? 'monthly'));
            $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

            $payload = self::computeBunkAnalytics($attendant, $period, $offset);
            $normalizedPeriod = (string) $payload['period'];
            $capPeriod = ucfirst($normalizedPeriod);
            $rangeLabel = (string) $payload['range_label'];
            $periodLabel = "{$capPeriod} Report • {$rangeLabel}";
            $stationName = $attendant->fullName !== '' ? $attendant->fullName : $attendant->username;

            $pdfBytes = PdfReportService::generateBunkReportPdf(
                periodLabel: $periodLabel,
                chartTitle: (string) $payload['chart_title'],
                stationName: $stationName,
                generatedBy: "{$stationName} ({$attendant->role})",
                summary: $payload['summary'],
                timeSeries: $payload['time_series'],
                fuelTypeStats: $payload['fuel_type_stats'],
                records: $payload['records']
            );

            $filePeriod = "{$capPeriod}_{$payload['start_date']}";
            http_response_code(200);
            header('Content-Type: application/pdf');
            header("Content-Disposition: attachment; filename=\"GMU_Fuel_Station_{$filePeriod}.pdf\"");
            header('Content-Length: ' . strlen($pdfBytes));
            echo $pdfBytes;
            exit;
        }

        if ($method === 'GET' && $subPath === '/history') {
            $attendant = AuthMiddleware::requireRole(['PETROL_BUNK', 'ADMIN']);
            $rows = Database::queryRows(
                self::BUNK_TICKET_QUERY . ' WHERE t.bunk_user_id = :bunk_id AND t.dispense_status = "DISPENSED" ORDER BY t.dispensed_at DESC LIMIT 50',
                ['bunk_id' => $attendant->id]
            );

            $list = array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'ticket_number' => isset($r['ticket_number']) ? (string) $r['ticket_number'] : null,
                'bus_number' => (string) ($r['bus_number'] ?? ''),
                'driver_name' => (string) ($r['driver_name'] ?? ''),
                'fuel_type' => (string) ($r['fuel_type'] ?? 'DIESEL'),
                'dispensed_litres' => isset($r['dispensed_litres']) ? (float) $r['dispensed_litres'] : 0.0,
                'dispensed_at' => DateUtils::formatIsoUtc($r['dispensed_at'] ?? null),
                'dispensed_at_ist' => DateUtils::formatIstDateTime($r['dispensed_at'] ?? null),
            ], $rows);

            ResponseUtils::json(['history' => $list, 'count' => count($list)]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
