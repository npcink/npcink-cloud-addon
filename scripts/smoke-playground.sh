#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
PLAYGROUND_CLI_VERSION="${NPCINK_PLAYGROUND_CLI_VERSION:-3.1.43}"
PLAYGROUND_WP_VERSION="${NPCINK_PLAYGROUND_WP_VERSION:-https://wordpress.org/wordpress-7.0.4.zip}"
PLAYGROUND_PHP_VERSION="${NPCINK_PLAYGROUND_PHP_VERSION:-8.2}"
PLAYGROUND_PORT="${NPCINK_PLAYGROUND_PORT:-9417}"
BLUEPRINT="${ROOT_DIR}/tests/playground/blueprint.json"
MU_PLUGIN_DIR="${ROOT_DIR}/tests/playground/mu-plugins"
RESULT_PATH="/wp-json/npcink-cloud-addon-playground/v1/smoke"
SITE_KNOWLEDGE_RESULT_PATH="${RESULT_PATH}?mode=site_knowledge"
TEMP_DIR=""
SERVER_PID=""

fail() {
	echo "[fail] $*" >&2
	exit 1
}

cleanup() {
	local status=$?
	if [ -n "${SERVER_PID}" ] && kill -0 "${SERVER_PID}" 2>/dev/null; then
		kill "${SERVER_PID}" 2>/dev/null || true
		wait "${SERVER_PID}" 2>/dev/null || true
	fi
	if [ -n "${TEMP_DIR}" ] && [ -d "${TEMP_DIR}" ]; then
		rm -rf "${TEMP_DIR}"
	fi
	exit "${status}"
}
trap cleanup EXIT INT TERM

case "${PLAYGROUND_PORT}" in
	*[!0-9]* | '') fail 'NPCINK_PLAYGROUND_PORT must be a TCP port number.' ;;
esac

if [ "${PLAYGROUND_PORT}" -lt 1024 ] || [ "${PLAYGROUND_PORT}" -gt 65535 ]; then
	fail 'NPCINK_PLAYGROUND_PORT must be between 1024 and 65535.'
fi

command -v node >/dev/null 2>&1 || fail 'Node.js 20.18 or later is required for WordPress Playground CLI.'
command -v npx >/dev/null 2>&1 || fail 'npx is required for WordPress Playground CLI.'
command -v curl >/dev/null 2>&1 || fail 'curl is required for Playground smoke verification.'
command -v unzip >/dev/null 2>&1 || fail 'unzip is required for Playground cache verification.'

NODE_VERSION="$(node -p 'process.versions.node')"
if ! node -e '
const [major, minor] = process.versions.node.split(".").map(Number);
process.exit(major > 20 || (major === 20 && minor >= 18) ? 0 : 1);
'; then
	fail "Node.js 20.18 or later is required; found v${NODE_VERSION}."
fi

if [ ! -f "${BLUEPRINT}" ] || [ ! -d "${MU_PLUGIN_DIR}" ]; then
	fail 'Playground Blueprint or ephemeral MU-plugin fixture is missing.'
fi

if lsof -nP -iTCP:"${PLAYGROUND_PORT}" -sTCP:LISTEN >/dev/null 2>&1; then
	fail "Port ${PLAYGROUND_PORT} is already in use; choose NPCINK_PLAYGROUND_PORT=<free-port>."
fi

TEMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/npcink-cloud-addon-playground.XXXXXX")"
SERVER_LOG="${TEMP_DIR}/server.log"
RESULT_JSON="${TEMP_DIR}/result.json"
PLUGIN_MOUNT="${ROOT_DIR}:/wordpress/wp-content/plugins/npcink-cloud-addon"
if [ "${NPCINK_PLAYGROUND_RELEASE:-0}" = 1 ]; then
	# No source tree is visible to the plugin: a missing release file must fail activation.
	php "${ROOT_DIR}/scripts/verify-release.php"
	mkdir "${TEMP_DIR}/release"
	cp "${ROOT_DIR}/build/npcink-cloud-addon.zip" "${TEMP_DIR}/release/"
	PLUGIN_MOUNT="${TEMP_DIR}/release:/npcink-release"
	BLUEPRINT="${ROOT_DIR}/tests/playground/release.json"
fi

