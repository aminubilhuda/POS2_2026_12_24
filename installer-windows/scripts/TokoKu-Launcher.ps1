<#
.SYNOPSIS
    TokoKu POS Desktop Launcher & Windows System Tray Controller
.DESCRIPTION
    Menjalankan backend Laravel + PHP portable secara silent di background pada port
    khusus (default 18780, otomatis mencari port kosong 18780-18799 jika terpakai),
    menyimpan database & backup dengan aman di %LOCALAPPDATA%\TokoKuPOS,
    membuka jendela desktop bersih (Edge/Chrome App Mode), dan menyediakan
    ikon System Tray untuk mengelola Single-PC maupun Multi-Kasir LAN.
#>
param(
    [switch]$LanMode,
    [int]$Port = 18780,
    [switch]$NoBrowser
)

$ErrorActionPreference = 'Stop'

# Load Windows Forms for System Tray & dialogs (built into Windows 10/11)
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

# Resolve installation directory (parent of scripts\)
$ScriptDir  = Split-Path -Parent $MyInvocation.MyCommand.Path
$InstallDir = Split-Path -Parent $ScriptDir
$AppDir     = Join-Path $InstallDir 'app'
$PublicDir  = Join-Path $AppDir 'public'
$RouterPhp  = Join-Path $ScriptDir 'router.php'
$PhpDir     = Join-Path $InstallDir 'php'
$PhpExtDir  = Join-Path $PhpDir 'ext'
$PhpExe     = Join-Path $PhpDir 'php.exe'
$BasePhpIni = Join-Path $PhpDir 'php.ini'
$IconPath   = Join-Path $InstallDir 'assets\tokoku.ico'

# Writable per-user data directory (safe when installed in C:\Program Files\TokoKu POS)
$DataDir       = Join-Path $env:LOCALAPPDATA 'TokoKuPOS'
$StorageDir    = Join-Path $DataDir 'storage'
$CacheDir      = Join-Path $DataDir 'cache'
$EnvFile       = Join-Path $DataDir '.env'
$DbFile        = Join-Path $DataDir 'database.sqlite'
$RuntimePhpIni = Join-Path $DataDir 'php.runtime.ini'
$PortStateFile = Join-Path $DataDir 'active.port'
$LogFile       = Join-Path $StorageDir 'logs\launcher.log'
$ServerErrLog  = Join-Path $StorageDir 'logs\server-error.log'

$Utf8NoBom = New-Object System.Text.UTF8Encoding($false)

function Write-Utf8NoBom([string]$Path, [string]$Content) {
    [System.IO.File]::WriteAllText($Path, $Content, $Utf8NoBom)
}

function Write-LauncherLog([string]$Message) {
    try {
        $dir = Split-Path -Parent $LogFile
        if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        $ts = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
        [System.IO.File]::AppendAllText($LogFile, "[$ts] $Message`r`n", $Utf8NoBom)
    } catch {}
}

function Get-LanIpAddress {
    try {
        $ips = [System.Net.Dns]::GetHostAddresses([System.Net.Dns]::GetHostName()) |
            Where-Object {
                $_.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetwork -and
                -not $_.IPAddressToString.StartsWith('127.') -and
                -not $_.IPAddressToString.StartsWith('169.254.')
            }
        if ($ips) { return $ips[0].IPAddressToString }
    } catch {}
    return '127.0.0.1'
}

function Open-PosWindow([string]$Url) {
    $browserCandidates = @(
        "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
        "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
        "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
        "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
        "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
    )

    $profileDir = Join-Path $DataDir 'browser-profile'
    foreach ($browser in $browserCandidates) {
        if ($browser -and (Test-Path $browser)) {
            $args = "--app=`"$Url`" --user-data-dir=`"$profileDir`" --window-size=1366,820 --disable-features=TranslateUI"
            Start-Process -FilePath $browser -ArgumentList $args | Out-Null
            return
        }
    }

    Start-Process $Url | Out-Null
}

function Test-PortInUse([int]$CheckPort) {
    try {
        $client = New-Object System.Net.Sockets.TcpClient
        $async = $client.BeginConnect('127.0.0.1', $CheckPort, $null, $null)
        $ok = $async.AsyncWaitHandle.WaitOne(200, $false)
        if ($ok -and $client.Connected) {
            $client.EndConnect($async)
            $client.Close()
            return $true
        }
        $client.Close()
    } catch {}
    return $false
}

