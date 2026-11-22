#!/usr/bin/env bash
# Builds the two AxiTrace OpenCart packages.
#
# Usage: scripts/build-zip.sh [output-dir]
#   default output-dir: ../landing-page/public/downloads (monorepo layout)
#   writes <output-dir>/opencart-3/axitrace.ocmod.zip and <output-dir>/opencart-4/axitrace.ocmod.zip,
#   each with a .sha256 next to it.
#
# Both files must be named axitrace.ocmod.zip: OpenCart 4 derives the extension code from the file
# name (admin/controller/marketplace/installer.php).
#
# OpenCart 3 package: upload/** only (the 3.0.x installer copies upload/ into allow-listed
#   directories), with the core in upload/system/library/axitrace/core/ and the storefront JS in
#   upload/catalog/view/javascript/axitrace/.
# OpenCart 4 package: install.json at the root plus admin/, catalog/, system/ (installed into
#   extension/axitrace/), with the core in system/library/axitrace/core/ and the storefront JS in
#   catalog/view/javascript/.
#
# Never shipped: tests/, scripts/, vendor/, build/, dotfiles, composer files, phpunit/phpstan config.
set -euo pipefail

EXT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_DIR="${1:-${EXT_DIR}/../landing-page/public/downloads}"
PACKAGE='axitrace.ocmod.zip'

mkdir -p "${OUT_DIR}"
OUT_DIR="$(cd "${OUT_DIR}" && pwd)"

# install.json: valid JSON, every field OpenCart 4.0.2.3 requires, code axitrace, and the core version.
php -r '
    $manifest = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    foreach (["name", "version", "author", "link", "code"] as $field) {
        if (!isset($manifest[$field]) || !is_string($manifest[$field]) || trim($manifest[$field]) === "") {
            fwrite(STDERR, "oc4/install.json: \"$field\" is missing or empty\n");
            exit(1);
        }
    }
    if ($manifest["code"] !== "axitrace") {
        fwrite(STDERR, "oc4/install.json: code must be axitrace\n");
        exit(1);
    }
    require $argv[2];
    if ($manifest["version"] !== \Axitrace\OpenCart\Core\Version::EXTENSION) {
        fwrite(STDERR, "oc4/install.json version " . $manifest["version"] . " differs from core Version::EXTENSION " . \Axitrace\OpenCart\Core\Version::EXTENSION . "\n");
        exit(1);
    }
' "${EXT_DIR}/oc4/install.json" "${EXT_DIR}/core/src/Version.php"

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT

copy_tree() {
    # copy_tree <source dir> <target dir>: everything except dotfiles and editor leftovers
    mkdir -p "$2"
    rsync -a --exclude='.*' --exclude='*.swp' --exclude='*~' "$1/" "$2/"
}

stage_core() {
    # stage_core <library dir>: core and platform sources, their loaders and the licence
    copy_tree "${EXT_DIR}/core/src" "$1/core/src"
    cp "${EXT_DIR}/core/autoload.php" "$1/core/autoload.php"
    copy_tree "${EXT_DIR}/platform/src" "$1/platform/src"
    copy_tree "${EXT_DIR}/platform/language" "$1/platform/language"
    cp "${EXT_DIR}/platform/autoload.php" "$1/platform/autoload.php"
    cp "${EXT_DIR}/LICENSE" "$1/LICENSE"
}

checksum() {
    if command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1"; else sha256sum "$1"; fi
}

package() {
    # package <staging dir> <output subdir> <entries...>
    local staging="$1" target="${OUT_DIR}/$2"
    shift 2
    mkdir -p "${target}"
    # `zip -r` updates an existing archive in place and never removes entries, so start fresh.
    rm -f "${target}/${PACKAGE}" "${target}/${PACKAGE}.sha256"
    ( cd "${staging}" && zip -r -X -q "${target}/${PACKAGE}" "$@" )
    ( cd "${target}" && checksum "${PACKAGE}" > "${PACKAGE}.sha256" )
    echo "Built:   ${target}/${PACKAGE} ($(du -h "${target}/${PACKAGE}" | cut -f1), sha256 $(cut -d' ' -f1 < "${target}/${PACKAGE}.sha256"))"
}

# --- OpenCart 3 ----------------------------------------------------------------------------------
OC3="${TMP_DIR}/oc3"
copy_tree "${EXT_DIR}/oc3/upload" "${OC3}/upload"
stage_core "${OC3}/upload/system/library/axitrace"
mkdir -p "${OC3}/upload/catalog/view/javascript/axitrace"
cp "${EXT_DIR}/assets/axitrace-storefront.js" "${OC3}/upload/catalog/view/javascript/axitrace/axitrace-storefront.js"
package "${OC3}" opencart-3 upload

# --- OpenCart 4 ----------------------------------------------------------------------------------
OC4="${TMP_DIR}/oc4"
copy_tree "${EXT_DIR}/oc4" "${OC4}"
stage_core "${OC4}/system/library/axitrace"
mkdir -p "${OC4}/catalog/view/javascript"
cp "${EXT_DIR}/assets/axitrace-storefront.js" "${OC4}/catalog/view/javascript/axitrace-storefront.js"
( cd "${OC4}" && ls -A ) > "${TMP_DIR}/oc4-entries"
# shellcheck disable=SC2046
package "${OC4}" opencart-4 $(cat "${TMP_DIR}/oc4-entries")
