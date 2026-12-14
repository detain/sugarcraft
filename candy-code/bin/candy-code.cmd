@echo off
rem Launch shim for Windows: candy-code/bin/candy-code is a PHP script, which
rem cmd.exe cannot run directly. Exit status is propagated unchanged.
rem CANDY_CODE_PHP names the php.exe to use when the first php on PATH is
rem not PHP 8.4+ (an IDE's bundled PHP, say).
setlocal
set "CANDY_CODE_PHP_EXE=%CANDY_CODE_PHP%"
if "%CANDY_CODE_PHP_EXE%"=="" set "CANDY_CODE_PHP_EXE=php"
"%CANDY_CODE_PHP_EXE%" "%~dp0candy-code" %*
exit /b %ERRORLEVEL%
