#!/usr/bin/env bash
# Static checks for the OpenCart Marketplace review rules and the AxiTrace text rules.
#
#   bash scripts/lint-package.sh                       # the shipped source tree (core/, oc3/, oc4/, assets/)
#   bash scripts/lint-package.sh --zip FILE [FILE...]  # built packages: rules 11-12, then 1-10 on the contents
#
# Exit 0 when clean, 1 with one line per violation ("rule N: location: message").
#
#  1. no eval(, exec(, shell_exec(, system(, passthru(, proc_open(, popen(, base64_decode( (bare calls,
#     so curl_exec(, ->exec( and filesystem( pass) and no backtick shell operator in shipped PHP
#  2. no curl_* call or file_get_contents('http...') outside core/src/Http/CurlTransport.php
#  3. no hard-coded host in an http(s):// URL in shipped PHP, twig, JS or JSON other than axitrace.com
#     and stat.axitrace.com
#  4. every PHP file carries the SPDX-License-Identifier: GPL-3.0-or-later header line
#  5. SQL table names always go through the prefix (DB_PREFIX / DbGateway::prefix())
#  6. the cron token is compared with hash_equals(): in the cron controller, or in the core
#     CronResponder the controller delegates to
#  7. no em/en dash (character or HTML entity) in language files, templates, install.json, README.md
#  8. no Polish letters in shipped files (English only)
#  9. no `axitrace-config"` element id without the -opencart infix (the SDK's Shopware adapter owns it)
# 10. no minified or obfuscated JS (a line over 400 characters)
# 11. --zip: file name axitrace.ocmod.zip, under 32 MB, no tests/, vendor/, dotfiles or composer files;
#     OpenCart 3: only upload/ at the top level; OpenCart 4: valid install.json at the root with
#     non-empty name, version, author, link and code axitrace
# 12. --zip, OpenCart 3: every path inside the 3.0.x installer's allow-list of directories
set -euo pipefail

# Byte-wise matching: the dash and letter patterns below are raw UTF-8 byte sequences.
export LC_ALL=C

EXT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MAX_ZIP_BYTES=$((32 * 1024 * 1024))

violations=0

report() {
    # report <rule> <location> <message>
    printf 'rule %s: %s: %s\n' "$1" "$2" "$3"
    violations=$((violations + 1))
}

# --- content rules 1-10 on a tree ----------------------------------------------------------------
# lint_tree <root>: <root> holds core/, oc3/, oc4/, assets/ (source) or an extracted package. The
# rules run in one PHP process (scripts/lint-tree.php); a process per file and rule is far too slow.
lint_tree() {
    local line
    while IFS= read -r line; do
        [ -n "${line}" ] || continue
        printf '%s\n' "${line}"
        violations=$((violations + 1))
    done < <(php "${EXT_DIR}/scripts/lint-tree.php" "$1" || true)
}

# --- package rules 11-12 -------------------------------------------------------------------------
OC3_ALLOWED=(
    'admin/controller/extension/'
    'admin/language/'
    'admin/model/extension/'
    'admin/view/image/'
    'admin/view/javascript/'
    'admin/view/stylesheet/'
    'admin/view/template/extension/'
    'catalog/controller/extension/'
    'catalog/language/'
    'catalog/model/extension/'
    'catalog/view/javascript/'
    'catalog/view/theme/'
    'system/config/'
    'system/library/'
    'image/catalog/'
)

# The 3.0.3.8 installer's test (admin/controller/marketplace/install.php): a destination is safe
# when it is a parent directory of an allowed entry or lies inside one. The installer globs the
# extracted tree, so directory destinations carry no trailing slash; neither do ours.
oc3_path_allowed() {
    local destination="$1" allowed
    for allowed in "${OC3_ALLOWED[@]}"; do
        if [ "${#destination}" -lt "${#allowed}" ] && [ "${allowed:0:${#destination}}" = "${destination}" ]; then
            return 0
        fi
        if [ "${#destination}" -gt "${#allowed}" ] && [ "${destination:0:${#allowed}}" = "${allowed}" ]; then
            return 0
        fi
    done
    return 1
}

