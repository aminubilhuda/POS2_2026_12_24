@echo off
chcp 65001 >nul
setlocal
echo ======================================================
echo   TokoKu POS — Buka Windows Firewall Multi-Kasir LAN
echo ======================================================
echo.
echo Menambahkan aturan Firewall port TCP 18780 (Private LAN)...
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "Start-Process -Verb RunAs -Wait -FilePath 'netsh.exe' -ArgumentList 'advfirewall firewall delete rule name=\"TokoKu POS LAN (Port 18780)\"'; " ^
  "Start-Process -Verb RunAs -Wait -FilePath 'netsh.exe' -ArgumentList 'advfirewall firewall add rule name=\"TokoKu POS LAN (Port 18780)\" dir=in action=allow protocol=TCP localport=18780 profile=private'"

echo.
echo Selesai! PC Kasir 2-5 di jaringan WiFi/LAN yang sama kini dapat
echo terhubung ke PC Server ini pada port 18780.
echo.
pause
