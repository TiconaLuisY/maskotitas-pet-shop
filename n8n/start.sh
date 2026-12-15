#!/bin/sh
set -eu
marker=/home/node/.n8n/.maskotitas-workflow-installed
if [ ! -f "$marker" ]; then
  n8n import:workflow --input=/bootstrap/maskotitas-chat.json
  n8n publish:workflow --id=MaskotitasChat01
  touch "$marker"
fi
exec n8n start
