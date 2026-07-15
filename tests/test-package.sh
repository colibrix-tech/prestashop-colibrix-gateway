#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARCHIVE_PATH="${ROOT_DIR}/build/colibrix-gateway-prestashop.zip"
EXTRACT_DIR="$(mktemp -d "${TMPDIR:-/tmp}/presta-plugin-package.XXXXXX")"

cleanup() {
  rm -rf "${EXTRACT_DIR}"
}
trap cleanup EXIT

"${ROOT_DIR}/bin/build-package.sh"

test -f "${ARCHIVE_PATH}"

TOP_LEVEL_ENTRIES="$(
  unzip -Z1 "${ARCHIVE_PATH}" \
    | sed '/^$/d' \
    | cut -d/ -f1 \
    | sort -u
)"

if [[ "${TOP_LEVEL_ENTRIES}" != "presta_plugin" ]]; then
  printf 'Archive must contain exactly one top-level presta_plugin directory.\n' >&2
  exit 1
fi

unzip -q "${ARCHIVE_PATH}" -d "${EXTRACT_DIR}"
MODULE_DIR="${EXTRACT_DIR}/presta_plugin"

REQUIRED_PATHS=(
  "presta_plugin.php"
  "composer.json"
  "config.xml"
  "index.php"
  "logo.png"
  "vendor/autoload.php"
  "src/Api/ApiClient.php"
  "src/Payment/OrderManager.php"
  "src/Payment/PayloadFactory.php"
  "src/Persistence/PaymentRepository.php"
  "src/Security/TokenManager.php"
  "controllers/front/notify.php"
  "controllers/front/return.php"
  "controllers/front/validation.php"
  "upgrade/install-1.2.0.php"
  "views/templates/front/error.tpl"
  "views/templates/hook/payment_info.tpl"
  "views/templates/hook/payment_return.tpl"
)

for path in "${REQUIRED_PATHS[@]}"; do
  if [[ ! -f "${MODULE_DIR}/${path}" ]]; then
    printf 'Required runtime file missing from package: %s\n' "${path}" >&2
    exit 1
  fi
done

FORBIDDEN_PATHS=(
  ".git"
  ".github"
  "bin"
  "build"
  "classes"
  "docker"
  "tests"
  "colibrixgateway.php"
)

for path in "${FORBIDDEN_PATHS[@]}"; do
  if [[ -e "${MODULE_DIR}/${path}" ]]; then
    printf 'Development or obsolete path leaked into package: %s\n' "${path}" >&2
    exit 1
  fi
done

while IFS= read -r -d '' php_file; do
  php -l "${php_file}" >/dev/null
done < <(find "${MODULE_DIR}" -type f -name '*.php' -print0)

printf 'Package contract OK: %s\n' "${ARCHIVE_PATH}"
