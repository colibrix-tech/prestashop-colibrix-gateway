#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_DIR="${ROOT_DIR}/build"
ARCHIVE_PATH="${BUILD_DIR}/colibrix-gateway-prestashop.zip"
STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/presta-plugin-build.XXXXXX")"
MODULE_DIR="${STAGING_DIR}/presta_plugin"

cleanup() {
  rm -rf "${STAGING_DIR}"
}
trap cleanup EXIT

if [[ ! -f "${ROOT_DIR}/vendor/autoload.php" ]]; then
  printf 'vendor/autoload.php is missing. Run composer install --no-dev --optimize-autoloader first.\n' >&2
  exit 1
fi

mkdir -p "${BUILD_DIR}" "${MODULE_DIR}"

RUNTIME_FILES=(
  "LICENSE"
  "README.md"
  "presta_plugin.php"
  "composer.json"
  "composer.lock"
  "config.xml"
  "index.php"
  "logo.png"
)

for path in "${RUNTIME_FILES[@]}"; do
  if [[ ! -f "${ROOT_DIR}/${path}" ]]; then
    printf 'Required runtime file is missing: %s\n' "${path}" >&2
    exit 1
  fi

  cp "${ROOT_DIR}/${path}" "${MODULE_DIR}/${path}"
done

RUNTIME_DIRECTORIES=(
  "controllers"
  "src"
  "upgrade"
  "vendor"
  "views"
)

for path in "${RUNTIME_DIRECTORIES[@]}"; do
  if [[ ! -d "${ROOT_DIR}/${path}" ]]; then
    printf 'Required runtime directory is missing: %s\n' "${path}" >&2
    exit 1
  fi

  cp -R "${ROOT_DIR}/${path}" "${MODULE_DIR}/${path}"
done

# Normalize mtimes and strip platform-specific metadata so equivalent source
# trees produce stable archives on developer machines and GitHub runners.
find "${MODULE_DIR}" -exec touch -t 202001010000.00 {} +

rm -f "${ARCHIVE_PATH}"
(
  cd "${STAGING_DIR}"
  COPYFILE_DISABLE=1 zip -X -q -r "${ARCHIVE_PATH}" "presta_plugin"
)

printf 'Built %s\n' "${ARCHIVE_PATH}"
