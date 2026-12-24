#!/usr/bin/env bash
set -euo pipefail

# Build a ready-to-run TokoKu POS Windows 64-bit Portable ZIP directly from macOS!
# Copy the resulting ZIP to any Windows 10/11 PC, extract, and double-click TokoKu-POS.vbs
# (or run Buat-Shortcut-Desktop.bat to create Desktop shortcuts).

VERSION="${1:-1.0.0}"
INSTALLER_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "$INSTALLER_DIR/.." && pwd)"
CACHE_DIR="$INSTALLER_DIR/cache"
STAGE_DIR="$INSTALLER_DIR/build/stage"
DIST_DIR="$INSTALLER_DIR/dist"

PHP_LOCAL="/Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php"
COMPOSER_LOCAL="/Users/godboy/Library/FlyEnv/app/composer-2.9.8/composer"
if [ ! -x "$PHP_LOCAL" ]; then PHP_LOCAL="$(command -v php)"; fi

mkdir -p "$CACHE_DIR" "$DIST_DIR"

echo "=== TokoKu POS Windows Portable Builder (dari macOS) v$VERSION ==="

# 1. Resolve Public Key ONLY (never private.key)
PUB_KEY="${POS_LICENSE_PUBLIC_KEY:-}"
if [ -z "$PUB_KEY" ] && [ -f "$REPO_ROOT/license-tools/public.key" ]; then
  PUB_KEY="$(tr -d '\r\n' < "$REPO_ROOT/license-tools/public.key")"
fi

# 2. Download official PHP 8.4 Windows x64 NTS ZIP (cached)
PHP_WIN_ZIP="$CACHE_DIR/php-8.4-win64-nts.zip"
if [ ! -f "$PHP_WIN_ZIP" ]; then
  echo "[1/5] Mengunduh PHP 8.4 Windows x64 NTS resmi..."
  DL_PATH="$(curl -fsSL -A "TokoKuPOS-Builder/1.0" "https://windows.php.net/downloads/releases/releases.json" | node -e '
    const data = JSON.parse(require("fs").readFileSync(0, "utf8"));
    process.stdout.write(data?.["8.4"]?.["nts-vs17-x64"]?.zip?.path || "");
  ')"
  if [ -z "$DL_PATH" ]; then
    echo "Gagal mengambil URL PHP 8.4 dari windows.php.net." >&2
    exit 1
  fi
  echo "      Mengunduh: https://windows.php.net/downloads/releases/$DL_PATH"
  curl -fL -A "TokoKuPOS-Builder/1.0" "https://windows.php.net/downloads/releases/$DL_PATH" -o "$PHP_WIN_ZIP"
else
  echo "[1/5] Menggunakan cache PHP 8.4 Windows: $PHP_WIN_ZIP"
fi

# 3. Build Vite production assets
echo "[2/5] Membangun aset Vue produksi (npm run build)..."
(cd "$REPO_ROOT" && npm run build)

# 4. Stage clean production bundle
echo "[3/5] Menyusun paket aplikasi bersih (tanpa license-tools & tanpa rahasia)..."
rm -rf "$STAGE_DIR"
mkdir -p "$STAGE_DIR/php" "$STAGE_DIR/app" "$STAGE_DIR/scripts" "$STAGE_DIR/config" "$STAGE_DIR/assets"

unzip -q "$PHP_WIN_ZIP" -d "$STAGE_DIR/php"
cp "$INSTALLER_DIR/config/php.ini" "$STAGE_DIR/php/php.ini"

rsync -a \
  --exclude='.git' --exclude='.github' --exclude='node_modules' --exclude='tests' \
  --exclude='license-tools' --exclude='installer-windows' --exclude='vendor' \
  --exclude='storage' --exclude='.env' --exclude='.env.backup' --exclude='.env.production' \
  --exclude='database/*.sqlite*' --exclude='.DS_Store' --exclude='prototype.html' \
  --exclude='PRD.md' --exclude='design.md' --exclude='Mulai-POS.command' \
  --exclude='Mulai-Server-LAN.command' --exclude='AGENTS.md' --exclude='CLAUDE.md' \
  --exclude='.phpunit.result.cache' \
  "$REPO_ROOT/" "$STAGE_DIR/app/"

mkdir -p \
  "$STAGE_DIR/app/storage/app/public" \
  "$STAGE_DIR/app/storage/framework/cache/data" \
  "$STAGE_DIR/app/storage/framework/sessions" \
  "$STAGE_DIR/app/storage/framework/views" \
  "$STAGE_DIR/app/storage/logs"

echo "[4/5] Memasang dependensi Composer produksi (--no-dev --optimize-autoloader)..."
if [ -f "$COMPOSER_LOCAL" ]; then
  (cd "$STAGE_DIR/app" && "$PHP_LOCAL" "$COMPOSER_LOCAL" install --no-dev --optimize-autoloader --no-interaction --prefer-dist --ignore-platform-reqs)
else
  (cd "$STAGE_DIR/app" && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --ignore-platform-reqs)
fi

cp "$INSTALLER_DIR/scripts/"* "$STAGE_DIR/scripts/"
cp "$INSTALLER_DIR/assets/"* "$STAGE_DIR/assets/"
sed "s|__PUBLIC_KEY__|$PUB_KEY|g" "$INSTALLER_DIR/config/env.desktop" > "$STAGE_DIR/config/env.desktop"

if [ -f "$REPO_ROOT/Panduan-POS-Desktop.pdf" ]; then
  cp "$REPO_ROOT/Panduan-POS-Desktop.pdf" "$STAGE_DIR/Panduan-POS-Desktop.pdf"
fi

# Root-level convenience files for Portable Windows execution
cat > "$STAGE_DIR/TokoKu-POS.vbs" <<'EOF'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
rootDir = fso.GetParentFolderName(WScript.ScriptFullName)
psScript = fso.BuildPath(rootDir, "scripts\TokoKu-Launcher.ps1")
cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & psScript & """"
shell.Run cmd, 0, False
EOF

cat > "$STAGE_DIR/TokoKu-POS-Server-LAN.vbs" <<'EOF'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
rootDir = fso.GetParentFolderName(WScript.ScriptFullName)
psScript = fso.BuildPath(rootDir, "scripts\TokoKu-Launcher.ps1")
cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & psScript & """ -LanMode"
shell.Run cmd, 0, False
EOF

cp "$INSTALLER_DIR/scripts/Setup-Shortcut-Desktop.bat" "$STAGE_DIR/Buat-Shortcut-Desktop.bat"
cp "$INSTALLER_DIR/scripts/Buka-Firewall-LAN.bat" "$STAGE_DIR/Buka-Firewall-LAN.bat"
cp "$INSTALLER_DIR/scripts/Hubungkan-Kasir-Client.bat" "$STAGE_DIR/Hubungkan-Kasir-Client.bat"

OUT_ZIP="$DIST_DIR/TokoKu-POS-Portable-v${VERSION}-win64.zip"
rm -f "$OUT_ZIP"
echo "[5/5] Mengemas ke ZIP: $OUT_ZIP"
(cd "$STAGE_DIR" && zip -qr "$OUT_ZIP" .)

echo ""
echo "=== SELESAI! ==="
echo "File siap dicopy ke Windows: $OUT_ZIP"
ls -lh "$OUT_ZIP"
