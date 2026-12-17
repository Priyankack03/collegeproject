# API & Environment Configuration

## Technology Stack
The College Bus Fuel Management System uses strictly three technologies:
1. **Frontend:** Flutter + Dart (`flutter_web/` for Web, `driver_app/` for Android & mobile)
2. **Backend:** PHP 8.3+ REST API (`php_backend/`) using PDO (`pdo_mysql`)
3. **Database:** Local MySQL Community Server 8.0+ (`gmu_fuel_management`)

No Firebase, Supabase, TiDB, cloud databases, external OCR keys, or Dart Shelf services are used.

---

## Environment File Location & Loading Order
Actual credentials live **only** in the Gitignored project-root `.env` file:
- **Primary path:** `college_bus_fuel_system/.env`
- **Fallback path checked by `Env.php`:** `college_bus_fuel_system/php_backend/.env`

`App\Config\Env::load()` preserves whitespace inside `MYSQL_PASSWORD` and `JWT_SECRET_KEY` and strips UTF-8 BOMs if present. Never store real passwords or secrets inside `api_configuration/`.

---

## Environment Variables Reference

| Variable | Required | Default | Purpose |
| :--- | :---: | :--- | :--- |
| `APP_ENV` | No | `development` | Application runtime mode (`development` / `production`). |
| `PORT` | Yes | `5000` | Port for the PHP REST API (`http://0.0.0.0:5000` and `[::1]:5000`). |
| `JWT_SECRET_KEY` | Yes | *(generate random hex)* | Server-side HMAC-SHA256 (`HS256`) signing secret for JWT tokens. |
| `MYSQL_HOST` | Yes | `127.0.0.1` | Local MySQL Community Server host (`127.0.0.1` preferred over `localhost` on Windows TCP). |
| `MYSQL_PORT` | Yes | `3306` | Local MySQL Community Server port. |
| `MYSQL_USER` | Yes | `root` | Local MySQL username with privileges on `gmu_fuel_management`. |
| `MYSQL_PASSWORD` | Yes | *(empty in template)* | Password for `MYSQL_USER` (set only in root `.env`). |
| `MYSQL_DATABASE` | Yes | `gmu_fuel_management` | Local MySQL schema name. |
| `MAX_CONTENT_LENGTH` | No | `16777216` | Maximum fuel bill upload size in bytes (`16 MB`). |
| `UPLOAD_FOLDER` | No | `uploads/bills` | Directory relative to `php_backend/` for uploaded receipt images/PDFs. |
| `ALLOWED_EXTENSIONS` | No | `png,jpg,jpeg,webp,pdf` | Permitted receipt extensions validated by `BillRoutes` / `UploadUtils`. |

---

## MySQL Database Configuration (PDO)
`App\Config\Database::connection()` connects via PDO MySQL (`mysql:host=...;port=...;dbname=...;charset=utf8mb4`) with:
- `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
- `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`
- `PDO::ATTR_EMULATE_PREPARES => false` (native prepared SQL statements)
- Session `SET time_zone = '+00:00'` (all stored timestamps are UTC; UI helpers format IST `Asia/Kolkata` where displayed).

### Setting Up Local Credentials Safely
Run the interactive setup script from `college_bus_fuel_system/`:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File ".\php_backend\scripts\setup_local_mysql.ps1"
```
This prompts for your MySQL password with masked input, updates `college_bus_fuel_system/.env`, verifies MySQL connectivity, backs up any existing `gmu_fuel_management` database, and asks for explicit `YES` confirmation before running idempotent `schema.sql` / `seed.sql`.

---

## JWT Authentication Architecture
Implemented server-side in `App\Utils\AuthHelpers` and `App\Middleware\AuthMiddleware`:
- **Algorithm:** `HS256` (HMAC-SHA256 using `JWT_SECRET_KEY`)
- **Password Hashing:** `PASSWORD_BCRYPT` (`password_hash` / `password_verify`)
- **Token Claims:** `sub`, `user_id`, `username`, `role` (`ADMIN`, `DRIVER`, `PETROL_BUNK`, `STUDENT`), `type: "access"`, `iss: "college_bus_fuel_system"`, `iat`, `exp`
- **Token Lifetime:** `86400` seconds (24 hours)
- **Transport:**
  - Standard API calls: `Authorization: Bearer <access_token>`
  - Browser download links (`/api/bills/{filename}`, `/api/reports/fuel-pdf`, `/api/bunk/reports/pdf`): accepts `Authorization: Bearer <token>` or `?token=<access_token>` query parameter
- **Security Rules:**
  - `JWT_SECRET_KEY` and `MYSQL_PASSWORD` must **never** be placed in `flutter_web/`, `driver_app/`, or `api_configuration/`.

Generate a 64-character hex `JWT_SECRET_KEY` on Windows:
```powershell
& "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe" -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

---

## Client API Base URLs

| Client Target | Configured / Default Base URL | API Prefix | Notes |
| :--- | :--- | :--- | :--- |
| **Flutter Web (`http://localhost:3000`)** | Same-origin (`""`) | `/api` (`http://localhost:3000/api`) | `php_backend/public/web_router.php` serves `flutter_web/build/web` and reverse-proxies `/api/*` to `http://127.0.0.1:5000/api/*`. |
| **Flutter Web (Debug port, e.g. `flutter run -d chrome`)** | `http://localhost:5000` (or `http://127.0.0.1:5000`) | `http://localhost:5000/api` | Direct CORS-enabled connection (`Access-Control-Allow-Origin: *`). |
| **Android Emulator (`emulator-5554`)** | `http://10.0.2.2:5000` | `http://10.0.2.2:5000/api` | `10.0.2.2` maps from the Android emulator to host `127.0.0.1` (`ApiClient.defaultEmulatorUrl`). Do **not** use `localhost:5000` inside an emulator. |
| **Physical Android Phone (USB / same Wi-Fi)** | `http://172.24.238.105:5000` *(configurable via `--dart-define=API_BASE_URL=...`)* | `http://<HOST_LAN_IP>:5000/api` | Configured via `ApiClient.configuredBaseUrl` (`API_BASE_URL` build define) and editable at runtime via the login screen **Server IP** settings. Both devices must share the same network and allow Windows Firewall TCP port `5000` (`fix_firewall.bat`). |
