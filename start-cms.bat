@echo off
REM Starts the Conference CMS (Laravel API 127.0.0.1:4237 + React/Vite 127.0.0.1:5276, served at http://localhost).
REM Manual recovery tool; normally the CMS starts and stops with XAMPP Apache. See XAMPP_AUTOMATIC_STARTUP.md.
REM Arguments are passed to scripts\start-cms.ps1. Set CMS_NO_PAUSE=1 to skip the pause.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\start-cms.ps1" %*
set CMS_EXIT=%ERRORLEVEL%
if not defined CMS_NO_PAUSE pause
exit /b %CMS_EXIT%