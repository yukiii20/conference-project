@echo off
rem Live Docker copy of the CMS (your real data, http://localhost:8080). See LIVE_DOCKER.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" -Live restart %*
if not "%CMS_NO_PAUSE%"=="1" pause
