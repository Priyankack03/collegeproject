<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\UserModel;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class StudentRoutes
{
    private const DAY_NAMES = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    private const MONTH_ABBR = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** @return array<string, string> */
    private static function istTodayInfo(): array
    {
        $nowIst = DateUtils::nowIst();
        $dateLabel = sprintf('%02d %s %d', (int) $nowIst->format('j'), self::MONTH_ABBR[(int) $nowIst->format('n')], (int) $nowIst->format('Y'));
        $dayName = self::DAY_NAMES[(int) $nowIst->format('N')];
        $time24 = $nowIst->format('H:i:s');
        $time12 = $nowIst->format('h:i A');

        return [
            'date_label' => $dateLabel,
            'day_name' => $dayName,
            'full_date_label' => "{$dayName}, {$dateLabel}",
            'current_time_24h' => $time24,
            'current_time_ist' => $time12,
        ];
    }

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'POST' && $subPath === '/login') {
            $data = ResponseUtils::readJsonBody(true);
            $identifier = trim((string) ($data['identifier'] ?? ''));
            $password = (string) ($data['password'] ?? '');

            if ($identifier === '' || $password === '') {
                ResponseUtils::error('Student username/email and password are required.', 400);
            }

            $userRow = Database::queryOne(
                'SELECT * FROM users WHERE username = :id OR email = :id_lower',
                ['id' => $identifier, 'id_lower' => strtolower($identifier)]
            );
            if ($userRow === null) {
                ResponseUtils::error('Invalid student credentials.', 401);
            }

            $userModel = UserModel::fromMap($userRow);
            if ($userModel->role !== 'STUDENT') {
                ResponseUtils::error(
                    "Access denied. Non-student accounts ({$userModel->role}) must sign in using the main Admin / Driver / Bunk login tabs.",
                    403
                );
            }

            $passwordHash = isset($userRow['password_hash']) ? (string) $userRow['password_hash'] : null;
            if (!AuthHelpers::checkPassword($password, $passwordHash, $userModel->username, $userModel->role)) {
                ResponseUtils::error('Invalid student credentials.', 401);
            }

            if (!$userModel->isActive) {
                ResponseUtils::error('Student account has been deactivated. Please contact Administrator.', 403);
            }

            Database::execute(
                'INSERT IGNORE INTO student_profiles (user_id, selected_stop_name) VALUES (:uid, NULL)',
                ['uid' => $userModel->id]
            );
            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $userModel->id]
            );

            $token = AuthHelpers::generateAccessToken($userModel->id, $userModel->username, $userModel->role);

            AuthHelpers::logAuditAction(
                userId: $userModel->id,
                action: 'STUDENT_LOGIN',
                entityType: 'USER',
                entityId: $userModel->id,
                userRole: $userModel->role,
                moduleName: 'Student Portal',
                details: "Student {$userModel->username} ({$userModel->fullName}) signed into Student Portal."
            );

            ResponseUtils::json([
                'message' => 'Student authentication successful.',
                'access_token' => $token,
                'user' => $userModel->toDict(),
                'selected_stop_name' => $profileRow['selected_stop_name'] ?? null,
                'today' => self::istTodayInfo(),
                'policies' => ['role' => $userModel->role],
            ]);
        }

        if ($method === 'GET' && $subPath === '/me') {
            $student = AuthMiddleware::requireRole(['STUDENT']);

            Database::execute(
                'INSERT IGNORE INTO student_profiles (user_id, selected_stop_name) VALUES (:uid, NULL)',
                ['uid' => $student->id]
            );
            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id AND is_active = 1', ['id' => $student->id]);
            if ($userRow === null) {
                ResponseUtils::error('Student account not found or inactive.', 404);
            }

            ResponseUtils::json([
                'user' => UserModel::fromMap($userRow)->toDict(),
                'selected_stop_name' => $profileRow['selected_stop_name'] ?? null,
                'today' => self::istTodayInfo(),
            ]);
        }

        if ($method === 'GET' && $subPath === '/stops') {
            $student = AuthMiddleware::requireRole(['STUDENT']);
            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );

            $rows = Database::queryRows("
                SELECT rs.stop_name,
                       GROUP_CONCAT(DISTINCT br.route_name ORDER BY br.id SEPARATOR ' | ') AS routes_list,
                       COUNT(DISTINCT br.id) AS route_count
                FROM route_stops rs
                INNER JOIN bus_routes br ON rs.route_id = br.id AND br.is_active = 1
                GROUP BY rs.stop_name
                ORDER BY rs.stop_name ASC
            ");

            $stops = array_map(static fn (array $r): array => [
                'stop_name' => (string) ($r['stop_name'] ?? ''),
                'routes_summary' => (string) ($r['routes_list'] ?? ''),
                'route_count' => (int) ($r['route_count'] ?? 0),
            ], $rows);

            ResponseUtils::json([
                'selected_stop_name' => $profileRow['selected_stop_name'] ?? null,
                'stops' => $stops,
            ]);
        }

        if ($method === 'PUT' && $subPath === '/pickup-stop') {
            $student = AuthMiddleware::requireRole(['STUDENT']);
            $data = ResponseUtils::readJsonBody(true);

            $rawStop = trim((string) ($data['stop_name'] ?? ''));
            if ($rawStop === '') {
                ResponseUtils::error('stop_name is required.', 400);
            }

            $validStop = Database::queryOne(
                'SELECT rs.stop_name FROM route_stops rs '
                . 'INNER JOIN bus_routes br ON rs.route_id = br.id AND br.is_active = 1 '
                . 'WHERE LOWER(TRIM(rs.stop_name)) = LOWER(:sn) LIMIT 1',
                ['sn' => $rawStop]
            );
            if ($validStop === null) {
                ResponseUtils::error('Selected pickup stop does not exist in configured routes.', 400);
            }
            $canonicalStopName = (string) $validStop['stop_name'];

            $prevRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $prevStop = isset($prevRow['selected_stop_name']) ? (string) $prevRow['selected_stop_name'] : null;

            Database::execute(
                'INSERT INTO student_profiles (user_id, selected_stop_name) '
                . 'VALUES (:uid, :sn) '
                . 'ON DUPLICATE KEY UPDATE selected_stop_name = VALUES(selected_stop_name)',
                ['uid' => $student->id, 'sn' => $canonicalStopName]
            );

            AuthHelpers::logAuditAction(
                userId: $student->id,
                action: 'STUDENT_PICKUP_STOP_UPDATED',
                entityType: 'USER',
                entityId: $student->id,
                userRole: $student->role,
                moduleName: 'Student Portal',
                details: "Student {$student->username} updated pickup stop to '{$canonicalStopName}'.",
                previousState: ['selected_stop_name' => $prevStop],
                newState: ['selected_stop_name' => $canonicalStopName]
            );

            ResponseUtils::json([
                'message' => "Pickup stop updated to {$canonicalStopName}.",
                'selected_stop_name' => $canonicalStopName,
            ]);
        }

        if ($method === 'GET' && $subPath === '/schedules') {
            $student = AuthMiddleware::requireRole(['STUDENT']);

            $shiftPeriod = strtoupper(trim((string) ($_GET['shift_period'] ?? 'MORNING')));
            if ($shiftPeriod !== 'MORNING' && $shiftPeriod !== 'EVENING') {
                ResponseUtils::error('shift_period must be MORNING or EVENING.', 400);
            }
            $maxShift = $shiftPeriod === 'MORNING' ? 3 : 2;
            $rawShiftParam = isset($_GET['shift_number']) ? strtolower(trim((string) $_GET['shift_number'])) : null;
            $shiftNumber = null;
            if ($rawShiftParam !== null && $rawShiftParam !== '' && $rawShiftParam !== 'all' && $rawShiftParam !== '0') {
                if (!ctype_digit($rawShiftParam)) {
                    ResponseUtils::error("shift_number for {$shiftPeriod} must be between 1 and {$maxShift}.", 400);
                }
                $shiftNumber = (int) $rawShiftParam;
                if ($shiftNumber < 1 || $shiftNumber > $maxShift) {
                    ResponseUtils::error("shift_number for {$shiftPeriod} must be between 1 and {$maxShift}.", 400);
                }
            }

            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $queryStop = isset($_GET['stop_name']) ? trim((string) $_GET['stop_name']) : null;
            $selectedStop = ($queryStop !== null && $queryStop !== '')
                ? $queryStop
                : ($profileRow['selected_stop_name'] ?? null);

            $today = self::istTodayInfo();
            $current24h = $today['current_time_24h'];

            if ($selectedStop === null || trim((string) $selectedStop) === '') {
                ResponseUtils::json([
                    'selected_stop_name' => null,
                    'shift_period' => $shiftPeriod,
                    'shift_number' => $shiftNumber,
                    'today' => $today,
                    'buses' => [],
                ]);
            }

            $shiftClause = $shiftNumber !== null ? 'AND bs.shift_number = :snum' : '';
            $params = [
                'sn' => $selectedStop,
                'sp' => $shiftPeriod,
            ];
            if ($shiftNumber !== null) {
                $params['snum'] = $shiftNumber;
            }

            $rows = Database::queryRows("
                SELECT bs.id AS schedule_id,
                       bs.shift_period,
                       bs.shift_number,
                       b.id AS bus_id,
                       b.bus_number,
                       b.registration_number,
                       b.model_name,
                       drv.full_name AS driver_name,
                       br.id AS route_id,
                       br.route_name,
                       br.direction,
                       rs.id AS route_stop_id,
                       rs.stop_order,
                       rs.stop_name,
                       TIME_FORMAT(st.arrival_time, '%H:%i:%s') AS arrival_time_24h,
                       TIME_FORMAT(st.arrival_time, '%h:%i %p') AS arrival_time_formatted,
                       (SELECT COUNT(*) FROM route_stops rs_all WHERE rs_all.route_id = br.id) AS total_stops,
                       (SELECT rs_first.stop_name FROM route_stops rs_first WHERE rs_first.route_id = br.id ORDER BY rs_first.stop_order ASC LIMIT 1) AS start_stop,
                       (SELECT rs_last.stop_name FROM route_stops rs_last WHERE rs_last.route_id = br.id ORDER BY rs_last.stop_order DESC LIMIT 1) AS end_stop
                FROM bus_schedules bs
                INNER JOIN buses b ON bs.bus_id = b.id AND b.status = 'ACTIVE'
                LEFT JOIN users drv ON b.assigned_driver_id = drv.id
                INNER JOIN bus_routes br ON bs.route_id = br.id AND br.is_active = 1
                INNER JOIN route_stops rs ON rs.route_id = br.id AND LOWER(TRIM(rs.stop_name)) = LOWER(TRIM(:sn))
                INNER JOIN bus_schedule_stop_times st ON st.schedule_id = bs.id AND st.route_stop_id = rs.id
                WHERE bs.is_active = 1
                  AND bs.shift_period = :sp
                  {$shiftClause}
                ORDER BY st.arrival_time ASC, bs.shift_number ASC, rs.stop_order ASC, bs.id ASC
            ", $params);

            $seenScheduleIds = [];
            $seenBusIds = [];
            $buses = [];
            $assignedNextBus = false;

            foreach ($rows as $r) {
                $schedId = (int) $r['schedule_id'];
                if (isset($seenScheduleIds[$schedId])) {
                    continue;
                }
                $seenScheduleIds[$schedId] = true;
                $busId = (int) $r['bus_id'];
                $seenBusIds[$busId] = true;

                $snum = (int) ($r['shift_number'] ?? 1);
                $arr24 = (string) ($r['arrival_time_24h'] ?? '00:00:00');
                $isUpcoming = strcmp($arr24, $current24h) >= 0;
                $isNextBus = false;
                if ($isUpcoming && !$assignedNextBus) {
                    $isNextBus = true;
                    $assignedNextBus = true;
                }

                $buses[] = [
                    'schedule_id' => $schedId,
                    'bus_id' => $busId,
                    'bus_number' => (string) ($r['bus_number'] ?? ''),
                    'registration_number' => (string) ($r['registration_number'] ?? ''),
                    'model_name' => (string) ($r['model_name'] ?? ''),
                    'driver_name' => $r['driver_name'] ?? null,
                    'route_id' => (int) $r['route_id'],
                    'route_name' => (string) ($r['route_name'] ?? ''),
                    'direction' => (string) ($r['direction'] ?? 'GMIT Campus Route'),
                    'start_stop' => (string) ($r['start_stop'] ?? ''),
                    'end_stop' => (string) ($r['end_stop'] ?? ''),
                    'total_stops' => (int) ($r['total_stops'] ?? 0),
                    'shift_period' => $shiftPeriod,
                    'shift_number' => $snum,
                    'shift_label' => ($shiftPeriod === 'MORNING' ? 'Morning' : 'Evening') . " • Shift {$snum}",
                    'pickup_stop_name' => (string) ($r['stop_name'] ?? $selectedStop),
                    'pickup_stop_order' => (int) ($r['stop_order'] ?? 0),
                    'scheduled_arrival' => (string) ($r['arrival_time_formatted'] ?? ''),
                    'scheduled_arrival_24h' => $arr24,
                    'schedule_type' => 'FIXED TIMETABLE',
                    'is_upcoming' => $isUpcoming,
                    'is_next_bus' => $isNextBus,
                ];
            }

            if ($shiftPeriod === 'MORNING' && ($shiftNumber === null || $shiftNumber === 1)) {
                $fleetRows = Database::queryRows("
                    SELECT b.id AS bus_id,
                           b.bus_number,
                           b.registration_number,
                           b.model_name,
                           drv.full_name AS driver_name,
                           br.id AS route_id,
                           br.route_name,
                           br.direction,
                           rs.stop_order,
                           rs.stop_name,
                           TIME_FORMAT(rs.default_arrival_time, '%H:%i:%s') AS default_time_24h,
                           TIME_FORMAT(rs.default_arrival_time, '%h:%i %p') AS default_time_formatted,
                           (SELECT COUNT(*) FROM route_stops rs_all WHERE rs_all.route_id = br.id) AS total_stops,
                           (SELECT rs_first.stop_name FROM route_stops rs_first WHERE rs_first.route_id = br.id ORDER BY rs_first.stop_order ASC LIMIT 1) AS start_stop,
                           (SELECT rs_last.stop_name FROM route_stops rs_last WHERE rs_last.route_id = br.id ORDER BY rs_last.stop_order DESC LIMIT 1) AS end_stop
                    FROM buses b
                    LEFT JOIN users drv ON b.assigned_driver_id = drv.id
                    INNER JOIN bus_routes br ON br.is_active = 1
                      AND (b.route_id = br.id OR (b.route_id IS NULL AND LOWER(TRIM(b.bus_route)) = LOWER(TRIM(br.route_name))))
                    INNER JOIN route_stops rs ON rs.route_id = br.id AND LOWER(TRIM(rs.stop_name)) = LOWER(TRIM(:sn))
                    WHERE b.status = 'ACTIVE'
                      AND NOT EXISTS (
                        SELECT 1 FROM bus_schedules bs_any
                        WHERE bs_any.bus_id = b.id AND bs_any.shift_period = 'MORNING' AND bs_any.shift_number = 1
                      )
                    ORDER BY b.bus_number ASC, rs.stop_order ASC
                ", ['sn' => $selectedStop]);

                foreach ($fleetRows as $r) {
                    $busId = (int) $r['bus_id'];
                    if (isset($seenBusIds[$busId])) {
                        continue;
                    }
                    $seenBusIds[$busId] = true;

                    $def24 = (string) ($r['default_time_24h'] ?? '');
                    $defFormatted = (string) ($r['default_time_formatted'] ?? '');
                    $hasDef = $def24 !== '';
                    $isUpcoming = $hasDef && strcmp($def24, $current24h) >= 0;
                    $isNextBus = false;
                    if ($isUpcoming && !$assignedNextBus) {
                        $isNextBus = true;
                        $assignedNextBus = true;
                    }

                    $buses[] = [
                        'schedule_id' => 0,
                        'bus_id' => $busId,
                        'bus_number' => (string) ($r['bus_number'] ?? ''),
                        'registration_number' => (string) ($r['registration_number'] ?? ''),
                        'model_name' => (string) ($r['model_name'] ?? ''),
                        'driver_name' => $r['driver_name'] ?? null,
                        'route_id' => (int) $r['route_id'],
                        'route_name' => (string) ($r['route_name'] ?? ''),
                        'direction' => (string) ($r['direction'] ?? 'GMIT Campus Route'),
                        'start_stop' => (string) ($r['start_stop'] ?? ''),
                        'end_stop' => (string) ($r['end_stop'] ?? ''),
                        'total_stops' => (int) ($r['total_stops'] ?? 0),
                        'shift_period' => 'MORNING',
                        'shift_number' => 1,
                        'shift_label' => 'Assigned Route',
                        'pickup_stop_name' => (string) ($r['stop_name'] ?? $selectedStop),
                        'pickup_stop_order' => (int) ($r['stop_order'] ?? 0),
                        'scheduled_arrival' => $hasDef ? $defFormatted : 'Assigned Route',
                        'scheduled_arrival_24h' => $hasDef ? $def24 : '99:99:99',
                        'schedule_type' => 'ASSIGNED ROUTE',
                        'is_upcoming' => $isUpcoming,
                        'is_next_bus' => $isNextBus,
                    ];
                }
            }

            ResponseUtils::json([
                'selected_stop_name' => $selectedStop,
                'shift_period' => $shiftPeriod,
                'shift_number' => $shiftNumber,
                'today' => $today,
                'buses' => $buses,
            ]);
        }

        if ($method === 'GET' && preg_match('#^/schedules/bus/(\d+)$#', $subPath, $m) === 1) {
            $student = AuthMiddleware::requireRole(['STUDENT']);
            $bid = (int) $m[1];

            $busRow = Database::queryOne("
                SELECT b.id AS bus_id,
                       b.bus_number,
                       b.registration_number,
                       b.model_name,
                       drv.full_name AS driver_name,
                       br.id AS route_id,
                       br.route_name,
                       br.direction
                FROM buses b
                LEFT JOIN users drv ON b.assigned_driver_id = drv.id
                INNER JOIN bus_routes br ON br.is_active = 1
                  AND (b.route_id = br.id OR (b.route_id IS NULL AND LOWER(TRIM(b.bus_route)) = LOWER(TRIM(br.route_name))))
                WHERE b.id = :bid AND b.status = 'ACTIVE'
            ", ['bid' => $bid]);

            if ($busRow === null) {
                ResponseUtils::error('Assigned bus route not found.', 404);
            }

            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $selectedStop = strtolower(trim((string) ($profileRow['selected_stop_name'] ?? '')));

            $stopRows = Database::queryRows("
                SELECT rs.id AS route_stop_id,
                       rs.stop_order,
                       rs.stop_name,
                       TIME_FORMAT(rs.default_arrival_time, '%H:%i:%s') AS arrival_time_24h,
                       TIME_FORMAT(rs.default_arrival_time, '%h:%i %p') AS arrival_time_formatted
                FROM route_stops rs
                WHERE rs.route_id = :rid
                ORDER BY rs.stop_order ASC
            ", ['rid' => (int) $busRow['route_id']]);

            $stops = [];
            $totalStops = count($stopRows);
            foreach ($stopRows as $i => $sr) {
                $stopName = (string) ($sr['stop_name'] ?? '');
                $stops[] = [
                    'route_stop_id' => (int) $sr['route_stop_id'],
                    'stop_order' => (int) $sr['stop_order'],
                    'stop_name' => $stopName,
                    'scheduled_arrival' => (string) ($sr['arrival_time_formatted'] ?? ''),
                    'scheduled_arrival_24h' => (string) ($sr['arrival_time_24h'] ?? ''),
                    'is_student_pickup' => $selectedStop !== '' && strtolower(trim($stopName)) === $selectedStop,
                    'is_start' => $i === 0,
                    'is_end' => $i === ($totalStops - 1),
                ];
            }

            ResponseUtils::json([
                'schedule' => [
                    'schedule_id' => 0,
                    'bus_id' => $bid,
                    'bus_number' => (string) ($busRow['bus_number'] ?? ''),
                    'registration_number' => (string) ($busRow['registration_number'] ?? ''),
                    'model_name' => (string) ($busRow['model_name'] ?? ''),
                    'driver_name' => $busRow['driver_name'] ?? null,
                    'route_id' => (int) $busRow['route_id'],
                    'route_name' => (string) ($busRow['route_name'] ?? ''),
                    'direction' => (string) ($busRow['direction'] ?? 'GMIT Campus Route'),
                    'shift_period' => 'MORNING',
                    'shift_number' => 1,
                    'shift_label' => 'Assigned Route',
                    'schedule_type' => 'ASSIGNED ROUTE',
                ],
                'selected_stop_name' => $profileRow['selected_stop_name'] ?? null,
                'today' => self::istTodayInfo(),
                'stops' => $stops,
            ]);
        }

        if ($method === 'GET' && preg_match('#^/schedules/(\d+)$#', $subPath, $m) === 1) {
            $student = AuthMiddleware::requireRole(['STUDENT']);
            $scheduleId = (int) $m[1];

            $schedRow = Database::queryOne('
                SELECT bs.id AS schedule_id,
                       bs.shift_period,
                       bs.shift_number,
                       b.id AS bus_id,
                       b.bus_number,
                       b.registration_number,
                       b.model_name,
                       drv.full_name AS driver_name,
                       br.id AS route_id,
                       br.route_name,
                       br.direction
                FROM bus_schedules bs
                INNER JOIN buses b ON bs.bus_id = b.id
                LEFT JOIN users drv ON b.assigned_driver_id = drv.id
                INNER JOIN bus_routes br ON bs.route_id = br.id
                WHERE bs.id = :sid AND bs.is_active = 1
            ', ['sid' => $scheduleId]);

            if ($schedRow === null) {
                ResponseUtils::error('Bus schedule not found.', 404);
            }

            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $selectedStop = strtolower(trim((string) ($profileRow['selected_stop_name'] ?? '')));

            $stopRows = Database::queryRows("
                SELECT rs.id AS route_stop_id,
                       rs.stop_order,
                       rs.stop_name,
                       TIME_FORMAT(st.arrival_time, '%H:%i:%s') AS arrival_time_24h,
                       TIME_FORMAT(st.arrival_time, '%h:%i %p') AS arrival_time_formatted
                FROM route_stops rs
                INNER JOIN bus_schedule_stop_times st
                  ON st.route_stop_id = rs.id AND st.schedule_id = :sid
                WHERE rs.route_id = :rid
                ORDER BY rs.stop_order ASC
            ", [
                'sid' => $scheduleId,
                'rid' => (int) $schedRow['route_id'],
            ]);

            $stops = [];
            $totalStops = count($stopRows);
            foreach ($stopRows as $i => $sr) {
                $stopName = (string) ($sr['stop_name'] ?? '');
                $stops[] = [
                    'route_stop_id' => (int) $sr['route_stop_id'],
                    'stop_order' => (int) $sr['stop_order'],
                    'stop_name' => $stopName,
                    'scheduled_arrival' => (string) ($sr['arrival_time_formatted'] ?? ''),
                    'scheduled_arrival_24h' => (string) ($sr['arrival_time_24h'] ?? ''),
                    'is_student_pickup' => $selectedStop !== '' && strtolower(trim($stopName)) === $selectedStop,
                    'is_start' => $i === 0,
                    'is_end' => $i === ($totalStops - 1),
                ];
            }

            $period = (string) ($schedRow['shift_period'] ?? 'MORNING');
            $snum = (int) ($schedRow['shift_number'] ?? 1);

            ResponseUtils::json([
                'schedule' => [
                    'schedule_id' => $scheduleId,
                    'bus_id' => (int) $schedRow['bus_id'],
                    'bus_number' => (string) ($schedRow['bus_number'] ?? ''),
                    'registration_number' => (string) ($schedRow['registration_number'] ?? ''),
                    'model_name' => (string) ($schedRow['model_name'] ?? ''),
                    'driver_name' => $schedRow['driver_name'] ?? null,
                    'route_id' => (int) $schedRow['route_id'],
                    'route_name' => (string) ($schedRow['route_name'] ?? ''),
                    'direction' => (string) ($schedRow['direction'] ?? 'GMIT Campus Route'),
                    'shift_period' => $period,
                    'shift_number' => $snum,
                    'shift_label' => ($period === 'MORNING' ? 'Morning' : 'Evening') . " • Shift {$snum}",
                    'schedule_type' => 'FIXED TIMETABLE',
                ],
                'selected_stop_name' => $profileRow['selected_stop_name'] ?? null,
                'today' => self::istTodayInfo(),
                'stops' => $stops,
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
