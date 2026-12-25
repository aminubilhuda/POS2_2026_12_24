<#
.SYNOPSIS
    Build TokoKu POS Windows Installer (.exe) and Portable ZIP
.DESCRIPTION
    Jalankan script ini di Windows 10/11 (atau GitHub Actions windows-latest).
    Otomatis mengunduh PHP 8.4 Windows x64 resmi, membangun aset Vue produksi,
    memasang dependency Laravel tanpa dev-packages, membuang license-tools & rahasia,
    dan meng-compile installer .exe memakai Inno Setup 6.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File .\build-windows.ps1 -Version 1.0.0
#>
param(
    [string]$Version = '1.0.0',
    [string]$PublicKey = '',
    [switch]$SkipInstaller,
    [switch]$CreatePortableZip
)

$ErrorActionPreference = 'Stop'

$InstallerRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$RepoRoot      = Split-Path -Parent $InstallerRoot
$CacheDir      = Join-Path $InstallerRoot 'cache'
$StageDir      = Join-Path $InstallerRoot 'build\stage'
$DistDir       = Join-Path $InstallerRoot 'dist'

New-Item -ItemType Directory -Path $CacheDir, $DistDir -Force | Out-Null

Write-Host "=== TokoKu POS Windows Installer Builder v$Version ===" -ForegroundColor Green

# 1. Resolve public license key (NEVER private.key)
if (-not $PublicKey -and $env:POS_LICENSE_PUBLIC_KEY) {
    $PublicKey = $env:POS_LICENSE_PUBLIC_KEY.Trim()
}
$pubKeyFile = Join-Path $RepoRoot 'license-tools\public.key'
if (-not $PublicKey -and (Test-Path $pubKeyFile)) {
    $PublicKey = (Get-Content $pubKeyFile -Raw).Trim()
}
if ($PublicKey) {
    Write-Host "[OK] Public key lisensi ditemukan dan akan ditanam ke env.desktop." -ForegroundColor Cyan
} else {
    Write-Host "[INFO] POS_LICENSE_PUBLIC_KEY kosong (mode demo 14 hari / isi manual nanti)." -ForegroundColor Yellow
}

# 2. Download official PHP 8.4 NTS Windows x64 runtime (cached)
$phpZipPath = Join-Path $CacheDir 'php-8.4-win64-nts.zip'
if (-not (Test-Path $phpZipPath)) {
    Write-Host "[1/6] Mengunduh PHP 8.4 Windows x64 NTS resmi..." -ForegroundColor Cyan
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $relJson = Invoke-RestMethod -Uri 'https://windows.php.net/downloads/releases/releases.json' -UserAgent 'TokoKuPOS-Builder/1.0' -TimeoutSec 30
    $php84 = $relJson.'8.4'
    $zipInfo = $php84.'nts-vs17-x64'.zip
    if (-not $zipInfo -or -not $zipInfo.path) {
        throw "Tidak menemukan paket PHP 8.4 nts-vs17-x64 pada windows.php.net/downloads/releases/releases.json"
    }
    $downloadUrl = "https://windows.php.net/downloads/releases/$($zipInfo.path)"
    Write-Host "      URL: $downloadUrl"
    Invoke-WebRequest -Uri $downloadUrl -OutFile $phpZipPath -UserAgent 'TokoKuPOS-Builder/1.0' -UseBasicParsing
} else {
    Write-Host "[1/6] Menggunakan cache PHP 8.4 Windows x64: $phpZipPath" -ForegroundColor Cyan
}

# 3. Build frontend assets (Vite production build)
Write-Host "[2/6] Membangun aset frontend Vue (npm run build)..." -ForegroundColor Cyan
Push-Location $RepoRoot
try {
    if (-not (Test-Path (Join-Path $RepoRoot 'node_modules'))) {
        npm ci
    }
    npm run build
} finally {
    Pop-Location
}

# 4. Prepare clean staging directory
Write-Host "[3/6] Menyiapkan direktori staging bersih..." -ForegroundColor Cyan
if (Test-Path $StageDir) {
    Remove-Item -Path $StageDir -Recurse -Force
}
$StagePhp     = Join-Path $StageDir 'php'
$StageApp     = Join-Path $StageDir 'app'
$StageScripts = Join-Path $StageDir 'scripts'
$StageConfig  = Join-Path $StageDir 'config'
$StageAssets  = Join-Path $StageDir 'assets'
New-Item -ItemType Directory -Path $StagePhp, $StageApp, $StageScripts, $StageConfig, $StageAssets -Force | Out-Null

