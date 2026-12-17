# College Bus Fuel Management System

A campus fleet fuel management, QR-verified dispensing, audit, and student bus scheduling platform powered strictly by:

1. **Frontend:** Flutter + Dart (`flutter_web/` & `driver_app/`)
2. **Backend:** PHP 8.2+ REST API (`php_backend/`) with PDO & HS256 JWT
3. **Database:** Local MySQL Community Server 8.0+ (`gmu_fuel_management`)

---

## Architecture Overview

1. **PHP 8.2+ REST API (`php_backend/`)**:
   - Uses native PHP 8.2+, `PDO` (`pdo_mysql`) prepared statements, bcrypt password hashing, and HS256 JWT authentication.
   - Connects exclusively to local MySQL Community Server (`127.0.0.1:3306`, database `gmu_fuel_management`).
   - Preserves all 14 API modules: Auth, Fuel Tickets & QR Lifecycle, Petrol Bunk Verification/Dispensing/Analytics, Fuel Records & Receipt Uploads, Approvals, Fleet Management & 12 Canonical Routes, Driver Records, User Accounts, Secure Bill Vault, Analytics, Pure-PHP PDF Audit Reports, Institutional Audit Trail, Student Portal, and Bus Schedules.

2. **Flutter Web Portal (`flutter_web/`)**:
   - Unified web portal for **Admin**, **Driver**, **Petrol Bunk**, and **Student** roles.

3. **Flutter Driver Mobile Application (`driver_app/`)**:
   - Cross-platform mobile app for Android / iOS / Web.

---

## Windows 11 Quick-Start Instructions

### 1. Prerequisites
- **Flutter SDK** (3.x+) in `PATH`
- **PHP 8.2+** in `PATH` (with `pdo_mysql`, `openssl`, `mbstring`, `fileinfo` enabled in `php.ini`):
  ```powershell
  winget install --id PHP.PHP.8.3 -e --accept-source-agreements --accept-package-reements
  ```
- **Local MySQL Community Server 8.0+** running on `127.0.0.1:3306`

### 2. Setup Local MySQL Database
Run the idempotent schema and seed SQL scripts (preserves any existing data):
```powershell
mysql -u root -p < php_backend\database\schema.sql
mysql -u root -p < php_backend\database\seed.sql
```

### 3. Configure `.env`
Copy `.env.example` to `.env` inside `college_bus_fuel_system\` and set your local MySQL credentials and JWT secret:
```env
APP_ENV=development
PORT=5000
JWT_SECRET_KEY=replace-with-strong-random-hex-secret

MYSQL_HOST=127.0.0.1
MYSQL_PORT=3306
MYSQL_USER=root
MYSQL_PASSWORD=your_mysql_password
MYSQL_DATABASE=gmu_fuel_management
```
See [API_CONFIGURATION.md](API_CONFIGURATION.md) and [API_DOCUMENTATION.md](API_DOCUMENTATION.md) for complete details.

### 4. Launching Services
Run from `college_bus_fuel_system\`:

- **PHP REST API (Port 5000):**
  ```powershell
  .\start_backend.bat
  ```
- **Flutter Web Portal (Port 3000):**
  ```powershell
  .\start_frontend.bat
  ```
- **Flutter Driver Mobile App:**
  ```powershell
  .\start_driver_app.bat
  ```

---

## Automated Verification
Run the PHP end-to-end API & MySQL verification suite while the PHP server is running on port 5000:
```powershell
php php_backend\tests\parity_test.php
```
