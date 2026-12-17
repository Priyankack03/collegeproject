# API & Environment Configuration Guide

## Stack Overview
This system runs strictly on three technologies:
1. **Frontend:** Flutter + Dart (`flutter_web` and `driver_app`)
2. **Backend:** PHP 8.2+ REST API (`php_backend/`) using PDO (`pdo_mysql`)
3. **Database:** Local MySQL Community Server 8.0+ (`gmu_fuel_management`)

No third-party APIs, no cloud databases, no TiDB, no Firebase, no Supabase, and no Dart Shelf backend are used.

---

## Required Credentials & Environment Variables

All credentials are stored strictly server-side in `college_bus_fuel_system/.env` (or `php_backend/.env`) and are **never** embedded in Flutter frontend code.

| Variable | Required | Default | Description |
|---|---|---|---|
| `APP_ENV` | No | `development` | Runtime environment (`development` / `production`). |
| `PORT` | Yes | `5000` | Port where the PHP REST API listens (`http://127.0.0.1:5000`). |
| `JWT_SECRET_KEY` | Yes | *(none in prod)* | HMAC-SHA256 signing secret for 24-hour JWT access tokens. |
| `MYSQL_HOST` | Yes | `127.0.0.1` | Local MySQL Community Server hostname/IP. |
| `MYSQL_PORT` | Yes | `3306` | Local MySQL Community Server TCP port. |
| `MYSQL_USER` | Yes | `root` | Local MySQL username with access to `gmu_fuel_management`. |
| `MYSQL_PASSWORD` | Yes | *(empty)* | Local MySQL password for `MYSQL_USER`. |
| `MYSQL_DATABASE` | Yes | `gmu_fuel_management` | Local MySQL schema name. |
| `MAX_CONTENT_LENGTH` | No | `16777216` | Max upload size in bytes (16 MB) for fuel bill receipts. |
| `UPLOAD_FOLDER` | No | `uploads/bills` | Directory inside `php_backend/` for uploaded fuel bill receipts. |
| `ALLOWED_EXTENSIONS` | No | `png,jpg,jpeg,webp,pdf` | Permitted receipt file extensions. |

### Actual Required Credentials Checklist
1. **Local MySQL Community Server credentials** (`MYSQL_USER`, `MYSQL_PASSWORD`) for database `gmu_fuel_management` on `127.0.0.1:3306`.
2. **Server-side JWT secret** (`JWT_SECRET_KEY`) for signing and verifying bearer tokens.
3. **No third-party keys required:** No OCR API keys, no Firebase keys, no cloud storage keys, and no cloud DB SSL certificates are used.

---

## Windows 11 Local Setup Commands

### 1. Install PHP 8.2+ (if not already installed)
```powershell
winget install --id PHP.PHP.8.3 -e --accept-source-agreements --accept-package-agreements
```
Ensure `php.exe` is in `PATH` and `php.ini` enables these built-in extensions:
- `extension=pdo_mysql`
- `extension=openssl`
- `extension=mbstring`
- `extension=fileinfo`

### 2. Initialize Local MySQL Database (Idempotent — Preserves Existing Data)
```powershell
mysql -u root -p < php_backend\database\schema.sql
mysql -u root -p < php_backend\database\seed.sql
```

### 3. Configure `.env`
Copy `.env.example` to `.env` in `college_bus_fuel_system\` and set `MYSQL_PASSWORD` and `JWT_SECRET_KEY`.

### 4. Start Services
- **Start PHP REST API (Port 5000):**
  ```powershell
  .\start_backend.bat
  ```
- **Start Flutter Web Portal via PHP Static/Proxy Server (Port 3000):**
  ```powershell
  .\start_frontend.bat
  ```
- **Run Flutter Driver Mobile App:**
  ```powershell
  .\start_driver_app.bat
  ```