lint_zip() {
    local zip="$1" name size entries entry top extract

    name="$(basename "${zip}")"
    [ "${name}" = 'axitrace.ocmod.zip' ] || report 11 "${zip}" "file name must be axitrace.ocmod.zip (OpenCart 4 takes the extension code from it), got ${name}"
    size="$(wc -c < "${zip}" | tr -d ' ')"
    [ "${size}" -lt "${MAX_ZIP_BYTES}" ] || report 11 "${zip}" "package is ${size} bytes, the limit is 32 MB"

    entries="$(zipinfo -1 "${zip}")"
    while IFS= read -r entry; do
        case "/${entry}" in
            */tests/* | */vendor/* | */.* | */composer.json | */composer.lock | */phpunit.xml* | */phpstan.neon*)
                report 11 "${zip}:${entry}" 'development file in the package'
                ;;
        esac
    done <<< "${entries}"

    if grep -qx 'install.json' <<< "${entries}"; then
        # OpenCart 4
        if ! unzip -p "${zip}" install.json | php -r '
            $manifest = json_decode((string) stream_get_contents(STDIN), true);
            if (!is_array($manifest)) { fwrite(STDERR, "install.json is not valid JSON\n"); exit(1); }
            $ok = true;
            foreach (["name", "version", "author", "link"] as $field) {
                if (!isset($manifest[$field]) || !is_string($manifest[$field]) || trim($manifest[$field]) === "") {
                    fwrite(STDERR, "install.json: \"$field\" is missing or empty\n");
                    $ok = false;
                }
            }
            if (($manifest["code"] ?? null) !== "axitrace") { fwrite(STDERR, "install.json: code must be axitrace\n"); $ok = false; }
            exit($ok ? 0 : 1);' 2> "${TMP_DIR}/manifest.err"; then
            while IFS= read -r line; do report 11 "${zip}:install.json" "${line}"; done < "${TMP_DIR}/manifest.err"
        fi
    else
        # OpenCart 3
        while IFS= read -r top; do
            [ "${top}" = 'upload' ] || report 11 "${zip}:${top}" 'OpenCart 3 package: only upload/ may sit at the top level'
        done < <(cut -d/ -f1 <<< "${entries}" | sort -u)
        while IFS= read -r entry; do
            case "${entry}" in
                upload/) continue ;;
                upload/*) entry="${entry%/}"; oc3_path_allowed "${entry#upload/}" || report 12 "${zip}:${entry}" 'outside the OpenCart 3 installer allow-list' ;;
            esac
        done <<< "${entries}"
    fi

    extract="${TMP_DIR}/extract-$((++zip_index))"
    mkdir -p "${extract}"
    unzip -q "${zip}" -d "${extract}"
    lint_tree "${extract}"
}

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT
zip_index=0

if [ "${1:-}" = '--zip' ]; then
    shift
    [ "$#" -gt 0 ] || { echo "usage: $0 --zip FILE [FILE...]" >&2; exit 2; }
    for zip in "$@"; do
        [ -f "${zip}" ] || { echo "No such package: ${zip}" >&2; exit 2; }
        lint_zip "${zip}"
    done
else
    # The shipped source: core/, oc3/, oc4/, assets/ and README.md (rule 7), copied so that only
    # these parts are scanned.
    SHIPPED="${TMP_DIR}/source"
    mkdir -p "${SHIPPED}"
    for part in core platform oc3 oc4 assets README.md; do
        if [ -e "${EXT_DIR}/${part}" ]; then
            cp -R "${EXT_DIR}/${part}" "${SHIPPED}/${part}"
        fi
    done
    lint_tree "${SHIPPED}"
fi

if [ "${violations}" -gt 0 ]; then
    echo "lint-package: ${violations} violation(s)" >&2
    exit 1
fi
echo 'lint-package: OK'
