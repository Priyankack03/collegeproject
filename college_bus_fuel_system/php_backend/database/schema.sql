-- ==============================================================================
-- College Bus Fuel Management System — Local MySQL Community Server Schema
-- Database: gmu_fuel_management
-- Engine:   InnoDB (UTF8MB4)
-- Safe & Idempotent: Uses CREATE DATABASE IF NOT EXISTS / CREATE TABLE IF NOT EXISTS
-- so existing application data is never overwritten or lost.
-- ==============================================================================

CREATE DATABASE IF NOT EXISTS `gmu_fuel_management`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `gmu_fuel_management`;

-- 1. Users (ADMIN, DRIVER, PETROL_BUNK, STUDENT, historical VC)
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `email` VARCHAR(120) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `phone_number` VARCHAR(20) NULL,
  `role` VARCHAR(20) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`),
  INDEX `ix_users_role` (`role`),
  INDEX `ix_users_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Canonical Bus Routes (12 GMIT Campus Routes)
CREATE TABLE IF NOT EXISTS `bus_routes` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `route_name` VARCHAR(120) NOT NULL,
  `direction` VARCHAR(80) NOT NULL DEFAULT 'Campus Loop',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bus_routes_name` (`route_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Ordered Route Stops
CREATE TABLE IF NOT EXISTS `route_stops` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `route_id` INT NOT NULL,
  `stop_order` INT NOT NULL,
  `stop_name` VARCHAR(150) NOT NULL,
  `default_arrival_time` TIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_route_stop_order` (`route_id`, `stop_order`),
  INDEX `ix_route_stops_name` (`stop_name`),
  CONSTRAINT `fk_route_stops_route`
    FOREIGN KEY (`route_id`) REFERENCES `bus_routes` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Fleet Buses
CREATE TABLE IF NOT EXISTS `buses` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `bus_number` VARCHAR(30) NOT NULL,
  `registration_number` VARCHAR(50) NOT NULL,
  `model_name` VARCHAR(80) NULL,
  `fuel_tank_capacity` DECIMAL(7, 2) NOT NULL DEFAULT 150.00,
  `fuel_type` VARCHAR(20) NOT NULL DEFAULT 'DIESEL',
  `current_odometer` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
  `status` VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  `assigned_driver_id` INT NULL,
  `route_id` INT NULL,
  `bus_route` VARCHAR(150) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buses_bus_number` (`bus_number`),
  UNIQUE KEY `uq_buses_reg_number` (`registration_number`),
  INDEX `ix_buses_driver_id` (`assigned_driver_id`),
  INDEX `ix_buses_route_id` (`route_id`),
  CONSTRAINT `fk_buses_driver`
    FOREIGN KEY (`assigned_driver_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_buses_route`
    FOREIGN KEY (`route_id`) REFERENCES `bus_routes` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Fuel Tickets & QR Token Lifecycle
CREATE TABLE IF NOT EXISTS `fuel_tickets` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `ticket_number` VARCHAR(40) NOT NULL,
  `driver_id` INT NOT NULL,
  `bus_id` INT NOT NULL,
  `fuel_type` VARCHAR(20) NOT NULL DEFAULT 'DIESEL',
  `requested_litres` DECIMAL(8, 2) NOT NULL,
  `reason` TEXT NOT NULL,
  `odometer_reading` DECIMAL(10, 2) NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'PENDING',
  `reviewed_by` INT NULL,
  `reviewed_at` DATETIME NULL,
  `rejection_reason` TEXT NULL,
  `qr_token` VARCHAR(80) NULL,
  `qr_expires_at` DATETIME NULL,
  `bunk_user_id` INT NULL,
  `is_scanned` TINYINT(1) NOT NULL DEFAULT 0,
  `scanned_at` DATETIME NULL,
  `dispense_status` VARCHAR(20) NOT NULL DEFAULT 'NOT_DISPENSED',
  `dispensed_litres` DECIMAL(8, 2) NULL,
  `dispensed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fuel_tickets_number` (`ticket_number`),
  UNIQUE KEY `uq_fuel_tickets_qr_token` (`qr_token`),
  INDEX `ix_fuel_tickets_driver_id` (`driver_id`),
  INDEX `ix_fuel_tickets_bus_id` (`bus_id`),
  INDEX `ix_fuel_tickets_status` (`status`),
  INDEX `ix_fuel_tickets_reviewed_by` (`reviewed_by`),
  INDEX `ix_fuel_tickets_bunk_user_id` (`bunk_user_id`),
  CONSTRAINT `fk_ft_driver`
    FOREIGN KEY (`driver_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_ft_bus`
    FOREIGN KEY (`bus_id`) REFERENCES `buses` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_ft_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_ft_bunk_user`
    FOREIGN KEY (`bunk_user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Petrol Bunk Scanned Bills (Idempotent QR scan & dispense record)
CREATE TABLE IF NOT EXISTS `bunk_scanned_bills` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `bill_number` VARCHAR(50) NOT NULL,
  `ticket_id` INT NOT NULL,
  `ticket_number` VARCHAR(40) NOT NULL,
  `driver_id` INT NOT NULL,
  `driver_name` VARCHAR(120) NOT NULL,
  `bus_id` INT NOT NULL,
  `bus_number` VARCHAR(30) NOT NULL,
  `bunk_user_id` INT NOT NULL,
  `fuel_station_name` VARCHAR(150) NOT NULL,
  `fuel_type` VARCHAR(20) NOT NULL DEFAULT 'DIESEL',
  `fuel_quantity` DECIMAL(8, 2) NOT NULL,
  `rate_per_litre` DECIMAL(8, 2) NOT NULL,
  `fuel_amount` DECIMAL(10, 2) NOT NULL,
  `bill_details` TEXT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'SCANNED',
  `scanned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bsb_ticket_id` (`ticket_id`),
  INDEX `ix_bsb_bunk_user_id` (`bunk_user_id`),
  INDEX `ix_bsb_scanned_at` (`scanned_at`),
  CONSTRAINT `fk_bsb_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `fuel_tickets` (`id`)
    ON DELETE CASCADE,
  CONSTRAINT `fk_bsb_driver`
    FOREIGN KEY (`driver_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_bsb_bus`
    FOREIGN KEY (`bus_id`) REFERENCES `buses` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_bsb_bunk_user`
    FOREIGN KEY (`bunk_user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Fuel Records & Mileage Telemetry
CREATE TABLE IF NOT EXISTS `fuel_records` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `reference_code` VARCHAR(40) NOT NULL,
  `ticket_id` INT NULL,
  `bus_id` INT NOT NULL,
  `driver_id` INT NOT NULL,
  `fuel_litres` DECIMAL(8, 2) NOT NULL,
  `rate_per_litre` DECIMAL(8, 2) NOT NULL,
  `total_cost` DECIMAL(10, 2) NOT NULL,
  `odometer_reading` DECIMAL(10, 2) NOT NULL,
  `fuel_station_name` VARCHAR(120) NOT NULL,
  `fuel_type` VARCHAR(20) NOT NULL DEFAULT 'DIESEL',
  `bill_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `bill_image_filename` VARCHAR(255) NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'PENDING',
  `admin_remarks` TEXT NULL,
  `correction_notes` TEXT NULL,
  `reviewed_by` INT NULL,
  `reviewed_at` DATETIME NULL,
  `distance_travelled_km` DECIMAL(9, 2) NULL,
  `calculated_kmpl` DECIMAL(6, 2) NULL,
  `is_mileage_reliable` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fuel_records_ref` (`reference_code`),
  UNIQUE KEY `uq_fuel_records_ticket_id` (`ticket_id`),
  INDEX `ix_fuel_records_bus_id` (`bus_id`),
  INDEX `ix_fuel_records_driver_id` (`driver_id`),
  INDEX `ix_fuel_records_status` (`status`),
  INDEX `ix_fuel_records_bill_date` (`bill_date`),
  INDEX `ix_fuel_records_created_at` (`created_at`),
  CONSTRAINT `fk_fr_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `fuel_tickets` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_fr_bus`
    FOREIGN KEY (`bus_id`) REFERENCES `buses` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_fr_driver`
    FOREIGN KEY (`driver_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_fr_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Institutional Audit Logs
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `actor_id` INT NULL,
  `actor_role` VARCHAR(30) NOT NULL,
  `action` VARCHAR(60) NOT NULL,
  `entity_type` VARCHAR(40) NOT NULL,
  `entity_id` INT NOT NULL DEFAULT 0,
  `module_name` VARCHAR(80) NULL,
  `bus_route` VARCHAR(150) NULL,
  `previous_state` JSON NULL,
  `new_state` JSON NULL,
  `details` TEXT NULL,
  `ip_address` VARCHAR(50) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `ix_audit_logs_action` (`action`),
  INDEX `ix_audit_logs_entity_id` (`entity_id`),
  INDEX `ix_audit_logs_created_at` (`created_at`),
  CONSTRAINT `fk_al_actor`
    FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Bus Shift Schedules
CREATE TABLE IF NOT EXISTS `bus_schedules` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `bus_id` INT NOT NULL,
  `route_id` INT NOT NULL,
  `shift_period` VARCHAR(16) NOT NULL,
  `shift_number` TINYINT NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bus_shift` (`bus_id`, `shift_period`, `shift_number`),
  INDEX `ix_bs_route_shift` (`route_id`, `shift_period`, `shift_number`),
  CONSTRAINT `fk_bs_bus`
    FOREIGN KEY (`bus_id`) REFERENCES `buses` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_bs_route`
    FOREIGN KEY (`route_id`) REFERENCES `bus_routes` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_bs_creator`
    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Per-Stop Schedule Arrival Times
CREATE TABLE IF NOT EXISTS `bus_schedule_stop_times` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `schedule_id` INT NOT NULL,
  `route_stop_id` INT NOT NULL,
  `arrival_time` TIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sched_stop` (`schedule_id`, `route_stop_id`),
  CONSTRAINT `fk_bsst_schedule`
    FOREIGN KEY (`schedule_id`) REFERENCES `bus_schedules` (`id`)
    ON DELETE CASCADE,
  CONSTRAINT `fk_bsst_stop`
    FOREIGN KEY (`route_stop_id`) REFERENCES `route_stops` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Student Pickup Stop Preferences
CREATE TABLE IF NOT EXISTS `student_profiles` (
  `user_id` INT NOT NULL,
  `selected_stop_name` VARCHAR(150) NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_student_profile_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Live GPS Bus Trips & Latest Location
CREATE TABLE IF NOT EXISTS `bus_trips` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `bus_id` INT NOT NULL,
  `driver_id` INT NOT NULL,
  `route_id` INT NULL,
  `schedule_id` INT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  `latitude` DECIMAL(10,7) NULL,
  `longitude` DECIMAL(10,7) NULL,
  `accuracy_meters` DECIMAL(7,2) NULL,
  `speed_mps` DECIMAL(7,2) NULL,
  `heading` DECIMAL(6,2) NULL,
  `location_updated_at` DATETIME NULL,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ended_at` DATETIME NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `ix_trips_bus_status` (`bus_id`, `status`, `updated_at`),
  INDEX `ix_trips_driver_status` (`driver_id`, `status`),
  CONSTRAINT `fk_trip_bus`
    FOREIGN KEY (`bus_id`) REFERENCES `buses` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_trip_driver`
    FOREIGN KEY (`driver_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT,
  CONSTRAINT `fk_trip_route`
    FOREIGN KEY (`route_id`) REFERENCES `bus_routes` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_trip_schedule`
    FOREIGN KEY (`schedule_id`) REFERENCES `bus_schedules` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
