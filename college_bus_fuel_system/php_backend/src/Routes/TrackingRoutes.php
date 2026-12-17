<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\BusModel;
use App\Services\TrackingSchemaService;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class TrackingRoutes
{
    public const STALE_THRESHOLD_SECONDS = 45;

    /**
     * @param array<string, mixed>|null $trip
     * @return array<string, mixed>|null
     */
    private static function serializeTrip(?array $trip): ?array
    {
        if ($trip === null) {
            return null;
        }

        $statusInfo = self::evaluateTripStatus($trip);

        return [
            'id' => (int) $trip['id'],
            'trip_id' => (int) $trip['id'],
            'bus_id' => (int) $trip['bus_id'],
            'bus_number' => $trip['bus_number'] ?? null,
            'driver_id' => (int) $trip['driver_id'],
            'driver_name' => $trip['driver_name'] ?? null,
            'route_id' => isset($trip['route_id']) ? (int) $trip['route_id'] : null,
            'route_name' => $trip['route_name'] ?? null,
            'schedule_id' => isset($trip['schedule_id']) ? (int) $trip['schedule_id'] : null,
            'status' => strtoupper((string) ($trip['status'] ?? 'ACTIVE')),
            'tracking_status' => $statusInfo['tracking_status'],
            'seconds_since_update' => $statusInfo['seconds_since_update'],
            'latitude' => isset($trip['latitude']) ? (float) $trip['latitude'] : null,
            'longitude' => isset($trip['longitude']) ? (float) $trip['longitude'] : null,
            'accuracy_meters' => isset($trip['accuracy_meters']) ? (float) $trip['accuracy_meters'] : null,
            'speed_mps' => isset($trip['speed_mps']) ? (float) $trip['speed_mps'] : null,
            'heading' => isset($trip['heading']) ? (float) $trip['heading'] : null,
            'location_updated_at' => DateUtils::formatIsoUtc($trip['location_updated_at'] ?? null),
            'location_updated_at_ist' => DateUtils::formatIstDateTime($trip['location_updated_at'] ?? null),
            'started_at' => DateUtils::formatIsoUtc($trip['started_at'] ?? null),
            'started_at_ist' => DateUtils::formatIstDateTime($trip['started_at'] ?? null),
            'ended_at' => DateUtils::formatIsoUtc($trip['ended_at'] ?? null),
            'ended_at_ist' => DateUtils::formatIstDateTime($trip['ended_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed>|null $trip
     * @return array{tracking_status: string, seconds_since_update: ?int}
     */
    private static function evaluateTripStatus(?array $trip): array
    {
        if ($trip === null) {
            return ['tracking_status' => 'LOCATION_UNAVAILABLE', 'seconds_since_update' => null];
        }

        $tripState = strtoupper((string) ($trip['status'] ?? ''));
        if ($tripState === 'ENDED') {
            return ['tracking_status' => 'TRIP_ENDED', 'seconds_since_update' => null];
        }

        $hasCoords = isset($trip['latitude'], $trip['longitude']);
        $updatedDt = DateUtils::parseDate($trip['location_updated_at'] ?? null);
        if (!$hasCoords || $updatedDt === null) {
            return ['tracking_status' => 'LOCATION_UNAVAILABLE', 'seconds_since_update' => null];
        }

        $nowUtc = DateUtils::nowUtc();
        $age = max(0, $nowUtc->getTimestamp() - $updatedDt->getTimestamp());
        if ($age > self::STALE_THRESHOLD_SECONDS) {
            return ['tracking_status' => 'OFFLINE', 'seconds_since_update' => $age];
        }

        return ['tracking_status' => 'LIVE', 'seconds_since_update' => $age];
    }

    /** @return array<string, mixed>|null */
    private static function fetchTripById(int $tripId): ?array
    {
        return Database::queryOne(
            'SELECT t.*, b.bus_number, drv.full_name AS driver_name, br.route_name '
            . 'FROM bus_trips t '
            . 'LEFT JOIN buses b ON t.bus_id = b.id '
            . 'LEFT JOIN users drv ON t.driver_id = drv.id '
            . 'LEFT JOIN bus_routes br ON t.route_id = br.id '
            . 'WHERE t.id = :id',
            ['id' => $tripId]
        );
    }

    /** @return array<string, mixed>|null */
    private static function findAssignedBusForDriver(int $driverId): ?array
    {
        return Database::queryOne(
            "SELECT b.*, u.full_name AS assigned_driver_name "
            . "FROM buses b "
            . "LEFT JOIN users u ON b.assigned_driver_id = u.id "
            . "WHERE b.assigned_driver_id = :did AND b.status = 'ACTIVE' "
            . "ORDER BY b.id ASC LIMIT 1",
            ['did' => $driverId]
        );
    }

    /** @return list<array<string, mixed>> */
    private static function findAuthorizedBusesForStop(string $selectedStop): array
    {
        if (trim($selectedStop) === '') {
            return [];
        }

        return Database::queryRows("
            SELECT DISTINCT
                   b.id AS bus_id,
                   b.bus_number,
                   b.registration_number,
                   b.model_name,
                   drv.full_name AS driver_name,
                   br.id AS route_id,
                   br.route_name,
                   br.direction,
                   rs.stop_name AS pickup_stop_name,
                   rs.stop_order AS pickup_stop_order
            FROM buses b
            LEFT JOIN users drv ON b.assigned_driver_id = drv.id
            INNER JOIN bus_routes br ON br.is_active = 1
              AND (b.route_id = br.id OR (b.route_id IS NULL AND LOWER(TRIM(b.bus_route)) = LOWER(TRIM(br.route_name))))
            INNER JOIN route_stops rs ON rs.route_id = br.id
              AND LOWER(TRIM(rs.stop_name)) = LOWER(TRIM(:sn))
            WHERE b.status = 'ACTIVE'
            ORDER BY b.bus_number ASC
        ", ['sn' => $selectedStop]);
    }

    public static function dispatch(string $method, string $subPath): void
    {
        TrackingSchemaService::ensureInitialized();

        // 1. Driver Status & Active Trip
        if ($method === 'GET' && $subPath === '/driver/status') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $busRow = self::findAssignedBusForDriver($driver->id);
            $busModel = $busRow !== null ? BusModel::fromMap($busRow) : null;

            $activeTripRow = Database::queryOne(
                "SELECT t.*, b.bus_number, drv.full_name AS driver_name, br.route_name "
                . "FROM bus_trips t "
                . "LEFT JOIN buses b ON t.bus_id = b.id "
                . "LEFT JOIN users drv ON t.driver_id = drv.id "
                . "LEFT JOIN bus_routes br ON t.route_id = br.id "
                . "WHERE t.driver_id = :did AND t.status = 'ACTIVE' "
                . "ORDER BY t.id DESC LIMIT 1",
                ['did' => $driver->id]
            );

            $latestTripRow = $activeTripRow ?? Database::queryOne(
                "SELECT t.*, b.bus_number, drv.full_name AS driver_name, br.route_name "
                . "FROM bus_trips t "
                . "LEFT JOIN buses b ON t.bus_id = b.id "
                . "LEFT JOIN users drv ON t.driver_id = drv.id "
                . "LEFT JOIN bus_routes br ON t.route_id = br.id "
                . "WHERE t.driver_id = :did "
                . "ORDER BY t.id DESC LIMIT 1",
                ['did' => $driver->id]
            );

            ResponseUtils::json([
                'bus' => $busModel?->toDict(),
                'active_trip' => self::serializeTrip($activeTripRow),
                'latest_trip' => self::serializeTrip($latestTripRow),
            ]);
        }

        // 2. Driver Explicitly Starts Trip
        if ($method === 'POST' && $subPath === '/driver/start-trip') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $data = ResponseUtils::readJsonBody(false);

            $busRow = self::findAssignedBusForDriver($driver->id);
            if ($busRow === null) {
                ResponseUtils::error('No active bus is assigned to your driver profile.', 404);
            }

            $assignedBusId = (int) $busRow['id'];
            if (isset($data['bus_id']) && (int) $data['bus_id'] > 0 && (int) $data['bus_id'] !== $assignedBusId) {
                ResponseUtils::error('You are only authorized to start trips for your assigned bus.', 403);
            }

            $existingActive = Database::queryOne(
                "SELECT * FROM bus_trips WHERE driver_id = :did AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1",
                ['did' => $driver->id]
            );
            if ($existingActive !== null) {
                if ((int) $existingActive['bus_id'] !== $assignedBusId) {
                    ResponseUtils::error('You already have an active trip on another bus. End it before starting a new trip.', 409);
                }
                $trip = self::fetchTripById((int) $existingActive['id']);
                ResponseUtils::json([
                    'message' => 'Active bus trip resumed.',
                    'trip' => self::serializeTrip($trip),
                ]);
            }

            $routeId = isset($busRow['route_id']) ? (int) $busRow['route_id'] : null;
            if ($routeId === null && !empty($busRow['bus_route'])) {
                $rRow = Database::queryOne(
                    'SELECT id FROM bus_routes WHERE LOWER(TRIM(route_name)) = LOWER(TRIM(:rn)) LIMIT 1',
                    ['rn' => (string) $busRow['bus_route']]
                );
                if ($rRow !== null) {
                    $routeId = (int) $rRow['id'];
                }
            }

            $scheduleId = isset($data['schedule_id']) && (int) $data['schedule_id'] > 0
                ? (int) $data['schedule_id']
                : null;
            if ($scheduleId !== null) {
                $schedRow = Database::queryOne(
                    'SELECT id FROM bus_schedules WHERE id = :sid AND bus_id = :bid AND is_active = 1',
                    ['sid' => $scheduleId, 'bid' => $assignedBusId]
                );
                if ($schedRow === null) {
                    $scheduleId = null;
                }
            }

            $nowSql = DateUtils::sqlUtc(DateUtils::nowUtc());
            Database::execute(
                "INSERT INTO bus_trips (bus_id, driver_id, route_id, schedule_id, status, started_at, updated_at) "
                . "VALUES (:bid, :did, :rid, :sid, 'ACTIVE', :sa, :ua)",
                [
                    'bid' => $assignedBusId,
                    'did' => $driver->id,
                    'rid' => $routeId,
                    'sid' => $scheduleId,
                    'sa' => $nowSql,
                    'ua' => $nowSql,
                ]
            );
            $newTripId = Database::lastInsertId();
            $createdTrip = self::fetchTripById($newTripId);

            AuthHelpers::logAuditAction(
                userId: $driver->id,
                action: 'TRIP_STARTED',
                entityType: 'BUS_TRIP',
                entityId: $newTripId,
                userRole: $driver->role,
                moduleName: 'Live GPS Tracking',
                busRoute: (string) ($busRow['bus_route'] ?? ''),
                details: "Driver {$driver->fullName} started live GPS trip #{$newTripId} for Bus #{$busRow['bus_number']}."
            );

            ResponseUtils::json([
                'message' => "Live GPS trip started for Bus {$busRow['bus_number']}.",
                'trip' => self::serializeTrip($createdTrip),
            ], 201);
        }

        // 3. Driver Sends Real GPS Location Update During Active Trip
        if ($method === 'POST' && $subPath === '/driver/location') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $data = ResponseUtils::readJsonBody(true);

            $tripId = isset($data['trip_id']) ? (int) $data['trip_id'] : 0;
            $busId = isset($data['bus_id']) ? (int) $data['bus_id'] : 0;
            if ($tripId <= 0 || $busId <= 0) {
                ResponseUtils::error('Valid trip_id and bus_id are required.', 400);
            }

            if (!isset($data['latitude'], $data['longitude']) || !is_numeric($data['latitude']) || !is_numeric($data['longitude'])) {
                ResponseUtils::error('Valid numeric latitude and longitude are required.', 400);
            }
            $lat = (float) $data['latitude'];
            $lng = (float) $data['longitude'];
            if (!is_finite($lat) || !is_finite($lng) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
                ResponseUtils::error('GPS coordinates are out of valid bounds (lat [-90,90], lng [-180,180]).', 400);
            }

            $accuracy = null;
            if (isset($data['accuracy']) && $data['accuracy'] !== null && is_numeric($data['accuracy'])) {
                $accVal = (float) $data['accuracy'];
                if ($accVal >= 0.0 && is_finite($accVal)) {
                    $accuracy = round($accVal, 2);
                }
            }

            $speed = null;
            if (isset($data['speed']) && $data['speed'] !== null && is_numeric($data['speed'])) {
                $spdVal = (float) $data['speed'];
                if ($spdVal >= 0.0 && is_finite($spdVal)) {
                    $speed = round($spdVal, 2);
                }
            }

            $heading = null;
            if (isset($data['heading']) && $data['heading'] !== null && is_numeric($data['heading'])) {
                $hdVal = (float) $data['heading'];
                if ($hdVal >= 0.0 && $hdVal <= 360.0 && is_finite($hdVal)) {
                    $heading = round($hdVal, 2);
                }
            }

            $nowUtc = DateUtils::nowUtc();
            $locDt = $nowUtc;
            if (isset($data['timestamp']) && trim((string) $data['timestamp']) !== '') {
                $parsedTs = DateUtils::parseDate($data['timestamp']);
                if ($parsedTs === null) {
                    ResponseUtils::error('Invalid GPS timestamp format. Expected ISO-8601 datetime.', 400);
                }
                if (($parsedTs->getTimestamp() - $nowUtc->getTimestamp()) > 300) {
                    ResponseUtils::error('GPS timestamp cannot be more than 5 minutes in the future.', 400);
                }
                $locDt = $parsedTs;
            }

            $busRow = self::findAssignedBusForDriver($driver->id);
            if ($busRow === null || (int) $busRow['id'] !== $busId) {
                ResponseUtils::error('You are not assigned to this active bus.', 403);
            }

            $tripRow = Database::queryOne(
                'SELECT * FROM bus_trips WHERE id = :tid AND driver_id = :did AND bus_id = :bid',
                ['tid' => $tripId, 'did' => $driver->id, 'bid' => $busId]
            );
            if ($tripRow === null) {
                ResponseUtils::error('Active trip not found for this driver and bus.', 404);
            }
            if (strtoupper((string) ($tripRow['status'] ?? '')) !== 'ACTIVE') {
                ResponseUtils::error('Trip has already ended. Location updates are no longer accepted.', 409);
            }

            Database::execute(
                'UPDATE bus_trips SET latitude = :lat, longitude = :lng, accuracy_meters = :acc, speed_mps = :spd, heading = :hd, location_updated_at = :lua, updated_at = :ua WHERE id = :tid',
                [
                    'lat' => round($lat, 7),
                    'lng' => round($lng, 7),
                    'acc' => $accuracy,
                    'spd' => $speed,
                    'hd' => $heading,
                    'lua' => DateUtils::sqlUtc($locDt),
                    'ua' => DateUtils::sqlUtc($nowUtc),
                    'tid' => $tripId,
                ]
            );

            $updatedTrip = self::fetchTripById($tripId);
            ResponseUtils::json([
                'message' => 'Live GPS location recorded.',
                'trip' => self::serializeTrip($updatedTrip),
            ]);
        }

        // 4. Driver Ends Active Trip (Immediately Stops Location Sharing)
        if ($method === 'POST' && $subPath === '/driver/end-trip') {
            $driver = AuthMiddleware::requireRole(['DRIVER']);
            $data = ResponseUtils::readJsonBody(false);
            $requestedTripId = isset($data['trip_id']) ? (int) $data['trip_id'] : 0;

            $tripRow = $requestedTripId > 0
                ? Database::queryOne(
                    'SELECT * FROM bus_trips WHERE id = :tid AND driver_id = :did',
                    ['tid' => $requestedTripId, 'did' => $driver->id]
                )
                : Database::queryOne(
                    "SELECT * FROM bus_trips WHERE driver_id = :did AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1",
                    ['did' => $driver->id]
                );

            if ($tripRow === null) {
                ResponseUtils::error('No active bus trip found to end.', 404);
            }

            $tid = (int) $tripRow['id'];
            if (strtoupper((string) ($tripRow['status'] ?? '')) !== 'ENDED') {
                $nowSql = DateUtils::sqlUtc(DateUtils::nowUtc());
                Database::execute(
                    "UPDATE bus_trips SET status = 'ENDED', ended_at = :ea, updated_at = :ua WHERE id = :tid",
                    ['ea' => $nowSql, 'ua' => $nowSql, 'tid' => $tid]
                );

                AuthHelpers::logAuditAction(
                    userId: $driver->id,
                    action: 'TRIP_ENDED',
                    entityType: 'BUS_TRIP',
                    entityId: $tid,
                    userRole: $driver->role,
                    moduleName: 'Live GPS Tracking',
                    details: "Driver {$driver->fullName} ended live GPS trip #{$tid}."
                );
            }

            $endedTrip = self::fetchTripById($tid);
            ResponseUtils::json([
                'message' => 'Trip ended and live GPS sharing stopped.',
                'trip' => self::serializeTrip($endedTrip),
            ]);
        }

        // 5. Student Portal: View Authorized Assigned Buses & Latest Live Locations
        if ($method === 'GET' && $subPath === '/student/buses') {
            $student = AuthMiddleware::requireRole(['STUDENT']);

            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $selectedStop = trim((string) ($profileRow['selected_stop_name'] ?? ''));

            if ($selectedStop === '') {
                ResponseUtils::json([
                    'selected_stop_name' => null,
                    'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
                    'buses' => [],
                ]);
            }

            $authBuses = self::findAuthorizedBusesForStop($selectedStop);
            $result = [];

            foreach ($authBuses as $ab) {
                $bid = (int) $ab['bus_id'];
                $latestTrip = Database::queryOne(
                    "SELECT t.*, b.bus_number, drv.full_name AS driver_name, br.route_name "
                    . "FROM bus_trips t "
                    . "LEFT JOIN buses b ON t.bus_id = b.id "
                    . "LEFT JOIN users drv ON t.driver_id = drv.id "
                    . "LEFT JOIN bus_routes br ON t.route_id = br.id "
                    . "WHERE t.bus_id = :bid "
                    . "ORDER BY (t.status = 'ACTIVE') DESC, t.id DESC LIMIT 1",
                    ['bid' => $bid]
                );
                $statusInfo = self::evaluateTripStatus($latestTrip);
                $serializedTrip = self::serializeTrip($latestTrip);

                $result[] = [
                    'bus_id' => $bid,
                    'bus_number' => (string) ($ab['bus_number'] ?? ''),
                    'registration_number' => (string) ($ab['registration_number'] ?? ''),
                    'model_name' => (string) ($ab['model_name'] ?? ''),
                    'driver_name' => $ab['driver_name'] ?? null,
                    'route_id' => (int) ($ab['route_id'] ?? 0),
                    'route_name' => (string) ($ab['route_name'] ?? ''),
                    'direction' => (string) ($ab['direction'] ?? 'GMIT Campus Route'),
                    'pickup_stop_name' => (string) ($ab['pickup_stop_name'] ?? $selectedStop),
                    'pickup_stop_order' => (int) ($ab['pickup_stop_order'] ?? 0),
                    'tracking_status' => $statusInfo['tracking_status'],
                    'seconds_since_update' => $statusInfo['seconds_since_update'],
                    'latitude' => $serializedTrip['latitude'] ?? null,
                    'longitude' => $serializedTrip['longitude'] ?? null,
                    'accuracy_meters' => $serializedTrip['accuracy_meters'] ?? null,
                    'speed_mps' => $serializedTrip['speed_mps'] ?? null,
                    'location_updated_at' => $serializedTrip['location_updated_at'] ?? null,
                    'location_updated_at_ist' => $serializedTrip['location_updated_at_ist'] ?? null,
                    'trip' => $serializedTrip,
                ];
            }

            ResponseUtils::json([
                'selected_stop_name' => $selectedStop,
                'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
                'buses' => $result,
            ]);
        }

        // 6. Student Portal: View Specific Authorized Bus Location & Ordered Stops
        if ($method === 'GET' && preg_match('#^/student/bus/(\d+)$#', $subPath, $m) === 1) {
            $student = AuthMiddleware::requireRole(['STUDENT']);
            $targetBusId = (int) $m[1];

            $profileRow = Database::queryOne(
                'SELECT selected_stop_name FROM student_profiles WHERE user_id = :uid',
                ['uid' => $student->id]
            );
            $selectedStop = trim((string) ($profileRow['selected_stop_name'] ?? ''));
            if ($selectedStop === '') {
                ResponseUtils::error('Please select your pickup stop first in Bus Route before tracking a bus.', 403);
            }

            $authBuses = self::findAuthorizedBusesForStop($selectedStop);
            $matchedBus = null;
            foreach ($authBuses as $ab) {
                if ((int) $ab['bus_id'] === $targetBusId) {
                    $matchedBus = $ab;
                    break;
                }
            }
            if ($matchedBus === null) {
                ResponseUtils::error('You are only authorized to track active buses serving your selected pickup stop.', 403);
            }

            $latestTrip = Database::queryOne(
                "SELECT t.*, b.bus_number, drv.full_name AS driver_name, br.route_name "
                . "FROM bus_trips t "
                . "LEFT JOIN buses b ON t.bus_id = b.id "
                . "LEFT JOIN users drv ON t.driver_id = drv.id "
                . "LEFT JOIN bus_routes br ON t.route_id = br.id "
                . "WHERE t.bus_id = :bid "
                . "ORDER BY (t.status = 'ACTIVE') DESC, t.id DESC LIMIT 1",
                ['bid' => $targetBusId]
            );
            $statusInfo = self::evaluateTripStatus($latestTrip);
            $serializedTrip = self::serializeTrip($latestTrip);

            $stopRows = Database::queryRows(
                "SELECT id, stop_order, stop_name, TIME_FORMAT(default_arrival_time, '%h:%i %p') AS arrival_formatted "
                . 'FROM route_stops WHERE route_id = :rid ORDER BY stop_order ASC',
                ['rid' => (int) $matchedBus['route_id']]
            );

            ResponseUtils::json([
                'selected_stop_name' => $selectedStop,
                'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
                'bus' => [
                    'bus_id' => $targetBusId,
                    'bus_number' => (string) ($matchedBus['bus_number'] ?? ''),
                    'registration_number' => (string) ($matchedBus['registration_number'] ?? ''),
                    'model_name' => (string) ($matchedBus['model_name'] ?? ''),
                    'driver_name' => $matchedBus['driver_name'] ?? null,
                    'route_id' => (int) ($matchedBus['route_id'] ?? 0),
                    'route_name' => (string) ($matchedBus['route_name'] ?? ''),
                    'direction' => (string) ($matchedBus['direction'] ?? 'GMIT Campus Route'),
                    'pickup_stop_name' => (string) ($matchedBus['pickup_stop_name'] ?? $selectedStop),
                    'pickup_stop_order' => (int) ($matchedBus['pickup_stop_order'] ?? 0),
                ],
                'tracking_status' => $statusInfo['tracking_status'],
                'seconds_since_update' => $statusInfo['seconds_since_update'],
                'latitude' => $serializedTrip['latitude'] ?? null,
                'longitude' => $serializedTrip['longitude'] ?? null,
                'accuracy_meters' => $serializedTrip['accuracy_meters'] ?? null,
                'speed_mps' => $serializedTrip['speed_mps'] ?? null,
                'location_updated_at' => $serializedTrip['location_updated_at'] ?? null,
                'location_updated_at_ist' => $serializedTrip['location_updated_at_ist'] ?? null,
                'trip' => $serializedTrip,
                'stops' => $stopRows,
            ]);
        }

        ResponseUtils::error('Tracking endpoint not found.', 404);
    }
}