function Find-AvailablePort([int]$PreferredPort) {
    for ($p = $PreferredPort; $p -lt ($PreferredPort + 25); $p++) {
        if (-not (Test-PortInUse $p)) {
            return $p
        }
    }
    return $PreferredPort
}

# Single-instance mutex so clicking the desktop icon again opens the running POS window
$mutexCreated = $false
$mutex = New-Object System.Threading.Mutex($true, 'Global\TokoKuPOSDesktopInstance', [ref]$mutexCreated)
if (-not $mutexCreated) {
    $runningPort = $Port
    if (Test-Path $PortStateFile) {
        $saved = (Get-Content -Path $PortStateFile -Raw).Trim()
        if ($saved -match '^\d+$') { $runningPort = [int]$saved }
    }
    if (-not $NoBrowser) {
        Open-PosWindow "http://127.0.0.1:$runningPort"
    }
    exit 0
}

# Validate bundled runtime
if (-not (Test-Path $PhpExe)) {
    [System.Windows.Forms.MessageBox]::Show(
        "Runtime PHP portable tidak ditemukan di:`n$PhpExe`n`nSilakan ekstrak ulang atau install ulang TokoKu POS.",
        'TokoKu POS — Error Runtime',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Error
    ) | Out-Null
    exit 1
}

# Ensure writable data directory structure
$dirs = @(
    $DataDir,
    $CacheDir,
    (Join-Path $StorageDir 'app\backups'),
    (Join-Path $StorageDir 'app\private'),
    (Join-Path $StorageDir 'app\public'),
    (Join-Path $StorageDir 'framework\cache\data'),
    (Join-Path $StorageDir 'framework\sessions'),
    (Join-Path $StorageDir 'framework\testing'),
    (Join-Path $StorageDir 'framework\views'),
    (Join-Path $StorageDir 'logs')
)
foreach ($d in $dirs) {
    if (-not (Test-Path $d)) {
        New-Item -ItemType Directory -Path $d -Force | Out-Null
    }
}

