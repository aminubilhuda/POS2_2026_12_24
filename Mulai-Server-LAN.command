#!/bin/zsh
set -e

ROOT_DIR="$(cd "$(dirname "$0")" && pwd)"
PHP_BIN="/Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php"
if [ ! -x "$PHP_BIN" ]; then
  PHP_BIN="$(which php)"
fi

LAN_IP="$(ipconfig getifaddr en0 2>/dev/null || ipconfig getifaddr en1 2>/dev/null || echo '127.0.0.1')"

cd "$ROOT_DIR"
echo "====================================================="
echo " TokoKu POS — Mode Server Multi-Kasir (LAN)"
echo "====================================================="
echo " Akses di PC Server : http://127.0.0.1:8000"
echo " Akses di PC Kasir  : http://${LAN_IP}:8000"
echo "-----------------------------------------------------"
echo " Tekan Ctrl+C untuk menghentikan server."
echo ""

export POS_ALLOW_LAN=true
exec "$PHP_BIN" artisan serve --host=0.0.0.0 --port=8000
