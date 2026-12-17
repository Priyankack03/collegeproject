@echo off
setlocal
title College Bus Fuel API - Windows Firewall Helper

set "FW_SCRIPT=%~dp0php_backend\scripts\fix_windows_firewall.ps1"
if not exist "%FW_SCRIPT%" (
    echo [ERROR] Firewall script not found: "%FW_SCRIPT%"
    pause
    exit /b 1
)

net session >nul 2>&1
if %errorlevel% equ 0 goto :RUN_DIRECT

echo Requesting Administrator permission to allow TCP port 5000 on your local subnet...
powershell -NoProfile -ExecutionPolicy Bypass -Command "try { $s = $env:FW_SCRIPT; $q = [string][char]34; $p = Start-Process -FilePath 'powershell.exe' -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File',($q + $s + $q)) -Verb RunAs -Wait -PassThru; exit $p.ExitCode } catch { Write-Host '[ERROR] Administrator approval was cancelled or could not start elevated PowerShell.'; exit 1 }"
set "FW_EXIT=%errorlevel%"
if %FW_EXIT% neq 0 goto :FAILED

echo.
echo Verifying Windows Firewall rules after update...
powershell -NoProfile -ExecutionPolicy Bypass -File "%FW_SCRIPT%" -CheckOnly
set "CHK_EXIT=%errorlevel%"
if %CHK_EXIT% neq 0 goto :VERIFY_FAILED

echo.
echo [SUCCESS] Windows Firewall is enabled and permits your local hotspot/LAN subnet on TCP port 5000.
pause
exit /b 0

:RUN_DIRECT
powershell -NoProfile -ExecutionPolicy Bypass -File "%FW_SCRIPT%"
set "FW_EXIT=%errorlevel%"
if %FW_EXIT% neq 0 goto :FAILED
echo.
echo [SUCCESS] Windows Firewall is enabled and permits your local hotspot/LAN subnet on TCP port 5000.
pause
exit /b 0

:FAILED
echo.
echo [ERROR] Administrator approval was cancelled or firewall update failed ^(exit code %FW_EXIT%^).
pause
exit /b %FW_EXIT%

:VERIFY_FAILED
echo.
echo [ERROR] Firewall verification detected remaining blocking rules ^(exit code %CHK_EXIT%^).
pause
exit /b %CHK_EXIT%
