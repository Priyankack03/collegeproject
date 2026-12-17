<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\TicketModel;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;
use DateTimeImmutable;

final class TicketRoutes
{
    private const TICKET_BASE_QUERY = "
        SELECT t.*,
               u.full_name as driver_name, u.username as driver_username,
               b.bus_number, b.registration_number, b.fuel_tank_capacity, b.bus_route,
               r.full_name as reviewer_name,
               bunk.full_name as bunk_name,
               (t.is_scanned = 1 OR t.dispense_status = 'DISPENSED' OR sb.id IS NOT NULL) as effective_is_scanned,
               COALESCE(t.scanned_at, sb.scanned_at, t.dispensed_at) as effective_scanned_at
        FROM fuel_tickets t
        LEFT JOIN users u ON t.driver_id = u.id
        LEFT JOIN buses b ON t.bus_id = b.id
        LEFT JOIN users r ON t.reviewed_by = r.id
        LEFT JOIN users bunk ON t.bunk_user_id = bunk.id
        LEFT JOIN bunk_scanned_bills sb ON sb.ticket_id = t.id
    ";

    private static function isActiveQrTicket(TicketModel $t, DateTimeImmutable $nowUtc): bool
    {
        if (strtoupper($t->status) !== 'APPROVED') {
            return false;
        }
        if (trim($t->qrToken ?? '') === '') {
            return false;
        }
        if (strtoupper($t->dispenseStatus) === 'DISPENSED') {
            return false;
        }
        $expUtc = $t->effectiveQrExpiresAt();
        if ($expUtc === null) {
            return true;
        }
        return $nowUtc < $expUtc;
    }

