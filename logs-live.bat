@echo off
REM Logs for the operational CMS (live Docker copy). Sends no email.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" -Live logs %*
if not "%CMS_NO_PAUSE%"=="1" pause
