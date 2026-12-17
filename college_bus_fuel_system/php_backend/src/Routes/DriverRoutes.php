<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\FuelRecordModel;
use App\Utils\ResponseUtils;

final class DriverRoutes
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
        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            AuthMiddleware::requireRole(['ADMIN']);

            $drivers = Database::queryRows("SELECT * FROM users WHERE role = 'DRIVER' ORDER BY full_name ASC");
            $results = [];

            foreach ($drivers as $d) {
                $did = (int) $d['id'];
                $bus = Database::queryOne('SELECT * FROM buses WHERE assigned_driver_id = :did', ['did' => $did]);

                $totalRecordsRow = Database::queryOne('SELECT COUNT(*) as cnt FROM fuel_records WHERE driver_id = :did', ['did' => $did]);
                $pendingRow = Database::queryOne("SELECT COUNT(*) as cnt FROM fuel_records WHERE driver_id = :did AND status = 'PENDING'", ['did' => $did]);
                $approvedRow = Database::queryOne("SELECT COUNT(*) as cnt, COALESCE(SUM(total_cost), 0) as spend FROM fuel_records WHERE driver_id = :did AND status = 'APPROVED'", ['did' => $did]);

                $results[] = [
                    'id' => $did,
                    'username' => $d['username'],
                    'full_name' => $d['full_name'],
                    'email' => $d['email'],
                    'phone_number' => $d['phone_number'],
                    'is_active' => ($d['is_active'] ?? 0) === 1 || ($d['is_active'] ?? false) === true || (string) ($d['is_active'] ?? '') === '1',
                    'assigned_bus_id' => $bus !== null ? (int) $bus['id'] : null,
                    'assigned_bus_number' => $bus['bus_number'] ?? null,
                    'assigned_bus_registration' => $bus['registration_number'] ?? null,
                    'assigned_bus_fuel_type' => $bus['fuel_type'] ?? null,
                    'total_records' => (int) ($totalRecordsRow['cnt'] ?? 0),
                    'pending_count' => (int) ($pendingRow['cnt'] ?? 0),
                    'approved_count' => (int) ($approvedRow['cnt'] ?? 0),
                    'approved_spend' => (float) ($approvedRow['spend'] ?? 0.0),
                ];
            }

            ResponseUtils::json(['drivers' => $results]);
        }

        if ($method === 'GET' && preg_match('#^/(\d+)/records$#', $subPath, $m) === 1) {
            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);
            $driverId = (int) $m[1];

            if ($user->role === 'DRIVER' && $user->id !== $driverId) {
                ResponseUtils::error('Forbidden: You cannot view records of other drivers.', 403);
            }

            $driver = Database::queryOne("SELECT * FROM users WHERE id = :id AND role = 'DRIVER'", ['id' => $driverId]);
            if ($driver === null) {
                ResponseUtils::error("User ID {$m[1]} is not a driver.", 400);
            }

            $bus = Database::queryOne('SELECT * FROM buses WHERE assigned_driver_id = :did', ['did' => $driverId]);
            $where = 'r.driver_id = :did';
            $params = ['did' => $driverId];

            $st = $_GET['status'] ?? null;
            if (is_string($st) && $st !== '') {
                $where .= ' AND r.status = :st';
                $params['st'] = strtoupper($st);
            }

            $bid = $_GET['bus_id'] ?? null;
            if (is_string($bid) && $bid !== '') {
                $where .= ' AND r.bus_id = :bid';
                $params['bid'] = (int) $bid;
            }

            $rows = Database::queryRows(self::FUEL_BASE_QUERY . " WHERE {$where} ORDER BY r.bill_date DESC, r.created_at DESC", $params);
            $records = array_map(static fn (array $r): array => FuelRecordModel::fromMap($r)->toDict(), $rows);

            ResponseUtils::json([
                'driver' => [
                    'id' => $driverId,
                    'username' => $driver['username'],
                    'full_name' => $driver['full_name'],
                    'email' => $driver['email'],
                    'phone_number' => $driver['phone_number'],
                    'assigned_bus_number' => $bus['bus_number'] ?? null,
                    'assigned_bus_fuel_type' => $bus['fuel_type'] ?? null,
                ],
                'records' => $records,
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
