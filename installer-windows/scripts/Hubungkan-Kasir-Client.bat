@echo off
chcp 65001 >nul
setlocal
set "ROOT=%~dp0"
if "%ROOT:~-1%"=="\" set "ROOT=%ROOT:~0,-1%"

echo ============================================================
echo   TokoKu POS — Setup PC Kasir Client (Kasir 2-5 + Print USB)
echo ============================================================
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
echo 1. Membuat shortcut Desktop "TokoKu POS (Client)" menuju %URL% ...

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
  "$agentVbs = '%ROOT%\scripts\Launch-Print-Agent.vbs'; " ^
  "if (Test-Path $agentVbs) { " ^
  "  $startup = [Environment]::GetFolderPath('Startup'); " ^
  "  $scA = $ws.CreateShortcut((Join-Path $startup 'TokoKu Print Agent.lnk')); " ^
  "  $scA.TargetPath = 'wscript.exe'; " ^
  "  $scA.Arguments = \"`\"$agentVbs`\"\"; " ^
  "  $scA.WorkingDirectory = '%ROOT%'; " ^
  "  if (Test-Path $icon) { $scA.IconLocation = \"$icon,0\" }; " ^
  "  $scA.Description = 'TokoKu Print Agent USB Lokal (Auto-Start)'; " ^
  "  $scA.Save(); " ^
  "  $scD = $ws.CreateShortcut((Join-Path $desk 'TokoKu Print Agent.lnk')); " ^
  "  $scD.TargetPath = 'wscript.exe'; " ^
  "  $scD.Arguments = \"`\"$agentVbs`\"\"; " ^
  "  $scD.WorkingDirectory = '%ROOT%'; " ^
  "  if (Test-Path $icon) { $scD.IconLocation = \"$icon,0\" }; " ^
  "  $scD.Save(); " ^
  "  Start-Process 'wscript.exe' -ArgumentList \"`\"$agentVbs`\"\"; " ^
  "} " ^
  "Start-Process -FilePath $browser -ArgumentList \"--app=`\"$url`\" --window-size=1366,820\""

echo.
echo Selesai!
echo - Shortcut "TokoKu POS (Client)" sudah terpasang di Desktop.
echo - "TokoKu Print Agent" (cetak USB lokal tanpa sharing) sudah aktif
echo   dan otomatis menyala setiap PC Kasir ini dinyalakan.
echo.
pause
