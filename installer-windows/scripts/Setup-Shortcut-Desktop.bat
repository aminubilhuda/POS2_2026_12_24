@echo off
chcp 65001 >nul
setlocal
set "ROOT=%~dp0"
if "%ROOT:~-1%"=="\" set "ROOT=%ROOT:~0,-1%"

echo Membuat shortcut TokoKu POS di Desktop Anda...
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "$ws = New-Object -ComObject WScript.Shell; " ^
  "$desk = [Environment]::GetFolderPath('Desktop'); " ^
  "$s1 = $ws.CreateShortcut((Join-Path $desk 'TokoKu POS.lnk')); " ^
  "$s1.TargetPath = 'wscript.exe'; " ^
  "$s1.Arguments = '\"%ROOT%\scripts\Launch-POS.vbs\"'; " ^
  "$s1.WorkingDirectory = '%ROOT%'; " ^
  "$s1.IconLocation = '%ROOT%\assets\tokoku.ico,0'; " ^
  "$s1.Description = 'Jalankan TokoKu POS Desktop'; " ^
  "$s1.Save(); " ^
  "$s2 = $ws.CreateShortcut((Join-Path $desk 'TokoKu POS (Server LAN).lnk')); " ^
  "$s2.TargetPath = 'wscript.exe'; " ^
  "$s2.Arguments = '\"%ROOT%\scripts\Launch-POS-LAN.vbs\"'; " ^
  "$s2.WorkingDirectory = '%ROOT%'; " ^
  "$s2.IconLocation = '%ROOT%\assets\tokoku.ico,0'; " ^
  "$s2.Description = 'Jalankan TokoKu POS Mode Server Multi-Kasir LAN'; " ^
  "$s2.Save();"

echo.
echo Selesai! Shortcut "TokoKu POS" dan "TokoKu POS (Server LAN)" sudah muncul di Desktop.
pause
