@echo off
REM Brevo connection and email queue check for the operational CMS (live Docker copy). Sends no email.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\scalable.ps1" -Live email-check %*
if not "%CMS_NO_PAUSE%"=="1" pause
