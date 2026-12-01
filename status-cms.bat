@echo off
REM Shows the state of Apache, MySQL, the Laravel API, React, health, ports, auto-start and logs.
REM Manual recovery tool; normally the CMS starts and stops with XAMPP Apache. See XAMPP_AUTOMATIC_STARTUP.md.
REM Arguments are passed to scripts\status-cms.ps1. Set CMS_NO_PAUSE=1 to skip the pause.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\status-cms.ps1" %*
set CMS_EXIT=%ERRORLEVEL%
if not defined CMS_NO_PAUSE pause
exit /b %CMS_EXIT%