@echo off
rem UAT demo through an ngrok HTTPS tunnel (practice copy, synthetic data only). UAT_DEMO_ACCESS.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\demo.ps1" status %*
if not "%CMS_NO_PAUSE%"=="1" pause