# Extract PHP runtime + copy production php.ini
Expand-Archive -Path $phpZipPath -DestinationPath $StagePhp -Force
Copy-Item -Path (Join-Path $InstallerRoot 'config\php.ini') -Destination (Join-Path $StagePhp 'php.ini') -Force

# Copy Laravel application EXCLUDING secrets, license-tools, dev folders, git, installer-windows
Write-Host "[4/6] Menyalin aplikasi Laravel produksi (tanpa license-tools & tanpa rahasia)..." -ForegroundColor Cyan
$excludeDirs = @(
    '.git', '.github', 'node_modules', 'tests', 'license-tools', 'installer-windows',
    'vendor', 'storage', '.idea', '.vscode', '.codex', '.cursor', '.nova', '.zed'
)
$excludeFiles = @(
    '.env', '.env.backup', '.env.production', '.DS_Store', 'Thumbs.db',
    '.phpunit.result.cache', 'prototype.html', 'PRD.md', 'design.md',
    'Mulai-POS.command', 'Mulai-Server-LAN.command', 'AGENTS.md', 'CLAUDE.md'
)

$robocopyArgs = @(
    $RepoRoot, $StageApp, '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP',
    '/XD'
) + $excludeDirs + @('/XF') + $excludeFiles

$rc = Start-Process -FilePath 'robocopy.exe' -ArgumentList $robocopyArgs -Wait -PassThru -NoNewWindow
if ($rc.ExitCode -gt 7) {
    throw "Robocopy gagal dengan kode $($rc.ExitCode)"
}

# Ensure no SQLite dev DB is copied
Get-ChildItem -Path (Join-Path $StageApp 'database') -Filter '*.sqlite*' -ErrorAction SilentlyContinue | Remove-Item -Force

# Create minimal empty storage skeleton inside app (runtime redirects to %LOCALAPPDATA%\TokoKuPOS)
$emptyStorage = @(
    'storage\app\public', 'storage\framework\cache\data',
    'storage\framework\sessions', 'storage\framework\views', 'storage\logs'
)
foreach ($rel in $emptyStorage) {
    New-Item -ItemType Directory -Path (Join-Path $StageApp $rel) -Force | Out-Null
}

# Install production-only Composer dependencies inside staged app
Write-Host "[5/6] Memasang dependensi Composer produksi (--no-dev --optimize-autoloader)..." -ForegroundColor Cyan
$composerPhar = Join-Path $CacheDir 'composer.phar'
if (-not (Test-Path $composerPhar)) {
    Invoke-WebRequest -Uri 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile $composerPhar -UseBasicParsing
}
$stagePhpExe = Join-Path $StagePhp 'php.exe'
$stagePhpIni = Join-Path $StagePhp 'php.ini'

Push-Location $StageApp
try {
    & $stagePhpExe -c $stagePhpIni $composerPhar install --no-dev --optimize-autoloader --no-interaction --prefer-dist
    if ($LASTEXITCODE -ne 0) {
        throw "Composer install gagal (exit code $LASTEXITCODE)"
    }
} finally {
    Pop-Location
}

# Copy launcher scripts, config template (with public key), icon, and PDF manual
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\*') -Destination $StageScripts -Force
Copy-Item -Path (Join-Path $InstallerRoot 'assets\*') -Destination $StageAssets -Force

$envTemplate = Get-Content -Path (Join-Path $InstallerRoot 'config\env.desktop') -Raw -Encoding UTF8
$envTemplate = $envTemplate.Replace('__PUBLIC_KEY__', $PublicKey)
Set-Content -Path (Join-Path $StageConfig 'env.desktop') -Value $envTemplate -Encoding UTF8

$pdfManual = Join-Path $RepoRoot 'Panduan-POS-Desktop.pdf'
if (Test-Path $pdfManual) {
    Copy-Item -Path $pdfManual -Destination (Join-Path $StageDir 'Panduan-POS-Desktop.pdf') -Force
}

# Add root-level launchers for portable users (pointing to scripts\TokoKu-Launcher.ps1)
@'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
rootDir = fso.GetParentFolderName(WScript.ScriptFullName)
psScript = fso.BuildPath(rootDir, "scripts\TokoKu-Launcher.ps1")
cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & psScript & """"
shell.Run cmd, 0, False
'@ | Set-Content -Path (Join-Path $StageDir 'TokoKu-POS.vbs') -Encoding ASCII

@'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
rootDir = fso.GetParentFolderName(WScript.ScriptFullName)
psScript = fso.BuildPath(rootDir, "scripts\TokoKu-Launcher.ps1")
cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & psScript & """ -LanMode"
shell.Run cmd, 0, False
'@ | Set-Content -Path (Join-Path $StageDir 'TokoKu-POS-Server-LAN.vbs') -Encoding ASCII

