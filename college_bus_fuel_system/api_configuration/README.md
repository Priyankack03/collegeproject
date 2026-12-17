# API Configuration Folder (`api_configuration/`)

This folder centralizes environment templates, authentication/MySQL setup documentation, client base URL mappings, and the complete PHP REST API endpoint reference for the **College Bus Fuel Management System**.

## Folder Structure

```text
college_bus_fuel_system/
│
├── api_configuration/
│   ├── API_CONFIGURATION.md   # PHP + MySQL PDO, HS256 JWT auth, and client base URLs
│   ├── .env.example           # Safe placeholder template (zero real passwords/secrets)
│   ├── API_ENDPOINTS.md       # Complete catalog of all PHP REST API endpoints
│   └── README.md              # Overview and quick usage guide
│
├── .env                       # Actual local secrets (Gitignored, stays in project root)
├── php_backend/               # PHP 8.3+ REST API server (reads root .env via Env.php)
├── flutter_web/               # Flutter Web frontend
└── driver_app/                # Flutter Android / mobile frontend
```

## Quick Links
- **[API_CONFIGURATION.md](API_CONFIGURATION.md):** Environment variables, PDO MySQL settings, `HS256` JWT details, and Web / Emulator / Physical Phone URLs.
- **[API_ENDPOINTS.md](API_ENDPOINTS.md):** Verified HTTP methods, paths, role permissions, payloads, and responses for all 14 route controllers + `/api/health`.
- **[.env.example](.env.example):** Copy to `college_bus_fuel_system/.env` on a fresh setup and populate `MYSQL_PASSWORD` and `JWT_SECRET_KEY`.

## Security Checklist
- Keep your real `.env` strictly at `college_bus_fuel_system/.env` (never move passwords or `JWT_SECRET_KEY` into `api_configuration/`).
- Confirm `.env` remains ignored by Git (`git check-ignore -v .env`).
- Never embed database credentials or `JWT_SECRET_KEY` inside `flutter_web/` or `driver_app/`.
