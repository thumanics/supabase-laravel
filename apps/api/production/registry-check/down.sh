#!/bin/sh
# Removes everything up.sh and check.sh created (containers, volumes, network,
# generated secrets). The images are kept: `docker rmi sl-reg-api:test sl-reg-web:test`.
set -u

docker rm -f sl-reg-web sl-reg-web-a sl-reg-api sl-reg-redis sl-reg-pg >/dev/null 2>&1
docker volume rm sl-reg-pgdata sl-reg-storage sl-reg-backups >/dev/null 2>&1
docker network rm sl-reg-net >/dev/null 2>&1
# The state directory is removed only when up.sh made it (its marker file).
STATE=${SL_REG_STATE:-/root/sl-reg/state}
if [ -f "$STATE/.sl-reg-state" ]; then
    rm -rf "$STATE"
else
    echo "state directory $STATE left alone (no marker of up.sh in it)"
fi
echo "removed"
