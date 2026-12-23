@echo off
rem Starts the UAT practice copy (the Docker TEST copy: http://localhost:8090, synthetic data only, every e-mail caught at
rem http://localhost:8026) on the final verified release-candidate images (conference-cms:candidate). Never the live copy.
rem start-scalable.bat would start the older :local images instead. Stop with stop-scalable.bat. UAT_GUIDE.md section 2.
setlocal
set "ENVF=%LOCALAPPDATA%\ConferenceCMS\scalable\scalable.env"
if not exist "%ENVF%" (echo The test copy has not been created on this computer: UAT_GUIDE.md section 2. & goto end)
docker image inspect conference-cms:candidate conference-cms-gateway:candidate >nul 2>&1
if errorlevel 1 (echo The release-candidate images are missing on this computer: UAT_GUIDE.md section 2. & goto end)
docker compose -p cms-scalable --env-file "%ENVF%" -f "%~dp0deploy\scalable\compose.yaml" -f "%~dp0deploy\scalable\candidate.yaml" up -d --no-build --wait
if errorlevel 1 (echo PROBLEM: the practice copy did not start. Run status-scalable.bat and see UAT_GUIDE.md section 2. & goto end)
echo.
echo Ready: http://localhost:8090/c/uat-2027   (practice copy, synthetic data only)
echo Caught e-mail: http://localhost:8026
echo Accounts and password: UAT_GUIDE.md section 3
:end
if not "%CMS_NO_PAUSE%"=="1" pause