if [[ "${PLAYGROUND_WP_VERSION}" == https://* ]]; then
	PLAYGROUND_CACHE_ROOT="$(node -p 'require("os").homedir() + "/.wordpress-playground"')"
	PLAYGROUND_WP_CACHE_KEY="$(node -e 'const crypto = require("crypto"); process.stdout.write("custom-" + crypto.createHash("sha1").update(process.argv[1]).digest("hex").slice(0, 8));' "${PLAYGROUND_WP_VERSION}")"
	PLAYGROUND_WP_CACHE_FILE="${PLAYGROUND_CACHE_ROOT}/${PLAYGROUND_WP_CACHE_KEY}.zip"
	mkdir -p "${PLAYGROUND_CACHE_ROOT}"
	if [ ! -f "${PLAYGROUND_WP_CACHE_FILE}" ] || ! unzip -tqq "${PLAYGROUND_WP_CACHE_FILE}" >/dev/null 2>&1; then
		echo "[prepare] Downloading pinned WordPress archive into the persistent Playground cache."
		PLAYGROUND_WP_CACHE_PARTIAL="${PLAYGROUND_WP_CACHE_FILE}.partial"
		if ! curl --location --fail --silent --show-error --retry 4 --retry-all-errors --connect-timeout 15 --max-time 180 "${PLAYGROUND_WP_VERSION}" --output "${PLAYGROUND_WP_CACHE_PARTIAL}"; then
			rm -f "${PLAYGROUND_WP_CACHE_PARTIAL}"
			fail 'Playground environment download failed before plugin boot; verify access to the pinned WordPress archive and retry.'
		fi
		if ! unzip -tqq "${PLAYGROUND_WP_CACHE_PARTIAL}" >/dev/null 2>&1; then
			rm -f "${PLAYGROUND_WP_CACHE_PARTIAL}"
			fail 'Downloaded WordPress archive failed ZIP verification.'
		fi
		mv "${PLAYGROUND_WP_CACHE_PARTIAL}" "${PLAYGROUND_WP_CACHE_FILE}"
	fi
fi

echo "== WordPress Playground smoke (CLI ${PLAYGROUND_CLI_VERSION}; WP ${PLAYGROUND_WP_VERSION}; PHP ${PLAYGROUND_PHP_VERSION}) =="
for attempt in 1 2; do
	: >"${SERVER_LOG}"
	: >"${RESULT_JSON}"
	npx --yes "@wp-playground/cli@${PLAYGROUND_CLI_VERSION}" server \
		--port="${PLAYGROUND_PORT}" \
		--site-url="http://127.0.0.1:${PLAYGROUND_PORT}" \
		--wp="${PLAYGROUND_WP_VERSION}" \
		--php="${PLAYGROUND_PHP_VERSION}" \
		--mount-before-install="${PLUGIN_MOUNT}" \
		--mount-before-install="${MU_PLUGIN_DIR}:/wordpress/wp-content/mu-plugins" \
		--blueprint="${BLUEPRINT}" \
		--verbosity=normal >"${SERVER_LOG}" 2>&1 &
	SERVER_PID=$!

	for _ in $(seq 1 90); do
		if curl --location --fail --silent --show-error "http://127.0.0.1:${PLAYGROUND_PORT}${RESULT_PATH}" >"${RESULT_JSON}" 2>/dev/null; then
			break 2
		fi
		if ! kill -0 "${SERVER_PID}" 2>/dev/null; then
			wait "${SERVER_PID}" 2>/dev/null || true
			SERVER_PID=""
			if [ "${attempt}" -lt 2 ] && grep -Fq 'Error: fetch failed' "${SERVER_LOG}"; then
				echo '[retry] Playground dependency fetch failed before WordPress boot; retrying once.' >&2
				break
			fi
			cat "${SERVER_LOG}" >&2
			fail 'WordPress Playground stopped before the smoke route became available.'
		fi
		sleep 1
	done
done

if [ ! -s "${RESULT_JSON}" ]; then
	cat "${SERVER_LOG}" >&2
	fail 'Timed out waiting for the Playground smoke route.'
fi

node -e '
const fs = require("fs");
const result = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));
const expected = {
  plugin_active: true,
  public_api_present: true,
  concrete_client_seam_removed: true,
  connection_state_safe: true,
  connection_commit_safe: true,
  configured: false,
  verified_runtime_client_available: false,
  connector_marker_present: false,
  write_posture: "connector_only_no_direct_wordpress_write",
};
for (const [key, value] of Object.entries(expected)) {
  if (result[key] !== value) {
    throw new Error(`Unexpected ${key}: ${JSON.stringify(result[key])}`);
  }
}
console.log("[ok] Playground activated the addon and preserved its default fail-closed connector boundary.");
' "${RESULT_JSON}"

SITE_KNOWLEDGE_RESULT_JSON="${TEMP_DIR}/site-knowledge-result.json"
if ! curl --location --silent --show-error "http://127.0.0.1:${PLAYGROUND_PORT}${SITE_KNOWLEDGE_RESULT_PATH}" >"${SITE_KNOWLEDGE_RESULT_JSON}"; then
	cat "${SITE_KNOWLEDGE_RESULT_JSON}" >&2 || true
	fail 'WordPress Playground Site Knowledge reconciliation route failed.'
fi
node -e '
const fs = require("fs");
const result = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));
if (result.site_knowledge_reconciliation !== true) {
  throw new Error(`Unexpected Site Knowledge result: ${JSON.stringify(result)}`);
}
console.log("[ok] Playground verified the WordPress ordered reconciliation cursor across 51 same-second rows and a newer row.");
' "${SITE_KNOWLEDGE_RESULT_JSON}"