    private static function findActiveBlockingTicket(int $driverId, ?int $excludeTicketId = null): ?TicketModel
    {
        $rows = Database::queryRows(
            self::TICKET_BASE_QUERY . ' WHERE t.driver_id = :did ORDER BY t.created_at DESC, t.id DESC',
            ['did' => $driverId]
        );
        $nowUtc = DateUtils::nowUtc();
        foreach ($rows as $row) {
            $t = TicketModel::fromMap($row);
            if ($excludeTicketId !== null && $t->id === $excludeTicketId) {
                continue;
            }
            if (strtoupper($t->status) === 'PENDING' || self::isActiveQrTicket($t, $nowUtc)) {
                return $t;
            }
        }
        return null;
    }

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'POST' && ($subPath === '' || $subPath === '/')) {
            $driver = AuthMiddleware::requireRole(['DRIVER']);

            $existingActive = self::findActiveBlockingTicket($driver->id);
            if ($existingActive !== null) {
                if (strtoupper($existingActive->status) === 'APPROVED') {
                    ResponseUtils::error(
                        "You already have an active QR code for Ticket {$existingActive->ticketNumber}. Please use your existing QR code at the petrol bunk until the fuel transaction is completed before raising a new fuel ticket.",
                        409
                    );
                }
                ResponseUtils::error(
                    "You already have a pending fuel ticket ({$existingActive->ticketNumber}) awaiting Administrator approval. Only one active fuel ticket is allowed until the current process is completed.",
                    409
                );
            }

            $data = ResponseUtils::readJsonBody(false);
            $busIdParam = $data['bus_id'] ?? null;
            if ($busIdParam !== null) {
                $bus = Database::queryOne('SELECT * FROM buses WHERE id = :id', ['id' => (int) $busIdParam]);
                if ($bus === null) {
                    ResponseUtils::error("Bus with ID {$busIdParam} not found.", 404);
                }
            } else {
                $bus = Database::queryOne(
                    "SELECT * FROM buses WHERE assigned_driver_id = :id AND status = 'ACTIVE'",
                    ['id' => $driver->id]
                );
                if ($bus === null) {
                    ResponseUtils::error('No active bus is currently assigned to your driver account.', 400);
                }
            }

            $busId = (int) $bus['id'];
            $busNumber = (string) ($bus['bus_number'] ?? '');
            $busFuelType = strtoupper(trim((string) ($bus['fuel_type'] ?? 'DIESEL')));
            $tankCapacity = isset($bus['fuel_tank_capacity']) ? (float) $bus['fuel_tank_capacity'] : 200.0;
            $currentOdo = isset($bus['current_odometer']) ? (float) $bus['current_odometer'] : 0.0;

            $submittedFuelType = strtoupper(trim((string) ($data['fuel_type'] ?? $busFuelType)));
            if ($submittedFuelType !== $busFuelType) {
                ResponseUtils::error("Incompatible fuel type '{$submittedFuelType}'. Bus #{$busNumber} requires {$busFuelType}.", 400);
            }

            $requestedLitres = isset($data['requested_litres']) ? (float) $data['requested_litres'] : 0.0;
            if ($requestedLitres <= 0.0) {
                ResponseUtils::error('Requested fuel quantity must be greater than 0 litres.', 400);
            }
            if ($requestedLitres > $tankCapacity) {
                ResponseUtils::error("Requested quantity ({$requestedLitres}L) exceeds fuel tank capacity of Bus #{$busNumber} ({$tankCapacity}L).", 400);
            }

            $reason = trim((string) ($data['reason'] ?? ''));
            $odometer = array_key_exists('odometer_reading', $data) && $data['odometer_reading'] !== null
                ? (float) $data['odometer_reading']
                : $currentOdo;
            if ($odometer < 0.0) {
                ResponseUtils::error('Odometer reading cannot be negative.', 400);
            }

            $hexCode = strtoupper(bin2hex(random_bytes(3)));
            $ticketNum = 'TK-' . DateUtils::nowIst()->format('Y') . '-' . $hexCode;
            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());

            Database::execute(
                'INSERT INTO fuel_tickets (ticket_number, driver_id, bus_id, fuel_type, requested_litres, reason, odometer_reading, status, created_at, updated_at) '
                . 'VALUES (:tn, :did, :bid, :ft, :rl, :r, :odo, :st, :ca, :ua)',
                [
                    'tn' => $ticketNum,
                    'did' => $driver->id,
                    'bid' => $busId,
                    'ft' => $submittedFuelType,
                    'rl' => $requestedLitres,
                    'r' => $reason,
                    'odo' => $odometer,
                    'st' => 'PENDING',
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );

            $inserted = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.ticket_number = :tn', ['tn' => $ticketNum]);
            $ticketModel = TicketModel::fromMap($inserted);

            AuthHelpers::logAuditAction(
                userId: $driver->id,
                action: 'FUEL_TICKET_RAISED',
                entityType: 'FUEL_TICKET',
                entityId: $ticketModel->id,
                userRole: $driver->role,
                moduleName: 'Fuel Tickets',
                busRoute: $ticketModel->busRoute,
                details: "Driver {$driver->fullName} raised fuel ticket {$ticketNum} for Bus #{$busNumber} ({$requestedLitres}L {$submittedFuelType}).",
                previousState: null,
                newState: ['ticket_number' => $ticketNum, 'status' => 'PENDING', 'requested_litres' => $requestedLitres]
            );

            ResponseUtils::json([
                'message' => "Fuel ticket {$ticketNum} raised successfully and submitted to Administrator for approval.",
                'ticket' => $ticketModel->toDict(),
            ], 201);
        }

        if ($method === 'GET' && $subPath === '/driver-status') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $rows = Database::queryRows(
                self::TICKET_BASE_QUERY . ' WHERE t.driver_id = :did ORDER BY t.created_at DESC, t.id DESC',
                ['did' => $driver->id]
            );
            $all = array_map(static fn (array $r): TicketModel => TicketModel::fromMap($r), $rows);
            $nowUtc = DateUtils::nowUtc();

            $approved = array_values(array_filter($all, static fn (TicketModel $t): bool => self::isActiveQrTicket($t, $nowUtc)));
            $pending = array_values(array_filter($all, static fn (TicketModel $t): bool => $t->status === 'PENDING'));
            $rejected = array_values(array_filter($all, static fn (TicketModel $t): bool => $t->status === 'REJECTED'));
            $latestRejected = $rejected[0] ?? null;
            $activeBlocking = $approved[0] ?? ($pending[0] ?? null);

            ResponseUtils::json([
                'can_submit_bill' => $approved !== [],
                'can_raise_ticket' => $activeBlocking === null,
                'has_active_qr' => $approved !== [],
                'has_approved' => $approved !== [],
                'has_pending' => $pending !== [],
                'has_rejected' => $rejected !== [],
                'active_ticket' => $activeBlocking?->toDict(),
                'approved_tickets' => array_map(static fn (TicketModel $t): array => $t->toDict(), $approved),
                'pending_tickets' => array_map(static fn (TicketModel $t): array => $t->toDict(), $pending),
                'latest_rejected' => $latestRejected?->toDict(),
                'latest_rejected_reason' => $latestRejected?->rejectionReason,
            ]);
        }

        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);

            $whereClause = '1=1';
            $params = [];

            if ($user->role === 'DRIVER') {
                $whereClause .= ' AND t.driver_id = :did';
                $params['did'] = $user->id;
            } else {
                $driverId = $_GET['driver_id'] ?? null;
                if (is_string($driverId) && $driverId !== '') {
                    $whereClause .= ' AND t.driver_id = :did';
                    $params['did'] = (int) $driverId;
                }
                $busId = $_GET['bus_id'] ?? null;
                if (is_string($busId) && $busId !== '') {
                    $whereClause .= ' AND t.bus_id = :bid';
                    $params['bid'] = (int) $busId;
                }
            }

            $statusParam = $_GET['status'] ?? null;
            if (is_string($statusParam) && trim($statusParam) !== '') {
                $statuses = array_values(array_filter(
                    array_map(static fn (string $s): string => strtoupper(trim($s)), explode(',', $statusParam)),
                    static fn (string $s): bool => preg_match('/^[A-Z0-9_]+$/', $s) === 1
                ));
                if (count($statuses) === 1) {
                    $whereClause .= ' AND t.status = :st';
                    $params['st'] = $statuses[0];
                } elseif (count($statuses) > 1) {
                    $stList = implode(',', array_map(static fn (string $s): string => "'{$s}'", $statuses));
                    $whereClause .= " AND t.status IN ({$stList})";
                }
            }

            $rows = Database::queryRows(
                self::TICKET_BASE_QUERY . " WHERE {$whereClause} ORDER BY t.created_at DESC",
                $params
            );
            $tickets = array_map(static fn (array $r): array => TicketModel::fromMap($r)->toDict(), $rows);
            ResponseUtils::json(['tickets' => $tickets]);
        }

        if ($method === 'GET' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);
            $ticketId = (int) $m[1];

            $row = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.id = :id', ['id' => $ticketId]);
            if ($row === null) {
                ResponseUtils::error('Fuel ticket not found', 404);
            }

            $ticket = TicketModel::fromMap($row);
            if ($user->role === 'DRIVER' && $ticket->driverId !== $user->id) {
                ResponseUtils::error('Forbidden: You cannot view tickets submitted by other drivers.', 403);
            }

            ResponseUtils::json(['ticket' => $ticket->toDict()]);
        }

        if ($method === 'POST' && preg_match('#^/(\d+)/approve$#', $subPath, $m) === 1) {
            $user = AuthMiddleware::getCurrentUser();
            if ($user === null) {
                ResponseUtils::error('Authentication required. Please log in.', 401);
            }
            if ($user->role !== 'ADMIN') {
                ResponseUtils::error(
                    "Forbidden: Administrator role required to approve fuel tickets. Currently authenticated as '{$user->fullName}' ({$user->role}).",
                    403
                );
            }

            $ticketId = (int) $m[1];
            $row = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.id = :id', ['id' => $ticketId]);
            if ($row === null) {
                ResponseUtils::error('Fuel ticket not found.', 404);
            }

            $ticket = TicketModel::fromMap($row);
            if ($ticket->status !== 'PENDING') {
                ResponseUtils::error("Ticket cannot be approved because its current status is {$ticket->status}.", 400);
            }

            $existingActive = self::findActiveBlockingTicket($ticket->driverId, $ticketId);
            if ($existingActive !== null && strtoupper($existingActive->status) === 'APPROVED') {
                ResponseUtils::error(
                    "Driver already has an active QR code ({$existingActive->ticketNumber}). It must be scanned and completed at the petrol bunk before another QR code can be generated.",
                    409
                );
            }

            $now = DateUtils::nowUtc();
            $nowStr = DateUtils::sqlUtc($now);
            $tokenHex = bin2hex(random_bytes(32)); // 64 hex chars
            $qrToken = 'QTK-' . $now->format('Y') . '-' . $tokenHex;
            $qrExpiresAtStr = DateUtils::sqlUtc(DateUtils::addHours($now, 48));

            Database::execute(
                "UPDATE fuel_tickets SET "
                . "status = 'APPROVED', "
                . "reviewed_by = :uid, "
                . "reviewed_at = :ra, "
                . "updated_at = :ua, "
                . "rejection_reason = NULL, "
                . "qr_token = :qr, "
                . "qr_expires_at = :qre, "
                . "dispense_status = 'NOT_DISPENSED' "
                . "WHERE id = :id",
                [
                    'uid' => $user->id,
                    'ra' => $nowStr,
                    'ua' => $nowStr,
                    'qr' => $qrToken,
                    'qre' => $qrExpiresAtStr,
                    'id' => $ticketId,
                ]
            );

            $updatedRow = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.id = :id', ['id' => $ticketId]);
            $updatedTicket = TicketModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $user->id,
                action: 'FUEL_TICKET_APPROVED',
                entityType: 'FUEL_TICKET',
                entityId: $ticketId,
                userRole: $user->role,
                moduleName: 'Fuel Tickets',
                busRoute: $updatedTicket->busRoute,
                details: "Administrator {$user->fullName} approved fuel ticket {$ticket->ticketNumber} for {$ticket->requestedLitres}L (Bus #{$ticket->busNumber}).",
                previousState: ['status' => $ticket->status],
                newState: ['status' => 'APPROVED', 'qr_active' => true]
            );

            ResponseUtils::json([
                'message' => "Fuel ticket {$ticket->ticketNumber} successfully approved.",
                'ticket' => $updatedTicket->toDict(),
            ]);
        }

        if ($method === 'POST' && preg_match('#^/(\d+)/reject$#', $subPath, $m) === 1) {
            $user = AuthMiddleware::getCurrentUser();
            if ($user === null) {
                ResponseUtils::error('Authentication required. Please log in.', 401);
            }
            if ($user->role !== 'ADMIN') {
                ResponseUtils::error(
                    "Forbidden: Administrator role required to reject fuel tickets. Currently authenticated as '{$user->fullName}' ({$user->role}).",
                    403
                );
            }

            $ticketId = (int) $m[1];
            $row = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.id = :id', ['id' => $ticketId]);
            if ($row === null) {
                ResponseUtils::error('Fuel ticket not found.', 404);
            }

            $ticket = TicketModel::fromMap($row);
            if ($ticket->status !== 'PENDING') {
                ResponseUtils::error("Ticket cannot be rejected because its current status is {$ticket->status}.", 400);
            }

            $data = ResponseUtils::readJsonBody(false);
            $rejectionReason = trim((string) ($data['rejection_reason'] ?? ''));
            if ($rejectionReason === '') {
                ResponseUtils::error('A rejection reason is required to reject a fuel ticket.', 400);
            }

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            Database::execute(
                "UPDATE fuel_tickets SET status = 'REJECTED', reviewed_by = :uid, reviewed_at = :ra, updated_at = :ua, rejection_reason = :rr WHERE id = :id",
                [
                    'uid' => $user->id,
                    'ra' => $nowStr,
                    'ua' => $nowStr,
                    'rr' => $rejectionReason,
                    'id' => $ticketId,
                ]
            );

            $updatedRow = Database::queryOne(self::TICKET_BASE_QUERY . ' WHERE t.id = :id', ['id' => $ticketId]);
            $updatedTicket = TicketModel::fromMap($updatedRow);

            AuthHelpers::logAuditAction(
                userId: $user->id,
                action: 'FUEL_TICKET_REJECTED',
                entityType: 'FUEL_TICKET',
                entityId: $ticketId,
                userRole: $user->role,
                moduleName: 'Fuel Tickets',
                busRoute: $updatedTicket->busRoute,
                details: "Administrator {$user->fullName} rejected fuel ticket {$ticket->ticketNumber}. Reason: {$rejectionReason}",
                previousState: ['status' => $ticket->status],
                newState: ['status' => 'REJECTED', 'rejection_reason' => $rejectionReason]
            );

            ResponseUtils::json([
                'message' => "Fuel ticket {$ticket->ticketNumber} has been rejected.",
                'ticket' => $updatedTicket->toDict(),
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
