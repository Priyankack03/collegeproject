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

final class ApprovalRoutes
{
    private const FUEL_BASE_QUERY = '
        SELECT r.*,
               u.full_name as driver_name,
               b.bus_number, b.registration_number, b.fuel_type as bus_fuel_type,
               t.ticket_number,
               rev.full_name as reviewer_name
        FROM fuel_records r
        LEFT JOIN users u ON r.driver_id = u.id
        LEFT JOIN buses b ON r.bus_id = b.id
        LEFT JOIN fuel_tickets t ON r.ticket_id = t.id
        LEFT JOIN users rev ON r.reviewed_by = rev.id
    ';

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'POST' && preg_match('#^/(\d+)/approve$#', $subPath, $m) === 1) {
            $actor = AuthMiddleware::requireRole(['ADMIN']);
            $recordId = (int) $m[1];

            $row = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            if ($row === null) {
                ResponseUtils::error('Fuel record not found.', 404);
            }

            $record = FuelRecordModel::fromMap($row);
            if ($record->status === 'APPROVED') {
                ResponseUtils::error('Record has already been approved.', 400);
            }

            $data = ResponseUtils::readJsonBody(false);
            $remarks = trim((string) ($data['remarks'] ?? ''));
            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());

            Database::execute(
                "UPDATE fuel_records SET "
                . "status = 'APPROVED', reviewed_by = :uid, reviewed_at = :ra, updated_at = :ua, "
                . "admin_remarks = :rem "
                . "WHERE id = :id",
                [
                    'uid' => $actor->id,
                    'ra' => $nowStr,
                    'ua' => $nowStr,
                    'rem' => $remarks,
                    'id' => $recordId,
                ]
            );

            $busRow = Database::queryOne('SELECT current_odometer FROM buses WHERE id = :bid', ['bid' => $record->busId]);
            if ($busRow !== null) {
                $busOdo = isset($busRow['current_odometer']) ? (float) $busRow['current_odometer'] : 0.0;
                if ($record->odometerReading > $busOdo) {
                    Database::execute(
                        'UPDATE buses SET current_odometer = :odo, updated_at = :ua WHERE id = :bid',
                        ['odo' => $record->odometerReading, 'ua' => $nowStr, 'bid' => $record->busId]
                    );
                }
            }

            MileageService::calculateRecordMileage($recordId);

            $updatedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            $updatedModel = FuelRecordModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $actor->id,
                action: 'RECORD_APPROVED',
                entityType: 'FUEL_RECORD',
                entityId: $recordId,
                details: "Fuel record {$record->referenceCode} approved by {$actor->role} {$actor->fullName}. Remarks: {$remarks}"
            );

            ResponseUtils::json([
                'message' => "Fuel record {$record->referenceCode} approved successfully.",
                'fuel_record' => $updatedModel->toDict(),
            ]);
        }

        if ($method === 'POST' && preg_match('#^/(\d+)/reject$#', $subPath, $m) === 1) {
            $actor = AuthMiddleware::requireRole(['ADMIN']);
            $recordId = (int) $m[1];

            $row = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            if ($row === null) {
                ResponseUtils::error('Fuel record not found.', 404);
            }

            $record = FuelRecordModel::fromMap($row);
            $data = ResponseUtils::readJsonBody(false);
            $rejectionReason = trim((string) ($data['rejection_reason'] ?? ''));
            if ($rejectionReason === '') {
                ResponseUtils::error('A rejection reason is required.', 400);
            }

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            Database::execute(
                "UPDATE fuel_records SET "
                . "status = 'REJECTED', reviewed_by = :uid, reviewed_at = :ra, updated_at = :ua, "
                . "admin_remarks = :rem "
                . "WHERE id = :id",
                [
                    'uid' => $actor->id,
                    'ra' => $nowStr,
                    'ua' => $nowStr,
                    'rem' => $rejectionReason,
                    'id' => $recordId,
                ]
            );

            $updatedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            $updatedModel = FuelRecordModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $actor->id,
                action: 'RECORD_REJECTED',
                entityType: 'FUEL_RECORD',
                entityId: $recordId,
                details: "Fuel record {$record->referenceCode} rejected by Administrator {$actor->fullName}. Reason: {$rejectionReason}"
            );

            ResponseUtils::json([
                'message' => "Fuel record {$record->referenceCode} rejected.",
                'fuel_record' => $updatedModel->toDict(),
            ]);
        }

        if ($method === 'POST' && preg_match('#^/(\d+)/request-correction$#', $subPath, $m) === 1) {
            $actor = AuthMiddleware::requireRole(['ADMIN']);
            $recordId = (int) $m[1];

            $row = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            if ($row === null) {
                ResponseUtils::error('Fuel record not found.', 404);
            }

            $record = FuelRecordModel::fromMap($row);
            $data = ResponseUtils::readJsonBody(false);
            $correctionNotes = trim((string) ($data['correction_notes'] ?? ''));
            if ($correctionNotes === '') {
                ResponseUtils::error('Correction notes explaining what the driver needs to fix are required.', 400);
            }

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            Database::execute(
                "UPDATE fuel_records SET "
                . "status = 'CORRECTION_REQUIRED', correction_notes = :cn, reviewed_by = :uid, reviewed_at = :ra, updated_at = :ua "
                . "WHERE id = :id",
                [
                    'cn' => $correctionNotes,
                    'uid' => $actor->id,
                    'ra' => $nowStr,
                    'ua' => $nowStr,
                    'id' => $recordId,
                ]
            );

            $updatedRow = Database::queryOne(self::FUEL_BASE_QUERY . ' WHERE r.id = :id', ['id' => $recordId]);
            $updatedModel = FuelRecordModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $actor->id,
                action: 'RECORD_CORRECTION_REQUESTED',
                entityType: 'FUEL_RECORD',
                entityId: $recordId,
                details: "Correction requested for {$record->referenceCode} by {$actor->role} {$actor->fullName}. Instructions: {$correctionNotes}"
            );

            ResponseUtils::json([
                'message' => "Correction requested for {$record->referenceCode}. Driver notified for resubmission.",
                'fuel_record' => $updatedModel->toDict(),
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
