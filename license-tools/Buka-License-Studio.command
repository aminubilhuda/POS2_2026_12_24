#!/bin/zsh
set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PHP_BIN="/Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php"
if [ ! -x "$PHP_BIN" ]; then
  PHP_BIN="$(which php)"
fi

URL="http://127.0.0.1:9000"

if lsof -iTCP:9000 -sTCP:LISTEN -t >/dev/null 2>&1; then
  echo "Vendor License Studio sudah berjalan di $URL"
  open "$URL"
  exit 0
fi

echo "Menjalankan Vendor License Studio di $URL ..."
echo "Tutup jendela ini (Ctrl+C) untuk menghentikan."
(sleep 1 && open "$URL") &
exec "$PHP_BIN" -S 127.0.0.1:9000 -t "$SCRIPT_DIR"