Copy-Item -Path (Join-Path $InstallerRoot 'scripts\Setup-Shortcut-Desktop.bat') -Destination (Join-Path $StageDir 'Buat-Shortcut-Desktop.bat') -Force
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\Buka-Firewall-LAN.bat') -Destination (Join-Path $StageDir 'Buka-Firewall-LAN.bat') -Force
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\Hubungkan-Kasir-Client.bat') -Destination (Join-Path $StageDir 'Hubungkan-Kasir-Client.bat') -Force

@'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
rootDir = fso.GetParentFolderName(WScript.ScriptFullName)
psScript = fso.BuildPath(rootDir, "scripts\TokoKu-Print-Agent.ps1")
cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & psScript & """"
shell.Run cmd, 0, False
'@ | Set-Content -Path (Join-Path $StageDir 'TokoKu-Print-Agent.vbs') -Encoding ASCII

# Always build the ultra-lightweight Client + USB Print Agent Kit (~15 KB) for PC Kasir 2-5
$ClientStage = Join-Path $InstallerRoot 'build\client-kit'
if (Test-Path $ClientStage) { Remove-Item -Path $ClientStage -Recurse -Force }
New-Item -ItemType Directory -Path (Join-Path $ClientStage 'scripts'), (Join-Path $ClientStage 'assets') -Force | Out-Null
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\TokoKu-Print-Agent.ps1') -Destination (Join-Path $ClientStage 'scripts\') -Force
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\Launch-Print-Agent.vbs') -Destination (Join-Path $ClientStage 'scripts\') -Force
Copy-Item -Path (Join-Path $InstallerRoot 'scripts\Hubungkan-Kasir-Client.bat') -Destination (Join-Path $ClientStage 'Hubungkan-Kasir-Client.bat') -Force
Copy-Item -Path (Join-Path $InstallerRoot 'assets\tokoku.ico') -Destination (Join-Path $ClientStage 'assets\') -Force
Copy-Item -Path (Join-Path $StageDir 'TokoKu-Print-Agent.vbs') -Destination (Join-Path $ClientStage 'TokoKu-Print-Agent.vbs') -Force

$clientZip = Join-Path $DistDir "TokoKu-POS-Client-PrintAgent-v$Version-win64.zip"
if (Test-Path $clientZip) { Remove-Item $clientZip -Force }
Compress-Archive -Path "$ClientStage\*" -DestinationPath $clientZip -CompressionLevel Optimal
Write-Host "[OK] Client + USB Print Agent Kit siap: $clientZip" -ForegroundColor Green

# Optional Portable ZIP
if ($CreatePortableZip -or $SkipInstaller) {
    $zipOut = Join-Path $DistDir "TokoKu-POS-Portable-v$Version-win64.zip"
    if (Test-Path $zipOut) { Remove-Item $zipOut -Force }
    Write-Host "[ZIP] Membuat paket portable: $zipOut" -ForegroundColor Cyan
    Compress-Archive -Path "$StageDir\*" -DestinationPath $zipOut -CompressionLevel Optimal
    Write-Host "[OK] Portable ZIP siap: $zipOut" -ForegroundColor Green
}

# 6. Compile Inno Setup .exe installer
if (-not $SkipInstaller) {
    Write-Host "[6/6] Meng-compile installer .exe dengan Inno Setup..." -ForegroundColor Cyan
    $isccCandidates = @(
        "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
        "$env:ProgramFiles\Inno Setup 6\ISCC.exe",
        "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
    )
    $iscc = $isccCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
    if (-not $iscc) {
        $cmd = Get-Command iscc.exe -ErrorAction SilentlyContinue
        if ($cmd) { $iscc = $cmd.Source }
    }
    if (-not $iscc) {
        throw "Inno Setup 6 (ISCC.exe) tidak ditemukan. Install dari https://jrsoftware.org/isinfo.php atau jalankan dengan -SkipInstaller -CreatePortableZip."
    }

    $issFile = Join-Path $InstallerRoot 'TokoKuPOS.iss'
    & $iscc "/DAppVersion=$Version" $issFile
    if ($LASTEXITCODE -ne 0) {
        throw "Inno Setup gagal dengan exit code $LASTEXITCODE"
    }

    $exeOut = Join-Path $DistDir "TokoKu-POS-Setup-v$Version-win64.exe"
    Write-Host ""
    Write-Host "=== SELESAI! Installer Windows siap diuji: ===" -ForegroundColor Green
    Write-Host "    $exeOut" -ForegroundColor White
}
