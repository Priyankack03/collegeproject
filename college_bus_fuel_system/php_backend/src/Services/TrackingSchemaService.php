<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;

final class TrackingSchemaService
{
    private static bool $initialized = false;

    public static function ensureInitialized(): void
    {
        if (self::$initialized) {
            return;
        }

        Database::execute("
            CREATE TABLE IF NOT EXISTS bus_trips (
                id INT AUTO_INCREMENT PRIMARY KEY,
                bus_id INT NOT NULL,
                driver_id INT NOT NULL,
                route_id INT NULL,
                schedule_id INT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
                latitude DECIMAL(10,7) NULL,
                longitude DECIMAL(10,7) NULL,
                accuracy_meters DECIMAL(7,2) NULL,
                speed_mps DECIMAL(7,2) NULL,
                heading DECIMAL(6,2) NULL,
                location_updated_at DATETIME NULL,
                started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ended_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX ix_trips_bus_status (bus_id, status, updated_at),
                INDEX ix_trips_driver_status (driver_id, status),
                CONSTRAINT fk_trip_bus FOREIGN KEY (bus_id) REFERENCES buses(id) ON DELETE RESTRICT,
                CONSTRAINT fk_trip_driver FOREIGN KEY (driver_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_trip_route FOREIGN KEY (route_id) REFERENCES bus_routes(id) ON DELETE SET NULL,
                CONSTRAINT fk_trip_schedule FOREIGN KEY (schedule_id) REFERENCES bus_schedules(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::$initialized = true;
    }
}
