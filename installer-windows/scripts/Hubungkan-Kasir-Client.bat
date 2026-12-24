@echo off
chcp 65001 >nul
setlocal
set "ROOT=%~dp0"
if "%ROOT:~-1%"=="\" set "ROOT=%ROOT:~0,-1%"

echo ======================================================
echo   TokoKu POS — Hubungkan PC Kasir Client (Kasir 2-5)
echo ======================================================
echo.
echo Lihat alamat IP di PC Server Utama (klik kanan ikon hijau
echo TokoKu POS di System Tray ^> Info Alamat Multi-Kasir LAN).
echo.
set /p "SERVER_IP=Masukkan IP PC Server (contoh 192.168.1.10): "
if "%SERVER_IP%"=="" (
  echo IP Server tidak boleh kosong.
  pause
  exit /b 1
)

set "PORT=18780"
set /p "PORT_IN=Port Server [Tekan Enter untuk default 18780]: "
if not "%PORT_IN%"=="" set "PORT=%PORT_IN%"

set "URL=http://%SERVER_IP%:%PORT%"
echo.
echo Membuat shortcut Desktop "TokoKu POS (Client)" menuju %URL% ...

powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "$url = '%URL%'; " ^
  "$icon = '%ROOT%\assets\tokoku.ico'; " ^
  "$candidates = @(\"${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe\", \"$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe\", \"$env:ProgramFiles\Google\Chrome\Application\chrome.exe\"); " ^
  "$browser = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1; " ^
  "if (-not $browser) { Start-Process $url; exit 0 } " ^
  "$ws = New-Object -ComObject WScript.Shell; " ^
  "$desk = [Environment]::GetFolderPath('Desktop'); " ^
  "$sc = $ws.CreateShortcut((Join-Path $desk 'TokoKu POS (Client).lnk')); " ^
  "$sc.TargetPath = $browser; " ^
  "$sc.Arguments = \"--app=`\"$url`\" --window-size=1366,820\"; " ^
  "if (Test-Path $icon) { $sc.IconLocation = \"$icon,0\" }; " ^
  "$sc.Description = \"TokoKu POS Client ($url)\"; " ^
  "$sc.Save(); " ^
  "Start-Process -FilePath $browser -ArgumentList \"--app=`\"$url`\" --window-size=1366,820\""

echo.
echo Selesai! Shortcut "TokoKu POS (Client)" sudah terpasang di Desktop.
pause
