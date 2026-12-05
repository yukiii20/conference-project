@echo off
rem Scalable Docker test copy (http://localhost:8090). See INFRASTRUCTURE_SETUP.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" restart %*
if not "%CMS_NO_PAUSE%"=="1" pause
