@echo off
title Vendor License Studio
start "" http://127.0.0.1:9000
php -S 127.0.0.1:9000 -t "%~dp0"
pause