# Generate runtime php.ini with ABSOLUTE extension_dir & opcache path (works regardless of WorkingDirectory)
$extDirForward = $PhpExtDir.Replace('\', '/')
$opcacheDll    = (Join-Path $PhpExtDir 'php_opcache.dll').Replace('\', '/')
$errLogForward = $ServerErrLog.Replace('\', '/')
$iniText = if (Test-Path $BasePhpIni) { [System.IO.File]::ReadAllText($BasePhpIni) } else { "[PHP]`r`n" }
$iniText = $iniText -replace '(?m)^extension_dir\s*=.*$', "extension_dir = `"$extDirForward`""
$iniText = $iniText -replace '(?m)^zend_extension\s*=.*$', "zend_extension = `"$opcacheDll`""
if ($iniText -notmatch '(?m)^error_log\s*=') {
    $iniText += "`r`nerror_log = `"$errLogForward`"`r`n"
}
Write-Utf8NoBom $RuntimePhpIni $iniText

# First-run initialization: generate .env (UTF-8 without BOM), unique APP_KEY, SQLite DB
$isFirstRun = -not (Test-Path $EnvFile)
if ($isFirstRun) {
    $envTemplate = Join-Path $InstallDir 'config\env.desktop'
    if (Test-Path $envTemplate) {
        $content = [System.IO.File]::ReadAllText($envTemplate)
    } else {
        $content = "APP_NAME=`"TokoKu POS`"`r`nAPP_ENV=production`r`nAPP_KEY=`r`nAPP_DEBUG=false`r`nDB_CONNECTION=sqlite`r`nSESSION_DRIVER=file`r`nCACHE_STORE=file`r`n"
    }

    $bytes = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $rng.GetBytes($bytes)
    $appKey = 'base64:' + [Convert]::ToBase64String($bytes)

    $escapedDb = $DbFile.Replace('\', '/')
    $content = $content -replace '(?m)^APP_KEY=.*$', "APP_KEY=$appKey"
    $content = $content -replace '(?m)^DB_DATABASE=.*$', "DB_DATABASE=`"$escapedDb`""
    if ($content -notmatch '(?m)^DB_DATABASE=') {
        $content += "`r`nDB_DATABASE=`"$escapedDb`"`r`n"
    }
    if ($LanMode) {
        $content = $content -replace '(?m)^POS_ALLOW_LAN=.*$', 'POS_ALLOW_LAN=true'
    }

    Write-Utf8NoBom $EnvFile $content
    Write-LauncherLog "Initialized fresh .env at $EnvFile"
} else {
    # Strip any UTF-8 BOM from previous versions cleanly
    $existing = [System.IO.File]::ReadAllText($EnvFile)
    if ($existing.Length -gt 0 -and [int]$existing[0] -eq 0xFEFF) {
        $existing = $existing.Substring(1)
        Write-Utf8NoBom $EnvFile $existing
    }
}

if (-not (Test-Path $DbFile)) {
    New-Item -ItemType File -Path $DbFile -Force | Out-Null
}

# Read saved POS_ALLOW_LAN and optional custom POS_PORT from .env
$script:CurrentLanMode = $LanMode.IsPresent
$envRaw = [System.IO.File]::ReadAllText($EnvFile)
if (-not $script:CurrentLanMode -and $envRaw -match '(?m)^POS_ALLOW_LAN\s*=\s*(true|1)\s*$') {
    $script:CurrentLanMode = $true
}
if ($envRaw -match '(?m)^POS_PORT\s*=\s*(\d+)\s*$') {
    $Port = [int]$Matches[1]
}
$script:ActivePort = Find-AvailablePort $Port

# Sync APP_URL & POS_PORT in .env
$envUpdated = $envRaw
if ($envUpdated -match '(?m)^APP_URL=.*$') {
    $envUpdated = $envUpdated -replace '(?m)^APP_URL=.*$', "APP_URL=http://127.0.0.1:$($script:ActivePort)"
}
Write-Utf8NoBom $EnvFile $envUpdated

# Environment variables passed to PHP child processes so C:\Program Files\TokoKu POS stays 100% read-only
$env:POS_DATA_DIR        = $DataDir
$env:APP_SERVICES_CACHE  = Join-Path $CacheDir 'services.php'
$env:APP_PACKAGES_CACHE  = Join-Path $CacheDir 'packages.php'
$env:APP_EVENTS_CACHE    = Join-Path $CacheDir 'events.php'
$env:APP_ROUTES_CACHE    = Join-Path $CacheDir 'routes-v7.php'
$env:APP_CONFIG_CACHE    = Join-Path $CacheDir 'config.php'

function Invoke-Artisan([string[]]$ArtisanArgs) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe
    $quotedArgs = @("-c", "`"$RuntimePhpIni`"", "`"$(Join-Path $AppDir 'artisan')`"") + $ArtisanArgs
    $psi.Arguments = ($quotedArgs -join ' ')
    $psi.WorkingDirectory = $AppDir
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true

    $proc = [System.Diagnostics.Process]::Start($psi)
    $stdout = $proc.StandardOutput.ReadToEnd()
    $stderr = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit()
    Write-LauncherLog "artisan $($ArtisanArgs -join ' ') -> exit $($proc.ExitCode)"
    if ($stdout) { Write-LauncherLog "STDOUT: $($stdout.Trim())" }
    if ($stderr) { Write-LauncherLog "STDERR: $($stderr.Trim())" }
    return @{ Code = $proc.ExitCode; Stdout = $stdout; Stderr = $stderr }
}

# Verify PHP binary runs cleanly (catches missing Visual C++ Redistributable 0xC0000135 immediately)
$migRes = Invoke-Artisan @('migrate', '--force', '--no-interaction')
if ($migRes.Code -eq -1073741515 -or $migRes.Code -eq 3221225781) {
    [System.Windows.Forms.MessageBox]::Show(
        "PHP tidak dapat dijalankan karena komponen Windows 'Microsoft Visual C++ 2015-2022 Redistributable (x64)' belum terpasang.`n`nUnduh dan install vc_redist.x64.exe resmi dari Microsoft, lalu buka TokoKu POS lagi.",
        'TokoKu POS — Prasyarat Windows',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Warning
    ) | Out-Null
    $mutex.ReleaseMutex()
    exit 1
}

# Always ensure default roles, payment methods, settings & terminal K1 exist (100% idempotent via firstOrCreate)
if ($migRes.Code -eq 0) {
    Invoke-Artisan @('db:seed', '--class=PosDefaultsSeeder', '--force', '--no-interaction') | Out-Null
}

# Server process management (single-process PHP built-in server via router.php)
$script:ServerProc = $null

function Start-PosServer([bool]$AllowLan) {
    Stop-PosServer

    # Pick available port (uses preferred port 18780, falls back automatically if busy)
    $script:ActivePort = Find-AvailablePort $Port
    Write-Utf8NoBom $PortStateFile "$($script:ActivePort)"

    $env:POS_ALLOW_LAN = if ($AllowLan) { 'true' } else { 'false' }
    $bindHost = if ($AllowLan) { '0.0.0.0' } else { '127.0.0.1' }

    # Persist POS_ALLOW_LAN and APP_URL to .env
    if (Test-Path $EnvFile) {
        $raw = [System.IO.File]::ReadAllText($EnvFile)
        $val = if ($AllowLan) { 'true' } else { 'false' }
        if ($raw -match '(?m)^POS_ALLOW_LAN=.*$') {
            $raw = $raw -replace '(?m)^POS_ALLOW_LAN=.*$', "POS_ALLOW_LAN=$val"
        } else {
            $raw += "`r`nPOS_ALLOW_LAN=$val`r`n"
        }
        if ($raw -match '(?m)^APP_URL=.*$') {
            $raw = $raw -replace '(?m)^APP_URL=.*$', "APP_URL=http://127.0.0.1:$($script:ActivePort)"
        }
        Write-Utf8NoBom $EnvFile $raw
    }

    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe
    $psi.Arguments = "-c `"$RuntimePhpIni`" -S $bindHost`:$($script:ActivePort) -t `"$PublicDir`" `"$RouterPhp`""
    $psi.WorkingDirectory = $PublicDir
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true

    $script:ServerProc = [System.Diagnostics.Process]::Start($psi)
    $script:CurrentLanMode = $AllowLan
    Write-LauncherLog "Started server PID=$($script:ServerProc.Id) bind=$bindHost`:$($script:ActivePort) LAN=$AllowLan"

    # Wait up to 10 seconds for server socket to listen
    for ($i = 0; $i -lt 40; $i++) {
        if (Test-PortInUse $script:ActivePort) { return $true }
        if ($script:ServerProc.HasExited) {
            Write-LauncherLog "Server exited early with code $($script:ServerProc.ExitCode)"
            return $false
        }
        Start-Sleep -Milliseconds 250
    }
    return (Test-PortInUse $script:ActivePort)
}

function Stop-PosServer {
    if ($script:ServerProc -and -not $script:ServerProc.HasExited) {
        try {
            $script:ServerProc.Kill()
            $script:ServerProc.WaitForExit(3000) | Out-Null
            Write-LauncherLog "Stopped server PID=$($script:ServerProc.Id)"
        } catch {}
    }
    $script:ServerProc = $null
}

$started = Start-PosServer $script:CurrentLanMode
if (-not $started) {
    $detail = ''
    if (Test-Path $ServerErrLog) {
        $tail = (Get-Content -Path $ServerErrLog -Tail 5 -ErrorAction SilentlyContinue) -join "`n"
        if ($tail) { $detail = "`n`nDetail error:`n$tail" }
    }
    [System.Windows.Forms.MessageBox]::Show(
        "Gagal menjalankan server TokoKu POS pada port $($script:ActivePort).$detail`n`nCek log di:`n$LogFile",
        'TokoKu POS — Gagal Mulai',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Error
    ) | Out-Null
    Stop-PosServer
    $mutex.ReleaseMutex()
    exit 1
}

if (-not $NoBrowser) {
    Open-PosWindow "http://127.0.0.1:$($script:ActivePort)"
}

# Build Windows System Tray Icon & Context Menu
$tray = New-Object System.Windows.Forms.NotifyIcon
if (Test-Path $IconPath) {
    $tray.Icon = New-Object System.Drawing.Icon($IconPath)
} else {
    $tray.Icon = [System.Drawing.SystemIcons]::Application
}
$tray.Visible = $true

function Update-TrayText {
    if ($script:CurrentLanMode) {
        $ip = Get-LanIpAddress
        $tray.Text = "TokoKu POS (LAN: $ip`:$($script:ActivePort))"
    } else {
        $tray.Text = "TokoKu POS (Port $($script:ActivePort))"
    }
}
Update-TrayText

$menu = New-Object System.Windows.Forms.ContextMenuStrip

$miOpen = $menu.Items.Add('Buka TokoKu POS')
$miOpen.Font = New-Object System.Drawing.Font($miOpen.Font, [System.Drawing.FontStyle]::Bold)
$miOpen.Add_Click({ Open-PosWindow "http://127.0.0.1:$($script:ActivePort)" })

$miLanInfo = $menu.Items.Add('Info Alamat Multi-Kasir LAN...')
$miLanInfo.Add_Click({
    $ip = Get-LanIpAddress
    $modeLabel = if ($script:CurrentLanMode) { 'AKTIF (Multi-Kasir LAN)' } else { 'NONAKTIF (Hanya PC Ini)' }
    $url = "http://$ip`:$($script:ActivePort)"
    $msg = "Status Server: $modeLabel`nAlamat PC Ini: http://127.0.0.1:$($script:ActivePort)`nAlamat Kasir LAN: $url`n`nKlik OK untuk menyalin alamat LAN ke clipboard."
    $res = [System.Windows.Forms.MessageBox]::Show($msg, 'TokoKu POS — Multi-Kasir LAN', [System.Windows.Forms.MessageBoxButtons]::OKCancel, [System.Windows.Forms.MessageBoxIcon]::Information)
    if ($res -eq [System.Windows.Forms.DialogResult]::OK) {
        [System.Windows.Forms.Clipboard]::SetText($url)
    }
})

$miToggleLan = $menu.Items.Add($(if ($script:CurrentLanMode) { 'Matikan Mode Server LAN' } else { 'Aktifkan Mode Server LAN (Multi-Kasir)' }))
$miToggleLan.Add_Click({
    $nextMode = -not $script:CurrentLanMode
    Start-PosServer $nextMode | Out-Null
    $miToggleLan.Text = if ($script:CurrentLanMode) { 'Matikan Mode Server LAN' } else { 'Aktifkan Mode Server LAN (Multi-Kasir)' }
    Update-TrayText
    $ip = Get-LanIpAddress
    $tip = if ($script:CurrentLanMode) { "Mode Multi-Kasir LAN aktif di http://$ip`:$($script:ActivePort)" } else { "Mode Lokal aktif (http://127.0.0.1:$($script:ActivePort))" }
    $tray.ShowBalloonTip(4000, 'TokoKu POS', $tip, [System.Windows.Forms.ToolTipIcon]::Info)
})

$menu.Items.Add('-') | Out-Null

$miBackup = $menu.Items.Add('Buka Folder Data & Backup')
$miBackup.Add_Click({ Start-Process explorer.exe $DataDir | Out-Null })

$miRestart = $menu.Items.Add('Restart Server POS')
$miRestart.Add_Click({
    Start-PosServer $script:CurrentLanMode | Out-Null
    Update-TrayText
    $tray.ShowBalloonTip(3000, 'TokoKu POS', "Server POS aktif kembali pada port $($script:ActivePort).", [System.Windows.Forms.ToolTipIcon]::Info)
})

$menu.Items.Add('-') | Out-Null

$miExit = $menu.Items.Add('Keluar (Matikan Server POS)')
$miExit.Add_Click({
    $tray.Visible = $false
    Stop-PosServer
    [System.Windows.Forms.Application]::Exit()
})

$tray.ContextMenuStrip = $menu
$tray.Add_DoubleClick({ Open-PosWindow "http://127.0.0.1:$($script:ActivePort)" })

$startMsg = if ($script:CurrentLanMode) {
    "Server Multi-Kasir LAN aktif di http://$(Get-LanIpAddress):$($script:ActivePort)"
} else {
    "TokoKu POS berjalan pada port $($script:ActivePort). Klik kanan ikon ini untuk menu."
}
$tray.ShowBalloonTip(3500, 'TokoKu POS Aktif', $startMsg, [System.Windows.Forms.ToolTipIcon]::Info)

try {
    [System.Windows.Forms.Application]::Run()
} finally {
    $tray.Visible = $false
    $tray.Dispose()
    Stop-PosServer
    try { $mutex.ReleaseMutex() } catch {}
    $mutex.Dispose()
}
