<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Constants\BusRouteCatalog;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;

final class StudentSchemaService
{
    private static bool $initialized = false;

    private static function parseTimeToSql24h(string $rawTime): ?string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i', trim($rawTime), $m) !== 1) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $meridiem = strtoupper($m[3]);
        if ($meridiem === 'AM') {
            if ($hour === 12) {
                $hour = 0;
            }
        } elseif ($hour !== 12) {
            $hour += 12;
        }
        return sprintf('%02d:%02d:00', $hour, $minute);
    }

    public static function ensureInitialized(): void
    {
        if (self::$initialized) {
            return;
        }

        Database::execute("
            CREATE TABLE IF NOT EXISTS bus_routes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                route_name VARCHAR(120) NOT NULL UNIQUE,
                direction VARCHAR(80) NOT NULL DEFAULT 'Campus Loop',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        Database::execute("
            CREATE TABLE IF NOT EXISTS route_stops (
                id INT AUTO_INCREMENT PRIMARY KEY,
                route_id INT NOT NULL,
                stop_order INT NOT NULL,
                stop_name VARCHAR(150) NOT NULL,
                default_arrival_time TIME NULL,
                UNIQUE KEY uq_route_stop_order (route_id, stop_order),
                INDEX ix_route_stops_name (stop_name),
                CONSTRAINT fk_route_stops_route FOREIGN KEY (route_id) REFERENCES bus_routes(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        Database::execute("
            CREATE TABLE IF NOT EXISTS bus_schedules (
                id INT AUTO_INCREMENT PRIMARY KEY,
                bus_id INT NOT NULL,
                route_id INT NOT NULL,
                shift_period VARCHAR(16) NOT NULL,
                shift_number TINYINT NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bus_shift (bus_id, shift_period, shift_number),
                INDEX ix_bs_route_shift (route_id, shift_period, shift_number),
                CONSTRAINT fk_bs_bus FOREIGN KEY (bus_id) REFERENCES buses(id) ON DELETE RESTRICT,
                CONSTRAINT fk_bs_route FOREIGN KEY (route_id) REFERENCES bus_routes(id) ON DELETE RESTRICT,
                CONSTRAINT fk_bs_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        Database::execute("
            CREATE TABLE IF NOT EXISTS bus_schedule_stop_times (
                id INT AUTO_INCREMENT PRIMARY KEY,
                schedule_id INT NOT NULL,
                route_stop_id INT NOT NULL,
                arrival_time TIME NOT NULL,
                UNIQUE KEY uq_sched_stop (schedule_id, route_stop_id),
                CONSTRAINT fk_bsst_schedule FOREIGN KEY (schedule_id) REFERENCES bus_schedules(id) ON DELETE CASCADE,
                CONSTRAINT fk_bsst_stop FOREIGN KEY (route_stop_id) REFERENCES route_stops(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        Database::execute("
            CREATE TABLE IF NOT EXISTS student_profiles (
                user_id INT PRIMARY KEY,
                selected_stop_name VARCHAR(150) NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_student_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        foreach (BusRouteCatalog::ROUTES as $routeName => $rawStops) {
            Database::execute(
                'INSERT IGNORE INTO bus_routes (route_name, direction, is_active) VALUES (:rn, :dir, 1)',
                ['rn' => $routeName, 'dir' => 'GMIT Campus Route']
            );

            $routeRow = Database::queryOne('SELECT id FROM bus_routes WHERE route_name = :rn', ['rn' => $routeName]);
            if ($routeRow === null) {
                continue;
            }
            $routeId = (int) $routeRow['id'];

            $existingStops = Database::queryOne(
                'SELECT COUNT(*) as cnt FROM route_stops WHERE route_id = :rid',
                ['rid' => $routeId]
            );
            $stopsCount = (int) ($existingStops['cnt'] ?? 0);
            if ($stopsCount === 0) {
                $parts = array_values(array_filter(
                    array_map('trim', explode('→', $rawStops)),
                    static fn (string $s): bool => $s !== ''
                ));
                foreach ($parts as $i => $segment) {
                    $stopName = $segment;
                    $sqlTime = null;
                    if (preg_match('/^(.*?)\s*[–-]\s*(\d{1,2}:\d{2}\s*(?:AM|PM))$/iu', $segment, $m) === 1) {
                        $stopName = trim($m[1]);
                        $sqlTime = self::parseTimeToSql24h($m[2]);
                    }
                    Database::execute(
                        'INSERT IGNORE INTO route_stops (route_id, stop_order, stop_name, default_arrival_time) '
                        . 'VALUES (:rid, :ord, :sn, :tm)',
                        [
                            'rid' => $routeId,
                            'ord' => $i + 1,
                            'sn' => $stopName,
                            'tm' => $sqlTime,
                        ]
                    );
                }
            }
        }

        $busRouteIdCol = Database::queryOne(
            "SELECT column_name FROM information_schema.columns "
            . "WHERE table_schema = DATABASE() AND table_name = 'buses' AND column_name = 'route_id'"
        );
        if ($busRouteIdCol === null) {
            Database::execute(
                'ALTER TABLE buses ADD COLUMN route_id INT NULL AFTER assigned_driver_id, '
                . 'ADD INDEX ix_buses_route_id (route_id), '
                . 'ADD CONSTRAINT fk_buses_route FOREIGN KEY (route_id) REFERENCES bus_routes(id) ON DELETE SET NULL'
            );
        }

        Database::execute("
            UPDATE buses b
            INNER JOIN bus_routes br ON br.route_name = b.bus_route
            SET b.route_id = br.id
            WHERE b.bus_route IS NOT NULL AND (b.route_id IS NULL OR b.route_id != br.id)
        ");

        $studentCountRow = Database::queryOne("SELECT COUNT(*) as cnt FROM users WHERE role = 'STUDENT'");
        $studentCount = (int) ($studentCountRow['cnt'] ?? 0);
        if ($studentCount === 0) {
            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());
            $hash = AuthHelpers::hashPassword('Student@2026');
            Database::execute(
                'INSERT IGNORE INTO users (username, email, password_hash, full_name, phone_number, role, is_active, created_at, updated_at) '
                . 'VALUES (:u, :e, :h, :fn, :pn, :r, 1, :ca, :ua)',
                [
                    'u' => 'student_demo',
                    'e' => 'student@gmu.ac.in',
                    'h' => $hash,
                    'fn' => 'Aarav Sharma (Student)',
                    'pn' => '+91 98450 22001',
                    'r' => 'STUDENT',
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );
        }

        Database::execute("
            INSERT IGNORE INTO student_profiles (user_id, selected_stop_name)
            SELECT id, NULL FROM users WHERE role = 'STUDENT'
        ");

        self::$initialized = true;
    }
}
