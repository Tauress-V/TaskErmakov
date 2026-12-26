#!/bin/sh
# Передаём PHP реальный порт localhost при прямом подключении без прокси.
set -eu
external=${SITE_URL##*:}
case "$external" in
  ''|*[!0-9]*) echo "Не удалось определить порт из SITE_URL" >&2; exit 1 ;;
esac
sed -i "/map .*forwarded_server_port {/,/}/s/default [^;]*;/default $external;/" /etc/nginx/nginx.conf
