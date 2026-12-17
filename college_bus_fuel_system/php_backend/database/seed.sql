-- ==============================================================================
-- College Bus Fuel Management System — Idempotent Seed Data for Local MySQL
-- Database: gmu_fuel_management
-- Safe to run on an existing database: uses INSERT IGNORE so existing records
-- and production/demo history are preserved without overwriting.
-- ==============================================================================

USE `gmu_fuel_management`;

-- 1. Core Portal Accounts (Admin, Driver, Petrol Bunk, Student)
-- Passwords hashed with bcrypt ($2y$10$ / $2b$ compatible with PHP password_verify):
--   admin         -> admin123
--   driver_rajesh -> Driver@2026
--   bunk_ioc_test -> Bunk@2026
--   student_demo  -> Student@2026
INSERT IGNORE INTO `users` (`username`, `email`, `password_hash`, `full_name`, `phone_number`, `role`, `is_active`)
VALUES
  ('admin', 'admin@gmu.edu.in', '$2y$10$1WJC7iiAms4jgoaapW6b9e3HNCDSrE1OILUpGUY0k/TAeNyaTCj8y', 'System Administrator', '+91 98450 00001', 'ADMIN', 1),
  ('driver_rajesh', 'driver_rajesh@gmu.edu.in', '$2y$10$8rxZeKFu6LssHkHsnd9oA.o2.r6/ZS8JJewubJzi4gT84T/40wnIy', 'Rajesh Kumar', '+91 98450 11002', 'DRIVER', 1),
  ('bunk_ioc_test', 'bunk_ioc@gmu.edu.in', '$2y$10$0cWDoopRGuNQ7rH6eN3mEu6nXjnBN6M96dvzC.xemGvZqjBq4N81q', 'IOC DEALERS, DSS FUEL SOUK', '+91 98450 33001', 'PETROL_BUNK', 1),
  ('student_demo', 'student@gmu.ac.in', '$2y$10$QboKZznuztUt7a38PNUHwONFJp7pbes827IgZNYnQI//dWcUTsC52', 'Aarav Sharma (Student)', '+91 98450 22001', 'STUDENT', 1);

-- Ensure student_profiles row exists for every STUDENT
INSERT IGNORE INTO `student_profiles` (`user_id`, `selected_stop_name`)
SELECT `id`, NULL FROM `users` WHERE `role` = 'STUDENT';

-- 2. Canonical 12 GMIT Bus Routes
INSERT IGNORE INTO `bus_routes` (`route_name`, `direction`, `is_active`) VALUES
  ('GMIT – Alur Route', 'GMIT Campus Route', 1),
  ('GMIT – Budihal Route', 'GMIT Campus Route', 1),
  ('GMIT – Belludi Route', 'GMIT Campus Route', 1),
  ('GMIT – Guttur Route', 'GMIT Campus Route', 1),
  ('GMIT – Kumarapatnam Route', 'GMIT Campus Route', 1),
  ('GMIT – Basapur Route', 'GMIT Campus Route', 1),
  ('GMIT – Bhagirathi Circle / Ramanagara Route', 'GMIT Campus Route', 1),
  ('GMIT – Nittuvalli / Vidyanagar Route', 'GMIT Campus Route', 1),
  ('GMIT – Avaragere Route', 'GMIT Campus Route', 1),
  ('GMIT – Shamanur / SS Layout Route', 'GMIT Campus Route', 1),
  ('GMIT – Ring Road / Vinobhanagar Route', 'GMIT Campus Route', 1),
  ('GMIT – Kondajji Route', 'GMIT Campus Route', 1);

-- 3. Default Fleet Bus assigned to driver_rajesh (only if buses table is currently empty)
INSERT IGNORE INTO `buses` (`bus_number`, `registration_number`, `model_name`, `fuel_tank_capacity`, `fuel_type`, `current_odometer`, `status`, `assigned_driver_id`, `route_id`, `bus_route`)
SELECT 'BUS-01', 'KA-17-GM-1001', 'Ashok Leyland Viking 222', 160.00, 'DIESEL', 84250.00, 'ACTIVE',
       (SELECT `id` FROM `users` WHERE `username` = 'driver_rajesh' LIMIT 1),
       (SELECT `id` FROM `bus_routes` WHERE `route_name` = 'GMIT – Bhagirathi Circle / Ramanagara Route' LIMIT 1),
       'GMIT – Bhagirathi Circle / Ramanagara Route'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `buses`);
