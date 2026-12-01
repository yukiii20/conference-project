@echo off
REM Stops the Conference CMS servers these scripts started (MySQL and Apache keep running).
REM Manual recovery tool; normally the CMS starts and stops with XAMPP Apache. See XAMPP_AUTOMATIC_STARTUP.md.
REM Arguments are passed to scripts\stop-cms.ps1. Set CMS_NO_PAUSE=1 to skip the pause.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\stop-cms.ps1" %*
set CMS_EXIT=%ERRORLEVEL%
if not defined CMS_NO_PAUSE pause
exit /b %CMS_EXIT%