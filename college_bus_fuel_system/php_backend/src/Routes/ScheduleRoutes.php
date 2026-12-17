<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Utils\AuthHelpers;
use App\Utils\ResponseUtils;

final class ScheduleRoutes
{
    private static function normalizeSqlTime(?string $raw, ?string $shiftPeriod = null): ?string
    {
        if ($raw === null) {
            return null;
        }
        $t = trim($raw);
        if ($t === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})[:.](\d{2})\s*(AM|PM)$/i', $t, $m12) === 1) {
            $h = (int) $m12[1];
            $m = (int) $m12[2];
            $mer = strtoupper($m12[3]);
            if ($h < 1 || $h > 12 || $m < 0 || $m > 59) {
                return null;
            }
            if ($mer === 'AM') {
                if ($h === 12) {
                    $h = 0;
                }
            } elseif ($h !== 12) {
                $h += 12;
            }
            return sprintf('%02d:%02d:00', $h, $m);
        }

        if (preg_match('/^(\d{1,2})[:.](\d{2})(?::(\d{2}))?$/', $t, $m24) === 1) {
            $h = (int) $m24[1];
            $m = (int) $m24[2];
            $s = isset($m24[3]) && $m24[3] !== '' ? (int) $m24[3] : 0;
            if ($h >= 0 && $h <= 23 && $m >= 0 && $m <= 59 && $s >= 0 && $s <= 59) {
                $sp = strtoupper(trim($shiftPeriod ?? ''));
                if ($sp === 'EVENING' && $h >= 1 && $h <= 11) {
                    $h += 12;
                }
                return sprintf('%02d:%02d:%02d', $h, $m, $s);
            }
        }

        return null;
    }

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            AuthMiddleware::requireRole(['ADMIN']);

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
                    'route_id' => $rid,
                    'stop_order' => (int) $s['stop_order'],
                    'stop_name' => (string) ($s['stop_name'] ?? ''),
                    'default_time_24h' => isset($s['default_time_24h']) ? (string) $s['default_time_24h'] : null,
                    'default_time_formatted' => isset($s['default_time_formatted']) ? (string) $s['default_time_formatted'] : null,
                ];
            }

            $routes = array_map(static function (array $r) use ($stopsByRoute): array {
                $rid = (int) $r['id'];
                return [
                    'id' => $rid,
                    'route_name' => (string) ($r['route_name'] ?? ''),
                    'direction' => (string) ($r['direction'] ?? 'GMIT Campus Route'),
                    'stops' => $stopsByRoute[$rid] ?? [],
                ];
            }, $routeRows);

            $busRows = Database::queryRows(
                'SELECT id, bus_number, registration_number, model_name, status, bus_route FROM buses ORDER BY bus_number ASC'
            );
            $buses = array_map(static fn (array $b): array => [
                'id' => (int) $b['id'],
                'bus_number' => (string) ($b['bus_number'] ?? ''),
                'registration_number' => (string) ($b['registration_number'] ?? ''),
                'model_name' => (string) ($b['model_name'] ?? ''),
                'status' => (string) ($b['status'] ?? 'ACTIVE'),
                'bus_route' => $b['bus_route'] ?? null,
            ], $busRows);

            $schedRows = Database::queryRows('
                SELECT bs.id, bs.bus_id, bs.route_id, bs.shift_period, bs.shift_number, bs.is_active,
                       b.bus_number, b.registration_number, br.route_name
                FROM bus_schedules bs
                INNER JOIN buses b ON bs.bus_id = b.id
                INNER JOIN bus_routes br ON bs.route_id = br.id
                ORDER BY bs.shift_period ASC, bs.shift_number ASC, b.bus_number ASC
            ');

            $stRows = Database::queryRows("
                SELECT st.schedule_id, st.route_stop_id, rs.stop_order, rs.stop_name,
                       TIME_FORMAT(st.arrival_time, '%H:%i') AS arrival_time_24h,
                       TIME_FORMAT(st.arrival_time, '%h:%i %p') AS arrival_time_formatted
                FROM bus_schedule_stop_times st
                INNER JOIN route_stops rs ON st.route_stop_id = rs.id
                ORDER BY st.schedule_id ASC, rs.stop_order ASC
            ");

            $stBySched = [];
            foreach ($stRows as $st) {
                $sid = (int) $st['schedule_id'];
                $stBySched[$sid][] = [
                    'route_stop_id' => (int) $st['route_stop_id'],
                    'stop_order' => (int) $st['stop_order'],
                    'stop_name' => (string) ($st['stop_name'] ?? ''),
                    'arrival_time_24h' => (string) ($st['arrival_time_24h'] ?? ''),
                    'arrival_time_formatted' => (string) ($st['arrival_time_formatted'] ?? ''),
                ];
            }

            $schedules = array_map(static function (array $sc) use ($stBySched): array {
                $sid = (int) $sc['id'];
                $period = (string) ($sc['shift_period'] ?? 'MORNING');
                $snum = (int) ($sc['shift_number'] ?? 1);
                $isAct = $sc['is_active'] ?? 1;
                return [
                    'id' => $sid,
                    'bus_id' => (int) $sc['bus_id'],
                    'bus_number' => (string) ($sc['bus_number'] ?? ''),
                    'registration_number' => (string) ($sc['registration_number'] ?? ''),
                    'route_id' => (int) $sc['route_id'],
                    'route_name' => (string) ($sc['route_name'] ?? ''),
                    'shift_period' => $period,
                    'shift_number' => $snum,
                    'shift_label' => ($period === 'MORNING' ? 'Morning' : 'Evening') . " • Shift {$snum}",
                    'is_active' => $isAct === 1 || $isAct === true || (string) $isAct === '1' || strtolower((string) $isAct) === 'true',
                    'stop_times' => $stBySched[$sid] ?? [],
                ];
            }, $schedRows);

            ResponseUtils::json([
                'routes' => $routes,
                'buses' => $buses,
                'schedules' => $schedules,
            ]);
        }

        if ($method === 'POST' && ($subPath === '' || $subPath === '/')) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $data = ResponseUtils::readJsonBody(true);

            $busId = isset($data['bus_id']) && is_numeric($data['bus_id']) ? (int) $data['bus_id'] : null;
            $routeId = isset($data['route_id']) && is_numeric($data['route_id']) ? (int) $data['route_id'] : null;
            $shiftPeriod = strtoupper(trim((string) ($data['shift_period'] ?? '')));
            $shiftNumber = isset($data['shift_number']) && is_numeric($data['shift_number']) ? (int) $data['shift_number'] : null;
            $isActive = array_key_exists('is_active', $data)
                ? (($data['is_active'] === true || $data['is_active'] === 1 || (string) $data['is_active'] === '1') ? 1 : 0)
                : 1;
            $rawStopTimes = is_array($data['stop_times'] ?? null) ? $data['stop_times'] : [];

            if ($busId === null || $routeId === null || $shiftNumber === null) {
                ResponseUtils::error('bus_id, route_id, shift_period, and shift_number are required.');
            }
            if ($shiftPeriod !== 'MORNING' && $shiftPeriod !== 'EVENING') {
                ResponseUtils::error('shift_period must be MORNING or EVENING.');
            }
            $maxShift = $shiftPeriod === 'MORNING' ? 3 : 2;
            if ($shiftNumber < 1 || $shiftNumber > $maxShift) {
                ResponseUtils::error("shift_number for {$shiftPeriod} must be between 1 and {$maxShift}.");
            }

            $busRow = Database::queryOne('SELECT id, bus_number, bus_route FROM buses WHERE id = :id', ['id' => $busId]);
            if ($busRow === null) {
                ResponseUtils::error('Bus not found.', 404);
            }

            $routeRow = Database::queryOne('SELECT id, route_name FROM bus_routes WHERE id = :id', ['id' => $routeId]);
            if ($routeRow === null) {
                ResponseUtils::error('Route not found.', 404);
            }

            $dupRow = Database::queryOne(
                'SELECT id FROM bus_schedules WHERE bus_id = :bid AND shift_period = :sp AND shift_number = :sn',
                ['bid' => $busId, 'sp' => $shiftPeriod, 'sn' => $shiftNumber]
            );
            if ($dupRow !== null) {
                ResponseUtils::error(
                    "{$busRow['bus_number']} already has a configured schedule for {$shiftPeriod} Shift {$shiftNumber}. Edit or delete it instead.",
                    409
                );
            }

            $expectedStops = Database::queryRows(
                'SELECT id, stop_name FROM route_stops WHERE route_id = :rid ORDER BY stop_order ASC',
                ['rid' => $routeId]
            );
            if ($expectedStops === []) {
                ResponseUtils::error('Selected route has no stops configured.');
            }

            $stopTimeMap = [];
            foreach ($rawStopTimes as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $sid = isset($item['route_stop_id']) && is_numeric($item['route_stop_id']) ? (int) $item['route_stop_id'] : null;
                $normTime = self::normalizeSqlTime(isset($item['arrival_time']) ? (string) $item['arrival_time'] : null, $shiftPeriod);
                if ($sid !== null && $normTime !== null) {
                    $stopTimeMap[$sid] = $normTime;
                }
            }

            $timeExample = $shiftPeriod === 'EVENING' ? '04:15' : '07:15';
            foreach ($expectedStops as $stop) {
                $sid = (int) $stop['id'];
                if (!isset($stopTimeMap[$sid])) {
                    ResponseUtils::error("Please enter a valid arrival time (e.g. {$timeExample}) for stop \"{$stop['stop_name']}\".");
                }
            }

            Database::execute(
                'INSERT INTO bus_schedules (bus_id, route_id, shift_period, shift_number, is_active, created_by) '
                . 'VALUES (:bid, :rid, :sp, :sn, :act, :cb)',
                [
                    'bid' => $busId,
                    'rid' => $routeId,
                    'sp' => $shiftPeriod,
                    'sn' => $shiftNumber,
                    'act' => $isActive,
                    'cb' => $admin->id,
                ]
            );

            $inserted = Database::queryOne(
                'SELECT id FROM bus_schedules WHERE bus_id = :bid AND shift_period = :sp AND shift_number = :sn',
                ['bid' => $busId, 'sp' => $shiftPeriod, 'sn' => $shiftNumber]
            );
            $scheduleId = (int) $inserted['id'];

            foreach ($expectedStops as $stop) {
                $sid = (int) $stop['id'];
                Database::execute(
                    'INSERT INTO bus_schedule_stop_times (schedule_id, route_stop_id, arrival_time) '
                    . 'VALUES (:scid, :rsid, :at)',
                    ['scid' => $scheduleId, 'rsid' => $sid, 'at' => $stopTimeMap[$sid]]
                );
            }

            if (trim((string) ($busRow['bus_route'] ?? '')) === '') {
                Database::execute(
                    'UPDATE buses SET bus_route = :br, route_id = :rid WHERE id = :bid',
                    ['br' => $routeRow['route_name'], 'rid' => $routeId, 'bid' => $busId]
                );
            }

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'BUS_SCHEDULE_CREATED',
                entityType: 'BUS',
                entityId: $busId,
                userRole: $admin->role,
                moduleName: 'Bus Schedules',
                busRoute: (string) $routeRow['route_name'],
                details: "Created {$shiftPeriod} Shift {$shiftNumber} schedule for {$busRow['bus_number']} on {$routeRow['route_name']}.",
                newState: [
                    'schedule_id' => $scheduleId,
                    'bus_number' => $busRow['bus_number'],
                    'shift' => "{$shiftPeriod} Shift {$shiftNumber}",
                ]
            );

            ResponseUtils::json(['message' => 'Bus schedule saved successfully.', 'schedule_id' => $scheduleId], 201);
        }

        if ($method === 'PUT' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $scheduleId = (int) $m[1];

            $existing = Database::queryOne('SELECT * FROM bus_schedules WHERE id = :id', ['id' => $scheduleId]);
            if ($existing === null) {
                ResponseUtils::error('Schedule not found.', 404);
            }

            $data = ResponseUtils::readJsonBody(true);
            $busId = isset($data['bus_id']) && is_numeric($data['bus_id']) ? (int) $data['bus_id'] : (int) $existing['bus_id'];
            $routeId = isset($data['route_id']) && is_numeric($data['route_id']) ? (int) $data['route_id'] : (int) $existing['route_id'];
            $shiftPeriod = strtoupper(trim((string) ($data['shift_period'] ?? $existing['shift_period'])));
            $shiftNumber = isset($data['shift_number']) && is_numeric($data['shift_number'])
                ? (int) $data['shift_number']
                : (int) $existing['shift_number'];
            $isActive = array_key_exists('is_active', $data)
                ? (($data['is_active'] === true || $data['is_active'] === 1 || (string) $data['is_active'] === '1') ? 1 : 0)
                : (int) $existing['is_active'];

            if ($shiftPeriod !== 'MORNING' && $shiftPeriod !== 'EVENING') {
                ResponseUtils::error('shift_period must be MORNING or EVENING.');
            }
            $maxShift = $shiftPeriod === 'MORNING' ? 3 : 2;
            if ($shiftNumber < 1 || $shiftNumber > $maxShift) {
                ResponseUtils::error("shift_number for {$shiftPeriod} must be between 1 and {$maxShift}.");
            }

            $conflict = Database::queryOne(
                'SELECT id FROM bus_schedules WHERE bus_id = :bid AND shift_period = :sp AND shift_number = :sn AND id != :id',
                ['bid' => $busId, 'sp' => $shiftPeriod, 'sn' => $shiftNumber, 'id' => $scheduleId]
            );
            if ($conflict !== null) {
                ResponseUtils::error('Another schedule already exists for this bus and shift.', 409);
            }

            $routeRow = Database::queryOne('SELECT route_name FROM bus_routes WHERE id = :id', ['id' => $routeId]);
            if ($routeRow === null) {
                ResponseUtils::error('Route not found.', 404);
            }

            if (array_key_exists('stop_times', $data)) {
                $rawStopTimes = is_array($data['stop_times']) ? $data['stop_times'] : [];
                $expectedStops = Database::queryRows(
                    'SELECT id, stop_name FROM route_stops WHERE route_id = :rid ORDER BY stop_order ASC',
                    ['rid' => $routeId]
                );
                $stopTimeMap = [];
                foreach ($rawStopTimes as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $sid = isset($item['route_stop_id']) && is_numeric($item['route_stop_id']) ? (int) $item['route_stop_id'] : null;
                    $normTime = self::normalizeSqlTime(isset($item['arrival_time']) ? (string) $item['arrival_time'] : null, $shiftPeriod);
                    if ($sid !== null && $normTime !== null) {
                        $stopTimeMap[$sid] = $normTime;
                    }
                }
                $timeExample = $shiftPeriod === 'EVENING' ? '04:15' : '07:15';
                foreach ($expectedStops as $stop) {
                    $sid = (int) $stop['id'];
                    if (!isset($stopTimeMap[$sid])) {
                        ResponseUtils::error("Please enter a valid arrival time (e.g. {$timeExample}) for stop \"{$stop['stop_name']}\".");
                    }
                }

                Database::execute('DELETE FROM bus_schedule_stop_times WHERE schedule_id = :id', ['id' => $scheduleId]);
                foreach ($expectedStops as $stop) {
                    $sid = (int) $stop['id'];
                    Database::execute(
                        'INSERT INTO bus_schedule_stop_times (schedule_id, route_stop_id, arrival_time) VALUES (:scid, :rsid, :at)',
                        ['scid' => $scheduleId, 'rsid' => $sid, 'at' => $stopTimeMap[$sid]]
                    );
                }
            }

            $prevActive = (int) ($existing['is_active'] ?? 1);
            Database::execute(
                'UPDATE bus_schedules SET bus_id = :bid, route_id = :rid, shift_period = :sp, shift_number = :sn, is_active = :act WHERE id = :id',
                [
                    'bid' => $busId,
                    'rid' => $routeId,
                    'sp' => $shiftPeriod,
                    'sn' => $shiftNumber,
                    'act' => $isActive,
                    'id' => $scheduleId,
                ]
            );

            $statusOnlyToggle = !array_key_exists('stop_times', $data) && $isActive !== $prevActive;
            $actionName = $statusOnlyToggle
                ? ($isActive === 1 ? 'BUS_SCHEDULE_ACTIVATED' : 'BUS_SCHEDULE_DEACTIVATED')
                : 'BUS_SCHEDULE_UPDATED';

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: $actionName,
                entityType: 'BUS',
                entityId: $busId,
                userRole: $admin->role,
                moduleName: 'Bus Schedules',
                busRoute: (string) $routeRow['route_name'],
                details: $statusOnlyToggle
                    ? ($isActive === 1 ? 'Activated' : 'Deactivated') . " schedule #{$scheduleId} ({$shiftPeriod} Shift {$shiftNumber} on {$routeRow['route_name']})."
                    : "Updated schedule #{$scheduleId} ({$shiftPeriod} Shift {$shiftNumber} on {$routeRow['route_name']})."
            );

            ResponseUtils::json([
                'message' => $statusOnlyToggle
                    ? ($isActive === 1 ? 'Route schedule activated.' : 'Route schedule deactivated.')
                    : 'Schedule updated successfully.',
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $scheduleId = (int) $m[1];

            $existing = Database::queryOne(
                'SELECT bs.*, br.route_name, b.bus_number FROM bus_schedules bs '
                . 'LEFT JOIN bus_routes br ON bs.route_id = br.id '
                . 'LEFT JOIN buses b ON bs.bus_id = b.id '
                . 'WHERE bs.id = :id',
                ['id' => $scheduleId]
            );
            if ($existing === null) {
                ResponseUtils::error('Schedule not found.', 404);
            }

            Database::execute('DELETE FROM bus_schedules WHERE id = :id', ['id' => $scheduleId]);

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'BUS_SCHEDULE_DELETED',
                entityType: 'BUS',
                entityId: (int) ($existing['bus_id'] ?? 0),
                userRole: $admin->role,
                moduleName: 'Bus Schedules',
                busRoute: isset($existing['route_name']) ? (string) $existing['route_name'] : null,
                details: "Deleted {$existing['shift_period']} Shift {$existing['shift_number']} schedule for {$existing['bus_number']}."
            );

            ResponseUtils::json(['message' => 'Schedule deleted successfully.']);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
