@echo off
setlocal
title College Bus Fuel Management - Flutter Web Portal (Port 3000)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0php_backend\scripts\serve.ps1" -Mode web
if %errorlevel% neq 0 (
    echo [ERROR] Web portal server exited with error code %errorlevel%.
    pause
    exit /b %errorlevel%
)
pause
