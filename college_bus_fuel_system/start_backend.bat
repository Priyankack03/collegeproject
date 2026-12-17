@echo off
setlocal
title College Bus Fuel Management System - PHP 8.3+ Backend (Port 5000)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0php_backend\scripts\serve.ps1" -Mode backend
if %errorlevel% neq 0 (
    echo [ERROR] PHP backend service exited with error code %errorlevel%.
    pause
    exit /b %errorlevel%
)
pause
