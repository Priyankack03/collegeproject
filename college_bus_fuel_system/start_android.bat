@echo off
setlocal
title College Bus Driver Mobile App - Flutter Android
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0php_backend\scripts\launch_android.ps1" -DeviceId "%~1"
set "APP_EXIT=%errorlevel%"
if %APP_EXIT% neq 0 (
    echo [ERROR] Android launch exited with error code %APP_EXIT%.
    pause
    exit /b %APP_EXIT%
)
pause
