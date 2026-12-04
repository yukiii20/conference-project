@echo off
rem Scalable Docker environment (http://localhost:8080). See INFRASTRUCTURE_SETUP.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" stop %*
if not "%CMS_NO_PAUSE%"=="1" pause
