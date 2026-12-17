<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Constants\BusRouteCatalog;
use App\Middleware\AuthMiddleware;
use App\Models\BusModel;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class BusRoutes
{
    private const BUS_BASE_QUERY = '
        SELECT b.*, u.full_name as assigned_driver_name
        FROM buses b
        LEFT JOIN users u ON b.assigned_driver_id = u.id
    ';

    private static function isBusRouteDeactivated(int $busId): bool
    {
        $row = Database::queryOne(
            'SELECT COUNT(*) AS total_cnt, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_cnt '
            . 'FROM bus_schedules WHERE bus_id = :bid',
            ['bid' => $busId]
        );
        $total = (int) ($row['total_cnt'] ?? 0);
        $active = (int) ($row['active_cnt'] ?? 0);
        return $total > 0 && $active === 0;
    }

    /** @return array<string, mixed>|null */
    private static function buildAssignedBusRoutePayload(BusModel $bus): ?array
    {
        if (self::isBusRouteDeactivated($bus->id)) {
            return null;
        }

        $routeRow = null;
        if ($bus->routeId !== null) {
            $routeRow = Database::queryOne(
                'SELECT * FROM bus_routes WHERE id = :rid AND is_active = 1',
                ['rid' => $bus->routeId]
            );
        }
        if ($routeRow === null && $bus->busRoute !== null && trim($bus->busRoute) !== '') {
            $norm = BusRouteCatalog::normalizeRoute($bus->busRoute) ?? trim($bus->busRoute);
            $routeRow = Database::queryOne(
                'SELECT * FROM bus_routes WHERE LOWER(TRIM(route_name)) = LOWER(TRIM(:rn)) AND is_active = 1',
                ['rn' => $norm]
            );
        }
        if ($routeRow === null) {
            $routeRow = Database::queryOne("
                SELECT br.*
                FROM bus_schedules bs
                INNER JOIN bus_routes br ON bs.route_id = br.id AND br.is_active = 1
                WHERE bs.bus_id = :bid AND bs.is_active = 1
                ORDER BY FIELD(bs.shift_period, 'MORNING', 'EVENING'), bs.shift_number ASC
                LIMIT 1
            ", ['bid' => $bus->id]);
        }
        if ($routeRow === null) {
            return null;
        }

        $routeId = (int) $routeRow['id'];
        $stopRows = Database::queryRows("
            SELECT id, stop_order, stop_name,
                   TIME_FORMAT(default_arrival_time, '%H:%i:%s') AS default_time_24h,
                   TIME_FORMAT(default_arrival_time, '%h:%i %p') AS default_time_formatted
            FROM route_stops
            WHERE route_id = :rid
            ORDER BY stop_order ASC
        ", ['rid' => $routeId]);

        $schedRows = Database::queryRows("
            SELECT id, shift_period, shift_number
            FROM bus_schedules
            WHERE bus_id = :bid AND route_id = :rid AND is_active = 1
            ORDER BY FIELD(shift_period, 'MORNING', 'EVENING'), shift_number ASC
        ", ['bid' => $bus->id, 'rid' => $routeId]);

        $stopShiftTimes = [];
        $scheduleSummaries = [];

        foreach ($schedRows as $sc) {
            $schedId = (int) $sc['id'];
            $sp = (string) ($sc['shift_period'] ?? 'MORNING');
            $snum = (int) ($sc['shift_number'] ?? 1);
            $shiftLabel = ($sp === 'MORNING' ? 'Morning' : 'Evening') . " • Shift {$snum}";
            $scheduleSummaries[] = $shiftLabel;

            $stRows = Database::queryRows("
                SELECT route_stop_id,
                       TIME_FORMAT(arrival_time, '%H:%i:%s') AS arrival_time_24h,
                       TIME_FORMAT(arrival_time, '%h:%i %p') AS arrival_time_formatted
                FROM bus_schedule_stop_times
                WHERE schedule_id = :sid
            ", ['sid' => $schedId]);
            foreach ($stRows as $st) {
                $rsid = isset($st['route_stop_id']) ? (int) $st['route_stop_id'] : 0;
                if ($rsid <= 0) {
                    continue;
                }
                $stopShiftTimes[$rsid][] = [
                    'shift_label' => $shiftLabel,
                    'arrival_time' => (string) ($st['arrival_time_formatted'] ?? ''),
                    'arrival_time_24h' => (string) ($st['arrival_time_24h'] ?? ''),
                ];
            }
        }

        $stops = [];
        $totalStops = count($stopRows);
        foreach ($stopRows as $i => $sr) {
            $stopId = (int) $sr['id'];
            $shiftTimes = $stopShiftTimes[$stopId] ?? [];
            $primaryArrival = $shiftTimes !== []
                ? (string) $shiftTimes[0]['arrival_time']
                : (isset($sr['default_time_formatted']) ? (string) $sr['default_time_formatted'] : null);
            $primaryArrival24h = $shiftTimes !== []
                ? (string) $shiftTimes[0]['arrival_time_24h']
                : (isset($sr['default_time_24h']) ? (string) $sr['default_time_24h'] : null);
            $isFirst = $i === 0;
            $isLast = $i === ($totalStops - 1);

            $stops[] = [
                'route_stop_id' => $stopId,
                'stop_order' => (int) $sr['stop_order'],
                'stop_name' => (string) ($sr['stop_name'] ?? ''),
                'scheduled_arrival' => ($primaryArrival !== null && $primaryArrival !== '') ? $primaryArrival : null,
                'scheduled_arrival_24h' => ($primaryArrival24h !== null && $primaryArrival24h !== '') ? $primaryArrival24h : null,
                'shift_times' => $shiftTimes,
                'is_start' => $isFirst,
                'is_end' => $isLast,
                'is_pickup_stop' => !$isFirst && !$isLast,
            ];
        }

        return [
            'bus_id' => $bus->id,
            'bus_number' => $bus->busNumber,
            'registration_number' => $bus->registrationNumber,
            'model_name' => $bus->modelName ?? 'Campus Bus',
            'route_id' => $routeId,
            'route_name' => (string) ($routeRow['route_name'] ?? ''),
            'direction' => (string) ($routeRow['direction'] ?? 'GMIT Campus Route'),
            'start_stop' => $stops !== [] ? $stops[0]['stop_name'] : null,
            'end_stop' => $stops !== [] ? $stops[$totalStops - 1]['stop_name'] : null,
            'total_stops' => $totalStops,
            'schedule_summaries' => $scheduleSummaries,
            'stops' => $stops,
        ];
    }

    private static function syncBusSchedulesToRoute(int $busId, int $newRouteId): void
    {
        $existingSchedules = Database::queryRows(
            'SELECT id, route_id, shift_period, shift_number FROM bus_schedules WHERE bus_id = :bid',
            ['bid' => $busId]
        );
        if ($existingSchedules === []) {
            return;
        }

        $targetStops = Database::queryRows("
            SELECT id, stop_order, TIME_FORMAT(default_arrival_time, '%H:%i:%s') AS default_time_24h
            FROM route_stops
            WHERE route_id = :rid
            ORDER BY stop_order ASC
        ", ['rid' => $newRouteId]);
        if ($targetStops === []) {
            return;
        }

        foreach ($existingSchedules as $sc) {
            $schedId = (int) $sc['id'];
            $oldRid = isset($sc['route_id']) ? (int) $sc['route_id'] : null;
            if ($oldRid === $newRouteId) {
                continue;
            }

            $sp = strtoupper((string) ($sc['shift_period'] ?? 'MORNING'));
            $snum = (int) ($sc['shift_number'] ?? 1);

            Database::execute('UPDATE bus_schedules SET route_id = :rid WHERE id = :id', ['rid' => $newRouteId, 'id' => $schedId]);
            Database::execute('DELETE FROM bus_schedule_stop_times WHERE schedule_id = :id', ['id' => $schedId]);

            $baseMinutes = $sp === 'EVENING' ? (16 * 60 + ($snum - 1) * 45) : (7 * 60 + ($snum - 1) * 45);
            foreach ($targetStops as $i => $stop) {
                $stopId = (int) $stop['id'];
                $arrivalSql = ($sp === 'MORNING' && $snum === 1 && isset($stop['default_time_24h']))
                    ? (string) $stop['default_time_24h']
                    : '';
                if ($arrivalSql === '') {
                    $totalMins = $baseMinutes + $i * 3;
                    $hh = min(23, max(0, intdiv($totalMins, 60)));
                    $mm = $totalMins % 60;
                    $arrivalSql = sprintf('%02d:%02d:00', $hh, $mm);
                }
                Database::execute(
                    'INSERT INTO bus_schedule_stop_times (schedule_id, route_stop_id, arrival_time) VALUES (:scid, :rsid, :at)',
                    ['scid' => $schedId, 'rsid' => $stopId, 'at' => $arrivalSql]
                );
            }
        }
    }

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && $subPath === '/routes') {
            AuthMiddleware::requireRole(['ADMIN', 'DRIVER', 'PETROL_BUNK']);

            $routeRows = Database::queryRows('SELECT * FROM bus_routes WHERE is_active = 1 ORDER BY id ASC');
            $stopRows = Database::queryRows("
                SELECT id, route_id, stop_order, stop_name,
                       TIME_FORMAT(default_arrival_time, '%H:%i') AS default_time_24h,
                       TIME_FORMAT(default_arrival_time, '%h:%i %p') AS default_time_formatted
                FROM route_stops
                ORDER BY route_id ASC, stop_order ASC
            ");

            $stopsByRoute = [];
            foreach ($stopRows as $s) {
                $rid = (int) $s['route_id'];
                $stopsByRoute[$rid][] = [
                    'id' => (int) $s['id'],
                    'stop_order' => (int) $s['stop_order'],
                    'stop_name' => (string) ($s['stop_name'] ?? ''),
                    'default_time_24h' => isset($s['default_time_24h']) ? (string) $s['default_time_24h'] : null,
                    'default_time_formatted' => isset($s['default_time_formatted']) ? (string) $s['default_time_formatted'] : null,
                ];
            }

            $routes = [];
            foreach ($routeRows as $r) {
                $rid = (int) $r['id'];
                $stops = $stopsByRoute[$rid] ?? [];
                $routes[] = [
                    'id' => $rid,
                    'route_name' => (string) ($r['route_name'] ?? ''),
                    'direction' => (string) ($r['direction'] ?? 'GMIT Campus Route'),
                    'start_stop' => $stops !== [] ? $stops[0]['stop_name'] : null,
                    'end_stop' => $stops !== [] ? $stops[count($stops) - 1]['stop_name'] : null,
                    'stops_summary' => implode(' → ', array_map(static fn (array $s): string => $s['stop_name'], $stops)),
                    'stops' => $stops,
                ];
            }

            ResponseUtils::json(['routes' => $routes]);
        }

        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            AuthMiddleware::requireRole(['ADMIN', 'DRIVER', 'PETROL_BUNK']);
            $rows = Database::queryRows(self::BUS_BASE_QUERY . ' ORDER BY b.bus_number ASC');
            $buses = array_map(static fn (array $r): array => BusModel::fromMap($r)->toDict(), $rows);
            ResponseUtils::json(['buses' => $buses]);
        }

        if ($method === 'GET' && $subPath === '/my-assigned') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $row = Database::queryOne(
                self::BUS_BASE_QUERY . " WHERE b.assigned_driver_id = :did AND b.status = 'ACTIVE'",
                ['did' => $driver->id]
            );
            if ($row === null) {
                ResponseUtils::json(['bus' => null, 'message' => 'No active bus currently assigned to your profile.']);
            }

            $bus = BusModel::fromMap($row);
            $busDict = $bus->toDict();
            $effectiveCurrentOdo = $bus->currentOdometer;
            $busUpdatedUtc = DateUtils::parseDate($bus->updatedAt);

            $latestDispensed = Database::queryOne(
                "SELECT odometer_reading, COALESCE(dispensed_at, updated_at, created_at) as completed_at "
                . "FROM fuel_tickets "
                . "WHERE bus_id = :bid AND dispense_status = 'DISPENSED' AND odometer_reading > 0 "
                . "ORDER BY COALESCE(dispensed_at, updated_at, created_at) DESC, id DESC LIMIT 1",
                ['bid' => $bus->id]
            );
            if ($latestDispensed !== null) {
                $dispOdo = (float) ($latestDispensed['odometer_reading'] ?? 0);
                $dispTime = DateUtils::parseDate($latestDispensed['completed_at'] ?? null);
                if ($dispOdo > 0.0 && ($effectiveCurrentOdo <= 0.0 || ($dispTime !== null && ($busUpdatedUtc === null || $dispTime > $busUpdatedUtc)))) {
                    $effectiveCurrentOdo = $dispOdo;
                }
            }
            $busDict['current_odometer'] = $effectiveCurrentOdo;

            $previousOdo = $effectiveCurrentOdo;
            $latestTicket = Database::queryOne(
                'SELECT odometer_reading, created_at FROM fuel_tickets '
                . 'WHERE bus_id = :bid AND odometer_reading > 0 '
                . 'ORDER BY created_at DESC, id DESC LIMIT 1',
                ['bid' => $bus->id]
            );
            if ($latestTicket !== null) {
                $lastTicketOdo = (float) ($latestTicket['odometer_reading'] ?? 0);
                $ticketCreatedUtc = DateUtils::parseDate($latestTicket['created_at'] ?? null);
                if ($lastTicketOdo > 0.0 && ($previousOdo <= 0.0 || $ticketCreatedUtc === null || $busUpdatedUtc === null || !($busUpdatedUtc > $ticketCreatedUtc))) {
                    $previousOdo = $lastTicketOdo;
                }
            }
            $busDict['previous_odometer'] = $previousOdo;

            $assignedRoute = self::buildAssignedBusRoutePayload($bus);
            $routeDeactivated = $assignedRoute === null && self::isBusRouteDeactivated($bus->id);

            ResponseUtils::json([
                'bus' => $busDict,
                'assigned_route' => $assignedRoute,
                'route_deactivated' => $routeDeactivated,
            ]);
        }

        if ($method === 'GET' && $subPath === '/my-route') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $row = Database::queryOne(
                self::BUS_BASE_QUERY . " WHERE b.assigned_driver_id = :did AND b.status = 'ACTIVE'",
                ['did' => $driver->id]
            );
            if ($row === null) {
                ResponseUtils::json([
                    'bus' => null,
                    'assigned_route' => null,
                    'route_deactivated' => false,
                    'message' => 'No active bus currently assigned to your profile.',
                ]);
            }

            $bus = BusModel::fromMap($row);
            $assignedRoute = self::buildAssignedBusRoutePayload($bus);
            $routeDeactivated = $assignedRoute === null && self::isBusRouteDeactivated($bus->id);

            $res = [
                'bus' => $bus->toDict(),
                'assigned_route' => $assignedRoute,
                'route_deactivated' => $routeDeactivated,
            ];
            if ($routeDeactivated) {
                $res['message'] = 'Assigned bus route is currently deactivated by Administrator.';
            }
            ResponseUtils::json($res);
        }

        if ($method === 'GET' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            AuthMiddleware::requireRole(['ADMIN', 'DRIVER', 'PETROL_BUNK']);
            $row = Database::queryOne(self::BUS_BASE_QUERY . ' WHERE b.id = :id', ['id' => (int) $m[1]]);
            if ($row === null) {
                ResponseUtils::error('Bus not found', 404);
            }
            ResponseUtils::json(['bus' => BusModel::fromMap($row)->toDict()]);
        }

        if ($method === 'POST' && ($subPath === '' || $subPath === '/')) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $data = ResponseUtils::readJsonBody(true);

            $busNumber = trim((string) ($data['bus_number'] ?? ''));
            $regNumber = strtoupper(trim((string) ($data['registration_number'] ?? '')));
            $modelName = trim((string) ($data['model_name'] ?? ''));
            $tankCapacity = isset($data['fuel_tank_capacity']) ? (float) $data['fuel_tank_capacity'] : 150.0;
            $fuelType = strtoupper(trim((string) ($data['fuel_type'] ?? 'DIESEL')));
            $currentOdometer = isset($data['current_odometer']) ? (float) $data['current_odometer'] : 0.0;
            $assignedDriverId = isset($data['assigned_driver_id']) && $data['assigned_driver_id'] !== ''
                ? (int) $data['assigned_driver_id']
                : null;
            $rawRoute = isset($data['bus_route']) ? trim((string) $data['bus_route']) : null;
            $normalizedRoute = BusRouteCatalog::normalizeRoute($rawRoute);

            if ($busNumber === '' || $regNumber === '') {
                ResponseUtils::error('bus_number and registration_number are required.');
            }
            if ($rawRoute !== null && $rawRoute !== '' && $normalizedRoute === null) {
                ResponseUtils::error('Invalid bus_route. Must select a valid configured GMIT route.');
            }

            if (Database::queryOne('SELECT id FROM buses WHERE bus_number = :bn', ['bn' => $busNumber]) !== null) {
                ResponseUtils::error("Bus number {$busNumber} already exists.");
            }
            if (Database::queryOne('SELECT id FROM buses WHERE registration_number = :rn', ['rn' => $regNumber]) !== null) {
                ResponseUtils::error("Registration number {$regNumber} already exists.");
            }

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            $routeId = null;
            if ($normalizedRoute !== null) {
                $rr = Database::queryOne('SELECT id FROM bus_routes WHERE route_name = :rn', ['rn' => $normalizedRoute]);
                if ($rr !== null) {
                    $routeId = (int) $rr['id'];
                }
            }

            Database::execute(
                'INSERT INTO buses (bus_number, registration_number, model_name, fuel_tank_capacity, fuel_type, current_odometer, status, assigned_driver_id, route_id, bus_route, created_at, updated_at) '
                . 'VALUES (:bn, :rn, :mn, :ftc, :ft, :odo, :st, :did, :rid, :br, :ca, :ua)',
                [
                    'bn' => $busNumber,
                    'rn' => $regNumber,
                    'mn' => $modelName,
                    'ftc' => $tankCapacity,
                    'ft' => $fuelType,
                    'odo' => $currentOdometer,
                    'st' => strtoupper(trim((string) ($data['status'] ?? 'ACTIVE'))),
                    'did' => $assignedDriverId,
                    'rid' => $routeId,
                    'br' => $normalizedRoute,
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );

            $inserted = Database::queryOne(self::BUS_BASE_QUERY . ' WHERE b.bus_number = :bn', ['bn' => $busNumber]);
            $busModel = BusModel::fromMap($inserted);

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'BUS_CREATED',
                entityType: 'BUS',
                entityId: $busModel->id,
                userRole: $admin->role,
                moduleName: 'Fleet Management',
                busRoute: $busModel->busRoute,
                details: "Created college bus {$busNumber} ({$regNumber})" . ($busModel->busRoute !== null ? " • Route: {$busModel->busRoute}" : ''),
                previousState: null,
                newState: [
                    'bus_number' => $busModel->busNumber,
                    'registration_number' => $busModel->registrationNumber,
                    'bus_route' => $busModel->busRoute,
                    'status' => $busModel->status,
                ]
            );

            ResponseUtils::json([
                'message' => 'Bus registered successfully.',
                'bus' => $busModel->toDict(),
            ], 201);
        }

        if ($method === 'PUT' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $busId = (int) $m[1];

            $row = Database::queryOne(self::BUS_BASE_QUERY . ' WHERE b.id = :id', ['id' => $busId]);
            if ($row === null) {
                ResponseUtils::error('Bus not found', 404);
            }
            $oldBus = BusModel::fromMap($row);

            $data = ResponseUtils::readJsonBody(true);
            $updates = [];

            if (array_key_exists('bus_number', $data)) {
                $nextNum = trim((string) ($data['bus_number'] ?? ''));
                if ($nextNum === '') {
                    ResponseUtils::error('bus_number cannot be empty.');
                }
                $dupNum = Database::queryOne('SELECT id FROM buses WHERE bus_number = :bn AND id != :id', ['bn' => $nextNum, 'id' => $busId]);
                if ($dupNum !== null) {
                    ResponseUtils::error("Bus number {$nextNum} already exists.");
                }
                $updates['bus_number'] = $nextNum;
            }
            if (array_key_exists('registration_number', $data)) {
                $nextReg = strtoupper(trim((string) ($data['registration_number'] ?? '')));
                if ($nextReg === '') {
                    ResponseUtils::error('registration_number cannot be empty.');
                }
                $dupReg = Database::queryOne('SELECT id FROM buses WHERE registration_number = :rn AND id != :id', ['rn' => $nextReg, 'id' => $busId]);
                if ($dupReg !== null) {
                    ResponseUtils::error("Registration number {$nextReg} already exists.");
                }
                $updates['registration_number'] = $nextReg;
            }
            if (array_key_exists('model_name', $data)) {
                $updates['model_name'] = trim((string) $data['model_name']);
            }
            if (array_key_exists('fuel_tank_capacity', $data)) {
                $updates['fuel_tank_capacity'] = (float) $data['fuel_tank_capacity'];
            }
            if (array_key_exists('fuel_type', $data)) {
                $updates['fuel_type'] = strtoupper(trim((string) $data['fuel_type']));
            }
            if (array_key_exists('current_odometer', $data)) {
                $updates['current_odometer'] = (float) $data['current_odometer'];
            }
            if (array_key_exists('status', $data)) {
                $updates['status'] = strtoupper(trim((string) $data['status']));
            }
            if (array_key_exists('assigned_driver_id', $data)) {
                $val = $data['assigned_driver_id'];
                $updates['assigned_driver_id'] = ($val !== null && (string) $val !== '') ? (int) $val : null;
            }
            if (array_key_exists('bus_route', $data)) {
                $rawRoute = $data['bus_route'] !== null ? trim((string) $data['bus_route']) : null;
                $normRoute = BusRouteCatalog::normalizeRoute($rawRoute);
                if ($rawRoute !== null && $rawRoute !== '' && $normRoute === null) {
                    ResponseUtils::error('Invalid bus_route. Must select a valid configured GMIT route.');
                }
                $updates['bus_route'] = $normRoute;
                if ($normRoute !== null) {
                    $rr = Database::queryOne('SELECT id FROM bus_routes WHERE route_name = :rn', ['rn' => $normRoute]);
                    $updates['route_id'] = $rr !== null ? (int) $rr['id'] : null;
                } else {
                    $updates['route_id'] = null;
                }
            }

            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            $setSql = '';
            $params = ['id' => $busId, 'ua' => $nowStr];
            foreach ($updates as $k => $v) {
                $setSql .= "{$k} = :{$k}, ";
                $params[$k] = $v;
            }
            $setSql .= 'updated_at = :ua';

            Database::execute("UPDATE buses SET {$setSql} WHERE id = :id", $params);

            $newRouteId = array_key_exists('route_id', $updates) ? $updates['route_id'] : $oldBus->routeId;
            if (array_key_exists('route_id', $updates) && $newRouteId !== null && $newRouteId !== $oldBus->routeId) {
                self::syncBusSchedulesToRoute($busId, (int) $newRouteId);
            }

            $updatedRow = Database::queryOne(self::BUS_BASE_QUERY . ' WHERE b.id = :id', ['id' => $busId]);
            $updatedBus = BusModel::fromMap($updatedRow);
            $routeChanged = $oldBus->busRoute !== $updatedBus->busRoute;

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: $routeChanged ? 'BUS_ROUTE_CHANGED' : 'BUS_UPDATED',
                entityType: 'BUS',
                entityId: $busId,
                userRole: $admin->role,
                moduleName: 'Fleet Management',
                busRoute: $updatedBus->busRoute ?? $oldBus->busRoute,
                details: $routeChanged
                    ? "Updated bus {$updatedBus->busNumber} route from '" . ($oldBus->busRoute ?? 'Unassigned') . "' to '" . ($updatedBus->busRoute ?? 'Unassigned') . "'"
                    : "Updated details for bus {$updatedBus->busNumber}",
                previousState: [
                    'bus_number' => $oldBus->busNumber,
                    'bus_route' => $oldBus->busRoute,
                    'assigned_driver_id' => $oldBus->assignedDriverId,
                    'status' => $oldBus->status,
                ],
                newState: [
                    'bus_number' => $updatedBus->busNumber,
                    'bus_route' => $updatedBus->busRoute,
                    'assigned_driver_id' => $updatedBus->assignedDriverId,
                    'status' => $updatedBus->status,
                ]
            );

            ResponseUtils::json([
                'message' => 'Bus details updated successfully.',
                'bus' => $updatedBus->toDict(),
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $busId = (int) $m[1];

            $row = Database::queryOne(self::BUS_BASE_QUERY . ' WHERE b.id = :id', ['id' => $busId]);
            if ($row === null) {
                ResponseUtils::error('Bus not found', 404);
            }
            $oldBus = BusModel::fromMap($row);

            $ticketRef = Database::queryOne('SELECT COUNT(*) as cnt FROM fuel_tickets WHERE bus_id = :id', ['id' => $busId]);
            $recRef = Database::queryOne('SELECT COUNT(*) as cnt FROM fuel_records WHERE bus_id = :id', ['id' => $busId]);
            if ((int) ($ticketRef['cnt'] ?? 0) > 0 || (int) ($recRef['cnt'] ?? 0) > 0) {
                ResponseUtils::error(
                    "Cannot delete bus {$oldBus->busNumber} because it has existing fuel tickets or records. Set its status to INACTIVE instead.",
                    409
                );
            }

            Database::execute('DELETE FROM buses WHERE id = :id', ['id' => $busId]);

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'BUS_DELETED',
                entityType: 'BUS',
                entityId: $busId,
                userRole: $admin->role,
                moduleName: 'Fleet Management',
                busRoute: $oldBus->busRoute,
                details: "Deleted college bus {$oldBus->busNumber} ({$oldBus->registrationNumber})",
                previousState: [
                    'bus_number' => $oldBus->busNumber,
                    'registration_number' => $oldBus->registrationNumber,
                    'bus_route' => $oldBus->busRoute,
                ],
                newState: null
            );

            ResponseUtils::json(['message' => "Bus {$oldBus->busNumber} deleted successfully."]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
