@echo off
setlocal
title Stop College Bus Fuel Servers
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0php_backend\scripts\serve.ps1" -Mode stop
pause
