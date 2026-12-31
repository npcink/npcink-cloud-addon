#!/usr/bin/env bash
# Disposable WP Core HTTP API test. Mock Cloud at pre_http_request, never use a real site.
set -euo pipefail
cd "$(dirname "$0")/../.."
out=$(mktemp -d)
trap 'if [[ -f "$out/result.json" ]]; then unlink "$out/result.json"; fi; rmdir "$out"' EXIT
npm_config_offline=true npx --yes @wp-playground/cli@3.1.44 run-blueprint \
  --wp=7.0.4 --php=8.2 --mount-before-install="$PWD:/wordpress/wp-content/plugins/npcink-cloud-addon" \
  --mount-before-install="$out:/g1-evidence" --blueprint=tests/playground/managed-agent.json
cat "$out/result.json"
printf '\n'
