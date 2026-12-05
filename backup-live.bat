@echo off
rem Backs up the live Docker copy (database, files, checksums) and proves the backup restores. See LIVE_DOCKER.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" -Live backup %*
if not "%CMS_NO_PAUSE%"=="1" pause
