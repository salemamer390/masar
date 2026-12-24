@echo off
setlocal
node "%~dp0check-deploy-files.js" %*
exit /b %ERRORLEVEL%
