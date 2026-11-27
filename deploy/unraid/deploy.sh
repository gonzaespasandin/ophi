#!/bin/sh
# Sube el código a Unraid y reconstruye el backend. Se corre desde la Mac, en la raíz del repo:
#   UNRAID=root@10.10.20.20 deploy/unraid/deploy.sh
set -e

: "${UNRAID:?Definí UNRAID=usuario@ip}"
KEY="${UNRAID_KEY:-$HOME/.ssh/ophi_unraid}"
DIR="${UNRAID_DIR:-/mnt/user/appdata/ophim}"
SSH="ssh -i $KEY -o IdentitiesOnly=yes"

cd "$(dirname "$0")/../.."

$SSH "$UNRAID" "mkdir -p '$DIR/src' '$DIR/storage' '$DIR/mysql'"
rsync -az --delete -e "$SSH" \
    --exclude .git --exclude vendor --exclude node_modules --exclude .env --exclude '.phpunit*' \
    --exclude 'storage/logs/*' --exclude 'storage/framework/*' --exclude 'storage/app/*' --exclude 'bootstrap/cache/*.php' \
    ./ "$UNRAID:$DIR/src/"
rsync -az -e "$SSH" deploy/unraid/docker-compose.yml "$UNRAID:$DIR/docker-compose.yml"

$SSH "$UNRAID" "cd '$DIR' && docker compose build app && docker compose up -d --remove-orphans && docker image prune -f >/dev/null"
echo "Listo: https://apiophim.arcxvi.stream"
