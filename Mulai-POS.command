#!/bin/zsh
set -e

ROOT_DIR="$(cd "$(dirname "$0")" && pwd)"
PHP_BIN="/Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php"
if [ ! -x "$PHP_BIN" ]; then
  PHP_BIN="$(which php)"
fi

URL="http://127.0.0.1:8000"

if lsof -iTCP:8000 -sTCP:LISTEN -t >/dev/null 2>&1; then
  echo "Aplikasi POS sudah berjalan di $URL"
  open "$URL"
  exit 0
fi

cd "$ROOT_DIR"
echo "Menjalankan TokoKu POS Desktop di $URL ..."
echo "Tutup jendela ini (Ctrl+C) untuk menghentikan."
(sleep 1 && open "$URL") &
exec "$PHP_BIN" artisan serve --host=127.0.0.1 --port=8000
