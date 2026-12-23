#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"

OUTPUT="modpackinstaller.blueprint"
rm -f "$OUTPUT"

zip -r "$OUTPUT" \
  conf.yml \
  admin \
  app \
  components \
  routers

echo "Built $OUTPUT successfully."
