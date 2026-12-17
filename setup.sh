#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"

elastic_ip=
if [[ -f .env ]]; then
  elastic_ip=$(sed -n 's/^PATITAS_ELASTIC_IP=//p' .env | tail -n 1)
fi

if [[ -z $elastic_ip ]] && command -v curl >/dev/null; then
  metadata=http://169.254.169.254/latest
  if token=$(curl -fsS --noproxy '*' --max-time 3 -X PUT \
    -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' "$metadata/api/token" 2>/dev/null); then
    elastic_ip=$(curl -fsS --noproxy '*' --max-time 3 \
      -H "X-aws-ec2-metadata-token: $token" "$metadata/meta-data/public-ipv4" 2>/dev/null) || elastic_ip=
  fi
fi

if [[ ! $elastic_ip =~ ^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$ ]]; then
  echo 'No se encontró una IPv4 pública válida. Asocia la IP elástica en EC2 o configura PATITAS_ELASTIC_IP en .env y vuelve a ejecutar sudo bash ./setup.sh.' >&2
  exit 1
fi
IFS=. read -r -a octets <<< "$elastic_ip"
for octet in "${octets[@]}"; do
  if (( octet > 255 )); then
    echo 'La IP elástica debe ser una IPv4 válida.' >&2
    exit 1
  fi
done

umask 077
random_hex() { od -An -v -tx1 -N32 /dev/urandom | tr -d ' \n'; }
if [[ ! -f .env ]]; then
  {
    printf 'DRUPAL_DB_PASSWORD=%s\n' "$(random_hex)"
    printf 'DRUPAL_HASH_SALT=%s\n' "$(random_hex)"
  } > .env
fi
if grep -q '^PATITAS_ELASTIC_IP=' .env; then
  sed -i "s/^PATITAS_ELASTIC_IP=.*/PATITAS_ELASTIC_IP=$elastic_ip/" .env
else
  printf '\nPATITAS_ELASTIC_IP=%s\n' "$elastic_ip" >> .env
fi
export PATITAS_ELASTIC_IP="$elastic_ip"

if ! grep -Eq '^PATITAS_N8N_SECRET=.+$' .env; then
  sed -i '/^PATITAS_N8N_SECRET=/d' .env
  printf '\nPATITAS_N8N_SECRET=%s\n' "$(random_hex)" >> .env
fi

compose=(docker compose -f compose.yaml)
"${compose[@]}" up -d --build --wait web
"${compose[@]}" exec -T web sh -ec '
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
"${compose[@]}" exec -T --user www-data web vendor/bin/drush cr
workflow_file=/workflows/maskotitas-chat.json
workflow_hash=$(sha256sum n8n/maskotitas-chat.json | cut -d ' ' -f 1)
installed_hash=$("${compose[@]}" run --rm --no-deps --entrypoint sh n8n -c '
  if [ -f /home/node/.n8n/.maskotitas-workflow ]; then
    cat /home/node/.n8n/.maskotitas-workflow
  fi
')
if [[ "$installed_hash" != "$workflow_hash" ]]; then
  "${compose[@]}" stop n8n
  if [[ -n "$installed_hash" ]]; then
    "${compose[@]}" run --rm --no-deps n8n unpublish:workflow --id=maskotitasChat01
  fi
  "${compose[@]}" run --rm --no-deps n8n import:workflow --input="$workflow_file"
  "${compose[@]}" run --rm --no-deps n8n publish:workflow --id=maskotitasChat01
  "${compose[@]}" run --rm --no-deps --entrypoint sh n8n -c '
    printf "%s\n" "$1" > /home/node/.n8n/.maskotitas-workflow
  ' sh "$workflow_hash"
fi
"${compose[@]}" up -d --wait n8n

url="http://$elastic_ip"
printf 'Tienda: %s\n' "$url"
"${compose[@]}" exec -T --user www-data web vendor/bin/drush uli --uri="$url"
