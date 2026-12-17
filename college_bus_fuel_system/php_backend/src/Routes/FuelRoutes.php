<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\FuelRecordModel;
use App\Services\MileageService;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;
use App\Utils\UploadUtils;

final class FuelRoutes
{
    private const FUEL_BASE_QUERY = '
        SELECT r.*,
               u.full_name as driver_name,
               b.bus_number, b.registration_number, b.fuel_type as bus_fuel_type,
               t.ticket_number, t.requested_litres as ticket_requested_litres,
               t.dispensed_litres as bunk_dispensed_litres, t.dispensed_at as bunk_dispensed_at,
               bunk.full_name as bunk_station_name,
               rev.full_name as reviewer_name
        FROM fuel_records r
        LEFT JOIN users u ON r.driver_id = u.id
        LEFT JOIN buses b ON r.bus_id = b.id
        LEFT JOIN fuel_tickets t ON r.ticket_id = t.id
        LEFT JOIN users bunk ON t.bunk_user_id = bunk.id
        LEFT JOIN users rev ON r.reviewed_by = rev.id
    ';

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'POST' && $subPath === '/scan-receipt') {
            AuthMiddleware::requireRole(['DRIVER', 'ADMIN']);

            $filename = UploadUtils::saveUploadedReceipt('bill_image');
            if ($filename === null) {
                ResponseUtils::error('No bill_image file uploaded.', 400);
            }

            ResponseUtils::json([
                'message' => 'Receipt uploaded successfully.',
                'bill_image_filename' => $filename,
            ]);
        }

        if ($method === 'POST' && $subPath === '/submit') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $data = ResponseUtils::readJsonBody(false);

            $rawTicketId = $data['ticket_id'] ?? null;
            if ($rawTicketId === null) {
                ResponseUtils::error(
                    'An approved fuel ticket is required. You must raise a fuel ticket and get Administrator approval before submitting a fuel bill.',
                    400
                );
            }
            if (!is_numeric($rawTicketId)) {
                ResponseUtils::error('Invalid ticket_id format.', 400);
            }
            $ticketId = (int) $rawTicketId;

            $ticket = Database::queryOne('SELECT * FROM fuel_tickets WHERE id = :id', ['id' => $ticketId]);
            if ($ticket === null || (int) $ticket['driver_id'] !== $driver->id) {
                ResponseUtils::error('Invalid fuel ticket. The specified ticket does not belong to your account.', 404);
            }

            $ticketStatus = (string) ($ticket['status'] ?? '');
            $ticketNum = (string) ($ticket['ticket_number'] ?? '');

            if ($ticketStatus === 'PENDING') {
                ResponseUtils::error('Your fuel ticket is waiting for Administrator approval.', 400);
            }
            if ($ticketStatus === 'REJECTED') {
                $reasonMsg = isset($ticket['rejection_reason']) && $ticket['rejection_reason'] !== null
                    ? ' Reason: ' . $ticket['rejection_reason']
                    : '';
                ResponseUtils::error("This fuel ticket was rejected by the Administrator.{$reasonMsg} Please raise a new ticket.", 400);
            }
            if ($ticketStatus === 'BILL_SUBMITTED') {
                ResponseUtils::error("Fuel ticket {$ticketNum} has already been used for another fuel bill. Each ticket can only be used once.", 400);
            }
            if ($ticketStatus !== 'APPROVED') {
                ResponseUtils::error("Fuel ticket is in {$ticketStatus} status and cannot be used for bill submission.", 400);
            }

            $dispenseStatus = (string) ($ticket['dispense_status'] ?? 'NOT_DISPENSED');
            $dispensedLitres = isset($ticket['dispensed_litres']) ? (float) $ticket['dispensed_litres'] : 0.0;
            $hasQr = isset($ticket['qr_token']) && trim((string) $ticket['qr_token']) !== '';

            if ($hasQr && $dispenseStatus !== 'DISPENSED') {
                ResponseUtils::error('Fuel has not yet been confirmed by the petrol bunk. Please have the petrol bunk scan your QR code before submitting the bill.', 400);
            }

            if ($dispenseStatus === 'DISPENSED' && $dispensedLitres > 0.0) {
                $submittedLitres = isset($data['fuel_litres']) ? (float) $data['fuel_litres'] : 0.0;
                if ($submittedLitres > $dispensedLitres) {
                    ResponseUtils::error("Billed quantity ({$submittedLitres} L) exceeds the quantity confirmed by the petrol bunk ({$dispensedLitres} L). Please enter the correct quantity from your fuel receipt.", 400);
                }
            }

            $existingBill = Database::queryOne('SELECT reference_code FROM fuel_records WHERE ticket_id = :tid', ['tid' => $ticketId]);
            if ($existingBill !== null) {
                ResponseUtils::error("Fuel ticket {$ticketNum} has already been used for bill {$existingBill['reference_code']}.", 400);
            }

            $busId = isset($data['bus_id']) && is_numeric($data['bus_id']) ? (int) $data['bus_id'] : (int) $ticket['bus_id'];
            $bus = Database::queryOne('SELECT * FROM buses WHERE id = :id', ['id' => $busId]);
            if ($bus === null) {
                ResponseUtils::error("Bus with ID {$busId} not found.", 404);
            }

            $busNum = (string) ($bus['bus_number'] ?? '');
            if ($busId !== (int) $ticket['bus_id']) {
                ResponseUtils::error("Bus mismatch: Ticket {$ticketNum} was approved for a different bus.", 400);
            }

            $billImageFilename = trim((string) ($data['bill_image_filename'] ?? ''));
            if ($billImageFilename === '') {
                ResponseUtils::error('bill_image_filename is required. Please upload bill receipt first.', 400);
            }

            $fuelLitres = isset($data['fuel_litres']) ? (float) $data['fuel_litres'] : 0.0;
            $ratePerLitre = isset($data['rate_per_litre']) ? (float) $data['rate_per_litre'] : 0.0;
            $totalCost = isset($data['total_cost']) && is_numeric($data['total_cost'])
                ? (float) $data['total_cost']
                : ($fuelLitres * $ratePerLitre);
            $odometerReading = isset($data['odometer_reading']) ? (float) $data['odometer_reading'] : 0.0;
            $fuelStationName = trim((string) ($data['fuel_station_name'] ?? 'IOC DEALERS, DSS FUEL SOUK'));
            $fuelType = strtoupper(trim((string) ($data['fuel_type'] ?? ($bus['fuel_type'] ?? 'DIESEL'))));

            $now = DateUtils::nowUtc();
            $nowStr = DateUtils::sqlUtc($now);

            $billDate = null;
            if (!empty($data['bill_date'])) {
                $billDate = DateUtils::parseDate($data['bill_date']);
            }
            $billDate ??= $now;
            $billDateStr = DateUtils::sqlUtc($billDate);

            $hexCode = strtoupper(bin2hex(random_bytes(3)));
            $refCode = 'FL-' . DateUtils::nowIst()->format('Y') . '-' . $hexCode;

            Database::execute(
                'INSERT INTO fuel_records ('
                . 'reference_code, ticket_id, bus_id, driver_id, fuel_litres, rate_per_litre, total_cost, '
                . 'odometer_reading, fuel_station_name, fuel_type, bill_date, bill_image_filename, status, '
                . 'created_at, updated_at'
                . ') VALUES ('
                . ':rc, :tid, :bid, :did, :fl, :rpl, :tc, :odo, :fsn, :ft, :bd, :bif, :st, :ca, :ua'
                . ')',
                [
                    'rc' => $refCode,
                    'tid' => $ticketId,
                    'bid' => $busId,
                    'did' => $driver->id,
                    'fl' => $fuelLitres,
                    'rpl' => $ratePerLitre,
                    'tc' => $totalCost,
                    'odo' => $odometerReading,
                    'fsn' => $fuelStationName,
                    'ft' => $fuelType,
                    'bd' => $billDateStr,
                    'bif' => $billImageFilename,
                    'st' => 'PENDING',
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );

            Database::execute(
                "UPDATE fuel_tickets SET status = 'BILL_SUBMITTED', updated_at = :ua WHERE id = :id",
                ['ua' => $nowStr, 'id' => $ticketId]
            );

            $insertedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.reference_code = :rc', ['rc' => $refCode]);
            $recordId = (int) $insertedRow['id'];

            MileageService::calculateRecordMileage($recordId);

            $updatedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            $recordModel = FuelRecordModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $driver->id,
                action: 'FUEL_ENTRY_SUBMITTED',
                entityType: 'FUEL_RECORD',
                entityId: $recordId,
                details: "Driver {$driver->fullName} submitted fuel record {$refCode} against approved Ticket {$ticketNum} for Bus #{$busNum} ({$fuelLitres}L, Rs. {$totalCost})."
            );

            ResponseUtils::json([
                'message' => "Fuel entry submitted successfully under Ticket {$ticketNum} and queued for approval.",
                'fuel_record' => $recordModel->toDict(),
            ], 201);
        }

        if ($method === 'GET' && $subPath === '/records') {
            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);

            $whereClause = '1=1';
            $params = [];

            if ($user->role === 'DRIVER') {
                $whereClause .= ' AND r.driver_id = :did';
                $params['did'] = $user->id;
            } else {
                $driverId = $_GET['driver_id'] ?? null;
                if (is_string($driverId) && $driverId !== '') {
                    $whereClause .= ' AND r.driver_id = :did';
                    $params['did'] = (int) $driverId;
                }
            }

            $busId = $_GET['bus_id'] ?? null;
            if (is_string($busId) && $busId !== '') {
                $whereClause .= ' AND r.bus_id = :bid';
                $params['bid'] = (int) $busId;
            }

            $statusParam = $_GET['status'] ?? null;
            if (is_string($statusParam) && trim($statusParam) !== '') {
                $statuses = array_values(array_filter(
                    array_map(static fn (string $s): string => strtoupper(trim($s)), explode(',', $statusParam)),
                    static fn (string $s): bool => preg_match('/^[A-Z0-9_]+$/', $s) === 1
                ));
                if (count($statuses) === 1) {
                    $whereClause .= ' AND r.status = :st';
                    $params['st'] = $statuses[0];
                } elseif (count($statuses) > 1) {
                    $stList = implode(',', array_map(static fn (string $s): string => "'{$s}'", $statuses));
                    $whereClause .= " AND r.status IN ({$stList})";
                }
            }

            $fuelTypeParam = $_GET['fuel_type'] ?? null;
            if (is_string($fuelTypeParam) && trim($fuelTypeParam) !== '') {
                $whereClause .= ' AND r.fuel_type = :ft';
                $params['ft'] = strtoupper(trim($fuelTypeParam));
            }

            $rows = Database::queryRows(self::FUEL_BASE_QUERY . " WHERE {$whereClause} ORDER BY r.created_at DESC", $params);
            $records = array_map(static fn (array $r): array => FuelRecordModel::fromMap($r)->toDict(), $rows);
            ResponseUtils::json(['records' => $records]);
        }

        if ($method === 'GET' && preg_match('#^/records/(\d+)$#', $subPath, $m) === 1) {
            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);
            $recordId = (int) $m[1];

            $row = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            if ($row === null) {
                ResponseUtils::error('Fuel record not found', 404);
            }

            $record = FuelRecordModel::fromMap($row);
            if ($user->role === 'DRIVER' && $record->driverId !== $user->id) {
                ResponseUtils::error('Forbidden: You cannot view fuel records submitted by other drivers.', 403);
            }

            ResponseUtils::json(['fuel_record' => $record->toDict()]);
        }

        if ($method === 'PUT' && preg_match('#^/records/(\d+)/correct$#', $subPath, $m) === 1) {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $recordId = (int) $m[1];

            $row = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            if ($row === null) {
                ResponseUtils::error('Fuel record not found', 404);
            }

            $record = FuelRecordModel::fromMap($row);
            if ($record->driverId !== $driver->id) {
                ResponseUtils::error('Forbidden: You can only edit your own submissions.', 403);
            }
            if ($record->status !== 'CORRECTION_REQUIRED') {
                ResponseUtils::error("Record is in {$record->status} state. Corrections can only be made when CORRECTION_REQUIRED.", 400);
            }

            $data = ResponseUtils::readJsonBody(true);
            $updates = [];

            if (array_key_exists('fuel_litres', $data)) {
                $newLitres = (float) $data['fuel_litres'];
                if ($record->ticketId !== null) {
                    $ticketRow = Database::queryOne(
                        'SELECT dispensed_litres, dispense_status FROM fuel_tickets WHERE id = :tid',
                        ['tid' => $record->ticketId]
                    );
                    $dispensedLitres = isset($ticketRow['dispensed_litres']) ? (float) $ticketRow['dispensed_litres'] : 0.0;
                    if ($dispensedLitres > 0.0 && $newLitres > $dispensedLitres) {
                        ResponseUtils::error(
                            "Corrected fuel quantity ({$newLitres} L) cannot exceed the bunk-confirmed dispensed quantity ({$dispensedLitres} L).",
                            400
                        );
                    }
                }
                $updates['fuel_litres'] = $newLitres;
            }
            if (array_key_exists('rate_per_litre', $data)) {
                $updates['rate_per_litre'] = (float) $data['rate_per_litre'];
            }
            if (array_key_exists('total_cost', $data)) {
                $updates['total_cost'] = (float) $data['total_cost'];
            }
            if (array_key_exists('odometer_reading', $data)) {
                $updates['odometer_reading'] = (float) $data['odometer_reading'];
            }
            if (array_key_exists('fuel_station_name', $data)) {
                $updates['fuel_station_name'] = trim((string) $data['fuel_station_name']);
            }
            if (array_key_exists('fuel_type', $data)) {
                $updates['fuel_type'] = strtoupper(trim((string) $data['fuel_type']));
            }
            if (array_key_exists('bill_image_filename', $data)) {
                $updates['bill_image_filename'] = trim((string) $data['bill_image_filename']);
            }

            $now = DateUtils::nowUtc();
            $nowStr = DateUtils::sqlUtc($now);
            $notes = 'Resubmitted by driver on ' . DateUtils::formatIstDateTime($now);

            $setSql = '';
            $params = ['id' => $recordId, 'ua' => $nowStr, 'cn' => $notes];
            foreach ($updates as $k => $v) {
                $setSql .= "{$k} = :{$k}, ";
                $params[$k] = $v;
            }
            $setSql .= "status = 'PENDING', updated_at = :ua, correction_notes = :cn";

            Database::execute("UPDATE fuel_records SET {$setSql} WHERE id = :id", $params);
            MileageService::calculateRecordMileage($recordId);

            $updatedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            $updatedModel = FuelRecordModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $driver->id,
                action: 'RECORD_RESUBMITTED_AFTER_CORRECTION',
                entityType: 'FUEL_RECORD',
                entityId: $recordId,
                details: "Driver {$driver->fullName} resubmitted corrected record #{$record->referenceCode}"
            );

            ResponseUtils::json([
                'message' => 'Corrected fuel record successfully resubmitted for approval.',
                'fuel_record' => $updatedModel->toDict(),
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
