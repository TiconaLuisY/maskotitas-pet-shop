#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

if [[ ${1:-} == --domain && $# == 2 ]]; then
  domain=$2
  if [[ ! $domain =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?\.[a-zA-Z]{2,}$ ]]; then
    echo 'Indica un dominio DNS válido sin protocolo ni ruta.' >&2
    exit 1
  fi
elif (( $# )); then
  echo 'Uso: bash scripts/setup.sh [--domain tienda.ejemplo.com]' >&2
  exit 1
fi

umask 077
random_hex() { od -An -v -tx1 -N32 /dev/urandom | tr -d ' \n'; }
if [[ ! -f .env ]]; then
  {
    printf 'DRUPAL_DB_PASSWORD=%s\n' "$(random_hex)"
    printf 'DRUPAL_HASH_SALT=%s\n' "$(random_hex)"
  } > .env
fi
if ! grep -q '^N8N_ENCRYPTION_KEY=.' .env; then
  printf '\nN8N_ENCRYPTION_KEY=%s\n' "$(random_hex)" >> .env
fi
if [[ ${domain:-} ]]; then
  sed -i '/^PATITAS_DOMAIN=/d' .env
  printf 'PATITAS_DOMAIN=%s\n' "$domain" >> .env
fi
domain=$(sed -n 's/^PATITAS_DOMAIN=//p' .env | tail -n 1)

docker compose up -d --build --wait web
docker compose exec -T web sh -ec '
  if ! vendor/bin/drush status --fields=bootstrap --format=string | grep -q Successful; then
    php scripts/require-empty-database.php
    install_log=$(mktemp)
    trap "rm -f \"\$install_log\"" EXIT
    vendor/bin/drush site:install standard --locale=es --site-name=Maskotitas --account-name=admin --account-mail=admin@patitas.example -y >"$install_log" 2>&1 || {
      sed "/password/I d" "$install_log" >&2
      exit 1
    }
  fi
  chown -R www-data:www-data web/sites/default/files private
  if [ ! -f private/.maskotitas-installed ]; then
    runuser -u www-data -- vendor/bin/drush en patitas_shop -y
    runuser -u www-data -- vendor/bin/drush php:script scripts/seed.php
    runuser -u www-data -- vendor/bin/drush php:script scripts/import-aculi.php
    runuser -u www-data -- vendor/bin/drush cr
    touch private/.maskotitas-installed
  fi
'
if [[ $domain ]]; then
  url="https://$domain"
  docker compose --profile aws up -d proxy
else
  url=http://localhost:8088
fi
printf 'Tienda: %s\n' "$url"
docker compose exec -T --user www-data web vendor/bin/drush uli --uri="$url"
docker compose up -d n8n
docker compose up -d --wait --wait-timeout 130 --no-deps n8n
