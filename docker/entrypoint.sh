#!/bin/sh
set -e
web=/var/www/html
if [ ! -f "$web/inc/bootstrap.php" ]; then
  echo "panel: first start -- copying the panel into the webroot"
  cp -a /usr/src/wolftv-panel/. "$web/"
fi
# the web installer is not needed here (and the panel warns while it exists)
rm -rf "$web/install"
mkdir -p "$web/data/panel-backups"
chown -R www-data:www-data "$web"

# database, schema, first admin, config.php (idempotent) -- from the image's copy
su -s /bin/sh www-data -c "WOLFTV_WEBROOT=$web php /usr/src/wolftv-panel/install/docker-init.php"

# tick.php every minute (rotation, events, Twitch, pruning)
( while true; do su -s /bin/sh www-data -c "php $web/tick.php" >/dev/null 2>&1 || true; sleep 60; done ) &

exec "$@"
