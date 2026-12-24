#!/usr/bin/env bash
# Builds a zip of the W3PIE Roster Manager plugin that WordPress can install as
# it is (Plugins > Add New Plugin > Upload Plugin). The zip holds one folder,
# w3pie-roster-check/, without the tests, and with the given version stamped in.
#
#   tools/build-plugin-zip.sh 2026.12.24 dist
#
# Writes dist/w3pie-roster-check-2026.12.24.zip and prints its path.
set -euo pipefail

version="${1:?usage: build-plugin-zip.sh VERSION OUTDIR}"
outdir="${2:?usage: build-plugin-zip.sh VERSION OUTDIR}"

if ! [[ "$version" =~ ^[0-9A-Za-z.+-]+$ ]]; then
	echo "Version may only use letters, digits, dots, plus and minus: $version" >&2
	exit 1
fi

root="$(cd "$(dirname "$0")/.." && pwd)"
src="$root/wordpress/w3pie-roster-check"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

mkdir -p "$stage/w3pie-roster-check"
(cd "$src" && tar --exclude='./tests' --exclude='.DS_Store' -cf - .) | tar -xf - -C "$stage/w3pie-roster-check"

main="$stage/w3pie-roster-check/w3pie-roster-check.php"
sed -i -E \
	-e "s/^( \* Version:[[:space:]]+).*/\1${version}/" \
	-e "s/define\( 'W3PIE_ROSTER_CHECK_VERSION', '[^']*' \);/define( 'W3PIE_ROSTER_CHECK_VERSION', '${version}' );/" \
	"$main"
grep -q "^ \* Version: *${version}\$" "$main" || { echo "Version header not stamped" >&2; exit 1; }
grep -q "define( 'W3PIE_ROSTER_CHECK_VERSION', '${version}' );" "$main" || { echo "Version constant not stamped" >&2; exit 1; }

mkdir -p "$outdir"
zip_path="$(cd "$outdir" && pwd)/w3pie-roster-check-${version}.zip"
rm -f "$zip_path"
(cd "$stage" && zip -qrX "$zip_path" w3pie-roster-check)
echo "$zip_path"
